# requiresView by default

Decided on 17.12.2026, for the next major version (v13). Implemented on 23.12.2026, not released.

## Goal

`requiresView` of `Route` and `App::withHtmlRoute()` (since v12.5.0, default `false`) becomes `true` by default: a page
is only shown with its view. Security is on by default, content files without view are the explicit exception.

## Steps

1. Change the default in `Route` and `App::withHtmlRoute()`. Check the combination with `viewCallback`: today
   `requiresView: true` with it throws, so a route with `viewCallback` must work without naming `requiresView`.
2. Check the route without configuration (`App` without routes serves `app/view/frontend/`): keep it usable for a first
   page without view class.
3. Set `requiresView: false` where pages without view are wanted: example app, skeleton (`/auto/about.html`), tests.
4. `actra/backend`: check the backend routes.
5. `docs/views.md` ("Pages without view"), `docs/setup.md`, and a ⚠️ entry in `UPGRADE.md`: every route with pages
   without view class sets `requiresView: false`, otherwise these pages are a 404.

## Handover notes

- 23.12.2026: steps 1, 2, 4 and 5 done.
  - `viewCallback`: the exception is gone, `requiresView` has no effect there.
  - `App` without routes uses `requiresView: false`.
  - `ViewTestClient` uses `requiresView: false`: a factory that returns `null` renders the content file, as before.
  - The default also applies to `withFileRoute()` and `withJsonRoute()`: 404 instead of an empty response.
  - Example app: all pages have a view, nothing to change. `actra/backend`: its routes set nothing and get the default.
- Open: skeleton (`/auto/about.html`: `requiresView: false` in `public/index.php` and `tests/Double/TestApplication.php`,
  `docs/views.md`), after the release of v13.
