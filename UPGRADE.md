# Upgrade

Changes of yuf, newest first. ⚠️ marks breaking changes: read them before `composer update`. Older versions:
[v10](docs/upgrade/v10.md), [v9](docs/upgrade/v9.md), [v8](docs/upgrade/v8.md), [v7](docs/upgrade/v7.md),
[v6](docs/upgrade/v6.md), [v5](docs/upgrade/v5.md), [v4](docs/upgrade/v4.md), [v3](docs/upgrade/v3.md),
[v2](docs/upgrade/v2.md), [v1](docs/upgrade/v1.md), [v0](docs/upgrade/v0.md).

## v11.0.0 (2026-12-07)

### ⚠️ Spam protection: `SpamBlocklist` instead of `emailField:` and `rejectedEmailAddresses:`

`SpamProtection` takes a blocklist of e-mail addresses, phrases and phone numbers. It checks all e-mail, text,
textarea and phone number fields of the form, so it needs no e-mail field:

```php
// Before
emailField: $emailField,
rejectedEmailAddresses: ['spam@example.com'],

// After
blocklist: new SpamBlocklist(
    emailAddresses: ['spam@example.com'],
    phrases: [], // e.g. ['example.com']: found case-insensitively in every text value
    phoneNumbers: [], // in international format, e.g. ['+41 79 000 00 00']
    silentDrop: false, // true: validate() fails without error and sets $form->spamDropped
    logger: null, // or the Logger of the project: logs each match without the submitted values
),
```

- Replace `emailField: …, rejectedEmailAddresses: []` with `blocklist: null`.
- With `silentDrop: true`, show the usual confirmation when `$form->spamDropped` is `true`, without processing the
  submission: `if ($form->validate()) { … } elseif ($form->spamDropped) { /* confirmation */ }`.
- `SpamCheck`: no more `rejectedEmailAddresses:` and `check(emailAddress:)`;
  `SpamCheckResultEnum::REJECTED_EMAIL_ADDRESS` is removed (the blocklist reports `SpamBlocklistMatchEnum`).
- New text `FormMessages::$spamRejectedContent` (en/de/fr/it): the error of a phrase or phone number match without
  silent drop.
- Find the calls: `grep -rn "rejectedEmailAddresses\|emailField:" app/ tests/`.

