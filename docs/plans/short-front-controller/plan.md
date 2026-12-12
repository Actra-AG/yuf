# Plan: a short `public/index.php`

Goal: the front controller of a project only says what is special about the project (languages, routes, backend
`configure()`, exception handler, CSP, sessions, `run()`). Nothing that every project repeats: no clock, rate
limiter, mailer, logger or database connection built by hand. Non-breaking minor releases of yuf (and actra/backend
if needed), after the rollout of backend v8.

Requested by Christof via the actra.domains session (12.12.2026), with actra.domains as the example.

## Today (actra.domains, backend v8.0.0 / yuf v12.1.1)

- `$clock = new SystemClock()` only to pass it to `withFileLogger()`, `withFileSessions()`, the rate limiter,
  `ProjectBackend::create()` and `ProjectContext::create()`.
- `new RateLimiter(…)` by hand, the same as `App::getRateLimiter()`.
- `ProjectBackend::create()` builds its own `SmtpMailer` (same as `App::getSmtpMailer()`) and its own `FrameworkDb`
  from flat keys `db.hostname`, … (yuf's `withRepositories()` reads `db.<name>.hostName`, …), and passes languages,
  logger and clock to `ActraBackend::create()` by hand.
- `ProjectContext::create(core:, envSettings:, actraBackend:, clock:, rateLimiter:)` gets everything again, and a
  `ClassNameViewFactory` passes `project:` to every view.

Cause in yuf: `getSmtpMailer()`, `getRateLimiter()` and `getLogger()` (without `withLogger()`) create a new object on
every call, and the App has no clock. So a project that wants one shared mailer (sent-email log of the backend for all
mails), one rate limiter and one clock builds them itself. `ActraBackend::fromApp()` exists, but would get other
instances than the project.

## yuf (minor release)

1. **Clock of the App:** `App::fromEnvironment(clock: Clock = new SystemClock())` and `fromCore(clock:)`, readable as
   `$app->clock`. `withFileLogger()`, `withFileSessions()`, `getSmtpMailer()` and `getRateLimiter()` take
   `?Clock $clock = null` and use `$app->clock` without one. `Repositories` gets the clock for its query log.
2. **One instance per App:** `getSmtpMailer()`, `getRateLimiter()` and `getLogger()` create their object on the first
   call and return the same object afterwards, also on copies of the App (`with…()` returns clones: the cache is a
   small mutable holder object shared by all clones). A call with another clock than `$app->clock` creates a new,
   uncached object. Still lazy: a project without `mailer.*` or `rateLimit.secret` in `.env.php` does not fail until
   it asks for the mailer or the limiter.
3. **Docs:** `docs/setup.md` (front controller example), `UPGRADE.md`: getters now return a shared instance (a
   listener added to the mailer, e.g. the sent-email log of the backend, then sees all mails of the project; this is
   the intended behaviour).

Not changed: `withRepositories()` stays opt-in (projects without a database), `withProjectContext()` exists already.

## actra/backend

- Nothing required: `ActraBackend::fromApp()` already takes languages, logger, repositories, mailer and rate limiter
  from the App. With step 2 of yuf, they are the same objects the project uses.
- Optional: raise the yuf constraint and mention in its README that `fromApp()` and the project share the services.

## Projects (each in its own session, after the releases)

- `.env.php`: database keys `db.main.hostName`, … instead of `db.hostname`, … (`withRepositories()`), if they still
  use the flat keys.
- `ProjectBackend::create(app:)` calls `ActraBackend::fromApp()` with the project's settings only.
- `ProjectContext` takes `App $app` (clock, mailer, rate limiter, repositories, logger from it) and is set with
  `withProjectContext()`; views read it with `projectContext()`: no `ClassNameViewFactory` with `project:` anymore.

Result:

```php
$app = App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2025)
    ->withLanguage(code: 'de', locale: 'de_CH')
    ->withLanguage(code: 'en', locale: 'en_GB')
    ->withFileLogger()
    ->withRepositories();
$actraBackend = ProjectBackend::create(app: $app);
$app = $app->withProjectContext(projectContext: new ProjectContext(app: $app, actraBackend: $actraBackend));
// … project routes …
$actraBackend->configure(app: $app, formerPaths: ['/auth/'])
    ->withExceptionHandler(exceptionHandler: new ProjectExceptionHandler())
    ->withCsp(cspPolicySettings: new CspPolicySettings(styleSrc: "'self' 'unsafe-inline'", connectSrc: "'self'"))
    ->withFileSessions(sessionSettings: new SessionSettings(maxLifeTime: 43200))
    ->run();
```

## Open questions

- Should the App also offer a default database (`withRepositories()` on by default when `db.main.*` exists)? Not
  planned: explicit is clearer and costs one line.

## Handover notes

- 12.12.2026: plan approved by Christof and the yuf part implemented (steps 1–3): `AppServices` (internal holder
  shared by the clones), `App::$clock`, getters with `?Clock $clock = null`, `Repositories(clock:)`, `prepare()` passes
  `getLogger()` to `Core` (one default logger for project and Core). Tests in `AppTest`, `composer check` green.
  `UPGRADE.md` v12.2.0 (unreleased). Risk: a project that calls `ActraBackend::fromApp()` twice now adds two
  sent-email listeners to the same mailer (double log entries); one backend per App is the normal case.
- Next: release yuf v12.2.0, then actra/backend (optional README note) and the projects in their own sessions
  (section "Projects"), starting with actra.domains.
