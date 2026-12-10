<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\session;

use actra\yuf\clock\FixedClock;
use actra\yuf\core\RequestMethodEnum;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\session\FileSessionHandler;
use actra\yuf\session\NativeStrictCompanionCookieWriter;
use actra\yuf\session\SameSiteModeEnum;
use actra\yuf\session\SessionSettings;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\session\RecordingStrictCompanionCookieWriter;
use DateTimeImmutable;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`: the `Strict` companion cookie of a session and the refusal of requests
 * that change data without it.
 */
final class StrictCompanionTest extends TestCase
{
    private const string SESSION_NAME = 'yufTestSession';
    private const string COOKIE_NAME = '__Host-' . StrictCompanionTest::SESSION_NAME;
    private const string COMPANION_NAME = '__Host-yufTestSession-strict';
    private const string SESSION_ID = '0123456789abcdef0123456789abcdef';
    private const string COMPANION = 'companion-value-of-the-browser';
    private const int NOW = 1_790_000_200;
    private string $savePath = '';
    private RecordingStrictCompanionCookieWriter $cookieWriter;

    #[Override]
    protected function setUp(): void
    {
        $this->savePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yuf-companion-test-'
            . bin2hex(string: random_bytes(length: 8));
        mkdir(directory: $this->savePath);
        $this->cookieWriter = new RecordingStrictCompanionCookieWriter();
    }

    #[Override]
    protected function tearDown(): void
    {
        $sessionFilePaths = glob(pattern: $this->savePath . DIRECTORY_SEPARATOR . 'sess_*');
        foreach ($sessionFilePaths === false ? [] : $sessionFilePaths as $sessionFilePath) {
            unlink(filename: $sessionFilePath);
        }
        rmdir(directory: $this->savePath);
    }

    /**
     * An existing, trusted session; `null`: without companion hash (from before the mode was turned on).
     */
    private function writeExistingSession(?string $companion, int $sessionCreated = StrictCompanionTest::NOW - 100): void
    {
        $handlerData = [
            'sessionCreated' => $sessionCreated,
            'sessionStarted' => $sessionCreated,
            'trustedRemoteAddress' => '192.0.2.1',
            'trustedUserAgent' => 'Browser',
            'lastActivity' => StrictCompanionTest::NOW - 100,
        ];
        if ($companion !== null) {
            $handlerData['strictCompanionHash'] = hash(algo: 'sha256', data: $companion);
        }
        file_put_contents(
            filename: $this->getSessionFilePath(),
            data: 'yuf|' . serialize(value: ['handler' => $handlerData]) . 'cart|' . serialize(value: 'full'),
        );
    }

    private function getSessionFilePath(): string
    {
        return $this->savePath . DIRECTORY_SEPARATOR . 'sess_' . StrictCompanionTest::SESSION_ID;
    }

    /**
     * @param array<string, string> $cookies
     */
    private function createHandler(
        RequestMethodEnum $method,
        array $cookies,
        SameSiteModeEnum $sameSiteMode = SameSiteModeEnum::LAX_WITH_STRICT_COMPANION,
        string $fetchSite = '',
    ): FileSessionHandler {
        if (array_key_exists(key: StrictCompanionTest::COOKIE_NAME, array: $cookies)) {
            $_COOKIE[StrictCompanionTest::COOKIE_NAME] = $cookies[StrictCompanionTest::COOKIE_NAME];
        }

        return new FileSessionHandler(
            httpRequest: HttpRequestFactory::create(
                method: $method,
                headers: $fetchSite === ''
                    ? ['User-Agent' => 'Browser']
                    : ['User-Agent' => 'Browser', 'Sec-Fetch-Site' => $fetchSite],
                cookies: $cookies,
            ),
            sessionSettings: new SessionSettings(
                savePath: $this->savePath,
                individualName: StrictCompanionTest::SESSION_NAME,
                sameSiteMode: $sameSiteMode,
            ),
            defaultSavePath: '/not/used',
            clock: new FixedClock(now: new DateTimeImmutable(datetime: '@' . StrictCompanionTest::NOW)),
            strictCompanionCookieWriter: $this->cookieWriter,
        );
    }

    /**
     * @return array<string, string>
     */
    private function sessionCookies(?string $companion): array
    {
        $cookies = [StrictCompanionTest::COOKIE_NAME => StrictCompanionTest::SESSION_ID];
        if ($companion !== null) {
            $cookies[StrictCompanionTest::COMPANION_NAME] = $companion;
        }

        return $cookies;
    }

    private function readStoredHash(): mixed
    {
        $yuf = $_SESSION['yuf'] ?? [];

        return is_array(value: $yuf) && is_array(value: $yuf['handler'] ?? null)
            ? $yuf['handler']['strictCompanionHash'] ?? null
            : null;
    }

    #[RunInSeparateProcess]
    public function testNewSessionGetsACompanionAndStoresOnlyItsHash(): void
    {
        $sessionHandler = $this->createHandler(method: RequestMethodEnum::GET, cookies: []);

        $sessionHandler->ensureStarted();
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertCount(1, $this->cookieWriter->cookies);
        $cookie = $this->cookieWriter->cookies[0];
        $this->assertSame(StrictCompanionTest::COMPANION_NAME, $cookie['name']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $cookie['value']);
        $this->assertSame(hash(algo: 'sha256', data: $cookie['value']), $storedHash);
        $this->assertSame('Lax', session_get_cookie_params()['samesite']);
    }

    /**
     * @return array<string, array{RequestMethodEnum}>
     */
    public static function changingMethodProvider(): array
    {
        return [
            'POST' => [RequestMethodEnum::POST],
            'PUT' => [RequestMethodEnum::PUT],
            'PATCH' => [RequestMethodEnum::PATCH],
            'DELETE' => [RequestMethodEnum::DELETE],
        ];
    }

    #[DataProvider('changingMethodProvider')]
    #[RunInSeparateProcess]
    public function testRequestThatChangesDataWithTheCompanionIsAccepted(RequestMethodEnum $method): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: $method,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
        );

        $sessionHandler->ensureStarted();
        $cart = $_SESSION['cart'] ?? null;
        session_write_close();

        $this->assertSame('full', $cart);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    /**
     * @return array<string, array{RequestMethodEnum, ?string}>
     */
    public static function refusedProvider(): array
    {
        return [
            'POST without companion (form post from another site)' => [RequestMethodEnum::POST, null],
            'POST with a wrong companion' => [RequestMethodEnum::POST, 'wrong'],
            'POST with an empty companion' => [RequestMethodEnum::POST, ''],
            'PUT without companion' => [RequestMethodEnum::PUT, null],
            'PATCH without companion' => [RequestMethodEnum::PATCH, null],
            'DELETE without companion' => [RequestMethodEnum::DELETE, null],
        ];
    }

    /**
     * The session is neither read nor changed nor replaced: no new ID, no cookie, the file stays as it was, and every
     * further access is refused, too.
     */
    #[DataProvider('refusedProvider')]
    #[RunInSeparateProcess]
    public function testRequestThatChangesDataWithoutTheCompanionIsRefused(
        RequestMethodEnum $method,
        ?string $companion,
    ): void {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $fileBefore = file_get_contents(filename: $this->getSessionFilePath());
        $sessionHandler = $this->createHandler(method: $method, cookies: $this->sessionCookies(companion: $companion));

        $refusals = 0;
        for ($i = 0; $i < 2; $i++) {
            try {
                $sessionHandler->ensureStarted();
            } catch (UnauthorizedException) {
                $refusals++;
            }
        }
        $sessionHandler->writeClose();

        $this->assertSame(2, $refusals);
        $this->assertSame([], $_SESSION);
        $this->assertFalse($sessionHandler->isStarted());
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame([], $this->cookieWriter->cookies);
        $this->assertSame($fileBefore, file_get_contents(filename: $this->getSessionFilePath()));
    }

    /**
     * A link from another site has the `Lax` session cookie only: the session is resumed.
     */
    #[RunInSeparateProcess]
    public function testReadingRequestWithoutCompanionResumesTheSession(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: null),
            fetchSite: 'cross-site',
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        $cart = $_SESSION['cart'] ?? null;
        $storedHash = $this->readStoredHash();
        $sessionId = session_id();
        session_write_close();

        $this->assertFalse($isStrictContext);
        $this->assertSame('full', $cart);
        $this->assertSame(StrictCompanionTest::SESSION_ID, $sessionId);
        $this->assertSame(hash(algo: 'sha256', data: StrictCompanionTest::COMPANION), $storedHash);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    #[RunInSeparateProcess]
    public function testSessionWithoutCompanionGetsOneOnAReadingRequest(): void
    {
        $this->writeExistingSession(companion: null);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: null),
        );

        $sessionHandler->ensureStarted();
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertCount(1, $this->cookieWriter->cookies);
        $this->assertSame(hash(algo: 'sha256', data: $this->cookieWriter->cookies[0]['value']), $storedHash);
    }

    /**
     * Never on a request that changes data: that would accept a form post from another site.
     */
    #[RunInSeparateProcess]
    public function testSessionWithoutCompanionRefusesARequestThatChangesData(): void
    {
        $this->writeExistingSession(companion: null);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: $this->sessionCookies(companion: 'any'),
        );

        $this->expectException(UnauthorizedException::class);
        try {
            $sessionHandler->ensureStarted();
        } finally {
            $this->assertSame([], $this->cookieWriter->cookies);
        }
    }

    /**
     * A new ID gets a new companion: the old one is not accepted any more.
     */
    #[RunInSeparateProcess]
    public function testNewIdGetsANewCompanion(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
        );

        $sessionHandler->regenerateId();
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertCount(1, $this->cookieWriter->cookies);
        $newCompanion = $this->cookieWriter->cookies[0]['value'];
        $this->assertNotSame(StrictCompanionTest::COMPANION, $newCompanion);
        $this->assertSame(hash(algo: 'sha256', data: $newCompanion), $storedHash);
    }

    /**
     * The 30-minute rotation of the ID also happens on a link from another site.
     */
    #[RunInSeparateProcess]
    public function testRotationOfTheIdGetsANewCompanion(): void
    {
        $this->writeExistingSession(
            companion: StrictCompanionTest::COMPANION,
            sessionCreated: StrictCompanionTest::NOW - 1801,
        );
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: null),
            fetchSite: 'cross-site',
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        $storedHash = $this->readStoredHash();
        $sessionId = session_id();
        session_write_close();

        $this->assertCount(1, $this->cookieWriter->cookies);
        $this->assertSame(hash(algo: 'sha256', data: $this->cookieWriter->cookies[0]['value']), $storedHash);
        $this->assertNotSame(StrictCompanionTest::SESSION_ID, $sessionId);
        // The new companion is for the next request: this one still comes from another site
        $this->assertFalse($isStrictContext);
    }

    /**
     * @return array<string, array{SameSiteModeEnum}>
     */
    public static function modeWithoutCompanionProvider(): array
    {
        return [
            'strict' => [SameSiteModeEnum::STRICT],
            'lax' => [SameSiteModeEnum::LAX],
        ];
    }

    #[DataProvider('modeWithoutCompanionProvider')]
    #[RunInSeparateProcess]
    public function testOtherModesHaveNoCompanion(SameSiteModeEnum $sameSiteMode): void
    {
        $this->writeExistingSession(companion: null);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: $this->sessionCookies(companion: null),
            sameSiteMode: $sameSiteMode,
        );

        $sessionHandler->ensureStarted();
        $cart = $_SESSION['cart'] ?? null;
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertSame('full', $cart);
        $this->assertNull($storedHash);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    /**
     * @return array<string, array{RequestMethodEnum}>
     */
    public static function readOnlyMethodProvider(): array
    {
        return [
            'GET' => [RequestMethodEnum::GET],
            'HEAD' => [RequestMethodEnum::HEAD],
            'OPTIONS' => [RequestMethodEnum::OPTIONS],
        ];
    }

    #[DataProvider('readOnlyMethodProvider')]
    #[RunInSeparateProcess]
    public function testReadOnlyMethodsFromAnotherSiteAreAccepted(RequestMethodEnum $method): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: $method,
            cookies: $this->sessionCookies(companion: null),
            fetchSite: 'cross-site',
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        session_write_close();

        $this->assertFalse($isStrictContext);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    #[RunInSeparateProcess]
    public function testRequestWithTheCompanionIsAStrictContext(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
            fetchSite: 'same-origin',
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        session_write_close();

        $this->assertTrue($isStrictContext);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    /**
     * A new session has nothing to protect.
     */
    #[RunInSeparateProcess]
    public function testNewSessionIsAStrictContext(): void
    {
        $sessionHandler = $this->createHandler(method: RequestMethodEnum::GET, cookies: [], fetchSite: 'cross-site');

        $isStrictContext = $sessionHandler->isStrictContext();
        session_write_close();

        $this->assertTrue($isStrictContext);
    }

    /**
     * @return array<string, array{SameSiteModeEnum, string, bool}>
     */
    public static function strictContextOfOtherModesProvider(): array
    {
        return [
            'strict: its cookie is only sent from the site itself' => [SameSiteModeEnum::STRICT, 'same-origin', true],
            'strict, browser without fetch metadata' => [SameSiteModeEnum::STRICT, '', true],
            // The cookie may be Lax after changeCookieSameSiteToLax() (shared login) or a switch from LAX
            'strict, cross-site' => [SameSiteModeEnum::STRICT, 'cross-site', false],
            'lax: no way to tell' => [SameSiteModeEnum::LAX, 'same-origin', false],
        ];
    }

    #[DataProvider('strictContextOfOtherModesProvider')]
    #[RunInSeparateProcess]
    public function testStrictContextOfAResumedSessionInOtherModes(
        SameSiteModeEnum $sameSiteMode,
        string $fetchSite,
        bool $expected,
    ): void {
        $this->writeExistingSession(companion: null);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: null),
            sameSiteMode: $sameSiteMode,
            fetchSite: $fetchSite,
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        session_write_close();

        $this->assertSame($expected, $isStrictContext);
    }

    /**
     * A request the browser marks as cross-site is never strict, even with the companion (defence in depth).
     */
    #[RunInSeparateProcess]
    public function testCrossSiteRequestWithTheCompanionIsNotAStrictContext(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
            fetchSite: 'cross-site',
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        session_write_close();

        $this->assertFalse($isStrictContext);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    #[RunInSeparateProcess]
    public function testCrossSitePostWithTheCompanionIsRefused(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
            fetchSite: 'cross-site',
        );

        $this->expectException(UnauthorizedException::class);
        $sessionHandler->ensureStarted();
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function lostCompanionProvider(): array
    {
        return [
            'same-origin, missing' => ['same-origin', null],
            'same-origin, wrong' => ['same-origin', 'wrong'],
            'same-site, missing' => ['same-site', null],
            'typed URL or bookmark' => ['none', null],
            'browser without Fetch Metadata' => ['', null],
        ];
    }

    /**
     * A lost companion would lock the user out of all requests that change data, the login included: a request that
     * does not come from another site gets a new one. It is still no strict context itself.
     */
    #[DataProvider('lostCompanionProvider')]
    #[RunInSeparateProcess]
    public function testLostCompanionIsReplacedOnAReadingRequestFromTheSite(string $fetchSite, ?string $companion): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: $companion),
            fetchSite: $fetchSite,
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertFalse($isStrictContext);
        $this->assertCount(1, $this->cookieWriter->cookies);
        $this->assertSame(hash(algo: 'sha256', data: $this->cookieWriter->cookies[0]['value']), $storedHash);
    }

    #[RunInSeparateProcess]
    public function testWrongCompanionOfALinkFromAnotherSiteIsNotReplaced(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: 'wrong'),
            fetchSite: 'cross-site',
        );

        $isStrictContext = $sessionHandler->isStrictContext();
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertFalse($isStrictContext);
        $this->assertSame([], $this->cookieWriter->cookies);
        $this->assertSame(hash(algo: 'sha256', data: StrictCompanionTest::COMPANION), $storedHash);
    }

    /**
     * The companion lives as long as the session cookie (e.g. `session.cookie_lifetime` of the server).
     */
    #[RunInSeparateProcess]
    public function testCompanionHasTheLifetimeOfTheSessionCookie(): void
    {
        ini_set(option: 'session.cookie_lifetime', value: '86400');
        $sessionHandler = $this->createHandler(method: RequestMethodEnum::GET, cookies: []);

        $sessionHandler->ensureStarted();
        session_write_close();

        $this->assertCount(1, $this->cookieWriter->cookies);
        $this->assertSame(StrictCompanionTest::NOW + 86400, $this->cookieWriter->cookies[0]['expires']);
    }

    #[RunInSeparateProcess]
    public function testCompanionEndsWithTheBrowserSessionByDefault(): void
    {
        $sessionHandler = $this->createHandler(method: RequestMethodEnum::GET, cookies: []);

        $sessionHandler->ensureStarted();
        session_write_close();

        $this->assertCount(1, $this->cookieWriter->cookies);
        $this->assertSame(0, $this->cookieWriter->cookies[0]['expires']);
    }

    /**
     * After a new ID, the old companion is refused.
     */
    #[RunInSeparateProcess]
    public function testOldCompanionIsRefusedAfterANewId(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
        );
        $sessionHandler->regenerateId();
        $newSessionId = $sessionHandler->getId();
        session_write_close();
        $_COOKIE = [];
        $nextHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: [
                StrictCompanionTest::COOKIE_NAME => $newSessionId,
                StrictCompanionTest::COMPANION_NAME => StrictCompanionTest::COMPANION,
            ],
        );

        $this->expectException(UnauthorizedException::class);
        $nextHandler->ensureStarted();
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function newSessionOnPostProvider(): array
    {
        return [
            'unknown ID' => [false, 'fedcba9876543210fedcba9876543210'],
            'untrusted client' => [true, StrictCompanionTest::SESSION_ID],
        ];
    }

    /**
     * A request that changes data and gets a new, empty session has nothing to protect: no refusal, a new companion.
     */
    #[DataProvider('newSessionOnPostProvider')]
    #[RunInSeparateProcess]
    public function testPostThatGetsANewSessionIsNotRefused(bool $isUntrustedClient, string $cookieSessionId): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        if ($isUntrustedClient) {
            file_put_contents(
                filename: $this->getSessionFilePath(),
                data: str_replace(
                    search: 's:7:"Browser"',
                    replace: 's:13:"Other browser"',
                    subject: (string) file_get_contents(filename: $this->getSessionFilePath()),
                ),
            );
        }
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: [StrictCompanionTest::COOKIE_NAME => $cookieSessionId],
        );

        $sessionHandler->ensureStarted();
        $cart = $_SESSION['cart'] ?? null;
        $sessionId = session_id();
        session_write_close();

        $this->assertNull($cart);
        $this->assertNotSame(StrictCompanionTest::SESSION_ID, $sessionId);
        $this->assertCount(1, $this->cookieWriter->cookies);
    }

    #[RunInSeparateProcess]
    public function testExpiredSessionOnPostGetsANewSession(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        file_put_contents(
            filename: $this->getSessionFilePath(),
            data: str_replace(
                search: 's:12:"lastActivity";i:' . (StrictCompanionTest::NOW - 100) . ';',
                replace: 's:12:"lastActivity";i:' . (StrictCompanionTest::NOW - 7200) . ';',
                subject: (string) file_get_contents(filename: $this->getSessionFilePath()),
            ),
        );
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: $this->sessionCookies(companion: null),
        );

        $sessionHandler->ensureStarted();
        $cart = $_SESSION['cart'] ?? null;
        session_write_close();

        $this->assertNull($cart);
        $this->assertCount(1, $this->cookieWriter->cookies);
    }

    /**
     * After a refusal, nothing of the session can be used or changed.
     */
    #[RunInSeparateProcess]
    public function testRefusedSessionCannotBeUsedAfterwards(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $fileBefore = file_get_contents(filename: $this->getSessionFilePath());
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::POST,
            cookies: $this->sessionCookies(companion: null),
        );
        try {
            $sessionHandler->ensureStarted();
        } catch (UnauthorizedException) {
        }

        $refusals = 0;
        foreach ([$sessionHandler->getId(...), $sessionHandler->regenerateId(...), $sessionHandler->isStrictContext(...)] as $access) {
            try {
                $access();
            } catch (UnauthorizedException) {
                $refusals++;
            }
        }
        $sessionHandler->changeCookieSameSiteToLax();
        $sessionHandler->writeClose();

        $this->assertSame(3, $refusals);
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame([], $this->cookieWriter->cookies);
        $this->assertSame($fileBefore, file_get_contents(filename: $this->getSessionFilePath()));
    }

    /**
     * The shared login switches the session cookie to `Lax` after a login: the companion and its hash stay.
     */
    #[RunInSeparateProcess]
    public function testSwitchToLaxKeepsTheCompanion(): void
    {
        $this->writeExistingSession(companion: StrictCompanionTest::COMPANION);
        $sessionHandler = $this->createHandler(
            method: RequestMethodEnum::GET,
            cookies: $this->sessionCookies(companion: StrictCompanionTest::COMPANION),
        );
        $sessionHandler->ensureStarted();

        $sessionHandler->changeCookieSameSiteToLax();
        $storedHash = $this->readStoredHash();
        session_write_close();

        $this->assertSame(hash(algo: 'sha256', data: StrictCompanionTest::COMPANION), $storedHash);
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    #[RunInSeparateProcess]
    public function testRefusedAccessStartsNoSession(): void
    {
        $sessionHandler = $this->createHandler(method: RequestMethodEnum::POST, cookies: []);
        $sessionHandler->refuseAccess(reason: 'Refused for the test.');

        try {
            $sessionHandler->ensureStarted();
            StrictCompanionTest::fail('A refused session must not start.');
        } catch (UnauthorizedException $exception) {
            $this->assertSame('Refused for the test.', $exception->getMessage());
        }
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame([], $this->cookieWriter->cookies);
    }

    #[RunInSeparateProcess]
    public function testStartedSessionCannotBeRefused(): void
    {
        $sessionHandler = $this->createHandler(method: RequestMethodEnum::GET, cookies: []);
        $sessionHandler->ensureStarted();

        $this->expectException(LogicException::class);
        $sessionHandler->refuseAccess(reason: 'Too late.');
    }

    /**
     * `__Host-` requires `Secure`, path `/` and no domain: a domain would make browsers drop the cookie.
     */
    public function testNativeWriterSendsTheOptionsOfTheHostPrefix(): void
    {
        $this->assertSame(
            ['expires' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'],
            NativeStrictCompanionCookieWriter::createOptions(expires: 0),
        );
    }
}
