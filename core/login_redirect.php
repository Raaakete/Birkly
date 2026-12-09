<?php

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';

/**
 * Whether a post-login redirect target is same-site and limited to admin (or OAuth).
 */
function birkly_login_redirect_is_safe(string $redirect): bool
{
    if ($redirect === '') {
        return false;
    }

    if (str_contains($redirect, '\\') || preg_match('#\s#', $redirect)) {
        return false;
    }

    $path = $redirect;
    if (preg_match('/^https?:\/\//i', $redirect)) {
        $host = parse_url($redirect, PHP_URL_HOST);
        $scheme = parse_url($redirect, PHP_URL_SCHEME);
        $expectedHost = $_SERVER['HTTP_HOST'] ?? '';
        $expectedScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        if ($host !== $expectedHost || strtolower((string) $scheme) !== $expectedScheme) {
            return false;
        }
        $path = parse_url($redirect, PHP_URL_PATH) ?: '';
        $query = parse_url($redirect, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            $path .= '?' . $query;
        }
    }

    if (str_contains($path, '/oauth/authorize')) {
        return true;
    }

    $base = birkly_base_path();
    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base)) ?: '/';
    }

    if (!str_starts_with($path, '/')) {
        return false;
    }

    return str_starts_with($path, '/admin/') || $path === '/admin' || str_contains($path, '/admin/index.php');
}