# Plan: yuf v10 – shorter front controllers and views without constructors

Goal: the front controller (`public/index.php`) of a project keeps only what is specific to the project, and views need
no constructor. Found in the front controllers of drogeriehaas.ch, actra.domains, crm.actra.ch,
anmeldung.chlaus-winterthur.ch and actra.ch (2026-12-07): the same rate limiter, SMTP mailer, project context and
`create:` closures in almost every project; views with a constructor only to receive the project context or to set
the path vars.

## Steps

1. **`App::getRateLimiter()`** (additive): `RateLimiter` in `<cacheDirectory>rateLimit/` with `rateLimit.secret`.
2. **`App::getSmtpMailer()`** (additive): `SmtpMailer` from `mailer.hostname`, `mailer.username`, `mailer.password`,
   `mailer.encryption`, `mailer.port`.
3. **Project context** (additive): `App::withProjectContext(object)`, `ViewContext::getProjectContext()`,
   `BaseView::projectContext(): object`, narrowed once in the base view of the project (like `repositories()` of
   v9.4.0). Views need no `create:` closure of a view factory for the services of the project.
4. **⚠️ Path vars as class constant:** `protected const int MAX_ALLOWED_PATH_VARS = 0;` in `BaseView`, read with
   `static::`; the constructor argument `maxAllowedPathVars:` is removed (no compatibility layer).
5. **Release v10.0.0** with `UPGRADE.md` (migration of step 4), then actra/backend 6.0.0 (`BackendView` without
   `maxAllowedPathVars:`, `ActraBackend::configure()` without the need of `create:`), then the projects one by one
   (drogeriehaas.ch first, ihvr-new.ch, then the others).

Later, decided separately: a backend factory that takes rate limiter, mailer, logger and repositories from the `App`
(`ActraBackend::fromApp()`).

## Handover notes

- 2026-12-07: steps 1 and 2 built (not released), drogeriehaas.ch uses them locally with a copy of `src/` in
  `vendor/`.
- 2026-12-07: steps 3 and 4 built (not released): `withProjectContext()` / `projectContext()`, `MAX_ALLOWED_PATH_VARS`
  with `getMaxAllowedPathVars()`; docs (`views.md`, `setup.md`) and `UPGRADE.md` v10.0.0. Next: release v10.0.0
  (move the v9 sections of `UPGRADE.md` to `docs/upgrade/v9.md`), then actra/backend 6.0.0.
- 2026-12-07: v10.0.0 released after a test in drogeriehaas.ch (path vars of 53 views, `HaasContext` instead of
  `ViewArguments`); next: actra/backend 6.0.0, then the projects.
- 2026-12-07: done. actra/backend 6.0.0 released; drogeriehaas.ch (deployed) and ihvr-new.ch (branch `temp`) use it.
  The other projects are updated the next time someone works on them. `ActraBackend::fromApp()` is still open.
- 2026-12-07: `ActraBackend::fromApp()` released in actra/backend 6.1.0; drogeriehaas.ch uses it (deployed).
