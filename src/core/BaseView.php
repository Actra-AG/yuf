<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\auth\AccessRightCollection;
use actra\yuf\auth\AuthUser;
use actra\yuf\auth\UnauthorizedAccessRightException;
use actra\yuf\auth\UnauthorizedIpAddressException;
use actra\yuf\common\JsonUtils;
use actra\yuf\common\SimpleXmlExtended;
use actra\yuf\datacheck\Sanitizer;
use actra\yuf\datacheck\validatorTypes\IpValidator;
use actra\yuf\db\Repositories;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlDocument;
use actra\yuf\request\JsonRequestBody;
use actra\yuf\response\HttpErrorResponseContent;
use actra\yuf\response\HttpSuccessResponseContent;
use LogicException;
use stdClass;
use Throwable;

/**
 * Extension point: every view of a project extends it (abstract; the constructor is protected, a view passes its
 * view group, IP whitelist, access rights and input parameters). A view that takes path vars (`event-1.html`) sets
 * `protected const int MAX_ALLOWED_PATH_VARS = 1;`; more path vars than allowed are a 404.
 */
abstract class BaseView
{
    /** How many path vars the view takes (`event-1.html`: 1); a request with more is a 404 */
    protected const int MAX_ALLOWED_PATH_VARS = 0;

    /**
     * @param array<string> $ipWhitelist IP addresses and ranges the view may be called from (see
     *     `IpValidator::isInWhitelist()`), empty for all
     */
    protected function __construct(
        protected readonly ViewContext $context,
        string $requiredViewGroupName,
        array $ipWhitelist,
        ?AuthUser $authUser,
        AccessRightCollection $requiredAccessRights,
        private readonly InputParameterCollection $inputParameterCollection,
    ) {
        $viewGroup = $context->route->viewGroup;
        if ($viewGroup !== $requiredViewGroupName) {
            throw new LogicException(
                message: 'View group needs to be ' . $requiredViewGroupName . ' instead of ' . $viewGroup,
            );
        }
        $ipAddress = $context->httpRequest->getRemoteAddress();
        if (
            count(value: $ipWhitelist) > 0
            && !IpValidator::isInWhitelist(
                whiteList: $ipWhitelist,
                ipAddressToCheck: $ipAddress,
            )
        ) {
            throw new UnauthorizedIpAddressException(message: 'Invalid IP address ' . $ipAddress);
        }
        if (
            !$requiredAccessRights->isEmpty()
            && (
                $authUser === null
                || !$authUser->hasOneOfRights(accessRightCollection: $requiredAccessRights)
            )
        ) {
            throw new UnauthorizedAccessRightException(isNotLoggedIn: $authUser === null);
        }
        foreach ($inputParameterCollection->listRequiredParameters() as $inputParameter) {
            if ($this->isInputMissing(inputParameter: $inputParameter)) {
                if ($context->content->getContentType()->isHtml()) {
                    throw new NotFoundException();
                }
                $this->setErrorResponseContent(
                    errorMessage: 'missing or empty mandatory parameter: ' . $inputParameter->name,
                );

                return;
            }
        }
    }

    /**
     * Whether the value of the parameter is missing in its source, an empty text or an empty array.
     */
    private function isInputMissing(InputParameter $inputParameter): bool
    {
        $text = $this->readInputString(inputParameter: $inputParameter);
        if ($text !== null) {
            return $text === '';
        }
        $array = $this->readInputArray(inputParameter: $inputParameter);

        return $array === null || $array === [];
    }

    private function readInputString(InputParameter $inputParameter): ?string
    {
        $httpRequest = $this->context->httpRequest;

        return match ($inputParameter->source) {
            InputSourceEnum::QUERY => $httpRequest->getQueryString(name: $inputParameter->name),
            InputSourceEnum::POST => $httpRequest->getPostString(name: $inputParameter->name),
        };
    }

    /**
     * @return ?array<array-key, mixed>
     */
    private function readInputArray(InputParameter $inputParameter): ?array
    {
        $httpRequest = $this->context->httpRequest;

        return match ($inputParameter->source) {
            InputSourceEnum::QUERY => $httpRequest->getQueryArray(name: $inputParameter->name),
            InputSourceEnum::POST => $httpRequest->getPostArray(name: $inputParameter->name),
        };
    }

    /** `MAX_ALLOWED_PATH_VARS` of the view class */
    final public function getMaxAllowedPathVars(): int
    {
        return static::MAX_ALLOWED_PATH_VARS;
    }

    protected function setContent(string $contentString): void
    {
        $this->context->content->setContent(contentString: $contentString);
    }

    abstract public function execute(): void;

