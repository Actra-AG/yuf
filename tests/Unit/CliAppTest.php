<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit;

use actra\yuf\CliApp;
use actra\yuf\clock\FixedClock;
use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\FileLogger;
use actra\yuf\core\HostPatterns;
use actra\yuf\core\Logger;
use actra\yuf\security\RateLimit;
use actra\yuf\tests\Double\core\CoreWorkDirectory;
use actra\yuf\tests\Double\core\RecordingLogger;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class CliAppTest extends TestCase
{
    private CoreWorkDirectory $workDirectory;

    #[Override]
    protected function setUp(): void
    {
        $this->workDirectory = new CoreWorkDirectory();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->workDirectory->cleanUp();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createCliApp(array $values = [], ?string $logMailSenderAddress = null): CliApp
    {
        return CliApp::fromSettings(
            environmentSettings: new EnvironmentSettings(
                errorReporting: E_ALL,
                timeZone: 'UTC',
                allowedDomains: new HostPatterns(patterns: ['example.com']),
                logEmailRecipient: '',
                debug: false,
                robots: 'noindex',
                values: $values,
            ),
            cacheDirectory: $this->workDirectory->appDirectory . 'cache' . DIRECTORY_SEPARATOR,
            logDirectory: $this->workDirectory->appDirectory . 'logs' . DIRECTORY_SEPARATOR,
            serverAddress: '192.0.2.1',
            logMailSenderAddress: $logMailSenderAddress,
            clock: new FixedClock(now: new DateTimeImmutable(datetime: '2026-12-13 03:00:00 UTC')),
        );
    }

    #[RunInSeparateProcess]
    public function testFromEnvironmentNeedsNoDocumentRoot(): void
    {
        $envFile = $this->workDirectory->baseDirectory . '.env.php';
        file_put_contents(
            filename: $envFile,
            data: '<?php return ' . var_export(value: [
                'defaultTimeZone' => 'Europe/Zurich',
                'allowedDomains' => ['example.com'],
                'logEmailRecipient' => '',
                'debug' => false,
                'robots' => 'noindex',
                'rateLimit.secret' => str_repeat(string: 's', times: 32),
            ], return: true) . ';',
        );

        $cliApp = CliApp::fromEnvironment(
            envFilePath: $envFile,
            baseDirectory: $this->workDirectory->baseDirectory,
            logMailSenderAddress: null,
            serverAddress: '192.0.2.1',
        );

        $this->assertSame('Europe/Zurich', date_default_timezone_get());
        $this->assertSame($this->workDirectory->appDirectory . 'cache' . DIRECTORY_SEPARATOR, $cliApp->cacheDirectory);
        $this->assertSame($this->workDirectory->appDirectory . 'logs' . DIRECTORY_SEPARATOR, $cliApp->logDirectory);
        $this->assertInstanceOf(FileLogger::class, $cliApp->getLogger());
        $cliApp->getRateLimiter()->consume('cron:1', new RateLimit(maxHits: 1, windowSeconds: 60));
        $this->assertDirectoryExists($cliApp->cacheDirectory . 'rateLimit');
    }

    public function testServicesAreSharedByTheCopies(): void
    {
        $cliApp = $this->createCliApp(values: [
            'mailer.hostname' => 'mail.example.com',
            'mailer.username' => 'user',
            'mailer.password' => 'secret',
            'mailer.encryption' => 'implicit_tls',
            'mailer.port' => 465,
            'rateLimit.secret' => str_repeat(string: 's', times: 32),
        ]);
        $copy = $cliApp->withLanguage(code: 'en', locale: 'en_GB');

        $this->assertSame($cliApp->getSmtpMailer(), $copy->getSmtpMailer());
        $this->assertSame($cliApp->getRateLimiter(), $copy->getRateLimiter());
        $this->assertSame($cliApp->getLogger(), $copy->getLogger());
        $this->assertNotSame(
            $cliApp->getSmtpMailer(),
            $cliApp->getSmtpMailer(clock: new FixedClock(now: new DateTimeImmutable())),
        );
    }

    public function testRateLimiterCountsInTheCacheDirectory(): void
    {
        $cliApp = $this->createCliApp(values: ['rateLimit.secret' => str_repeat(string: 's', times: 32)]);
        $limit = new RateLimit(maxHits: 1, windowSeconds: 60);

        $this->assertTrue($cliApp->getRateLimiter()->consume('cron:1', $limit)->isAllowed);
        $this->assertFalse($cliApp->getRateLimiter()->consume('cron:1', $limit)->isAllowed);
        $this->assertDirectoryExists($cliApp->cacheDirectory . 'rateLimit');
    }

    public function testLanguagesAreAddedInOrder(): void
    {
        $languages = $this->createCliApp()
            ->withLanguage(code: 'de', locale: 'de_CH')
            ->withLanguage(code: 'en', locale: 'en_GB')
            ->getLanguages();

        $this->assertSame('de', $languages->getFirstLanguage()->code);
        $this->assertTrue($languages->hasLanguage(languageCode: 'en'));
    }

    public function testLanguageTwiceThrows(): void
    {
        $cliApp = $this->createCliApp()->withLanguage(code: 'en', locale: 'en_GB');

        $this->expectException(LogicException::class);
        $cliApp->withLanguage(code: 'en', locale: 'en_US');
    }

    public function testRepositoriesWithoutWithRepositoriesThrow(): void
    {
        $this->expectException(LogicException::class);
        $this->createCliApp()->getRepositories();
    }

    public function testRepositoriesAreTheSameForAllUses(): void
    {
        $cliApp = $this->createCliApp()->withRepositories();

        $this->assertSame($cliApp->getRepositories(), $cliApp->withLanguage(code: 'en', locale: 'en_GB')->getRepositories());
    }

    public function testClockIsThatOfTheSettings(): void
    {
        $provider = $this->createCliApp();

        $this->assertSame('2026-12-13 03:00:00', $provider->clock->now()->format(format: 'Y-m-d H:i:s'));
        $this->assertSame($provider->environmentSettings, $provider->getEnvironmentSettings());
    }

    public function testUncaughtExceptionIsLoggedAndPrintedWithoutItsMessage(): void
    {
        $logger = new RecordingLogger();
        $exception = new RuntimeException(message: 'Cannot send to person@example.com');

        $line = $this->createCliApp()->withLogger(logger: $logger)->logUncaughtException(throwable: $exception);

        $this->assertSame([$exception], $logger->loggedExceptions);
        $this->assertStringStartsWith('Uncaught RuntimeException: see the log of the application', $line);
        $this->assertStringNotContainsString('person@example.com', $line);
    }

    public function testUncaughtExceptionThatCannotBeLoggedIsPrintedWithoutItsMessage(): void
    {
        $logger = new class implements Logger {
            #[Override]
            public function logException(Throwable $throwable): void
            {
                throw new RuntimeException(message: 'Log directory is not writable');
            }

            #[Override]
            public function logMessage(string $message): void {}
        };

        $line = $this->createCliApp()->withLogger(logger: $logger)->logUncaughtException(
            throwable: new RuntimeException(message: 'Cannot send to person@example.com'),
        );

        $this->assertSame('Uncaught RuntimeException: it could not be logged, see the PHP error log.', $line);
    }

    public function testDefaultLoggerNeedsAValidSenderAddressForTheSmtpMailer(): void
    {
        $cliApp = $this->createCliApp(
            values: [
                'mailer.hostname' => 'mail.example.com',
                'mailer.username' => 'user',
                'mailer.password' => 'secret',
                'mailer.encryption' => 'implicit_tls',
                'mailer.port' => 465,
            ],
            logMailSenderAddress: 'not an address',
        );

        $this->expectException(InvalidArgumentException::class);
        $cliApp->getLogger();
    }
}
