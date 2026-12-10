<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\form\component\field;

use actra\yuf\form\component\FormField;
use actra\yuf\form\FormInput;
use actra\yuf\form\FormRenderer;
use actra\yuf\form\model\UploadedFile;
use actra\yuf\form\model\UploadInput;
use actra\yuf\form\renderer\FileFieldRenderer;
use actra\yuf\form\upload\FileTypeDetector;
use actra\yuf\form\upload\FileUploadStorage;
use actra\yuf\form\upload\FinfoFileTypeDetector;
use actra\yuf\form\upload\ImageReencoder;
use actra\yuf\form\upload\UploadFileType;
use actra\yuf\html\HtmlEncoder;
use actra\yuf\html\HtmlText;
use InvalidArgumentException;
use Override;

/**
 * Uploads one or several files. The value is the list of the files uploaded so far (`getFiles()`, key = hash of the
 * stored path), kept in a `FileUploadStorage` between the requests of the form, so a failed validation does not make
 * the user upload the files again. The field has no setter: files only come in with the request.
 *
 * Every upload is checked before it is stored: size (`maxFileSize`) and type. The type is detected from the content
 * of the file (`FileTypeDetector`), never taken from the client, and must be one of the `allowedFileTypes` together
 * with the extension of the client file name. `UploadedFile::$type` is the detected type. With an `ImageReencoder`,
 * stored images are written again from their pixels (no metadata, nothing appended); an image that cannot be
 * re-encoded is removed and rejected.
 */
final class FileField extends FormField
{
    public private(set) string $uniqueSessFileStorePointer;
    private readonly FileUploadStorage $storage;
    /** @var array<string, UploadedFile> */
    private array $files = [];
    /** @var list<string> The hashes of the files uploaded with this request */
    private array $newFileHashes = [];
    private ?string $deleteFileHash = null;

    /**
     * @param HtmlText|null $requiredError NULL, if file upload is not required, otherwise the error message if no
     *                                     file was uploaded
     * @param int $maxFileUploadCount Maximal amount of allowed files (at least 1, 1 by default) with that field
     * @param ?HtmlText $tooManyFilesErrMsg Individual error message if more than allowed amount of files are uploaded.
     *                                      Placeholder [max] will be replaced by the max amount. Default:
     *                                      `FormMessages::tooManyFiles`
     * @param HtmlText|null $alreadyExistsErrorMessage Individual error message if a file with that name has been
     *                                                 uploaded already. Placeholder [fileName]. Default:
     *                                                 `FormMessages::duplicateFile`
     * @param FileUploadStorage $storage Where the files are kept between the requests (the production one is
     *                                   `SessionFileUploadStorage`, with a private directory outside the document
     *                                   root)
     * @param list<UploadFileType> $allowedFileTypes The accepted kinds of files (at least one); everything else is
     *                                               rejected, e.g. `[UploadFileType::pdf(), UploadFileType::jpeg()]`
     * @param int $maxFileSize The maximal size of one file in bytes (more than 0, 10 MB by default)
     * @param FileTypeDetector $fileTypeDetector Detects the type of an uploaded file from its content
     * @param ?ImageReencoder $imageReencoder Re-encodes the stored images of the types it supports (e.g.
     *                                        `GdImageReencoder`); `null` stores them as uploaded
     * @throws InvalidArgumentException If `$allowedFileTypes` is empty or `$maxFileSize` or `$maxFileUploadCount` is
     *     not positive
     */
    public function __construct(
        string $name,
        HtmlText $label,
        FileUploadStorage $storage,
        public readonly array $allowedFileTypes,
        ?HtmlText $requiredError = null,
        public readonly int $maxFileUploadCount = 1,
        private readonly ?HtmlText $tooManyFilesErrMsg = null,
        private readonly ?HtmlText $alreadyExistsErrorMessage = null,
        private readonly int $maxFileSize = 10 * 1024 * 1024,
        private readonly FileTypeDetector $fileTypeDetector = new FinfoFileTypeDetector(),
        private readonly ?ImageReencoder $imageReencoder = null,
    ) {
        if ($this->allowedFileTypes === []) {
            throw new InvalidArgumentException(message: 'A file field needs at least one allowed file type.');
        }
        if ($this->maxFileSize < 1) {
            throw new InvalidArgumentException(message: 'The maximal file size must be more than 0 bytes.');
        }
        if ($this->maxFileUploadCount < 1) {
            throw new InvalidArgumentException(message: 'The maximal file upload count must be at least 1.');
        }
        $this->storage = $storage;
        $this->uniqueSessFileStorePointer = $this->createPointerPrefix(name: $name)
            . bin2hex(string: random_bytes(length: 16));
        // Only pointers issued to the user are taken over from a request (`readPointer()`)
        $this->storage->issue(pointer: $this->uniqueSessFileStorePointer);
        parent::__construct(
            name: $name,
            label: $label,
            labelInfoText: $this->maxFileUploadCount === 1 ? null : HtmlText::fromHtml(
                html: '(max. ' . $this->maxFileUploadCount . ')',
            ),
        );
        if ($requiredError !== null) {
            $this->addRequiredRule(errorMessage: $requiredError);
        }
    }