    public function getInputDomain(string $keyName): ?string
    {
        $value = $this->getInputString(keyName: $keyName);
        if ($value === null) {
            return null;
        }

        return Sanitizer::domain(input: $value);
    }

    /**
     * @throws LogicException if the view does not declare the input parameter
     */
    private function getDefinedInputParameter(string $parameterName): InputParameter
    {
        return $this->inputParameterCollection->findParameter(name: $parameterName)
            ?? throw new LogicException(message: 'Access to not defined input parameter "' . $parameterName . '"');
    }

    public function getInputString(string $keyName): ?string
    {
        return $this->readInputString(inputParameter: $this->getDefinedInputParameter(parameterName: $keyName));
    }

    public function getInputInteger(string $keyName): ?int
    {
        $inputParameter = $this->getDefinedInputParameter(parameterName: $keyName);

        return match ($inputParameter->source) {
            InputSourceEnum::QUERY => $this->context->httpRequest->getQueryInteger(name: $keyName),
            InputSourceEnum::POST => $this->context->httpRequest->getPostInteger(name: $keyName),
        };
    }

    public function getInputFloat(string $keyName): ?float
    {
        $inputParameter = $this->getDefinedInputParameter(parameterName: $keyName);

        return match ($inputParameter->source) {
            InputSourceEnum::QUERY => $this->context->httpRequest->getQueryFloat(name: $keyName),
            InputSourceEnum::POST => $this->context->httpRequest->getPostFloat(name: $keyName),
        };
    }

    /**
     * @return ?array<array-key, mixed>
     */
    public function getInputArray(string $keyName): ?array
    {
        return $this->readInputArray(inputParameter: $this->getDefinedInputParameter(parameterName: $keyName));
    }

    protected function setContentType(ContentType $contentType): void
    {
        $this->context->content->setContentType(contentType: $contentType);
    }

    protected function getPathVar(int $nr): ?string
    {
        return $this->context->pathVars->get(nr: $nr);
    }

    /**
     * `null` if the path variable is missing or not strictly an integer (e.g. `"12abc"`, `"+12"`, `" 12"`, overflow).
     */
    protected function getPathVarAsInt(int $nr): ?int
    {
        return $this->context->pathVars->getAsInt(nr: $nr);
    }

    /**
     * For an ID in the URL (`subscription-42.html`): a missing or non-integer value throws a `NotFoundException`.
     */
    protected function getRequiredPathVarAsInt(int $nr): int
    {
        return $this->context->pathVars->getRequiredAsInt(nr: $nr);
    }

    /**
     * The trimmed value; a missing or empty value throws a `NotFoundException`.
     */
    protected function getRequiredPathVarAsString(int $nr): string
    {
        return $this->context->pathVars->getRequiredAsString(nr: $nr);
    }

    /**
     * For a page whose content only depends on data with a known version (no session data, no CSRF token): answers
     * `304 Not Modified` before anything is rendered if the browser has this version, else the response carries the
     * version as ETag and the browser revalidates it on the next request. Call it first in `execute()`.
     *
     * Without effect if the request started the session already (the page may contain personal data); the response is
     * not stored either if the view starts the session later (e.g. a form with CSRF protection).
     *
     * @param string $dataVersion Everything the page depends on: e.g. the `updated_at` of the article, the language and
     *                            the version of the application (so a deployment with changed templates is seen). On a
     *                            route with `usesRequestLanguage`, yuf adds the language of the request itself
     */
    protected function respondNotModifiedIfUnchanged(string $dataVersion): void
    {
        if ($this->context->sessionHandler?->isStarted() === true) {
            return;
        }
        if ($this->context->route->usesRequestLanguage) {
            // The same path has another content per language
            $language = $this->context->locale->language;
            $dataVersion .= '|' . ($language === null ? '' : $language->code);
        }
        $eTag = hash(algo: 'sha256', data: $dataVersion);
        if (HttpResponse::isETagCurrent(httpRequest: $this->context->httpRequest, eTag: $eTag)) {
            HttpResponse::createNotModifiedResponse(eTag: $eTag)->sendAndExit(
                responseSender: $this->context->responseSender,
            );
        }
        $this->context->content->setETag(eTag: $eTag);
    }

