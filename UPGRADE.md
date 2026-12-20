# Upgrade

Changes of yuf, newest first. ⚠️ marks breaking changes: read them before `composer update`. Older versions:
[v11](docs/upgrade/v11.md), [v10](docs/upgrade/v10.md), [v9](docs/upgrade/v9.md), [v8](docs/upgrade/v8.md),
[v7](docs/upgrade/v7.md), [v6](docs/upgrade/v6.md), [v5](docs/upgrade/v5.md), [v4](docs/upgrade/v4.md),
[v3](docs/upgrade/v3.md), [v2](docs/upgrade/v2.md), [v1](docs/upgrade/v1.md), [v0](docs/upgrade/v0.md).

## v12.6.0 (2026-12-20)

- `ViewTestClient` has `pathVarSeparator:` for routes with another separator than `-`.
- `endWithBlankLine:` of `TextMail` and `AbstractMail::setTextBody()`: the text part ends with one empty line, e.g.
  before an attachment (`docs/mail.md`, "Body"). Without it, nothing changes.

## v12.5.0 (2026-12-17)

- Page names with hyphens (`about-us.html`), opt-in per route: `hyphenatedFileTitles:` of `Route` and
  `App::withHtmlRoute()` takes `new ExistingContentFiles()`, `new FileTitleList(fileTitles: [...])` or an own
  `FileTitleLookup`. The longest existing name wins, the rest are path variables; the view class has `__` instead of
  `-` (`about__us`). Without it, nothing changes. Read `docs/views.md`, "Access to pages with hyphens", first.
- `pathVarSeparator:` of `Route` and the three route methods of `App` (`PathVarSeparatorEnum`: `HYPHEN`, the default,
  `UNDERSCORE`, `TILDE`): with another separator than `-`, all page names of the route may contain hyphens
  (`news-archive_2026.html`). The same notes on access apply.
- `requiresView: true` of `Route` and `App::withHtmlRoute()`: a page without view is a 404 instead of its content file
  without view. Recommended for every route whose views check access (`docs/views.md`, "Pages without view").

## v12.4.0 (2026-12-13)

- `AppServiceProvider::getEnvironmentSettings()` (`App`, `CliApp`): a project factory reads its own `.env.php` keys
  without a second argument. Own implementations of the interface add the method.
- `FormMessages::with(...)` replaces single texts, e.g. `FormMessages::german()->with(selectEmptyOption: '…')`.
- A control rendered alone (`$field->render()` of an input, textarea or file field) no longer gets
  `aria-describedby="<name>-error"` / `<name>-info`: only a frame renders those elements. Own frame renderers get the
  control with `createFramedHtmlTag()` instead of `createHtmlTag()` to keep the reference (`docs/forms.md`).
- `HtmlDataObject::addInt()` / `addFloat()` (numbers for `gt`/`lt` of `tst:if`).
- `ParsedInputField::hasReadableValue()`: whether the typed getter of a number, date or time field can be read, e.g.
  for drafts saved with errors (`docs/forms.md`).
- `BaseView::redirectAndExit(uri:)` sends through the response sender of the context (recorded in tests). A project
  base view with an own method of that name renames it or makes it compatible.
- `SearchState::checkString()`, `checkOptionsFilter()`, `checkIntOptionsFilter()`: `preselected:` for a value the page
  chooses (e.g. from its URL); it is remembered even if it equals the default.
- Docs: migration guide from the old framework, project context in views, CLI and opcache notes.

## v12.3.0 (2026-12-13)

- New `CliApp` for CLI scripts and cron jobs: the services of `App` (logger, SMTP mailer, rate limiter, repositories,
  languages) from the same `.env.php`, without request. `App` and `CliApp` implement the new `AppServiceProvider`, so
  a project factory or a library that takes it runs in both (see `docs/setup.md`, "CLI scripts and cron jobs").
- `FileLogger` accepts `httpRequest: null` (CLI): the entry names the script instead of the request.
- New `EnvironmentSettings::fromFile()`; `Core::fromEnvironment()` uses it.

