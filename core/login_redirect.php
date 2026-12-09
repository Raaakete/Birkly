<?php

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';

/**
 * @return array{path: string, query: string}|null
 */
function birkly_login_redirect_parse(string $redirect): ?array
{
    $redirect = trim($redirect);
    if ($redirect === '' || preg_match('#\s#', $redirect)) {
        return null;
    }

    if (str_starts_with($redirect, '//') || str_starts_with($redirect, '/\\')) {
        return null;
    }

    $path = '';
    $query = '';

    if (preg_match('/^https?:\/\//i', $redirect)) {
        $host = parse_url($redirect, PHP_URL_HOST);
        $scheme = parse_url($redirect, PHP_URL_SCHEME);
        $expectedHost = $_SERVER['HTTP_HOST'] ?? '';
        $expectedScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        if ($host !== $expectedHost || strtolower((string) $scheme) !== $expectedScheme) {
            return null;
        }
        $path = (string) (parse_url($redirect, PHP_URL_PATH) ?: '');
        $parsedQuery = parse_url($redirect, PHP_URL_QUERY);
        $query = is_string($parsedQuery) ? $parsedQuery : '';
    } elseif (str_starts_with($redirect, '/')) {
        $qPos = strpos($redirect, '?');
        if ($qPos === false) {
            $path = $redirect;
        } else {
            $path = substr($redirect, 0, $qPos);
            $query = substr($redirect, $qPos + 1);
        }
    } else {
        return null;
    }

    if ($path === '' || $path[0] !== '/' || str_contains($path, '\\')) {
        return null;
    }

    foreach (explode('/', $path) as $segment) {
        if ($segment === '..') {
            return null;
        }
    }

    return ['path' => $path, 'query' => $query];
}

function birkly_login_redirect_path_is_allowed(string $path): bool
{
    $base = birkly_base_path();
    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base)) ?: '/';
    }

    if ($path === '/admin' || str_starts_with($path, '/admin/')) {
        return true;
    }

    if ($path === '/oauth/authorize' || str_starts_with($path, '/oauth/authorize/')) {
        return true;
    }

    return false;
}

function birkly_login_redirect_is_safe(string $redirect): bool
{
    $parsed = birkly_login_redirect_parse($redirect);

    return $parsed !== null && birkly_login_redirect_path_is_allowed($parsed['path']);
}

/**
 * Build a same-site Location URL from a validated redirect, or null when unsafe.
 */
function birkly_login_redirect_location(string $redirect): ?string
{
    $parsed = birkly_login_redirect_parse($redirect);
    if ($parsed === null || !birkly_login_redirect_path_is_allowed($parsed['path'])) {
        return null;
    }

    $target = $parsed['path'];
    if ($parsed['query'] !== '') {
        $target .= '?' . $parsed['query'];
    }

    return birkly_url($target);
}