    /**
     * Sends a redirect and ends the view (`HttpResponse::redirectAndExit()` with the request and the response sender
     * of the context, so a test records it with `RecordingResponseSender`). An absolute URI is used as it is: never
     * pass input of the request (open redirect); a return target from the request must be a path that starts with `/`
     * and not `//` (see `LoginRedirect::findReturnPath()`).
     *
     * @param bool $sameSiteLax Sends the session cookie with `SameSite=Lax`, so it comes back from another site (e.g.
     *     after a payment provider)
     */
    protected function redirectAndExit(
        string $uri,
        HttpStatusCodeEnum $httpStatusCode = HttpStatusCodeEnum::HTTP_SEE_OTHER,
        bool $sameSiteLax = false,
    ): never {
        HttpResponse::redirectAndExit(
            relativeOrAbsoluteUri: $uri,
            httpRequest: $this->context->httpRequest,
            httpStatusCode: $httpStatusCode,
            sameSiteLaxSessionHandler: $sameSiteLax ? $this->context->sessionHandler : null,
            responseSender: $this->context->responseSender,
        );
    }

    protected function getHtmlDocument(): HtmlDocument
    {
        return $this->context->getHtmlDocument();
    }

    /**
     * The repositories of `App::withRepositories()`. A project with its own class narrows the return type once in
     * its base view, e.g. `protected function repositories(): ProjectRepositories` with an `instanceof` check.
     *
     * @throws LogicException if none are set
     */
    protected function repositories(): Repositories
    {
        return $this->context->getRepositories();
    }

    /**
     * The project context of `App::withProjectContext()`. The base view of the project narrows the return type once,
     * e.g. `protected function projectContext(): ProjectContext` with an `instanceof` check.
     *
     * @throws LogicException if none is set
     */
    protected function projectContext(): object
    {
        return $this->context->getProjectContext();
    }

    protected function setContentByXmlObject(SimpleXmlExtended $xmlObject): void
    {
        $xml = $xmlObject->asXML();
        if ($xml === false) {
            throw new LogicException(message: 'The XML object cannot be converted to a string');
        }
        $this->setContent(contentString: $xml);
    }

    protected function setContentByJsonObject(stdClass $jsonObject): void
    {
        $this->setContent(contentString: JsonUtils::convertToJsonString(valueToConvert: $jsonObject));
    }

    protected function setSuccessResponseContent(
        stdClass $data = new stdClass(),
        bool $sendAndExit = false,
    ): void {
        $contentType = $this->context->content->getContentType();
        if ($contentType->isJson()) {
            $httpSuccessResponseContent = HttpSuccessResponseContent::createJsonResponseContent(
                data: $data,
            );
        } elseif ($contentType->isTxt() || $contentType->isCsv()) {
            $httpSuccessResponseContent = HttpSuccessResponseContent::createTextResponseContent(
                data: $data,
            );
        } else {
            throw new LogicException(message: 'Invalid contentType: ' . $contentType->type);
        }
        if (!$sendAndExit) {
            $this->setContent(contentString: $httpSuccessResponseContent->content);
            return;
        }
        HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: $httpSuccessResponseContent->content,
            contentType: $contentType,
            httpRequest: $this->context->httpRequest,
            securityHeaderSettings: $this->context->securityHeaderSettings,
        )->sendAndExit(responseSender: $this->context->responseSender);
    }

    protected function setErrorResponseContent(
        string $errorMessage,
        HttpStatusCodeEnum $httpStatusCode = HttpStatusCodeEnum::HTTP_BAD_REQUEST,
        int|string|null $errorCode = null,
        ?stdClass $data = null,
        bool $sendAndExit = false,
    ): void {
        $contentHandler = $this->context->content;
        $contentType = $contentHandler->getContentType();
        if ($contentType->isJson()) {
            $httpErrorResponseContent = HttpErrorResponseContent::createJsonResponseContent(
                errorMessage: $errorMessage,
                errorCode: $errorCode,
                data: $data,
            );
        } elseif ($contentType->isTxt() || $contentType->isCsv()) {
            $httpErrorResponseContent = HttpErrorResponseContent::createTextResponseContent(
                errorMessage: $errorMessage,
                errorCode: $errorCode,
            );
        } else {
            throw new LogicException(message: 'Invalid contentType: ' . $contentType->type);
        }
        if (!$sendAndExit) {
            $this->setContent(contentString: $httpErrorResponseContent->content);
            $contentHandler->httpStatusCode = $httpStatusCode;
            return;
        }
        HttpResponse::createResponseFromString(
            httpStatusCode: $httpStatusCode,
            contentString: $httpErrorResponseContent->content,
            contentType: $contentType,
            httpRequest: $this->context->httpRequest,
            securityHeaderSettings: $this->context->securityHeaderSettings,
        )->sendAndExit(responseSender: $this->context->responseSender);
    }

    protected function getJsonRequestBody(): JsonRequestBody
    {
        try {
            return $this->context->getJsonRequestBody();
        } catch (Throwable $throwable) {
            $this->setErrorResponseContent(
                errorMessage: $throwable->getMessage(),
                errorCode: $throwable->getCode(),
                sendAndExit: true,
            );
            exit;
        }
    }
}
