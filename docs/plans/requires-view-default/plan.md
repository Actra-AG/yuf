# requiresView by default

Decided on 17.12.2026, for the next major version (v13). Not started.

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

None yet.
