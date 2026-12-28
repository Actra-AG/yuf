# Views and requests

## Views

By default, the view of a request is the class `<viewClassPrefix>\view\<viewGroup>\php\[<fileGroup>\]<fileTitle>`
(`ClassNameViewFactory`), created with `new $className(context: $context)`. Its class name is the file name (e.g.
`welcome`), so it is lowercase: an allowed exception from PascalCase, to be documented in the project.

The file title (the file name before the first `-` and the extension) and the file group come from the request path.
`RequestHandler::resolveRoute()` answers with a 404 unless the file title only has letters, digits and `_` (it may be
empty) and the file group consists of such names separated by `/` (no empty names, no `.`, no `..`). The class name
and the language files are built from them, so a name with other characters is not found. Pages with a `-` in their
name: [Another separator](#another-separator) or [Hyphens in page names](#hyphens-in-page-names).

To pass further dependencies (e.g. a typed project context) to these views, give the `Route` a
`ClassNameViewFactory` with a `create` closure. yuf still builds the class name and checks that the class exists and
extends `BaseView`; the closure only creates the view:

```php
viewFactory: new ClassNameViewFactory(
    create: fn(string $className, ViewContext $context): BaseView => new $className(
        context: $context,
        projectContext: $projectContext,
    ),
),
```

For views with PascalCase names, give the `Route` a `ViewMap`: it maps the file name to a closure. Only the view of the
current request is created; a file without a mapped view is a 404 ([Pages without view](#pages-without-view)).

```php
new Route(
    path: '/',
    viewDirectory: $core->viewDirectory,
    requiresLogin: false,
    viewGroup: 'frontend',
    viewFactory: new ViewMap()->add(
        fileTitle: 'index',
        create: fn(ViewContext $context): BaseView => new IndexView(context: $context),
    ),
);
```

Every view receives the `ViewContext` of the request and passes it to `BaseView::__construct()`:

| `$this->context->…` | Content                                                       |
|:--------------------|:--------------------------------------------------------------|
| `route`             | The `Route`; also the file group, file title and `PathVars`   |
| `content`           | `ContentHandler` (`getContentType()`)                         |
| `locale`            | `LocaleHandler`                                               |
| `templateEngine`    | `TemplateEngine` of the request (see [templates.md](templates.md)) |
| `httpRequest`       | `HttpRequest`                                                 |
| `session`           | `?Session`, `null` without sessions (see [session-and-login.md](session-and-login.md)) |
| `authSession`       | `AuthSession`                                                 |
| `formContext`       | `FormContext` for forms (see [forms.md](forms.md))            |
| `documentRoot`      | Document root of the web server, with a trailing slash (e.g. for public files below it) |

`BaseView::getHtmlDocument()` and `getJsonRequestBody()` give the HTML document and the JSON request body.

### Content file

`HtmlDocument` renders the content file `contentFileDirectory` (default `<viewDirectory>html/`) + `[<fileGroup>/]` +
`contentFileName` (default `<fileTitle>.html`) inside the template `templateDirectory` + `templateName` + `.html`
(without template: the content file alone). For templates shipped with a library, on routes with and without file
groups, a view sets the full path; the file group of the request is not added, a missing file throws a
`LogicException`:

```php
$htmlDocument->useContentFile(filePath: __DIR__ . '/../html/confirmation.html');
```

### Services of the project

Views get the databases with `$this->repositories()` ([database.md](database.md#databases-of-the-project)) and the
other services of the project (mailer, settings, upload storage, …) with `$this->projectContext()`: an own class of
the project, set once in the front controller. Views need no constructor for them.

```php
// public/index.php
$app = App::fromEnvironment(…)->withRepositories();
$app = $app->withProjectContext(projectContext: new ProjectContext(
    mailer: $app->getSmtpMailer(),
    debug: $app->core->environmentSettings->debug,
    apiUrl: $app->core->environmentSettings->getString(key: 'api.url'), // an own key of .env.php
));

// the base view of the project narrows the type once
#[Override]
protected function projectContext(): ProjectContext
{
    $projectContext = parent::projectContext();
    if (!$projectContext instanceof ProjectContext) {
        throw new LogicException(message: 'Set App::withProjectContext(projectContext: new ProjectContext(…)).');
    }

    return $projectContext;
}
```

A service that needs the request (e.g. the session) is a method of the project context that takes the
`ViewContext`. Tests pass the project context to `ViewTestClient` (`projectContext:`).

### Navigation per request

A navigation is a `NavigationItemCollection` of `NavigationItem`s (`has(navKey:)` tells whether a level has a key).
Build it per request, not once per process: pass a provider to `Core::prepareHttpResponse()`; it gets the
`ViewContext` of each request (route, language, login) and returns the collection. Views read it with
`$this->context->getNavigation()`, which calls the provider on the first use of the request (`null` without
provider: nothing changes for projects that build their navigation themselves).

```php
$core->prepareHttpResponse(
    routeCollection: $routes,
    navigationProvider: static function (ViewContext $context): NavigationItemCollection {
        $navigation = new NavigationItemCollection();
        $navigation->addItem(navigationItem: new NavigationItem(
            navKey: 'home',
            href: $context->route->path,
            svgPath: '…',
            title: HtmlText::fromText(text: 'Home'),
            requiredAccessRights: AccessRightCollection::createEmpty(),
        ));

        return $navigation;
    },
);
```

### Required access rights and the login page

The route says whether its pages need a login (`requiresLogin:`, required, see [setup.md](setup.md)); Core checks it
before the view. A view passes `requiredAccessRights` (an empty collection: no right needed) and the `AuthUser` (or
`null`) to `BaseView::__construct()`; without a user or
without one of the rights it throws an `UnauthorizedAccessRightException` (answered with the page `unauthorized.html`,
status 401). `$isNotLoggedIn` of the exception tells "no user" from "user without the right".

Give the `App` (or the `RouteCollection`) a login target to send visitors without a login to the login page instead:

```php
$app->withLoginTarget(loginTarget: LoginTarget::local(path: '/de/login.html'));
new RouteCollection(routes: [...], loginTarget: LoginTarget::local(path: '/de/login.html'));
```

A `GET` request of an HTML page whose view threw the exception with `isNotLoggedIn` is answered with a redirect (303)
to `<login path>?returnTo=<requested URI, URL-encoded>`. A user without the right, a POST or JSON request, a file route
(`withFileRoute()`, e.g. a download) and the login page itself still get the 401 (no lost form data, no loop); without a login target nothing changes.
`LoginTarget::local()` throws for anything but a local path (`/…`, no host, no `//`).

After the login, the login page redirects to `LoginRedirect::findReturnPath(httpRequest: $httpRequest)`: the validated
`returnTo` target, `null` if it is missing or no local path (`//example.com`, `https://…`, `/\example.com`, control
characters), then redirect to the default page. Never redirect to the raw query value (open redirect).

#### Login page on another host

Sites on one server can share one login page on another host. The site and the login host share a directory
(`LoginHandOver`); the URLs carry only random IDs:

```php
$loginHandOver = new LoginHandOver(directory: '/var/www/shared/login-hand-over', clock: new SystemClock());
$app->withLoginTarget(loginTarget: LoginTarget::remote(
    url: 'https://login.example.net/login.html',
    loginHandOver: $loginHandOver,
    handOverPath: '/login-ticket.html', // the page of this site that redeems the ticket
    rateLimiter: $app->getRateLimiter(), // redirects per client IP address (each writes a file); null: none
));
```

The redirect stores the requested page as login request and goes to
`https://login.example.net/login.html?loginRequest=<ID>`. The login page itself is recognized by host and path.
Every redirect writes a file to the hand-over directory: `rateLimiter:` allows 120 per client IP address in 10
minutes (`redirectLimit:`, raise it for many users behind one address), more get the error page of the missing access
right. Delete expired
files with a cron job (`purgeExpired()`, [session-and-login.md](session-and-login.md#login-on-another-host)).
`LoginTarget::remote()` throws unless the URL is `https://<host>/<path>` (no user info, port, white space, backslash
or control characters, ASCII host) and the hand-over path is a local path without query. The login on the other host
and the way back: [session-and-login.md](session-and-login.md#login-on-another-host).

#### Login page of the site, shared login of a login host

The visitor logs in on the site's own login page (language, brand), the login is shared with a login host on the
same server (`SharedLogin`, [session-and-login.md](session-and-login.md#shared-login)):

```php
$sharedLogin = new SharedLogin(
    directory: '/var/www/shared/login-hand-over',
    loginLifetimeInSeconds: 86400,
    clock: new SystemClock(),
);
$app->withLoginTarget(loginTarget: LoginTarget::shared(
    sharedLogin: $sharedLogin,
    site: new SharedLoginSite(
        loginPath: '/fr/login.html',
        handOverPath: '/login-hand-over.html', // the page of this site that receives the steps
        loginHostUrl: 'https://login.example.net/login-hand-over.html',
    ),
    rateLimiter: $app->getRateLimiter(),
));
```

A page that needs a login redirects a visitor without login to the login host
(`https://login.example.net/login-hand-over.html?loginCheck=<ID>`), at every request, which returns them logged in or
to the login page of the site.

## The request

`HttpRequest` is an immutable snapshot of the request, created once by `Core` (`$core->httpRequest`,
`$this->context->httpRequest`). Nothing in yuf reads a superglobal afterwards; everything that needs the request gets it
as argument or constructor dependency.

```php
$httpRequest = $this->context->httpRequest;
$httpRequest->getMethod();               // RequestMethodEnum (GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS)
$httpRequest->getPath();                 // '/de/page.html', without the query string
$httpRequest->getUrl();                  // 'https://www.example.com/de/page.html?a=1'
$httpRequest->getProtocol();             // ProtocolEnum::HTTPS
$httpRequest->getRemoteAddress();        // client IP address
$httpRequest->getHeader(name: 'Accept'); // ?string, header names are case-insensitive
$httpRequest->getBearerToken();          // ?string
$httpRequest->getCookie(name: 'theme');  // ?string
$httpRequest->getBody();                 // raw body, e.g. for JSON
```

Input is never merged: `getQueryString()`, `getQueryInteger()`, `getQueryFloat()`, `getQueryArray()` and
`hasQueryValue()` read the query string, the `getPost…()` methods the posted form data. Strings are trimmed, a missing
value is `null`. Integers and floats must be complete numbers (`'12'`, `'-1.5'`, `'1e3'`): `'12abc'`, `''` and `'1.5'`
(as integer) give `null`. Uploads: `getFile()` for a field with one file, `getFiles()` for any field.

A view declares the source of each input parameter; `getInputString()`, `getInputInteger()`, `getInputFloat()` and
`getInputArray()` read from it and check required parameters:

```php
$inputParameters = new InputParameterCollection();
$inputParameters->add(inputParameter: new InputParameter(name: 'page', source: InputSourceEnum::QUERY, isRequired: false));
$inputParameters->add(inputParameter: new InputParameter(name: 'title', source: InputSourceEnum::POST, isRequired: true));
```

## Path variables

A file name like `subscription-42.html` is split at `-` into path variables (`0` → `subscription`, `1` → `42`); the
view allows them with a class constant (a request with more path variables is a 404):

```php
final class subscription extends FrontendView
{
    #[Override]
    protected const int MAX_ALLOWED_PATH_VARS = 1; // subscription-42.html
}
```

The constant is typed: a string or another type stops the class from loading. This gives readable URLs for dynamic items without a query string:
`news-today.html`, `news-fire_in_town.html` and `news-2026_10_29.html` are all handled by the view `news`, which reads
the item from path variable 1. `getPathVar()` returns the untyped `?string`. The typed getters of
`BaseView` throw a `NotFoundException` (404) for a wrong URL instead of turning it into ID `0`:

```php
$id = $this->getRequiredPathVarAsInt(nr: 1);      // int, 404 if missing or not an integer
$slug = $this->getRequiredPathVarAsString(nr: 2); // trimmed string, 404 if missing or empty
$page = $this->getPathVarAsInt(nr: 3) ?? 1;       // ?int, null if missing or not an integer
```

Integers are strict: optional minus and digits only; values outside the integer range are not an integer.
`$this->context->pathVars` (`PathVars`) also gives `list(): list<string>` (all trimmed values in order) and `count()`.

### Another separator

`pathVarSeparator:` (`Route`, all three route methods of `App`) sets the character between the page name and the path
variables. Every page name of the route may then contain hyphens, and so may the path variables (no `__DASH__`):

| `PathVarSeparatorEnum` | Example                     | File title     | Path variable 1 |
|:-----------------------|:----------------------------|:---------------|:----------------|
| `HYPHEN` (default)     | `news-2026.html`            | `news`         | `2026`          |
| `UNDERSCORE`           | `news-archive_my-title.html`| `news-archive` | `my-title`      |
| `TILDE`                | `news-archive~my-title.html`| `news-archive` | `my-title`      |

With `UNDERSCORE`, page names cannot contain `_`. Changing the separator of an existing route changes its addresses:
adapt the links and redirect the old ones. Read [Access to pages with hyphens](#access-to-pages-with-hyphens) first.

### Hyphens in page names

To keep `-` as separator and still have hyphens in page names, the route needs to know these names. By default the first
`-` starts the path variables. With `hyphenatedFileTitles:` (`Route`, `App::withHtmlRoute()`) the page names of a route
may contain hyphens. The longest name that exists wins, the rest are path variables:

| Request                    | Pages                    | File title     | Path variables from 1 |
|:---------------------------|:-------------------------|:---------------|:----------------------|
| `news-archive-2026.html`   | `news`, `news-archive`   | `news-archive` | `2026`                |
| `news-fire-in-town.html`   | `news`, `news-archive`   | `news`         | `fire`, `in`, `town`  |

Which names exist is decided by a `FileTitleLookup`:

- `new FileTitleList(fileTitles: ['about-us', 'news-archive'])` (recommended): the listed names, also pages without
  content file. Nothing else becomes a page.
- `new ExistingContentFiles()`: every file `<viewGroup>/html/[<fileGroup>/]<name>.html`. Read
  [Access to pages with hyphens](#access-to-pages-with-hyphens) first.
- An own class, e.g. for content files per language:

```php
final readonly class LocalizedContentFiles implements FileTitleLookup
{
    #[Override]
    public function hasFileTitle(Route $route, ?string $fileGroup, string $fileTitle): bool
    {
        return $route->language !== null && is_file(
            filename: $route->viewDirectory . 'html/' . $route->language->code . '/' . $fileTitle . '.html',
        );
    }
}
```

The lookup only gets names of letters, digits, `_` and single hyphens (at most 200 characters), never a path. A page
that only exists without its hyphen needs no entry: nothing found means the name is split at its first `-`.

The file title keeps its hyphens everywhere (`about-us`): content file, language file (`about-us.lang.php`), `ViewMap`,
`publicFileTitles` and `unguardedFileTitles`, body class and navigation ID. Only the class name of
`ClassNameViewFactory` has `__` instead: the class `about__us`. A new page can take over an address that was a path
variable before. `__DASH__` in a path variable is still a hyphen in its value and never part of a page name:
`news-archive__DASH__x.html` is `news` with `archive-x`.

### Access to pages with hyphens

Login and strict context are checked for the resolved page: with `publicFileTitles: ['news']`, `news-archive.html` needs
a login as soon as `news-archive` is a page. With `ExistingContentFiles` or another separator than `-`, also note:

- ⚠️ With [`requiresView: false`](#pages-without-view), a hyphenated template that only a view shows
  (`contentFileName`) becomes a page of its own, without the access check of that view. Prevent it with a dot in its
  name (`contentFileName = 'report.detail.html'`: a page name never has one) or with `FileTitleList`.
- The key of a `ViewMap` is the page name with its hyphens (`report-detail`). With `report_detail` as key,
  `report-detail.html` is a 404; ⚠️ with `requiresView: false` it is shown without its view and its access check.
- `ClassNameViewFactory`: `about-us` has the class `about__us`, `about_us` the class `about_us`. On these routes, page
  names with `__` or with `_` next to a hyphen would share a class with another page, so they are a 404.
- An own view factory that refuses pages compares case-insensitively, as PHP class names are.
- Only the page name is mapped to a class name: a file group with `-` never has a view class, its pages are a 404
  (with `requiresView: false`, its content files are shown without view).

## Pages without view

A page needs a view: a request of a content file without view class (or without entry in the `ViewMap`) is a 404. So no
template can be requested without the access checks of its view (`requiredAccessRights`, IP whitelist), whatever its
name.

`requiresView: false` (`Route`, `App::withHtmlRoute()`) also shows content files without view: `terms.html` then needs
no class. Set it only for a route whose content files are all public, and put them into their own view group, apart from
pages with access checks. An `App` without any route shows them, too (for a first page); as soon as you add a route, its
setting applies.

## Default file name

A `Route` with `redirectDefaultFileName: true` redirects a request of its default file name permanently (301) to its
path, with the query: `/shop/index.html` → `/shop/` for `path: '/shop/'` and `defaultFileName: 'index.html'`. The page
then has one URL (no duplicate content), without a redirect in the view. Routes with path variables in the path
(`${fileName}`) or `forceFileName` are not redirected. `App::withHtmlRoute()` sets it by default.

## JSON endpoints

- `BaseView::getJsonRequestBody()` reads and validates a JSON request body; `JsonRequestBody` has typed accessors for
  required and optional strings, integers, floats, booleans, arrays and nested objects (`getRequiredObject()` returns
  a `JsonRequestBody` with the same accessors). Values are not converted: `"1"` is no integer, `1` no boolean.
- `BaseView::setSuccessResponseContent()` answers `{"success": true, "data": {}}`.
- `BaseView::setErrorResponseContent()` answers `{"success": false, "error": {"code": 0, "message": "…"}}` with an
  HTTP status code; optional additional data is in a top-level `data` property.

## Responses and caching

- A view redirects with `$this->redirectAndExit(uri: '/done.html')` (303; `httpStatusCode:`, `sameSiteLax:`): it
  sends through the response sender of the context, so tests record the redirect instead of ending the process.
- Generated content (HTML, JSON, text) is sent with `Cache-Control: private, no-store`: it may contain personal data
  and CSRF tokens, so neither browsers nor proxies store it.
- A page that only depends on data with a known version calls `respondNotModifiedIfUnchanged(dataVersion: …)` first
  in `execute()`: if the browser has this version, yuf answers `304` without rendering; else the page is sent with an
  ETag and `private, no-cache`. The version contains everything the page depends on, including the version of the
  application (changed templates). Without effect if the request uses the session.

```php
public function execute(): void
{
    $article = $this->articles->findById(id: $this->getRequiredPathVarAsInt(nr: 1));
    $this->respondNotModifiedIfUnchanged(
        dataVersion: $article->updatedAt->format(format: 'c') . '|' . $this->context->locale->language?->code . '|'
            . App::VERSION,
    );
    // Render the page as usual
}
```
- Files (`HttpResponse::createResponseFromFilePath()`, `FileHandler`) have an ETag and `Last-Modified`; a request with
  the current version gets `304 Not Modified`. `maxAge:` sets `max-age` (0: the browser asks every time). Versioned
  assets without personal data (`/css/styles.min.css?v=20260922`) add `isPublic: true, isImmutable: true`.
- Every file response has `Content-Security-Policy: default-src 'none'; sandbox`. Without `forceDownload:` the content
  type decides if the browser shows a file or downloads it (e.g. PNG is shown, CSV downloaded); `true` downloads every
  file, `false` shows it. HTML, XHTML, XML, SVG and JavaScript files (by extension and content type) are always
  downloaded, also with `forceDownload: false`. A download has `Content-Disposition: attachment` with the file name as
  ASCII `filename` and UTF-8 `filename*`.
- A shown file has `Content-Disposition: inline` with the same names if `individualFileName:` is given, so the browser
  saves it under this name; without it the browser takes the name from the URL. For generated content, pass
  `inlineFileName: 'report.pdf'` to `HttpResponse::createResponseFromString()`; set the extension yourself to match the
  content type, never from user input.
- Generated XML (also SVG, XHTML, RSS, Atom) has the same policy as files: styles, stylesheets (XSL, CSS), images and
  scripts in it do not work when the browser shows it. XML without user input that needs them (e.g. a sitemap with a
  stylesheet) leaves the policy out: `$this->context->content->suppressCspHeader()` in a view,
  `removeHeader(key: 'Content-Security-Policy')` on an `HttpResponse`.
- `sendAndExit()` closes a started session before the content is sent, so a download does not block other requests of
  the user. Write the session before.

### Response headers

A view adds headers with `$this->context->content->setHeader(name:, value:)` (e.g. `Link`); a second call with the
same name (in any case) replaces the value. `setRetryAfter(seconds:)` sets `Retry-After` (at least 1) for a `429` or
`503`. The headers are sent with every status. Headers that yuf sets itself (`Content-Type`, `Cache-Control`, `ETag`,
`Content-Security-Policy`, the security headers, `Location`, `Set-Cookie`, …) and values with control characters
throw an `InvalidArgumentException`.

```php
if (!$result->isAllowed) {
    $this->context->content->httpStatusCode = HttpStatusCodeEnum::HTTP_TOO_MANY_REQUESTS;
    $this->context->content->setRetryAfter(seconds: $result->retryAfterSeconds);
}
```

### After the response

`$this->context->responseSender->afterResponse(callback: …)` runs a closure after the response was sent: the client
does not wait for a mail, a log entry or a cleanup (with PHP-FPM; other SAPIs run it at the end of the script). The
session is closed by then, so the callback must not write it, and it has to catch and log its own failures. A test
double of `ResponseSender` stores the callbacks and runs them when the test asks (see `RecordingResponseSender` in
`tests/Double/core/`).

```php
$this->context->responseSender->afterResponse(callback: fn() => $mailer->sendResetLink(user: $user));
```
