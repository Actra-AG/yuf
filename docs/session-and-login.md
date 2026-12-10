# Session and login

## Session

`Core::prepareHttpResponse()` creates the session handler and one `Session` per request: `$core->session` and
`$this->context->session` in a view (`null` with `individualSessionHandler: false`). The `Session` is the only way to
read and write session data: **projects must not use `$_SESSION`**, also not for their own data (cart, flash
messages, `requestedPageAfterLogin`). Only `NativeSessionStorage` and the session handler touch `$_SESSION`.

```php
$session = $this->context->session;                 // ?Session
$session?->set(key: 'cart', value: ['items' => 3]); // string|int|float|bool|array|null, arrays recursively
$items = $session?->getArray(key: 'cart');          // getString(), getInt(), getFloat(), getBool()
$session?->has(key: 'cart');
$session?->remove(key: 'cart');
```

- The typed getters return `null` for a missing key or a value of another type and never write. Objects are rejected.
- `getStringList()` returns `?list<string>` (a list of strings only) and `getStringMap()` `?array<string, string>`
  (string keys and values only). `getStruct(key:, map:)` gives the stored array to a mapper and returns its result,
  `null` if the key is missing or no array. The mapper narrows the array and returns `null` for an invalid shape:

```php
final readonly class Cart
{
    public function __construct(public int $items) {}

    /** @param array<array-key, mixed> $data */
    public static function fromSessionArray(array $data): ?Cart
    {
        return is_int(value: $data['items'] ?? null) ? new Cart(items: $data['items']) : null;
    }
}

$cart = $session->getStruct(key: 'cart', map: Cart::fromSessionArray(...)); // ?Cart
```
- `getId()`, `regenerateId()`, `close()` and `export()` (all data, for the debug page) complete the API.
- The key `yuf` is reserved: all data of yuf lives below `$_SESSION['yuf']` in the sections of `SessionSectionEnum`
  (`handler`, `auth`, `csrf`, `tables`, `tableFilters`, `search`, `uploads`, `uploadPointers`). Own data is stored next
  to it.

### Lifecycle

- The PHP session starts lazily, on the first read or write (also through CSRF protection or `AuthSession`). A request
  that never uses it takes no lock, sends no cookie and creates no session file.
