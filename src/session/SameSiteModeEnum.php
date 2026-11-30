<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\session;

/**
 * The `SameSite` protection of the session (`SessionSettings::$sameSiteMode`). A link from another site (webmail,
 * Outlook on the web, Safe Links, Teams in the browser) is a cross-site navigation: browsers send a `Strict` cookie
 * only on requests that start on the site itself.
 */
enum SameSiteModeEnum
{
    /**
     * The session cookie is `Strict`: no request from another site has the session, not even a link. Such a link
     * starts a new session whose cookie replaces the one of the browser, so all tabs lose their login.
     */
    case STRICT;
    /**
     * The session cookie is `Lax`: links from other sites (top-level `GET`) have the session, form posts, frames and
     * scripts of other sites have none.
     */
    case LAX;
    /**
     * The session cookie is `Lax` (links from other sites keep the login), a second cookie is `Strict`: guarded routes
     * (`requiresStrictContext`) show a "Continue" page to a link from another site instead of the view, and a request
     * that changes data (`POST`, `PUT`, `PATCH`, `DELETE`) without it is refused. For backends and multi-step forms.
     */
    case LAX_WITH_STRICT_COMPANION;

    /**
     * The `SameSite` attribute of the session cookie.
     */
    public function getSessionCookieSameSite(): string
    {
        return $this === SameSiteModeEnum::STRICT ? 'Strict' : 'Lax';
    }
}