## v12.2.0 (2026-12-12)

- `App` has a clock: `App::fromEnvironment(clock:)` / `fromCore(clock:)` (default `SystemClock`), readable as
  `$app->clock`. `withFileLogger()`, `withFileSessions()`, `getSmtpMailer()`, `getRateLimiter()` and the repositories
  use it without their own `clock:`.
- `getSmtpMailer()`, `getRateLimiter()` and `getLogger()` return one shared object per `App` (also on its copies)
  instead of a new one per call. A listener on the mailer (e.g. the log of sent emails of actra/backend) now sees all
  mails of the project. Remove a `SystemClock`, `RateLimiter` or `SmtpMailer` built by hand in `public/index.php` and
  use the getters (see `docs/setup.md`). Name the log of sent emails in the privacy policy (`docs/mail.md`).
- A mail sent while the `SentMailListener`s run (e.g. the error mail of a logger with the same mailer) is no longer
  reported to them, so a failing listener cannot mail and fail again without end.

## v12.1.1 (2026-12-12)

- `'csp' => 'off'` in `.env.php` is only allowed with `'debug' => true`: without debug, `Core` stops with an
  `UnexpectedValueException`. `reportOnly` stays allowed everywhere (e.g. on stage); keep `enforce` on production.

## v12.1.0 (2026-12-12)

- New optional key `csp` in `.env.php` (`enforce`, `reportOnly`, `off`; default `enforce`): e.g. `'csp' =>
  'reportOnly'` locally sends `Content-Security-Policy-Report-Only` instead of blocking. See `docs/setup.md`.

## v12.0.1 (2026-12-10)

- Logs mask the login hand-over parameters (`loginTicket`, `loginRequest`): values of names that contain `ticket`
  or `loginrequest` are logged as `***`.

## v12.0.0 (2026-12-10)

Security release. Users log in again once after the update (new session cookie name and absolute session lifetime).

### ⚠️ Routes require `requiresLogin:`

`withHtmlRoute()`, `withFileRoute()`, `withJsonRoute()` and `new Route()` require `requiresLogin:` (after
`viewGroup:` / `viewDirectory:`). With `true`, yuf checks before every view of the route that a user is logged in
(login page or 401); the login page is exempt, other public pages are listed in `publicFileTitles:`.

```php
$app->withHtmlRoute(path: '/admin/', viewGroup: 'backend', requiresLogin: true, publicFileTitles: ['passwordReset']);
$app->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);
```

- Backends: `true`, with password reset, login hand-over and other public pages in `publicFileTitles:`. Public
  sites: `false`. The views still check their `requiredAccessRights`.
- Find the calls: `grep -rn "withHtmlRoute\|withFileRoute\|withJsonRoute\|new Route(" app/ tests/`.

### ⚠️ Lock-out after wrong passwords ends after a time

`AuthUser` gets `lastWrongPasswordAttempt:` (new column, e.g. `last_wrong_login_attempt DATETIME NULL`), and the
abstract methods change:

```php
// Before
abstract protected function dbRegisterWrongPasswordAttempt(int $maxAllowedWrongPasswordAttempts): bool;
abstract protected function dbReleaseWrongPasswordAttempt(): void;

// After: count only below the limit or after the lock-out, in one UPDATE (see the doc comment)
abstract protected function dbRegisterWrongPasswordAttempt(
    int $maxAllowedWrongPasswordAttempts,
    DateTimeImmutable $lockedBefore,
    DateTimeImmutable $attemptTime,
): bool;
abstract protected function dbResetWrongPasswordAttempts(): void; // sets 0 and NULL
```

- `Authenticator` requires `clock:`, optional `lockoutSeconds:` (default 900; also on `MicrosoftAuthenticator`).
- `releaseWrongPasswordAttempt()` (`AuthUser`, `Authenticator`) is `resetWrongPasswordAttempts()`. A successful login
  resets the counter.
- Users locked before the update (counter at the limit, no time) get one attempt.

