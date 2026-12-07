# Upgrade

Changes of yuf, newest first. ⚠️ marks breaking changes: read them before `composer update`. Older versions:
[v8](docs/upgrade/v8.md), [v7](docs/upgrade/v7.md), [v6](docs/upgrade/v6.md), [v5](docs/upgrade/v5.md),
[v4](docs/upgrade/v4.md), [v3](docs/upgrade/v3.md), [v2](docs/upgrade/v2.md), [v1](docs/upgrade/v1.md),
[v0](docs/upgrade/v0.md).

## v9.5.0 (2026-12-07)

- New `App::getRepositories()`: the repositories of `withRepositories()` for the project's own setup (e.g. the
  `connectDb` of a backend), so the views and the setup share one connection per database.
- `'db.<name>.timeZone' => null` keeps the zone of the database server (a server without time zone tables). New
  `EnvironmentSettings::getNullableString()`.

---

## v9.4.0 (2026-12-07)

- New `Repositories` (`actra\yuf\db`): the databases of `.env.php` (`db.<name>.hostName`, `databaseName`,
  `userName`, `password`, optional `timeZone`), opened on the first use with `db(name:)`. Set them with
  `App::withRepositories()` (or `withRepositories(class: ProjectRepositories::class)` for an own subclass), views read
  them with `BaseView::repositories()` (no constructor argument needed). See
  [database.md](docs/database.md#databases-of-the-project).
- New optional arguments `repositories:` of `Core::prepareHttpResponse()`, `ContentHandler::processRequest()`,
  `ViewContext` (`getRepositories()`) and `ViewTestClient`. Existing calls are unchanged.

---


### ⚠️ `HtmlSanitizer`: `base`, `meta`, `srcdoc`, `http-equiv` and `archive` refused in the allowlist

Like `script` and `style`, these tags and attributes now throw an `InvalidArgumentException` in `allowedTags` of
`HtmlSanitizer::sanitize()` / `HtmlText::fromSanitizedHtml()`: `base` changes the target of every relative URL, `meta`
can redirect, and the content of the attributes (HTML, refresh URL, URL list of applets) cannot be checked. `base` and
`meta` are always removed. Before: `['iframe' => ['src', 'srcdoc'], 'meta' => ['name']]`. After:
`['iframe' => ['src']]`.

- Fix: the sanitizer now also checks the URLs of `data`, `codebase`, `classid`, `longdesc`, `manifest`, `icon`,
  `lowsrc`, `dynsrc`, `profile` and every URL of `ping` (scheme rule and `allowedUrlPrefixes`); `imagesrcset` is
  checked like `srcset`. Before, these attributes were kept unchecked when a project allowed them.

---

## v9.2.0 (2026-12-05)

- `HtmlSanitizer::sanitize()` / `HtmlText::fromSanitizedHtml()` accept `srcset` in the allowlist: kept only if
  every candidate URL is allowed and every descriptor (`2x`, `640w`) is valid, written back normalized.
- New argument `allowedUrlPrefixes:` (`['img' => ['/images/']]`): URL attributes of these tags (`src`, `srcset`,
  `href`, …) are kept only if they also start with one of the prefixes (root-relative path or `https://` URL, each
  ending with `/`), e.g. images of a rich-text editor only from the own upload path. Default `[]`: unchanged.

---

## v9.1.1 (2026-12-04)

- Fix: a form with more than one error showed its error list once per error (`DefaultFormRenderer`). It now shows one
  list with all errors.

---

## v9.1.0 (2026-11-30)

- New route option `unguardedFileTitles` (`withHtmlRoute()`, `withFileRoute()`, `withJsonRoute()`, `Route`): pages of
  a guarded route that a link from another site reaches directly, e.g. `['loginShared']` for the hand-over page of a
  shared login. Only with `requiresStrictContext`. See
  [session-and-login.md](docs/session-and-login.md#session-cookie-and-links-from-other-sites).

---

## v9.0.0 (2026-11-30)

### ⚠️ `SessionSettings`: `sameSiteMode:` replaces `isSameSiteStrict:`

Before: `new SessionSettings(isSameSiteStrict: false)`. After:
`new SessionSettings(sameSiteMode: SameSiteModeEnum::LAX)`. Projects that did not set `isSameSiteStrict` change
nothing (default `SameSiteModeEnum::STRICT`).

### ⚠️ Form posts from other sites are refused

A `POST`, `PUT`, `PATCH` or `DELETE` marked `Sec-Fetch-Site: cross-site` is refused before the view (401) without
touching the session. Routes that receive form
posts from other sites (Microsoft login, payment provider, a form on another site) need
`acceptsCrossSitePost: true` (`withHtmlRoute()`, `withFileRoute()`, `withJsonRoute()`, `Route`); their view must
verify the request before it touches the session. Browsers without Fetch Metadata are checked by the `Origin` header.
Webhooks of servers are not affected.

### Links from other sites keep the login

- New `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`: the session cookie is `Lax`, so a link from another site (Outlook
  Safe Links, Teams, webmail) no longer replaces the session and logs out all tabs; a second `Strict` cookie protects
  the rest. Requests that change data (`POST`, `PUT`, `PATCH`, `DELETE`) without it are refused (401).
- New route option `requiresStrictContext: true` (`withHtmlRoute()`, `withFileRoute()`, `withJsonRoute()`, `Route`)
  and `App::withStrictContextByDefault()` (before the routes): a link from another site to a guarded route gets a
  "Continue" page instead of the view. Optional template `continue.html` in the error docs directory (replacement
  `continueUri`; frontend review).
- To turn it on: `withFileSessions(sessionSettings: new SessionSettings(sameSiteMode:
  SameSiteModeEnum::LAX_WITH_STRICT_COMPANION))`, then guard the backend routes, or all routes with
  `withStrictContextByDefault()` and `requiresStrictContext: false` for login and hand-over routes.
- After the switch, browsers keep the old `Strict` session cookie until the next login or ID rotation (at most 30
  minutes), and a form already open fails once.
- See [session-and-login.md](docs/session-and-login.md#session-cookie-and-links-from-other-sites).