    private function isPointerOfThisField(string $pointer): bool
    {
        $pattern = '/^' . preg_quote(str: $this->createPointerPrefix(name: $this->name), delimiter: '/')
            . '[0-9a-f]{32}$/D';

        return preg_match(pattern: $pattern, subject: $pointer) === 1;
    }

    /**
     * `<name>__<hash>__`: the hash covers the exact name and the rules of the field (types, size, count,
     * re-encoding), so a field of another form takes over the files only if it would accept them the same way. Only
     * letters, digits and `_`, as the pointer becomes part of a file path.
     */
    private function createPointerPrefix(string $name): string
    {
        $rules = json_encode(
            value: [
                $name,
                array_map(
                    static fn(UploadFileType $type): array => [$type->mimeTypes, $type->extensions],
                    $this->allowedFileTypes,
                ),
                $this->maxFileSize,
                $this->maxFileUploadCount,
                $this->imageReencoder === null ? null : $this->imageReencoder::class,
            ],
            flags: JSON_THROW_ON_ERROR,
        );

        return preg_replace(pattern: '/[^a-zA-Z\d_]/', replacement: '', subject: $name)
            . '__' . substr(string: hash(algo: 'sha256', data: $rules), offset: 0, length: 16) . '__';
    }

    #[Override]
    public function getDefaultRenderer(): FormRenderer
    {
        return new FileFieldRenderer(fileField: $this);
    }

    /**
     * The files uploaded so far, by hash (`UploadedFile::getHash()`).
     *
     * @return array<string, UploadedFile>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * Reads the request: removes the old files of all forms, takes over the pointer of the form, removes the file the
     * user asked to remove and adds the new uploads. Manipulated upload data adds one error and the rules do not run;
     * the files uploaded before stay. Texts, lists and invalid values posted under the name of the field are ignored.
     */
    #[Override]
    protected function readInput(FormInput $input): void
    {
        $this->storage->removeExpired();
        $files = $this->removeRequestedFile(
            files: $this->storage->load(pointer: $this->uniqueSessFileStorePointer),
        );
        if ($input->hasMalformedUpload(name: $this->name)) {
            $this->rejectInput(errorMessage: $this->messages->invalidInput);
        } else {
            $files = $this->addUploads(files: $files, uploads: $input->getUploads(name: $this->name));
        }
        $this->files = $files;
        $this->storage->save(pointer: $this->uniqueSessFileStorePointer, files: $files);
    }

    /**
     * The pointer of the files and the removal request come with the form, not with the files themselves.
     */
    #[Override]
    protected function readAdditionalInput(FormInput $input): void
    {
        $this->readPointer(input: $input);
        $this->readRemoveRequest(input: $input);
    }

    /**
     * Takes the pointer of the files from the form, but only a pointer of this field (its name, see the constructor)
     * that was issued to this user (the session): any other value (tampered, of another field with other file types,
     * sizes or re-encoding, from another session, expired) is ignored and the field keeps its own new pointer, so it
     * starts with an empty list of files.
     */
    private function readPointer(FormInput $input): void
    {
        $receivedPointer = trim(string: $input->getText(name: $this->name . '_UID') ?? '');
        if (
            $receivedPointer !== ''
            && $this->isPointerOfThisField(pointer: $receivedPointer)
            && $this->storage->isIssued(pointer: $receivedPointer)
        ) {
            $this->uniqueSessFileStorePointer = $receivedPointer;
        }
    }

