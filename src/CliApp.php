<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf;

use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\common\FileCache;
use actra\yuf\core\AppServices;
use actra\yuf\core\DirectoryPathResolver;
use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\ErrorHandler;
use actra\yuf\core\FileLogger;
use actra\yuf\core\Language;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\Logger;
use actra\yuf\db\Repositories;
use actra\yuf\mailer\AbstractMailer;
use actra\yuf\mailer\SmtpMailer;
use actra\yuf\security\RateLimiter;
use InvalidArgumentException;
use LogicException;
use Override;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * The application of a CLI script (a cron job of the project): the services of `App` from the same `.env.php`
 * (logger, SMTP mailer, rate limiter, repositories, languages), without request, session and routes. A factory of the
 * project that takes an `AppServiceProvider` sets the project up the same way in the front controller and in the
 * script.
 *
 * ```php
 * // bin/cleanup.php, outside the public directory
 * require __DIR__ . '/../vendor/autoload.php';
 *
 * $cliApp = CliApp::fromEnvironment(
 *     envFilePath: __DIR__ . '/../.env.php',
 *     baseDirectory: __DIR__ . '/../',
 *     logMailSenderAddress: 'noreply@example.com',
 * )
 *     ->withLanguage(code: 'en', locale: 'en_GB')
 *     ->withRepositories();
 * ```
 *
 * Every `with…` method returns a changed copy; the copies share the mailer, the rate limiter and the default logger.
 */
