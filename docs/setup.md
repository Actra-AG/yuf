# Setup

## Application entry point

Create `.env.php` based on [.env.example.php](../.env.example.php) and an `index.php` in the document root based on
[index.example.php](../index.example.php). Composer loads all classes: the project maps its own namespace in
`composer.json` (`"autoload": {"psr-4": {"app\\": "app/"}}`).

`App` sets up the application with one line per language and route; everything that differs between environments
(dev, stage, prod) is in `.env.php`, languages and routes are the same everywhere:

```php
require __DIR__ . '/../vendor/autoload.php';

App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026)
    ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
    ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, defaultFileTitle: 'home')
    ->withHtmlRoute(path: '/news/', viewGroup: 'news', requiresLogin: false, defaultFileTitle: 'overview')
    ->withFileRoute(path: '/export/', viewGroup: 'export', requiresLogin: false, contentType: ContentType::createCsv())
    ->run();
```

- `withLanguage()`: before the routes. The first language is the language of every route that names none
  (`languageCode:`). One path per language (`/` and `/en/`) or one path for all languages:
  [Languages](#languages).
- `withHtmlRoute()`: `<path><name>.html` renders `app/view/<viewGroup>/html/<name>.html` with the view class
  `app\view\<viewGroup>\php\<name>` (or the views of `viewFactory:`, e.g. a `ViewMap`). The first HTML route of each
  language is the target of the redirect of `/`. Without any route, `App` serves `app/view/frontend/` at `/`.
  - `defaultFileTitle:` (default `index`) is the page of the path itself. Its file name is redirected permanently
    (301) to the path, so the page has one URL: `/home.html` → `/` with `defaultFileTitle: 'home'`
    (`redirectDefaultFileName: false` serves both).
  - `fileExtension: HtmlFileExtensionEnum::NONE` serves paths without extension (`/about`), e.g. to keep the URLs of a
    site taken over from another system; `.html` is then a 404. Prefer the default `.html`.
  - A `-` in the file name separates path variables ([views.md](views.md#path-variables)): `/about-us` is the page
    `about` with the variable `us`, so a view must allow it (`MAX_ALLOWED_PATH_VARS`) or the request is a 404. For
    pages with a hyphen in their name: `hyphenatedFileTitles:` ([views.md](views.md#hyphens-in-page-names)) or another
    `pathVarSeparator:` ([views.md](views.md#another-separator)).
- `requiresLogin:` (required, all three route methods): `true` checks before every view of the route that a user is
  logged in (`AuthSession::isLoggedIn()`); a visitor without login gets the login page (`withLoginTarget()`) or 401,
  so a page of a backend cannot be left open by a view that forgot its rights. The login page itself is exempt, other
  pages with `publicFileTitles: ['passwordReset']`. `false`: a public route. The views still check their
  `requiredAccessRights`.
- A page without view is a 404. `requiresView: false` (`withHtmlRoute()`) shows its template without view; only for a
  route whose templates are all public ([views.md](views.md#pages-without-view)).
- `withFileRoute()`: CSV, PDF, JSON and other files, only with the extension of the content type.
- `withJsonRoute()`: JSON at paths without extension (`/api/v1/domains`: REST API, webhooks, cron calls); a path with
  extension is a 404.
- `usesRequestLanguage: true` (all three route methods), `withRequestLanguageProvider()`, `withLanguageSwitchRoute()`:
  one path for all languages ([Languages](#languages)).
- `requiresStrictContext: true` (all three route methods) or `withStrictContextByDefault()` (before the routes): a
  guarded route; a link from another site gets a "Continue" page instead of the view. Needs
  `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`
  ([session-and-login.md](session-and-login.md#session-cookie-and-links-from-other-sites)).
  `unguardedFileTitles: ['loginShared']` exempts single pages of a guarded route.
- `acceptsCrossSitePost: true` (all three route methods): the route accepts form posts from other sites (Microsoft
  login, payment provider); others refuse them before the view
  ([session-and-login.md](session-and-login.md#session-cookie-and-links-from-other-sites)).
- `withCsp()`, `withoutSession()`, `withSessionHandler()`, `withLogger()`, `withLoginTarget()`, `withTemplateTags()`,
  `withNavigation()`, `withExceptionHandler()`: the arguments of `Core::prepareHttpResponse()`.
- `withSecurityHeaders(securityHeaderSettings: new SecurityHeaderSettings(…))`: the headers of HTML pages next to the
  CSP. Default: `Cross-Origin-Opener-Policy: same-origin` (`SAME_ORIGIN_ALLOW_POPUPS` for payment popups), a
  `Permissions-Policy` that turns off camera, microphone, geolocation, payment and other device features
  (`permissionsPolicy: 'geolocation=(self)'` to allow one), HSTS without `includeSubDomains` (opt-in). `X-Frame-Options`
  follows `frame-ancestors` of the CSP (`DENY` without CSP). JSON, text and files send the same HSTS: pass
  `$this->context->securityHeaderSettings` to `FileHandler::output()`, `CsvFile::pushDownloadAndExit()`,
  `DbResultTable::exportCsv()` and the `HttpResponse` factories in views.
- `withProjectContext(projectContext: new ProjectContext(…))`: the services of the project for its views
  (`$this->projectContext()`, [views.md](views.md#services-of-the-project)); views need no constructor argument and
  the view factories no `create` closure for it.
- `getSmtpMailer()`: an `SmtpMailer` from `mailer.hostname`, `mailer.username`, `mailer.password`,
  `mailer.encryption` and `mailer.port` of `.env.php` ([mail.md](mail.md)).
- `getRateLimiter()`: the `RateLimiter` of the project (`<cacheDirectory>rateLimit/`, `rateLimit.secret` of
  `.env.php`), for the backend login, public forms and own limits ([rate-limiting.md](rate-limiting.md)).
- `getSmtpMailer()`, `getRateLimiter()` and `getLogger()` create their object on the first call and return the same
  one afterwards, also on the copies the `with…()` methods return: the project, its `ProjectContext` and libraries
  (e.g. `ActraBackend::fromApp()`) share one mailer, one limiter and one logger. Build none of them by hand in
  `public/index.php`. Call `withFileLogger(mailer:)` before handing `getLogger()` to other objects: an object that got
  the logger before keeps it (without the mailer).
- `$app->clock`: the clock of the `App` (`fromEnvironment(clock:)`, default `SystemClock`), used by the logger, the
  sessions, the mailer, the rate limiter and the repositories; pass it to the project's own classes.
- `withRepositories()`: the databases of `.env.php` for the views (`$this->repositories()->db(name: 'main')`);
  `withRepositories(class: ProjectRepositories::class)` with an own class
  ([database.md](database.md#databases-of-the-project)).
- `withFileSessions(sessionSettings: new SessionSettings(maxLifeTime: 43200))`: the default session files with own
  settings.
- `withFileLogger(mailer:, mailSenderAddress:)`: the default `FileLogger` with a mailer
  ([Error log](#error-log)); `clock:` only to replace the clock of the `App`. `getLogger()` returns the logger of the `App` for the project's own classes (e.g. a
  `LoginRateLimit`), so they write the same tickets.
- `fromEnvironment()` takes the directories of `Core::fromEnvironment()`, `viewClassPrefix:` (the namespace of the
  view classes, default `app`) and `clock:`.
- Special cases: `withRoute()` with an own `Route` (its language from `$app->getLanguage(code:)`), `$app->core` for
  the settings and directories, or `Core` directly:

```php
$core = Core::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026);
$core->prepareHttpResponse(routeCollection: $routes)->sendAndExit();
```

Mistakes in the setup (a language added after a route, a route of a language that was not added, two routes with the
same path, a missing `.env.php`) throw at startup with a message that names the fix.

`fromEnvironment()` does everything global, once per process: it registers the error handler, reads the environment
file, sets `error_reporting()` and the time zone, creates the directories and the request from the PHP
globals. A request without HTTPS gets the redirect to HTTPS as response of `prepareHttpResponse()`, but only for an
allowed host (see [Host and client IP address](#host-and-client-ip-address); an unknown host gets a 404 without
redirect). Tests build `Core`
without globals (see [testing.md](testing.md)).

## CLI scripts and cron jobs

A CLI script has no request and no `DOCUMENT_ROOT`, so `App` and `Core` do not run there. `CliApp` gives the script
the services of `App` from the same `.env.php`: `getLogger()` (a `FileLogger` whose entries name the script),
`getSmtpMailer()`, `getRateLimiter()`, `withRepositories()` / `getRepositories()`, `withLanguage()` /
`getLanguages()` and `getEnvironmentSettings()` (own keys of `.env.php`), in the same directories as the web requests. `App` and `CliApp` both implement
`AppServiceProvider`: a factory of the project or a library that takes it (e.g. `ActraBackend::fromApp()` of
actra/backend) sets the project up the same way in `public/index.php` and in the script.

```php
<?php

// bin/cleanup.php, outside the public directory; run daily by cron: php bin/cleanup.php

declare(strict_types=1);

use actra\yuf\CliApp;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$cliApp = CliApp::fromEnvironment(
    envFilePath: __DIR__ . '/../.env.php',
    baseDirectory: __DIR__ . '/../',
    // The logger mails new issues with the SMTP mailer (mailer.* of .env.php) from an address of the project's
    // domain; null: PHP's mail() from error@<host name of the server>, which spam filters often reject
    logMailSenderAddress: 'noreply@example.com',
)
    ->withLanguage(code: 'en', locale: 'en_GB') // The languages of public/index.php
    ->withRepositories(); // db.main.* of .env.php

// The work of the script
$deleted = $cliApp->getRepositories()->db(name: 'main')->execute(
    sql: 'DELETE FROM project_log WHERE created < ?',
    parameters: [$cliApp->clock->now()->modify(modifier: '-90 days')->format(format: 'Y-m-d')],
)->rowCount();
if ($deleted > 0) {
    // Cron mails every output (Plesk: to the MAILTO of the task): print only what someone should read
    echo 'Deleted ' . $deleted . ' entries' . PHP_EOL;
}
```

Run the script as the user of the web requests (PHP-FPM; on Plesk the system user of the subscription), never as root:
files that root creates in `app/cache/` and `app/logs/` cannot be written by the web anymore, and the rate limiter of
the login then refuses every login.

`CliApp::fromEnvironment()` throws outside the CLI, sets `error_reporting()` and the time zone and registers the error
handler like `Core`. An uncaught exception is logged like in a web request (ticket in the log directory, mail to `logEmailRecipient`)
and ends the script with exit code 1 and one line with its class on stderr: cron mails the output, and PHP's fatal
error would put the trace with its arguments (SQL parameters, email addresses) into that mail. The SMTP mailer names the server by the reverse DNS of `gethostbyname(gethostname())`; pass
`serverAddress:` if that is not the public address of the server. Tests use `CliApp::fromSettings()` (no globals).

## Languages

The texts of a page are in language files of its view group: `app/view/<viewGroup>/language/<code>/global.lang.php`
for every page and `<fileTitle>.lang.php` for one page (`$txt['key'] = 'text';`), read with `{tst:lang key='…'}` or
`$this->context->locale->getText(key: '…')`. The language of the request also sets the system locale (`setlocale()`,
numbers stay `en_US`), the `Content-Language` header and the language of the error pages.

A route has either a fixed language or the language of the request:

- Fixed language (default): one path per language, e.g. a public site with `/` (`de`) and `/en/` (`en`, with
  `languageCode: 'en'`). The first HTML route of each language is the target of `/`; a session that the view used
  anyway remembers the language for the next request of `/` ([session-and-login.md](session-and-login.md#lifecycle)).
- Language of the request (`usesRequestLanguage: true`): one path for all languages, e.g. a backend where every user
  has a session (no search engines). The language of each request is the first available one of:
  1. the `RequestLanguageProvider` of `withRequestLanguageProvider()`, e.g. the profile language of the logged-in user
     (it gets the request and the session; `null` decides nothing),
  2. the language chosen in the session (`SessionPreferredLanguage`, only read from an existing session),
  3. the browser language (`Accept-Language`),
  4. the first language of `withLanguage()`.

  The first HTML route with `usesRequestLanguage` is the target of `/` if no route with a fixed language is.

```php
App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026)
    ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
    ->withLanguage(code: 'en', locale: 'en_GB.UTF-8')
    ->withRequestLanguageProvider(requestLanguageProvider: new ProfileLanguageProvider(…))
    ->withHtmlRoute(path: '/', viewGroup: 'backend', requiresLogin: false, usesRequestLanguage: true)
    ->withLanguageSwitchRoute(path: '/language/')
    ->run();
```

`withLanguageSwitchRoute()` serves the language switcher (`LanguageSwitch`): a link or form (GET or POST) with
`language` and `returnTo` sets the language of the session and redirects back (only to a local path, else to `/`). A
provider that returns a language (the profile) still wins, so a switcher in a profile-based backend saves the profile
too. Links:

```php
LanguageSwitch::createUri(switchPath: '/language/', languageCode: 'en', returnUri: $this->context->httpRequest->getUri())
```

## Environment settings

`.env.php` returns an array. `Core` checks it once when it starts and throws an `UnexpectedValueException` naming the
key if a setting is missing, has the wrong type or is invalid:

| Key                     | Type           | Meaning                                              |
|:------------------------|:---------------|:-----------------------------------------------------|
| `defaultErrorReporting` | `int`          | Optional, default `E_ALL`: `error_reporting()` level |
| `defaultTimeZone`       | `string`       | PHP time zone, e.g. `Europe/Zurich`                  |
| `allowedDomains`        | `list<string>` | Host names or patterns the application answers to (else 404) |
| `logEmailRecipient`     | `string`       | Mail address of new errors, empty for no mails       |
| `debug`                 | `bool`         | Shows the debug page for errors; `false` in production |
| `robots`                | `string`       | Content of the `robots` meta tag                     |
| `checkTemplateChanges`  | `bool`         | Optional, default `debug`: compile changed templates |
| `csp`                   | `string`       | Optional, default `enforce`: `reportOnly` or `off` (below) |

`csp` decides per environment how the policy of `withCsp()` applies: `enforce` sends `Content-Security-Policy`,
`reportOnly` sends `Content-Security-Policy-Report-Only` (the browser shows violations in its console but blocks
nothing, e.g. while developing or on stage), `off` sends no policy and is only allowed with `debug => true` (else
`Core` stops with an `UnexpectedValueException`). Prefer `reportOnly` over `off`: violations then still show. Keep
`enforce` on production. Without a policy (`withCsp(null)`) the key changes nothing.

Own keys of a project (flat, e.g. `'mailer.hostname'`) are read from `$core->environmentSettings` with `getString()`,
`getInt()`, `getBool()`, `getStringList()` and `getEnum(key:, enumClass:)` (a backed enum by its value, e.g.
`'mailer.encryption' => 'starttls'` for `SmtpEncryptionEnum`); `has()` tells if a key exists. A missing key, a wrong
type or an unknown enum value throws an `UnexpectedValueException`. Pass the values to your own settings class instead of reading them statically.

`.env.php` is PHP code and cached by the opcache: with `opcache.validate_timestamps=0` (production) or a long
`opcache.revalidate_freq`, a change takes effect only after a reload of PHP-FPM (DDEV: `ddev restart`).

## Host and client IP address

- The host of a request (`HttpRequest::getHost()`, the `Host` header) is sent by the client and only trustworthy after
  the host check. `Core` does it first, before the redirect to HTTPS and before the route is resolved; absolute URLs
  (redirects, links) use the host of the request, so a site with several domains allows all of them. Do not use
  `getHost()` for security decisions in code that runs before `Core`.
- `allowedDomains` lists host names and patterns (`HostPatterns`), compared in lower case:
  - `example.ch`, `localhost`, `127.0.0.1`, `[::1]`: exactly this host.
  - `*.example.ch`: exactly one label in front of `example.ch` (`dubach.example.ch`), neither `a.b.example.ch` nor
    `example.ch` itself (list it, too). The wildcard is only allowed as the whole first label, in front of at least
    two labels (no `*.ch`).
  - `example.ch:8443`: the port is compared literally; a pattern without port matches only a host without port.
  - International names in punycode (`xn--…`). An invalid pattern throws at startup.
- Check a host in project code with `$core->allowedDomains->isAllowed(host: $host)`, never with an own comparison.
- Hosts that patterns cannot describe (e.g. own domains of tenants in a database): implement `HostPolicy` and pass it
  to `prepareHttpResponse(hostPolicy:)` or `App::withHostPolicy()`. It replaces `allowedDomains` for the redirect to
  HTTPS and the route; the check cannot be switched off. It runs for every request (bots, 404, plain HTTP), so ask
  `$core->allowedDomains` first and look up only the other hosts.

### Multi-tenant hosts

```php
// .env.php
'allowedDomains' => ['example.ch', 'www.example.ch', '*.example.ch'],

// Own domains of the tenants, from the database
final readonly class TenantHostPolicy implements HostPolicy
{
    public function __construct(private HostPatterns $allowedDomains, private TenantDomainRepository $domains) {}

    public function isAllowed(string $host): bool
    {
        return $this->allowedDomains->isAllowed(host: $host)
            || $this->domains->hasActiveHost(host: strtolower(string: $host));
    }
}

$app = App::fromEnvironment(/* … */);
$app->withHostPolicy(
    hostPolicy: new TenantHostPolicy(allowedDomains: $app->core->allowedDomains, domains: $domains),
)->run();
```

Wildcard DNS records and a wildcard TLS certificate are the job of the operator. Sessions stay per host: yuf sets no
cookie domain (keep `session.cookie_domain` empty), so a login on one tenant host is not valid on another.
- The client IP address (`HttpRequest::getRemoteAddress()`) is `REMOTE_ADDR` only: yuf never reads `X-Forwarded-For`
  or similar headers, a client could send them. Behind a reverse proxy or load balancer, configure the web server so
  that `REMOTE_ADDR` is the client address of the trusted proxy (Apache `mod_remoteip` with `RemoteIPHeader` and
  `RemoteIPInternalProxy`, nginx `ngx_http_realip_module` with `set_real_ip_from` and `real_ip_header`).

## Production

- `opcache.validate_timestamps=0`: reset the opcache on every deployment (restart PHP-FPM or call `opcache_reset()`),
  else the old code keeps running. This includes the compiled templates in `app/cache/`.
- Without `debug`, compiled templates are used without comparing them with the templates (no file checks per render,
  `checkTemplateChanges` follows `debug`). Delete `app/cache/v[0-9]*/` on every deployment (`clearDirectories` of
  `deploy.json`), else changed templates are not compiled again; or set `'checkTemplateChanges' => true`. Not
  `app/cache/v*/`: that also deletes `app/cache/values/` (`FileCache`, e.g. access tokens). An application that
  changes or deletes a template file at runtime (e.g. a CMS publishing a page) calls
  `$templateEngine->removeCompiled(templateFile:)` afterwards (or `remove()` of its `TemplateCache`).
- `zend.exception_ignore_args=On` (the default of the `php.ini-production`): the stack traces of exceptions then carry
  no arguments (passwords, tokens) into the error log and the tickets.
- `debug` is `false`: the error pages show no details of the exception.
- Deploy with `composer install --no-dev --optimize-autoloader`: Composer's class map finds every class with one array
  lookup (and still finds classes added later by their PSR-4 path).
- Optional: `opcache.preload` with a script that loads the classes of yuf and your application.
- With PHP-FPM, yuf calls `fastcgi_finish_request()` after the response is sent: destructors and shutdown functions run
  after the client has the response. Nothing can be output afterwards, and the session is already closed (see
  [session-and-login.md](session-and-login.md)).

## Request and upload limits

PHP parses the request body (form data, uploads, the upload progress of the session) before any code of yuf runs. A
bug there cannot be caught by the application: the "php2shell" vulnerabilities of October 2026 (CVE-2026-109618,
CVE-2026-109619: memory errors in the multipart parser and the session upload progress) are fixed only by PHP itself:
8.6.0 has the fix, its release candidates do not. Always install the latest patch release of PHP; yuf's checks (CSRF,
rate limits, upload rules) are defence in depth.

Set in `php.ini` or the PHP-FPM pool (`php_admin_value[...]`; these settings cannot be changed with `ini_set()`):

| Setting | Recommended | Why |
| --- | --- | --- |
| `session.upload_progress.enabled` | `0` | yuf does not use it; it writes request data into the session while the body is parsed |
| `file_uploads` | `0` for sites without upload forms | no multipart file parsing at all |
| `max_file_uploads` | the largest `maxFileUploadCount` of the site | more files per request are dropped by PHP |
| `upload_max_filesize` | the largest `maxFileSize` | larger files arrive as `UPLOAD_ERR_INI_SIZE` |
| `post_max_size` | slightly above `max_file_uploads` × `upload_max_filesize`, as small as possible (e.g. `2M` without uploads) | limits the whole body |
| `max_input_vars` | `1000` (default) or the largest form | limits the number of parsed fields |
| `max_multipart_body_parts` | explicitly, e.g. `max_input_vars` + `max_file_uploads` | limits the parts of a multipart body (default `-1` = that sum) |

Limit the body in the web server too, matching `post_max_size` (Apache `LimitRequestBody`, nginx
`client_max_body_size`). A form without file field rejects uploads and multipart bodies itself
([forms.md](forms.md#file-uploads)).

## Error log

`Core` logs every exception with `FileLogger` (`app/logs/ticket_<hash>.txt`, one file per distinct issue; a new issue is
mailed to `logEmailRecipient`). The entry describes the request without secrets: request line without query string,
host, IP address, user agent, referrer without query string, a fixed list of server variables, query and post
parameters, uploaded files (name, type, size) and the cookie *names*. Values of parameters whose name contains
`password`, `token`, `secret`, `csrf`, `key` or `auth` (case-insensitive, at any depth) are replaced by `***`. Control
characters of logged values and messages (line feed, carriage return, ...) are written as `\n`, `\r` or `\xNN`, so a
value cannot forge lines of the log. A ticket is one distinct issue: its hash covers the exception class, file, line
and trace, not the message.

By default, new issues are mailed with PHP's `mail()`. To send them with `SmtpMailer` or `GraphMailer`
(see [mail.md](mail.md)), pass a mailer and a sender address:

```php
$app = $app->withFileLogger(mailer: $mailer, mailSenderAddress: 'noreply@example.com');
```

The mail contains the ticket file name, the issue and the request description. If the mailer fails (SMTP server or
Graph API not reachable), the failure is noted in the ticket file and the issue is mailed with `mail()` as fallback, so
the notification still arrives. The mail is sent after the response (shutdown function), so the error page does not
wait for the mail server; the ticket file is written at once.

Without `App`: `$core->prepareHttpResponse(logger: $core->createFileLogger(mailer: …, mailSenderAddress: …), …)`.
For another destination, implement `actra\yuf\core\Logger` and pass it as
`prepareHttpResponse(logger: …)` or `withLogger(logger: …)`.