### ⚠️ Microsoft login: authorization code flow with PKCE

`microsoftIdTokenLogin()` is replaced by `microsoftCodeLogin(tenantId:, clientId:, clientSecret:, redirectUri:,
code:, state:)` with the posted `code` and `state`. Register the app as "Web" with a client secret and switch the
implicit grant off. `SsoNonceCookieWriter::set()` and `delete()` lose `$path` (the cookie is `__Host-`, path `/`).
Each callback counts in the login budget of the client IP address. Needs `allow_url_fopen`.

### ⚠️ Rate limits

- `LoginTarget::remote()` and `shared()` require `rateLimiter:` (`$app->getRateLimiter()`, `null` as opt-out): 120
  redirects per client in 10 minutes (`redirectLimit:`). `createLoginUri()` returns `?string`.
- `LoginRateLimit::consumeCode()` and `Authenticator::consumeCodeAttempt()` require `userName:`, the pending user
  from the session (never from the form); codes are also limited per account (`codeAccountLimits:`, default 10 per
  hour). Invalidate a code after a few wrong tries.

### ⚠️ Sessions

- The session cookie is `__Host-<individualName or PHPSESSID>` (path `/`, no domain). `individualName` must match
  `^[A-Za-z][A-Za-z0-9_-]{0,63}$`. JavaScript or proxies that read the cookie by name use the new name.
- Sessions end 12 hours after their start (`SessionSettings(maxAbsoluteLifeTime:)`, at least `maxLifeTime`).

### ⚠️ HSTS on every response

`HttpResponse::createResponseFromString()`, `createResponseFromFilePath()`, `FileHandler::output()`,
`CsvFile::pushDownloadAndExit()` and `DbResultTable::exportCsv()` require `securityHeaderSettings:`, so JSON, text and
files send the same `Strict-Transport-Security` as the pages. In a view: `$this->context->securityHeaderSettings`
(`null`: no HSTS header).

### ⚠️ Other breaking changes

- `HtmlSanitizer` always removes `iframe`, `noscript`, `noembed`, `noframes`, `xmp` and `plaintext` with their
  content; listing them in `allowedTags` throws.
- `NavigationItem` encodes `href`: pass plain URLs (`&`, not `&amp;`).
- `loadSubTpl` with a path from the template data throws unless it is an `.html` file below the base directory of
  the project. `TemplateTagCollection::createDefault()` requires `templateBaseDirectory:`.
- HTML pages send `Cross-Origin-Opener-Policy: same-origin`, a restrictive `Permissions-Policy` and
  `X-Frame-Options`. Pages with payment popups, camera or geolocation configure them with
  `App::withSecurityHeaders(new SecurityHeaderSettings(…))`.
- Mailbox: `fetchMessage()` throws `ImapMessageTooLargeException` above `ImapSettings::$maxMessageBytes` (new, default
  25 MB); catch it and move the mail.

### Other changes

- The pointer of a `FileField` contains a hash of its rules: uploads of a form open during the update are lost once.
- A form submit rejected as spam deletes the uploads of that request (`FileField::discardNewUploads()`). With a
  `FormRateLimit`, an accepted submit uses up its render time; forms rendered before the update count as expired
  once.
- New `PublicHostResolver` and `PublicIpAddress::isPublic()` for URLs from users; pinned cURL requests abort on any
  other address and ignore proxy variables.
- New optional `DbSettings(tlsCaFile:)` / `.env.php` key `db.<name>.tlsCaFile` for database servers on other hosts.
  Settings hide the password in dumps.
- New `JsonUtils::convertToJsonForHtml()` for JSON inside HTML.
- Logs: POST values and SMTP message contents are no longer logged; log lines escape line breaks and control
  characters.
- SMTP and IMAP require TLS 1.2 or newer.
- Template cache, log and Core directories are created with `0750` (files `0640`): if the deploy user also writes
  there, clear the cache as the PHP user.
- The account key of the login rate limit is normalized (accents, case): running windows start fresh.