    /**
     * Referenced usage at `FileFieldRenderer::createHtmlTag()`
     */
    private function readRemoveRequest(FormInput $input): void
    {
        $hash = $input->getText(name: $this->name . '_removeAttachment');
        if ($hash !== null) {
            $this->deleteFileHash = trim(string: $hash);
        }
    }

    /**
     * @param array<string, UploadedFile> $files
     * @return array<string, UploadedFile>
     */
    private function removeRequestedFile(array $files): array
    {
        if ($this->deleteFileHash === null || !array_key_exists(key: $this->deleteFileHash, array: $files)) {
            return $files;
        }
        $this->storage->delete(file: $files[$this->deleteFileHash]);
        unset($files[$this->deleteFileHash]);

        return $files;
    }

    /**
     * @param array<string, UploadedFile> $files
     * @param list<UploadInput> $uploads
     * @return array<string, UploadedFile> The files including the new ones, or the same files if there are too many
     */
    private function addUploads(array $files, array $uploads): array
    {
        // An entry without a file represents "no file selected"
        $newUploads = array_filter(
            array: $uploads,
            callback: static fn(UploadInput $upload): bool => $upload->error !== UPLOAD_ERR_NO_FILE,
        );
        if (count(value: $files) + count(value: $newUploads) > $this->maxFileUploadCount) {
            $this->addError(
                errorMessage: $this->buildMessage(
                    individualMessage: $this->tooManyFilesErrMsg,
                    defaultMessage: $this->messages->tooManyFiles,
                    placeholder: '[max]',
                    replacement: (string) $this->maxFileUploadCount,
                ),
            );

            return $files;
        }
        foreach ($newUploads as $upload) {
            $file = $this->acceptUpload(upload: $upload, files: $files);
            if ($file !== null) {
                $files[$file->getHash()] = $file;
                $this->newFileHashes[] = $file->getHash();
            }
        }

        return $files;
    }

    /**
     * @param array<string, UploadedFile> $files The files of the field so far
     * @return ?UploadedFile `null` (with an error added) if the file was not accepted
     */
    private function acceptUpload(UploadInput $upload, array $files): ?UploadedFile
    {
        if ($upload->error !== UPLOAD_ERR_OK) {
            $this->addFileError(message: $this->getUploadErrorMessage(error: $upload->error), fileName: $upload->name);

            return null;
        }
        if (array_any(array: $files, callback: static fn(UploadedFile $file): bool => $file->name === $upload->name)) {
            $this->addError(
                errorMessage: $this->buildMessage(
                    individualMessage: $this->alreadyExistsErrorMessage,
                    defaultMessage: $this->messages->duplicateFile,
                    placeholder: '[fileName]',
                    replacement: HtmlEncoder::encode(value: $upload->name),
                ),
            );

            return null;
        }
        // Special case from LIVE/PROD:
        if ($upload->size === 0) {
            $this->addFileError(message: $this->messages->fileEmpty, fileName: $upload->name);

            return null;
        }
        if ($upload->size > $this->maxFileSize) {
            $this->addFileError(
                message: str_replace(
                    search: '[maxSize]',
                    replace: FileField::formatSize(bytes: $this->maxFileSize),
                    subject: $this->messages->fileExceedsMaxSize,
                ),
                fileName: $upload->name,
            );

            return null;
        }
        $detectedType = $this->fileTypeDetector->detectMimeType(path: $upload->tmpName);
        if ($detectedType === null || !$this->isTypeAllowed(detectedType: $detectedType, fileName: $upload->name)) {
            $this->addFileError(message: $this->messages->fileTypeNotAllowed, fileName: $upload->name);

            return null;
        }
        $file = $this->storage->store(
            pointer: $this->uniqueSessFileStorePointer,
            upload: $upload,
            detectedType: $detectedType,
        );
        if ($file === null) {
            $this->addFileError(message: $this->messages->fileTechnicalError, fileName: $upload->name);

            return null;
        }

        return $this->reencodeImage(file: $file);
    }

    /**
     * @return ?UploadedFile The file with its new size; `null` (removed, with an error) if it cannot be re-encoded
     */
    private function reencodeImage(UploadedFile $file): ?UploadedFile
    {
        if ($this->imageReencoder === null || !$this->imageReencoder->supports(mimeType: $file->type)) {
            return $file;
        }
        $size = $this->imageReencoder->reencode(path: $file->path, mimeType: $file->type);
        if ($size === null) {
            $this->storage->delete(file: $file);
            $this->addFileError(message: $this->messages->fileTypeNotAllowed, fileName: $file->name);

            return null;
        }

        return new UploadedFile(name: $file->name, type: $file->type, size: $size, path: $file->path);
    }

