# Lax session cookie with Strict companion cookie

Goal: a link from another site (webmail, Outlook on the web, Safe Links, Teams in the browser) keeps the login of the
user, while backends keep the protection of a `Strict` cookie. With a `Strict` session cookie, such a navigation has no
session, and the new session replaces the one of the browser.

Opt-in mode of the session (like GitHub): the session cookie is `Lax`, a second cookie is `Strict`. Routes that the
project guards need the `Strict` cookie: a link from another site to such a route shows a "Continue" page (one click,
same-origin) instead of the content. Projects that do not opt in keep `Strict`.

## Decisions (30.11.2026)

- **One setting:** `SessionSettings::$sameSiteMode` (`SameSiteModeEnum`: `STRICT` default, `LAX`,
  `LAX_WITH_STRICT_COMPANION`) replaces `isSameSiteStrict`.
- **Release v9.0.0:** decided deliberately (many changes since v8.0.0). The v8 entries of `UPGRADE.md` moved to
  `docs/upgrade/v8.md`.
- **Guard per route:** `requiresStrictContext` per route, `App::withStrictContextByDefault()` for all routes added
  after it (backend-only projects); login and hand-over routes of a shared login stay unguarded. A guarded route
  exempts single pages by file title (`unguardedFileTitles`, v9.1.0), e.g. the hand-over page of a backend.
- **Requests that change data** of a resumed session need the companion in this mode.
- **Form posts from other sites** (all modes, on by default): refused before the view without starting a session;
  routes that receive them (identity provider, payment provider) set `acceptsCrossSitePost: true`.
- **Project types:** a site without login stays `STRICT`; a backend-only project guards all routes; a hybrid project
  (frontend forms, backend) guards its backend routes; a shared login across domains leaves its login and hand-over
  routes unguarded, a guarded target page needs one click after a domain switch.
- **Not chosen:** a re-load page for navigations from other sites (one extra request per link, no gain over `Lax`).

## Design

- Companion: `__Host-<session name>-strict`, `Secure`, `HttpOnly`, `SameSite=Strict`, path `/`, the lifetime of the
  session cookie. 32 random bytes; the session stores only the SHA-256 hash, compared with `hash_equals()`. A new value
  with every new session and every new ID.
- Strict context (`AbstractSessionHandler::isStrictContext()`): the request has the companion of its session and is not
  marked `Sec-Fetch-Site: cross-site`; `STRICT`: a resumed session not marked `cross-site`; a new session: `true`.
- A missing companion is issued again on a read-only request that is not marked `cross-site`.
- `Core`, after the route is resolved and before the view: requests that change data from other sites
  (`Sec-Fetch-Site`, `Origin` as fallback) are refused unless the route accepts them; guarded routes need the strict
  context on read-only requests; a guarded route with `LAX` is a configuration error checked before routing.
- "Continue" page: `continue.html` of the project or a minimal built-in page; status 200, `no-store`, `noindex`,
  `Cross-Origin-Opener-Policy: same-origin`, a link to the requested local path only.

## Tests

`StrictCompanionTest`, `StrictContextGuardTest` (end to end with `FileSessionHandler`), `CoreTest`, `AppTest`,
`ExceptionHandlerTest`, `MicrosoftAuthenticatorTest`.

## Open points

- None (see the last handover note).

## Handover notes

- 30.11.2026: implemented with tests, docs (`docs/session-and-login.md`, `docs/setup.md`), `UPGRADE.md` v9.0.0 and
  the example (`/backend/`, `continue.html`). Verified in Chrome. `composer check` green.
- 30.11.2026: released as v9.0.0; v9.1.0 adds `unguardedFileTitles`. The skeleton is updated (template and hint only,
  no backend page). Open: the points above.
- 12.12.2026: verified in Chrome, Firefox and Safari with the example app (`/backend/`, link from `localhost`, ID
  regeneration interval shortened to 20 s for the test): the link shows the Continue page, the session ID rotates on
  that request, and after one click the backend shows the note of the session under the new ID, so all three browsers
  keep the new `Strict` companion set in the response to a navigation from another site. The consuming projects run
  yuf v9.1.0 or newer. Plan done.
