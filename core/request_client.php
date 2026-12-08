<?php
/**
 * Client IP resolution for rate limiting (respects trust_forwarded_proto settings file).
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/session.php';

/**
 * Best-effort client IP for server-side limits (not for log lines).
 */
function birkly_request_client_ip(): string
{
    if (birkly_trust_forwarded_proto()) {
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if (is_string($forwarded) && $forwarded !== '') {
            $parts = array_map('trim', explode(',', $forwarded));
            $parts = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
            // Use the last hop (added by the trusted proxy), not the client-spoofable first entry.
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                $candidate = $parts[$i];
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }
    }

    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if (is_string($remote) && $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
        return $remote;
    }

    return '0.0.0.0';
}

/**
 * Stable hashed bucket key for rate limits (never log or expose).
 */
function birkly_request_client_rate_bucket(string $prefix): string
{
    require_once __DIR__ . '/deploy_diagnostics.php';
    $salt = birkly_deploy_installation_id() ?? 'birkly';
    $ip = birkly_request_client_ip();

    return $prefix . hash('sha256', $ip . '|' . $salt);
}