- A route with a language remembers it as preferred language only if the view used the session anyway (login, form
  with CSRF protection): the language alone never starts a session or takes its lock. `/` reads it only from an
  existing session, else it uses the browser language. A route with `usesRequestLanguage` reads the language of an
  existing session and never writes it; `LanguageSwitch` does ([setup.md](setup.md#languages)).
- `prepareHttpResponse()` writes and closes a started session after the view, so parallel requests of the user do not
  wait for each other. Afterwards every write (`set()`, `remove()`, `regenerateId()`, `AuthSession::logIn()`, a new
  CSRF token, …) and a first access throw a `LogicException`: write the session while the view runs, not in a
  destructor or shutdown function.
- A long-running view (export, report) calls `$this->context->session?->close()` after its last write.

### Garbage collection and save path

`SessionSettings` collects expired sessions with a chance of `gcProbability / gcDivisor` per request, by default
1/1000. `FileSessionHandler` accepts the PHP form `"N;path"` and `"N;MODE;path"` as save path: the directory is the
last part, the levels `N` are the subdirectories PHP uses (they must exist; yuf creates only the directory itself).

### Unique identifiers

Identifiers are session keys: **form names, table identifiers, filter identifiers and the instance names of
`SearchState` must be unique per page.** Two tables with the same identifier share sorting and page, two forms with the
same name share the sent indicator. yuf does not check this.

### Without a session

Forms and table filters work without CSRF protection then: without a session cookie there is nothing to abuse. The
`FormContext` has no `CsrfTokenSource`, so a form has no CSRF field. Tables, `SearchState` and upload storage need a
`Session`: build one on an `ArraySessionStorage`, the state then lives for one request.

### Session cookie and links from other sites

The session cookie `__Host-<session name>` (`SessionSettings::$individualName`, default `PHPSESSID`) is `Secure`,
`HttpOnly`, host-only with path `/` (no other subdomain can set or overwrite it, whatever php.ini says) and `SameSite`
by `SessionSettings::$sameSiteMode`:

| `SameSiteModeEnum`          | Session cookie            | A link from another site                     | For                                 |
|-----------------------------|---------------------------|----------------------------------------------|-------------------------------------|
| `STRICT` (default)          | `Strict`                  | has no session: a new one replaces it        | sites without login                 |
| `LAX`                       | `Lax`                     | has the session                              | sites without guarded pages         |
| `LAX_WITH_STRICT_COMPANION` | `Lax`, plus `Strict` twin | has the session; guarded routes: "Continue"  | backends, multi-step forms          |

- **The problem with `STRICT`:** browsers do not send a `Strict` cookie on a navigation that starts on another site,
  also not on the redirects that follow it (Outlook Safe Links, Teams, webmail rewrite links into such a chain). yuf
  starts a new session whose cookie replaces the one of the browser: all tabs lose their login, a form being filled in
  fails on submit. A link typed, bookmarked or opened from a desktop app (`Sec-Fetch-Site: none`) has the cookie.
- **`LAX_WITH_STRICT_COMPANION`** (like GitHub): every new session and every new ID gets a random companion cookie
  `__Host-<session name>-strict` (`Strict`, `Secure`, `HttpOnly`, path `/`, the lifetime of the session cookie; the
  session stores only its hash). A request has the *strict context* (`AbstractSessionHandler::isStrictContext()`) if it
  has the companion of its session and is not marked `cross-site`.
  - **Guarded routes** (`requiresStrictContext: true` per route, or `App::withStrictContextByDefault()` for all routes
    added after it): a `GET`/`HEAD` of a page view without the strict context gets the "Continue" page instead of the
    view, other content types and `OPTIONS` a 401. The click on "Continue" is a same-origin navigation and has the
    companion. A request without session cookie is not checked (login redirect as usual).
  - **Requests that change data** (`POST`, `PUT`, `PATCH`, `DELETE`) of a resumed session without companion are
    refused (401) on every route, the session stays unchanged (defence in depth: browsers send no `Lax` cookie on a
    cross-site `POST` either).
  - **Lost companion** (deleted, cookie limit of the browser, session from before the switch): a read-only request
    that is not cross-site gets a new one; a guarded page shows "Continue" once.
  - A guarded route with `LAX` is a configuration error (`LogicException` on every request); with `STRICT`, a resumed
    session is strict unless the request is marked `cross-site` (e.g. after `changeCookieSameSiteToLax()`).
- **Which routes to guard:** a backend-only project calls `withStrictContextByDefault()` and opts out only the routes
  a link from another site must reach directly (`requiresStrictContext: false`: login, hand-over of a shared login). A
  hybrid project guards its backend routes; links to its frontend forms keep their session without a click. A shared
  login across domains leaves its login and hand-over routes unguarded: the target page of a domain switch needs one
  click if it is guarded (any link can start the login chain, so the chain does not lift the guard). A guarded route
  that holds such a page (e.g. a backend with its hand-over page) exempts it by file title:
  `unguardedFileTitles: ['loginShared']` (compared exactly; form posts from other sites are still refused).
- **What `Lax` allows on unguarded routes:** a page of another site can open them with the session (link,
  `window.open`). They must have no side effects on `GET` (also no session writes). Send
  `Cross-Origin-Opener-Policy: same-origin` on pages with personal data.
- **"Another site" is another registrable domain:** subdomains are the same site and get both cookies; CSRF tokens stay
  required.
- **The "Continue" page:** `continue.html` in the error docs directory (the design and texts of the project; the
  replacement `continueUri` is the requested path, only a local path, else the root of the language), else a minimal
  built-in page that shows the target. Both: status 200, `Cache-Control: private, no-store`, `X-Robots-Tag: noindex,
  nofollow`, `Cross-Origin-Opener-Policy: same-origin`; the built-in page has its own strict CSP. No JavaScript, no
  meta refresh, no form and no `csrfField` in `continue.html`. A `RequestLanguageProvider` runs before the guard: it
  must have no side effects.
- **Form posts from other sites** (all modes): browsers send no session cookie on them. `Core` refuses a request
  that changes data (`POST`, `PUT`, `PATCH`, `DELETE`) marked `Sec-Fetch-Site: cross-site` before the view (401),
  without touching the session (also not on the error page, also for an unknown path). Browsers without Fetch
  Metadata: a post with an `Origin` of another host (or `null`) counts as cross-site. A route that must receive such
  posts (identity provider, payment provider, a form on another site) sets `acceptsCrossSitePost: true`: its view
  must verify the request (nonce, signature) before it touches the session, also for the answer to a failed check:
  a session started without the cookie of the browser replaces it. Requests of servers (webhooks) send neither header and are
  not affected. A `RequestLanguageProvider` that starts the session is a configuration error (`LogicException` on such
  a post).
- **Switching from `STRICT`:** the browser keeps the old `Strict` session cookie until PHP sends a new ID (next login,
  or the rotation after at most 30 minutes). After the deploy, a form that is already open fails once.

## Login

`AuthSession` (`$this->context->authSession`) holds the login: `logIn()`, `logOut()`, `isLoggedIn()` and
`getAuthSessionId()` (throws a `LogicException` when nobody is logged in).

- `logIn()` gives the session a new ID (session fixation) and removes the CSRF token (a new one is created when it is
  needed). Impersonation (`logIn()` with the auth session ID of another user) does the same.
- `logOut()` resets the login and calls `Session::clearUserData()`: everything except the section `handler` is
  removed (breadcrumb, table and search state, uploads, CSRF token, own data), so the next user of the browser sees
  nothing of the previous one. Data that must survive a logout (a message for the login page) is written after
  `logOut()`. Call `clearUserData()` directly to clear the session without a logout.
- The session handler only accepts session IDs it issued itself, binds a session to the address and user agent of its
  client and replaces it, empty, if one of them changes or the session is expired: after `maxLifeTime` without
  activity (default 1 hour) or `maxAbsoluteLifeTime` after its start, however active (default 12 hours, kept across
  new session IDs) of `SessionSettings`.

### Authenticator: checks without login, two-factor flow

A project extends `Authenticator` (`createAuthUserByUserName()`, `logAuthResult()`, `checkLoginCredentials()`).
`passwordLogin()` and the project's own methods built on `doLogin()` check and log in in one step. The parts are
available separately:

| Method | Visibility | What it does |
| --- | --- | --- |
| `precheck(userName:)` | public | May this user get a token (reset link, one-time code)? Unknown user, IP whitelist, `checkLoginCredentials()`, inactive, lock-out; no password, no counting. Logs rejections like a login, so attacks stay visible; a success is not logged. |
| `verifyPassword(userName:, inputPassword:)` | public | Every check of `passwordLogin()` and the password itself (wrong ones are counted, outdated hashes rehashed), without logging in. Logs rejections. |
| `verifyCredentials(authMethod:, userName:, password:)` | protected | The same for any method; `null` as password skips the password check, so it is not callable from a view. |
| `logInVerifiedUser(authMethod:, authUser:, userName:)` | protected | Logs the success and the user in. |
| `consumeCodeAttempt(userName:, userId:)` | protected | Counts a code attempt per client IP address and account name before the check (`LoginRateLimit`); `false` = blocked, logged as `ERROR_RATE_LIMITED`, do not check the code. |
| `rejectWrongCode(userName:, userId:)` | protected | Logs a wrong code as `ERROR_WRONG_CODE` (never the code itself). |

`precheck()`, `verifyPassword()` and `verifyCredentials()` return `AuthResultEnum|AuthUser`: the reason of the
rejection (`$authResult` has it too), or the user. Like a login they are not repeatable on one authenticator after a
rejection, and throw while somebody is logged in. Show the user one message for every rejection.

A login with a second factor verifies in the first request and logs in in the second. The project exposes its own
public methods; `logInVerifiedUser()` stays protected, so no view can log in a user nobody verified:

```php
final class AppAuthenticator extends Authenticator
{
    // Request 1: the password
    public function startTwoFactorLogin(Session $session, string $userName, string $password): bool
    {
        $result = $this->verifyPassword(userName: $userName, inputPassword: $password);
        if ($result instanceof AuthResultEnum) {
            return false; // same message for every reason
        }
        $session->set(key: 'pendingLogin', value: $userName);
        // Store a new code (valid 10 minutes, at most 5 wrong tries), send it (`afterResponse()`)

        return true;
    }

    // Request 2: the code (a new authenticator). The pending user comes from the session, never from the form
    public function finishTwoFactorLogin(Session $session, string $code): bool
    {
        $userName = $session->getString(key: 'pendingLogin') ?? '';
        $authUser = $userName === '' ? null : $this->createAuthUserByUserName(userName: $userName);
        // Counted before the check (per client and account), also when the code is right; blocked: do not check it
        if (!$this->consumeCodeAttempt(userName: $userName, userId: $authUser?->id)) {
            return false;
        }
        // isCodeValid(): the project's check; it counts a wrong try and deletes the code after the fifth one
        if ($authUser === null || !$this->isCodeValid(authUser: $authUser, code: $code)) {
            $this->rejectWrongCode(userName: $userName, userId: $authUser?->id);

            return false;
        }
        // Delete the code, so it works once
        $session->remove(key: 'pendingLogin');

        return $this->logInVerifiedUser(authMethod: AuthMethodEnum::PASSWORD, authUser: $authUser, userName: $userName);
    }
}
```

`logInVerifiedUser()` checks the user again against what can change between the requests (IP whitelist,
`checkLoginCredentials()`, inactive, lock-out; a rejection is logged and returns `false`), but it cannot know whether
the password and the code were verified: call it only after your own check, with a user you loaded again from the
stored ID (never keep the object in the session). Count every code attempt with `consumeCodeAttempt()` before the
check (per client IP address and account name, see "Rate limit"; without `LoginRateLimit` it always returns `true`),
invalidate a code after a few wrong tries and log a wrong code
with `rejectWrongCode()`; the project checks the code itself. To count wrong codes per user as well, use
`registerWrongPasswordAttempt()` before the check and `resetWrongPasswordAttempts()` after the right code (see
"Lock-out"). `logAuthResult()` stays protected: the methods above write the log.

### Rate limit

The constructor of `Authenticator` (and `MicrosoftAuthenticator`) has the required argument `loginRateLimit:`
(`null` as explicit opt-out):

```php
parent::__construct(
    httpRequest: $httpRequest,
    authSession: $authSession,
    maxAllowedWrongPasswordAttempts: 5,
    loginRateLimit: new LoginRateLimit(
        rateLimiter: $rateLimiter, // see rate-limiting.md
        failMode: RateLimitFailModeEnum::CLOSED,
        logger: $logger,
        // clientLimits:, accountLimits:, codeLimits: and codeAccountLimits: override the defaults
    ),
    clock: new SystemClock(), // the time of the lock-out, see below
    // lockoutSeconds: 900 (default)
);
```

- `passwordLogin()` and every method built on `doLogin()`, `verifyPassword()` / `verifyCredentials()` and
  `precheck()` count the attempt first: per client IP address (`login|ip|<ip bucket>`, default 20 per 15 minutes and
  100 per day), then per account name (`login|account|<name>`, trimmed, case-folded, without accents, default 10 per
  15 minutes). A
  client blocked by its own limit uses up nothing of the account limit.
- A blocked attempt is rejected before the user is loaded (no password hash, no counter in the database),
  `$authResult` is `AuthResultEnum::ERROR_RATE_LIMITED` and logged like any rejection (`logAuthResult()`, user ID
  `null`), `$retryAfterSeconds` tells when the next attempt is allowed. Unknown account names are counted like existing
  ones, so the limit does not tell which accounts exist. Show the same message as for a wrong password, or a message
  "too many attempts, try again later" that does not depend on the account.
- `logInVerifiedUser()` and `logInIdentifiedUser()` are not counted (verified in an earlier, counted step or by the
  identity provider).
- `consumeCodeAttempt()` counts the one-time code of a second step per client IP address and per account name under
  their own keys (`login|code|ip|<ip bucket>`, default 30 per hour; `login|code|account|<name>`, default 10 per hour),
  so code attempts and logins do not use up each other's budget and many addresses cannot guess one account's code.
  Every attempt is counted before the check, also the right code (a hit cannot be given back, and counting first is
  safe against parallel requests). Blocked: `$authResult` is `ERROR_RATE_LIMITED` and logged with the given user,
  `$retryAfterSeconds` is set, and the code must not be checked.
- Anyone can use up the account limit of a name for the current window by trying it from many IP addresses: keep the
  account window short. The lock-out below stays the protection against slow guessing.
- `failMode: CLOSED` is recommended: if the rate limit directory is not writable, logins fail (and are logged) instead
  of losing the limit.

### Lock-out (wrong passwords)

Wrong passwords are counted per user, **in the database, before the password is checked**, so parallel requests cannot
try more passwords than allowed. A user who reached `$maxAllowedWrongPasswordAttempts` is refused (`ERROR_OUT_TRIED`),
also with the right password, for `$lockoutSeconds` (default 15 minutes) after the last counted attempt. Then one more
attempt is allowed; every further wrong one doubles the lock-out, at most one day (`AuthUser::getLockedUntil()`, e.g.
for the message to the owner). The right password and every successful login reset the counter. The project stores
the counter and the time of the last attempt (`AuthUser::$lastWrongPasswordAttempt`, constructor argument) and
implements two methods of `AuthUser`, each one statement:

```php
// Counts one attempt if the user is below the limit or the lock-out is over; false = locked, no password check
protected function dbRegisterWrongPasswordAttempt(
    int $maxAllowedWrongPasswordAttempts,
    DateTimeImmutable $lockedBefore,
    DateTimeImmutable $attemptTime,
): bool {
    // UPDATE users SET wrong_login_attempts = wrong_login_attempts + 1, last_wrong_login_attempt = :attemptTime
    //   WHERE id = :id AND (wrong_login_attempts < :max OR last_wrong_login_attempt IS NULL
    //   OR last_wrong_login_attempt <= :lockedBefore)
    return $affectedRows === 1;
}

// After the right password or a successful login
protected function dbResetWrongPasswordAttempts(): void
{
    // UPDATE users SET wrong_login_attempts = 0, last_wrong_login_attempt = NULL WHERE id = :id
}
```

Never read the counter and write it afterwards. `AuthUser::$wrongPasswordAttempts` is the value of the request (for
the lock-out check before the password); the database decides. Store both times in the same time zone as the clock.
A second factor counts the same way: `registerWrongPasswordAttempt()` of the `Authenticator` before the check,
`resetWrongPasswordAttempts()` after the right code.

### Login with a Microsoft account

`MicrosoftAuthenticator` (OpenID Connect authorization code flow with PKCE, form post) identifies the user by the
**object ID and the tenant ID of the token** (claims `oid` and `tid`, GUIDs), never by the email address: users and tenant administrators can
change it, and Microsoft does not verify it. The project implements the lookup and stores both IDs per user:

```php
protected function findAuthUserByMicrosoftAccount(string $objectId, string $tenantId): ?AuthUser
{
    // SELECT ... FROM users WHERE microsoft_object_id = :oid AND microsoft_tenant_id = :tid (GUIDs in lower case)
}
```

`MicrosoftIdToken::getEmail()` is available for display only. Existing users have no stored IDs: link them explicitly,
never by matching the email address automatically. Two ways: an administrator links the Microsoft account of a user
(the project shows the `oid` and `tid` of a login that failed with `ERROR_UNKNOWN_USER_NAME`, the log has the object
ID as user name), or a migration script fills the columns from the directory of the tenant (Microsoft Graph, `id` of
the user).

The secrets of the login are handled by yuf: `redirectToMicrosoftLogin(tenantId:, clientId:, redirectUri:)` creates
`state`, nonce and PKCE code verifier (32 random bytes each), sends `state`, nonce and the code challenge (`S256`) to
Microsoft and keeps all three in its own cookie (`__Host-yuf-sso-login-<hash of the redirect URI path>`: `Secure`,
`HttpOnly`, `SameSite=None`, path `/`, no domain, ten minutes; other hosts of the domain cannot set it). The callback
passes the posted values to `microsoftCodeLogin(tenantId:, clientId:, clientSecret:, redirectUri:, code:, state:)`
(the same `redirectUri`; `''` for a missing value): it deletes the cookie in every case, checks `state`, counts the
attempt per client IP address (`LoginRateLimit::consumeClient()`, the budget of the logins), redeems the
code with the client secret and the code verifier at the token endpoint of the tenant and verifies the ID token
(signature, claims, nonce). A callback without the cookie of the same browser fails. The project stores none of the
secrets, and the session cookie keeps `Strict`.

The app registration in Microsoft Entra: platform "Web" with the redirect URI, a client secret (in the environment
settings, never in the code; renew it before it expires), no implicit grant ("ID tokens" unticked). yuf reaches
Microsoft (token endpoint, signing keys) over HTTPS with TLS 1.2 or newer through PHP streams: `allow_url_fopen` must be
on.

Microsoft posts `code` and `state` from its own site: the route of the redirect URI needs `acceptsCrossSitePost: true`,
otherwise it is refused. `microsoftCodeLogin()` checks the cookie before it touches the session; on `false` (failed
check) the view answers without the session too (no form with CSRF field, no `AuthSession`) ([Session cookie and links from other sites](#session-cookie-and-links-from-other-sites)).

### Login on another host

Sites on one server can share a login page on another host (`LoginTarget::remote()`,
[views.md](views.md#login-page-on-another-host)). The session cookie belongs to one host, so `LoginHandOver` hands the
login over through a directory that the login host and the sites share. URLs carry only random IDs (32 bytes); the
requested page, the user and the hosts stay on the server:

1. **Site:** a visitor without login is redirected to `https://login.example.net/login.html?loginRequest=<ID>`; the
   login request stores the host of the site, the requested path and its hand-over path (valid 15 minutes).
2. **Login host:** the login page checks the request with `findLoginRequest()` (unknown, expired, used, other host or
   other browser: `null`, show the normal login), carries the ID through the steps of the login and, after the login,
   redirects to `createHandOverUrl()`: it uses the request up and stores a ticket for the user (valid 60 seconds).
3. **Site:** the hand-over page redeems the ticket with `redeemTicket()`, logs the user in and returns to the stored
   path.

```php
// Login host (allowedHosts: the sites it serves)
$requestId = $httpRequest->getQueryString(name: LoginHandOver::REQUEST_PARAMETER) ?? ''; // or the hidden form field
$loginRequest = $loginHandOver->findLoginRequest(
    httpRequest: $httpRequest,
    requestId: $requestId,
    allowedHosts: ['site-a.example.com', 'www.example.net'],
);
// after a successful login with a login request:
HttpResponse::redirectAndExit(
    relativeOrAbsoluteUri: $loginHandOver->createHandOverUrl(
        httpRequest: $httpRequest,
        requestId: $loginRequest->id,
        subject: (string) $userId,
        allowedHosts: ['site-a.example.com', 'www.example.net'],
    ),
    httpRequest: $httpRequest,
);

// Site: the hand-over page (a public view, GET)
try {
    $ticket = $loginHandOver->redeemTicket(httpRequest: $httpRequest);
} catch (UnauthorizedException) {
    // unknown, used, expired, other host or other browser: show a link to the login page
}
if ($authenticator->ticketLogin(subject: $ticket->subject)) {
    HttpResponse::redirectAndExit(
        relativeOrAbsoluteUri: $ticket->returnPath,
        httpRequest: $httpRequest,
        sameSiteLaxSessionHandler: $sessionHandler, // see below
    );
}

// AppAuthenticator extends Authenticator
public function ticketLogin(string $subject): bool
{
    return $this->logInIdentifiedUser(
        authMethod: AuthMethodEnum::SSO,
        authUser: $this->findAuthUserById(id: $subject), // the project's lookup
        identifier: $subject,
    );
}
```

- **Browser binding (login CSRF):** the site and the login host each set a random secret in the cookie
  `__Host-yuf-login-browser` (only its hash is stored). The first `findLoginRequest()` binds the request to the browser
  on the login host, `createHandOverUrl()` checks it, and `redeemTicket()` accepts the ticket only in the browser that
  started the login on the site. A ticket of another account cannot be pushed to a visitor.
- **Single use:** requests and tickets are used up by an atomic rename, also when a check fails afterwards.
- **Return target:** the path comes from the request the site stored itself, never from the URL, so there is no open
  redirect. The login host accepts requests only for its allowed hosts.
- **Session cookie:** with `SameSite=Strict` (default) browsers send no session cookie on a navigation that comes from
  another site, also not on the redirects that follow it within the site. The hand-over page therefore sends the new
  session cookie as `Lax` (`redirectAndExit(sameSiteLaxSessionHandler:)`), otherwise the return path would see no
  session.
- **The directory is the trust boundary:** whoever can write it can log in on every site. Keep it outside the document
  roots, owned by the user of the web server (`0700`, files `0600`; a directory that group or others may write is
  refused); all hosts must run on one server as this user. Reading it reveals no usable secret: only hashes of the
  IDs and browser secrets are stored. Every host of a directory trusts the others fully (a taken-over host can log in
  on all of them): share a directory only between sites of the same trust level, e.g. not a customer site with an
  admin backend.
  `subject` must mean the same user on the login host and on the sites (shared user database or a stable shared ID).
- Every redirect to the login page stores a small file; expired files are deleted with a chance of 1 % per login
  request (`purgeProbabilityPercent:`) or by `purgeExpired()` (e.g. a cron job).
- To keep the visitor on the site (its own login page, no page of the login host), use the shared login below.
- Sites on other servers are not supported yet (signed tickets:
  [plans/signed-login-tickets/plan.md](plans/signed-login-tickets/plan.md)).

### Shared login

`LoginHandOver` sends the visitor to the login page of the login host. With `SharedLogin` the visitor stays on the
site: the login (e.g. email and code) runs on the site's own login page, in its language and brand, and only
redirects pass the login host, on a hand-over page that shows nothing. Same directory and trust boundary as above
(the directory may be the same); every host has a hand-over page (a public view, GET):

| Flow | When | Redirects |
|:-----|:-----|:----------|
| Check | A site without login, at every GET of its login page or of a page that needs a login | site → login host → site (logged in on the requested page, or its login page) |
| Push | Right after the login on the site's login page | site → login host → site → login host → site (requested page) |
| Logout | Logout on any host | none: every host logs out at its next request |

```php
// Every host
$sharedLogin = new SharedLogin(
    directory: '/var/www/shared/login-hand-over',
    loginLifetimeInSeconds: 86400, // the longest session of all hosts: an ended login is remembered that long
    clock: new SystemClock(),
);
// A site (also its LoginTarget::shared(), views.md)
$site = new SharedLoginSite(
    loginPath: '/fr/login.html',
    handOverPath: '/login-hand-over.html',
    loginHostUrl: 'https://login.example.net/login-hand-over.html',
);

// Site, login page, GET without login: check at the login host unless the request returns from a check
if (!$sharedLogin->isChecked(httpRequest: $httpRequest)) {
    HttpResponse::redirectAndExit(
        relativeOrAbsoluteUri: $sharedLogin->createCheckUrl(
            httpRequest: $httpRequest,
            site: $site,
            returnPath: LoginRedirect::findReturnPath(httpRequest: $httpRequest) ?? '/',
        ),
        httpRequest: $httpRequest,
    );
}

// Site, login page, after the correct code: log in, then push the login to the login host
$user = new SharedLoginUser(subject: (string) $userId, sharedLoginId: SharedLogin::createSharedLoginId());
// … log in and store $user->sharedLoginId in the session
HttpResponse::redirectAndExit(
    relativeOrAbsoluteUri: $sharedLogin->createPushUrl(
        httpRequest: $httpRequest,
        site: $site,
        user: $user,
        returnPath: $returnPath,
    ),
    httpRequest: $httpRequest,
    sameSiteLaxSessionHandler: $sessionHandler, // the browser returns from the login host
);

// Site, hand-over page: never throws for a bad step, leads to the login page then
$step = $sharedLogin->receiveOnSite(httpRequest: $httpRequest, site: $site);
// Login host, hand-over page; $user: its login (subject and shared login ID from its session) or null
$step = $sharedLogin->receiveOnLoginHost(
    httpRequest: $httpRequest,
    allowedHosts: ['www.example.net', 'site-a.example.com'],
    user: $user,
); // UnauthorizedException for a bad step: there is no safe page of the site to return to

// Both hand-over pages
if ($step->failure !== null) {
    $logger->logMessage(message: 'Shared login: ' . $step->failure);
}
if ($step->logIn !== null) {
    // log $step->logIn->subject in (AuthMethodEnum::SSO), store $step->logIn->sharedLoginId in the session
}
HttpResponse::redirectAndExit(
    relativeOrAbsoluteUri: $step->redirectUrl,
    httpRequest: $httpRequest,
    sameSiteLaxSessionHandler: $sessionHandler,
);

// Every host, at every request with a login: log out if the login was ended on another host
if ($sharedLogin->isEnded(sharedLoginId: $storedSharedLoginId)) {
    // log out
}
// Every host, on logout
$sharedLogin->end(sharedLoginId: $storedSharedLoginId);
```

- **Shared login ID:** every login that is not handed over (the login page of a host) gets a new ID
  (`SharedLogin::createSharedLoginId()`); the check and the push carry it to the other hosts. `end()` marks it as
  ended in the directory, `isEnded()` is one file check per request. Logging out ends the login of this browser on all
  hosts, not the logins of the user in other browsers.
- **Check:** the login host answers with its login (`user:`) or "none"; the site logs the answer's user in and
  returns to the requested page, or goes to its login page marked with `loginChecked=1` (`isChecked()`), which makes
  no hop, also in a browser without cookies (no loop). Nothing else is remembered: every other GET of the login page
  or of a page that needs a login checks again (two invisible redirects), so a login on another host since the last
  check is always found. Only the login page and pages that need a login check, never other pages (crawlers,
  visitors without login); never on a POST (a sent login form and its redisplay with errors). A reload of the marked
  login page shows the form again, the next link without the mark checks.
- **Push:** the login host binds the push to its browser cookie, the site confirms it in the browser that started it,
  then the login host logs the same user in. A push of an attacker's account cannot be completed in the visitor's
  browser (login CSRF): each hop has a new ID that only the browser following the redirects sees, and both browser
  cookies must match.
- **Protections:** URLs carry only random IDs (single use, new at every hop, valid 60 seconds); the login host accepts
  only its allowed hosts and returns only to the hand-over page or the stored local return path of the requesting site;
  an answer is redeemed only on its host and in its browser; an ended login is neither answered nor pushed.
- **Session cookies:** the login host must see its session on a request that comes from a site, and the site its
  session on the way back: send the session cookie as `Lax` after every login
  (`redirectAndExit(sameSiteLaxSessionHandler:)`), on the login host also after the login on its own login page. A `Strict` session of a visitor without login is not
  sent on the way back; the hand-over page then starts a new one. With `LAX_WITH_STRICT_COMPANION`, keep the login
  and hand-over routes unguarded ([Session cookie and links from other sites](#session-cookie-and-links-from-other-sites)).

### Users without password

`AuthUser::$password` is `?Password`; `null` is a user without password (identity provider, one-time code, web token).
There is no right for the password login: it is allowed exactly when the user has a password. A password login of a
user without password gives `ERROR_NO_PASSWORD_LOGIN_ACTIVE`, is not counted as wrong attempt and rehashes nothing; it
costs the time of a verification (`Password::spendVerificationTime()`), so the answer time does not tell which users
have no password. All other login methods (`doLogin()` with `null`, `verifyCredentials()`, `precheck()`,
`logInVerifiedUser()`) work for these users. To block the password login of a user, set the password to `null`.

### Texts of the login results

`AuthResultEnum::label(messages: new AuthResultMessages())` returns the text of a result as `HtmlText` (plain text,
escaped), e.g. for a list of login attempts. The defaults are German, `AuthResultMessages::english()`, `french()` and
`italian()` have English, French and Italian texts, and an own instance (named arguments, one per result) gives any
language.

## Passwords and secret tokens

`Password::generateNew()` hashes with `password_hash()` (Argon2id; `PASSWORD_DEFAULT` without Argon2): store `salt`
(empty) and `hash` (at least 255 characters). Passwords of the earlier salt-and-SHA-256 format are still verified; the
`Authenticator` rehashes them (and hashes with weaker costs) after a successful login through
`AuthUser::rehashPassword()` / `dbUpdatePassword()`. A legacy hash takes the time of a verification as well, and a login
for an unknown user hashes with the same algorithm (`Password::spendVerificationTime()`), so the answer time tells
neither. Show one message for every failed login, whether the user name is
unknown or the password wrong (`Authenticator::$authResult` is for the log, not for the user).

`Password` is for passwords that humans choose. For random secrets the application generates (API keys, reset links,
remember-me tokens) use `SecretTokenHash`:

```php
$token = SecretTokenHash::generate();                        // $token->secret: show once
$stored = $token->hash->hash;                                // store this
new SecretTokenHash(hash: $stored)->isValid(secret: $given); // hash_equals()
SecretTokenHash::tryFrom(hash: $stored);                     // ?SecretTokenHash, null for another format
```

The secret has 32 random bytes (base64url), the hash is SHA-256 (64 hex characters). A fast hash is safe for a 256 bit
secret and avoids an Argon2id check (50 ms, 64 MB) on every API request. Never use it for something a human types.
