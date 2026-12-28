# Upgrade

Changes of yuf, newest first. ⚠️ marks breaking changes: read them before `composer update`. Older versions:
[v12](docs/upgrade/v12.md), [v11](docs/upgrade/v11.md), [v10](docs/upgrade/v10.md), [v9](docs/upgrade/v9.md),
[v8](docs/upgrade/v8.md), [v7](docs/upgrade/v7.md), [v6](docs/upgrade/v6.md), [v5](docs/upgrade/v5.md),
[v4](docs/upgrade/v4.md), [v3](docs/upgrade/v3.md), [v2](docs/upgrade/v2.md), [v1](docs/upgrade/v1.md),
[v0](docs/upgrade/v0.md).

## v13.1.0 (2026-12-28)

### ⚠️ Generated XML has a Content-Security-Policy

Views and `HttpResponse::createResponseFromString()` send XML (also SVG, XHTML, RSS, Atom) with
`Content-Security-Policy: default-src 'none'; sandbox`, like files. Styles, stylesheets (XSL, CSS), images and scripts
in it no longer work when the browser shows it. A browser that has the XML in its cache (ETag) applies the policy when
the data version changes.

- Only for XML without user input that needs them (e.g. a sitemap with a stylesheet): call
  `$this->context->content->suppressCspHeader()` in the view, or `removeHeader(key: 'Content-Security-Policy')` on the
  `HttpResponse`.

### ⚠️ `ContentType::isHtml()` goes by MIME type

It is also `true` for `htm` and `shtml`, so `HttpResponse::createResponseFromString()` throws a `LogicException` for
them, as for `html`: use `HttpResponse::createHtmlResponse()`.

### Other changes

- New `ContentType::isXml()`: XML and the formats based on it.
- A shown file (`HttpResponse::createResponseFromFilePath()`, `FileHandler`) with `individualFileName:` now has
  `Content-Disposition: inline` with this name, so the browser saves it under it. Before, only downloads had the name.
  A browser that has the file in its cache may use the old name until the file changes.
- `HttpResponse::createResponseFromString()` takes `inlineFileName:`, the name under which the browser saves shown
  content: pass it for generated PDFs (`docs/views.md`).

## v13.0.0 (2026-12-23)

### ⚠️ PHP 8.6

yuf needs PHP 8.6. Before the update, check the web server, the scheduled tasks that call PHP by path, CI and DDEV
(`php_version: "8.6"`, DDEV 1.25.6 or newer).

- PHPStan reports overridden constants without attribute: add `#[Override]` above
  `protected const int MAX_ALLOWED_PATH_VARS` of your views.
- The message of invalid JSON names the place of the error (`JSON error: Syntax error near location 1:6`).

### ⚠️ A page without view is a 404 by default

`requiresView` of `Route` and `App::withHtmlRoute()` is now `true`: a request of a content file without view class (or
without entry in the `ViewMap`) is a 404 instead of the content file (`docs/views.md`, "Pages without view").

- Find the content files (`app/view/<viewGroup>/html/`) without view class. If one is a page of its own, give it a view,
  or set `requiresView: false` for its route if all content files of the route are public.
- Remove `requiresView: true`, it is the default.
- Routes of `withFileRoute()` and `withJsonRoute()`: a path without view is a 404 instead of an empty response.
- Not affected: routes with `viewCallback` (`requiresView: true` no longer throws there) and an `App` without any route.

### Other changes

- `FormControl` takes `submitCssClasses:`, CSS classes of the submit button (`docs/forms.md`, "Submit button"). Without
  them, the HTML does not change.
- A quality value above the integer range in the `Accept-Language` header no longer leads to an error.