final readonly class CliApp implements AppServiceProvider
{
    /**
     * @param list<Language> $languages
     */
    private function __construct(
        public EnvironmentSettings $environmentSettings,
        public string $cacheDirectory,
        public string $logDirectory,
        /** Values that survive the script (e.g. the host name of the server), in `<cache directory>values/` */
        public FileCache $fileCache,
        private string $serverAddress,
        private ?string $logMailSenderAddress,
        #[Override]
        public Clock $clock,
        private AppServices $services,
        private array $languages = [],
        private ?Logger $logger = null,
        private ?Repositories $repositories = null,
    ) {}

    /**
     * Touches no globals and no files except the directories: the factory for tests. Scripts use `fromEnvironment()`.
     *
     * @param string $cacheDirectory An existing directory with a trailing separator
     * @param string $logDirectory An existing directory
     * @param string $serverAddress The IP address of this server: its host name is that of the mails (see
     *     `AbstractMailer`)
     * @param ?string $logMailSenderAddress The default logger mails new issues with the SMTP mailer
     *     (`getSmtpMailer()`) from this address of the project's domain; `null` as explicit opt-out: PHP's `mail()`
     *     from `error@<host name of the server>`, which spam filters often reject (no SPF)
     */
    public static function fromSettings(
        EnvironmentSettings $environmentSettings,
        string $cacheDirectory,
        string $logDirectory,
        string $serverAddress,
        ?string $logMailSenderAddress,
        Clock $clock = new SystemClock(),
    ): CliApp {
        return new CliApp(
            environmentSettings: $environmentSettings,
            cacheDirectory: $cacheDirectory,
            logDirectory: $logDirectory,
            fileCache: new FileCache(directory: $cacheDirectory . 'values', clock: $clock),
            serverAddress: $serverAddress,
            logMailSenderAddress: $logMailSenderAddress,
            clock: $clock,
            services: new AppServices(),
        );
    }

    /**
     * Creates the application of a CLI script like `App::fromEnvironment()` a web request: reads the environment file,
     * sets `error_reporting()` and the time zone, registers the error handler and creates the directories. Call it
     * once per script, after `require 'vendor/autoload.php'`; it is not unit tested (global, once per process). An
     * uncaught exception is logged (`logUncaughtException()`) and ends the script with exit code 1.
     *
     * The directory arguments may contain the placeholders `{BASE_DIRECTORY}` and `{APP_DIRECTORY}`; they are the
     * same directories as those of the web requests (`Core::fromEnvironment()`), so the script shares the cache and the
     * logs.
     *
     * @param string $baseDirectory The directory above the public directory (`__DIR__ . '/../'` in `bin/`): a CLI
     *     script has no `DOCUMENT_ROOT`
     * @param ?string $logMailSenderAddress See `fromSettings()`
     * @param ?string $serverAddress The IP address of this server (the host name of the mails, see `AbstractMailer`);
     *     `null`: the address of the host name of the server (`gethostbyname(gethostname())`)
     * @param Clock $clock See `fromSettings()`
     *
     * @throws LogicException if not called in the CLI
     * @throws UnexpectedValueException if the environment file is invalid
     * @throws RuntimeException if a directory cannot be created
     */
    public static function fromEnvironment(
        string $envFilePath,
        string $baseDirectory,
        ?string $logMailSenderAddress,
        string $appDirectory = '{BASE_DIRECTORY}/app/',
        string $cacheDirectory = '{APP_DIRECTORY}cache/',
        string $logsDirectory = '{APP_DIRECTORY}logs/',
        ?string $serverAddress = null,
        Clock $clock = new SystemClock(),
    ): CliApp {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException(message: 'CliApp runs in the CLI only: web requests use App.');
        }
        $resolvedBaseDirectory = DirectoryPathResolver::createIfNotExists(
            path: $baseDirectory,
            documentRoot: '',
            baseDirectory: '',
            appDirectory: '',
        );
        $resolvedAppDirectory = DirectoryPathResolver::createIfNotExists(
            path: $appDirectory,
            documentRoot: '',
            baseDirectory: $resolvedBaseDirectory,
            appDirectory: '',
        );
        $resolve = static fn(string $path): string => DirectoryPathResolver::createIfNotExists(
            path: $path,
            documentRoot: '',
            baseDirectory: $resolvedBaseDirectory,
            appDirectory: $resolvedAppDirectory,
        );
        $environment = EnvironmentSettings::fromFile(path: $envFilePath);
        error_reporting(error_level: $environment->errorReporting);
        date_default_timezone_set(timezoneId: $environment->timeZone);
        new ErrorHandler()->register();
        if ($serverAddress === null) {
            $hostName = gethostname();
            $serverAddress = $hostName === false ? '' : gethostbyname(hostname: $hostName);
        }

        $cliApp = CliApp::fromSettings(
            environmentSettings: $environment,
            cacheDirectory: $resolve(path: $cacheDirectory),
            logDirectory: $resolve(path: $logsDirectory),
            serverAddress: $serverAddress,
            logMailSenderAddress: $logMailSenderAddress,
            clock: $clock,
        );
        set_exception_handler(callback: static function (Throwable $throwable) use ($cliApp): never {
            fwrite(stream: STDERR, data: $cliApp->logUncaughtException(throwable: $throwable) . PHP_EOL);
            exit(1);
        });

        return $cliApp;
    }

    /**
     * Logs an exception that ends the script (the exception handler of `fromEnvironment()`) with the default logger,
     * like the web requests, and returns the short line the script prints instead of PHP's fatal error: cron mails
     * the output, and a trace can hold arguments (SQL parameters, email addresses).
     *
     * @return string The class of the exception, never its message
     */
    public function logUncaughtException(Throwable $throwable): string
    {
        try {
            $this->getLogger()->logException(throwable: $throwable);
        } catch (Throwable) {
            return 'Uncaught ' . $throwable::class . ': it could not be logged, see the PHP error log.';
        }

        return 'Uncaught ' . $throwable::class . ': see the log of the application (' . $this->logDirectory . ').';
    }

    /**
     * Adds a language of the project, like `App::withLanguage()`: add the languages before the services that take
     * them (`getLanguages()`).
     *
     * @throws LogicException if the code is already added
     */
    public function withLanguage(string $code, string $locale): CliApp
    {
        foreach ($this->languages as $language) {
            if ($language->code === $code) {
                throw new LogicException(message: 'The language "' . $code . '" is already added.');
            }
        }

        return clone($this, ['languages' => [...$this->languages, new Language(code: $code, locale: $locale)]]);
    }

    #[Override]
    public function getEnvironmentSettings(): EnvironmentSettings
    {
        return $this->environmentSettings;
    }

    /** A new collection of the languages added so far */
    #[Override]
    public function getLanguages(): LanguageCollection
    {
        return new LanguageCollection(languages: $this->languages);
    }

    /** Another logger than the default `FileLogger` */
    public function withLogger(Logger $logger): CliApp
    {
        return clone($this, ['logger' => $logger]);
    }

    /**
     * The default `FileLogger` (entries name the script) with a mailer for the new issues or a clock, see
     * `App::withFileLogger()`.
     *
     * @param ?Clock $clock `null`: the clock of the app
     *
     * @throws InvalidArgumentException for a mailer without a valid sender address
     */
    public function withFileLogger(
        ?AbstractMailer $mailer = null,
        string $mailSenderAddress = '',
        ?Clock $clock = null,
    ): CliApp {
        return $this->withLogger(
            logger: $this->createFileLogger(
                mailer: $mailer,
                mailSenderAddress: $mailSenderAddress,
                clock: $clock ?? $this->clock,
            ),
        );
    }

    /**
     * The logger of `withLogger()` or `withFileLogger()`; without one, the default `FileLogger` (`logEmailRecipient`
     * of `.env.php`, the log directory of the web requests, the mailer of `logMailSenderAddress`), created on the
     * first call and the same for all copies. The exception handler of `fromEnvironment()` uses the default logger.
     *
     * @throws UnexpectedValueException|InvalidArgumentException with `logMailSenderAddress` if the mailer cannot be
     *     created (see `getSmtpMailer()`) or the address is invalid
     */
    #[Override]
    public function getLogger(): Logger
    {
        return $this->logger ?? ($this->services->defaultLogger ??= $this->createFileLogger(
            mailer: $this->logMailSenderAddress === null ? null : $this->getSmtpMailer(),
            mailSenderAddress: $this->logMailSenderAddress ?? '',
            clock: $this->clock,
        ));
    }

    /** @see App::getSmtpMailer() */
    #[Override]
    public function getSmtpMailer(?Clock $clock = null): SmtpMailer
    {
        if ($clock === null || $clock === $this->clock) {
            return $this->services->smtpMailer ??= $this->createSmtpMailer(clock: $this->clock);
        }

        return $this->createSmtpMailer(clock: $clock);
    }

    /** @see App::getRateLimiter() */
    #[Override]
    public function getRateLimiter(?Clock $clock = null): RateLimiter
    {
        if ($clock === null || $clock === $this->clock) {
            return $this->services->rateLimiter ??= $this->createRateLimiter(clock: $this->clock);
        }

        return $this->createRateLimiter(clock: $clock);
    }

    /**
     * The databases of the project from `.env.php`, like `App::withRepositories()`.
     *
     * @param class-string<Repositories> $class `Repositories` or a project class that extends it
     */
    public function withRepositories(string $class = Repositories::class): CliApp
    {
        return clone($this, [
            'repositories' => new $class(environmentSettings: $this->environmentSettings, clock: $this->clock),
        ]);
    }

    #[Override]
    public function getRepositories(): Repositories
    {
        return $this->repositories ?? throw new LogicException(
            message: 'No repositories are set: call withRepositories() first.',
        );
    }

    private function createFileLogger(?AbstractMailer $mailer, string $mailSenderAddress, Clock $clock): FileLogger
    {
        return new FileLogger(
            logEmailRecipient: $this->environmentSettings->logEmailRecipient,
            logDirectory: $this->logDirectory,
            httpRequest: null,
            mailer: $mailer,
            clock: $clock,
            mailSenderAddress: $mailSenderAddress,
            // A CLI script has no response: the mail of a new issue is sent at once
            mailAfterResponse: false,
        );
    }

    private function createSmtpMailer(Clock $clock): SmtpMailer
    {
        return AppServices::createSmtpMailer(
            environmentSettings: $this->environmentSettings,
            serverAddress: $this->serverAddress,
            serverNameCache: $this->fileCache,
            clock: $clock,
        );
    }

    private function createRateLimiter(Clock $clock): RateLimiter
    {
        return AppServices::createRateLimiter(
            environmentSettings: $this->environmentSettings,
            cacheDirectory: $this->cacheDirectory,
            clock: $clock,
        );
    }
}