    private function isTypeAllowed(string $detectedType, string $fileName): bool
    {
        return array_any(
            array: $this->allowedFileTypes,
            callback: static fn(UploadFileType $type): bool => $type->accepts(
                detectedMimeType: $detectedType,
                fileName: $fileName,
            ),
        );
    }

    /**
     * A size in a readable unit (binary, 1 KB = 1024 bytes), e.g. `10 MB`, `1.5 KB`, `512 bytes`, `1 byte`.
     */
    private static function formatSize(int $bytes): string
    {
        foreach (['GB' => 1024 ** 3, 'MB' => 1024 ** 2, 'KB' => 1024] as $unit => $factor) {
            if ($bytes >= $factor) {
                $number = number_format(num: $bytes / $factor, decimals: 1, thousands_separator: '');

                return rtrim(string: rtrim(string: $number, characters: '0'), characters: '.') . ' ' . $unit;
            }
        }

        return $bytes . ($bytes === 1 ? ' byte' : ' bytes');
    }

    private function getUploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => $this->messages->fileTooBig,
            UPLOAD_ERR_PARTIAL => $this->messages->fileIncomplete,
            default => $this->messages->fileTechnicalError,
        };
    }

    private function addFileError(string $message, string $fileName): void
    {
        $this->addError(
            errorMessage: HtmlText::fromHtml(
                html: HtmlEncoder::encodeKeepQuotes(value: $message) . ' ' . HtmlEncoder::encode(
                    value: $fileName,
                ),
            ),
        );
    }

    /**
     * An individual message is HTML, the default message of `FormMessages` is plain text (its quotes stay as they
     * are, like in v3). The replacement must be encoded already.
     */
    private function buildMessage(
        ?HtmlText $individualMessage,
        string $defaultMessage,
        string $placeholder,
        string $replacement,
    ): HtmlText {
        $template = $individualMessage?->render() ?? HtmlEncoder::encodeKeepQuotes(value: $defaultMessage);

        return HtmlText::fromHtml(
            html: str_replace(search: $placeholder, replace: $replacement, subject: $template),
        );
    }

    /**
     * Removes all files older than 2 days (of all forms of this server)
     */
    public function removeOldFiles(): void
    {
        $this->storage->removeExpired();
    }

    /**
     * Deletes the files uploaded with this request (the form was rejected as spam or by the CAPTCHA, so they are not
     * kept for the next attempt); the files of earlier requests stay.
     */
    public function discardNewUploads(): void
    {
        if ($this->newFileHashes === []) {
            return;
        }
        foreach ($this->newFileHashes as $hash) {
            if (array_key_exists(key: $hash, array: $this->files)) {
                $this->storage->delete(file: $this->files[$hash]);
                unset($this->files[$hash]);
            }
        }
        $this->newFileHashes = [];
        $this->storage->save(pointer: $this->uniqueSessFileStorePointer, files: $this->files);
    }

    /**
     * Completely removes the stored files of this field. To be used after successful form processing.
     */
    public function clearData(): void
    {
        $this->storage->clear(pointer: $this->uniqueSessFileStorePointer);
        $this->files = [];
    }

    /**
     * The files uploaded so far, see `getFiles()`.
     *
     * @return list<UploadedFile>
     */
    public function getAddedValues(): array
    {
        return array_values(array: $this->files);
    }

    /**
     * Returns an array with the removed file hash if we removed (or tried to) a file with the current request.
     * This information can be used by the form to prevent from further actions like the final processing.
     *
     * @return list<string>
     */
    public function getRemovedValues(): array
    {
        return $this->deleteFileHash !== null ? [$this->deleteFileHash] : [];
    }

    #[Override]
    public function isValueEmpty(): bool
    {
        return $this->files === [];
    }

    #[Override]
    public function valueHasChanged(): bool
    {
        return $this->files !== [];
    }

    /**
     * A file field has no text value to render.
     */
    #[Override]
    public function renderValue(): string
    {
        return '';
    }
}
