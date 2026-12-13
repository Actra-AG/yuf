# yuf

**yuf** (pronounced "[jʌf]" or "[jʊf]") is a smart, fast and lightweight PHP framework without runtime dependencies,
installed and loaded with Composer.

- Routing, views, JSON endpoints and an immutable request object
- Template engine with escaping by default and own tags
- Typed form fields, rules, CSRF and spam protection with rate limits, blocklist and optional CAPTCHA, checked file uploads
- Session object, login with session fixation protection and rate limits, Argon2id passwords, IP whitelists
- PDO connection with typed rows and a safe query builder
- Mail via SMTP (incl. XOAUTH2) or the Microsoft Graph API, reading a mailbox via IMAP (without `ext-imap`)
- Phone numbers based on libphonenumber
- CSP nonces, rate limiting per IP address, ships no JavaScript

## Requirements

- PHP 8.5 or higher
- Extensions: `mbstring`, `openssl`, `pdo`, `intl`, `bcmath`, `simplexml`, `dom`, `iconv`, `curl`, `libxml`, `ctype`,
  `fileinfo`

## Installation

Start a new project with the [yuf skeleton](https://github.com/Actra-AG/yuf-skeleton):

```bash
composer create-project actra/yuf-skeleton my-project
```

Or add yuf to an existing project:

```bash
composer require actra/yuf
```

Composer is needed to build the application (`vendor/`), not on the server: deploy with
`composer install --no-dev --optimize-autoloader`.

## Usage

```php
require __DIR__ . '/../vendor/autoload.php';

App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026)
    ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
    ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
    ->withFileRoute(path: '/export/', viewGroup: 'export', requiresLogin: false, contentType: ContentType::createCsv())
    ->run();
```

Without routes, `App` serves `app/view/frontend/` at `/`. For special cases use `$app->core` and `withRoute()`, or
`Core` directly.

See [.env.example.php](.env.example.php), [index.example.php](index.example.php) and the documentation:

- [Setup](docs/setup.md): entry point, CLI scripts and cron jobs, environment settings, production (host, client IP,
  PHP settings, request and upload limits), error log
- [Views and requests](docs/views.md): views, request, path variables, JSON endpoints
- [Session and login](docs/session-and-login.md): session, login, passwords, secret tokens
- [Templates](docs/templates.md): syntax, escaping, snippets and tables, own tags
- [Forms](docs/forms.md): typed values, formatting amounts, rules, spam protection, uploads, extension points
- [CAPTCHA](docs/captcha.md): Cloudflare Turnstile in public forms, CSP, privacy
- [Database](docs/database.md): connection, databases of the project (`Repositories`), typed rows, query builder,
  boolean search
- [Mail](docs/mail.md): SMTP (STARTTLS or implicit TLS), Microsoft 365, log of sent mails
- [Mailbox](docs/mailbox.md): reading and moving the messages of an IMAP mailbox, text of HTML mails
- [Phone numbers](docs/phone-numbers.md): parsing, formats, validation
- [HTTP client](docs/http-client.md): requests to APIs, requests to URLs of users (SSRF)
- [Rate limiting](docs/rate-limiting.md): limits per IP address or globally, public forms and logins, without
  database
- [Testing](docs/testing.md): PHPStan and PHPUnit in projects using yuf, test objects, views, clock

## Upgrading

Read [UPGRADE.md](UPGRADE.md) before `composer update`: minor versions may contain breaking changes (marked ⚠️).
Libraries that use yuf require it with `~6.0.0` (minor version locked). Projects on the old
[Actra framework](https://github.com/Actra-AG/framework): [migration guide](docs/upgrade/from-framework.md).

## Contributing

Follow the [Actra coding standard](https://github.com/Actra-AG/coding-standard) and [AGENTS.md](AGENTS.md).
`composer check` (code style, PHPStan, tests) must be green; with [DDEV](https://ddev.com) run `ddev start` and
`ddev composer check`. The example app in `example/` then runs at https://yuf.ddev.site/.

## License

© 2026 [Actra AG](https://www.actra.ch). yuf is licensed under `MIT AND LGPL-2.1-only AND Apache-2.0`; the
`@license` tag in the header of each file says which applies:

- MIT, see [LICENSE](LICENSE): everything not listed below.
- LGPL-2.1-only, see [src/mailer/LICENSE](src/mailer/LICENSE): the classes in `src/mailer/` derived from
  [PHPMailer](https://github.com/PHPMailer/PHPMailer) (they say so in their header); the original copyright lines are
  kept.
- Apache-2.0, see [src/phone/LICENSE](src/phone/LICENSE) and [src/phone/NOTICE](src/phone/NOTICE): `src/phone/`,
  adapted from [libphonenumber-for-php](https://github.com/giggsey/libphonenumber-for-php).

Projects under any license, including proprietary ones, may use yuf. When you distribute yuf (or software containing
it), keep these license files and headers; the LGPL parts must stay replaceable and their source available, which
the PHP source of yuf in `vendor/` already ensures. Changes to the LGPL parts stay under the LGPL.
