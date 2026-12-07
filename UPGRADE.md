# Upgrade

Changes of yuf, newest first. ⚠️ marks breaking changes: read them before `composer update`. Older versions:
[v9](docs/upgrade/v9.md), [v8](docs/upgrade/v8.md), [v7](docs/upgrade/v7.md), [v6](docs/upgrade/v6.md), [v5](docs/upgrade/v5.md),
[v4](docs/upgrade/v4.md), [v3](docs/upgrade/v3.md), [v2](docs/upgrade/v2.md), [v1](docs/upgrade/v1.md),
[v0](docs/upgrade/v0.md).

## v10.0.0 (2026-12-07)

### ⚠️ Path variables: `MAX_ALLOWED_PATH_VARS` instead of `maxAllowedPathVars:`

The constructor of `BaseView` no longer takes `maxAllowedPathVars:`. A view that takes path variables sets a class
constant, so it needs no constructor for it and no base view in between has to pass the value on:

```php
// Before
public function __construct(ViewContext $context)
{
    parent::__construct(context: $context, maxAllowedPathVars: 1);
}

// After
protected const int MAX_ALLOWED_PATH_VARS = 1;
```

- Remove `maxAllowedPathVars:` from every call of a `BaseView` constructor and from the constructors of the base views
  of the project that pass it on; set the constant in the view classes instead (default `0`).
- `$view->maxAllowedPathVars` is now `$view->getMaxAllowedPathVars()`.
- Find the calls: `grep -rn "maxAllowedPathVars" app/`.

### New

- `App::withProjectContext()`: the services of the project for its views, read with `BaseView::projectContext()`
  (narrowed once in the base view of the project), so views need no constructor argument and the view factories no
  `create` closure for it. New optional argument `projectContext:` of `Core::prepareHttpResponse()`,
  `ContentHandler::processRequest()`, `ViewContext` (`getProjectContext()`) and `ViewTestClient`. See
  [views.md](docs/views.md#services-of-the-project).
- New `App::getSmtpMailer()`: an `SmtpMailer` from the keys `mailer.hostname`, `mailer.username`,
  `mailer.password`, `mailer.encryption` and `mailer.port` of `.env.php`.
- New `App::getRateLimiter()`: the `RateLimiter` of the project in `<cacheDirectory>rateLimit/` with the secret
  `rateLimit.secret` of `.env.php`, so projects no longer build it in the front controller.
