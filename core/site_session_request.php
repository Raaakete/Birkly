<?php
/**
 * Detect storefront (site user) session hints without starting PHP sessions.
 *
 * Used so SSR page cache can skip shared HTML for signed-in visitors while guests
 * keep the existing cache behaviour.
 */

declare(strict_types=1);

/** Cookie name for site (storefront) users — must match api/session.php birkly_site_session_start(). */
function birkly_site_session_cookie_name(): string
{
    return 'birkly_site_sid';
}

/**
 * Whether the request looks like a signed-in site user (cookie or credentialed header).
 * Does not call session_start(); guests with no cookie return false.
 */
function birkly_site_session_request_indicated(): bool
{
    $cookie = $_COOKIE[birkly_site_session_cookie_name()] ?? '';
    if (is_string($cookie) && $cookie !== '' && preg_match('/^[a-zA-Z0-9,-]{16,128}$/', $cookie) === 1) {
        return true;
    }

    $header = $_SERVER['HTTP_X_BIRKLY_SITE_SESSION'] ?? '';
    if (is_string($header) && $header !== '' && preg_match('/^[a-zA-Z0-9,-]{16,128}$/', $header) === 1) {
        return true;
    }

    return false;
}