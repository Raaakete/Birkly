<?php

declare(strict_types=1);

/**
 * Settings keys that must never be sent to the browser (admin UI, MCP, etc.).
 *
 * @return list<string>
 */
function birkly_settings_secret_exact_keys(): array
{
    return [
        'encryption_key',
        'github_token',
        'feedback_relay_secret',
        'smtp_password',
        'mcp_api_key',
        'api_key_encrypted',
        'license_key',
        'private_key',
    ];
}

function birkly_settings_key_is_allowlisted(string $key): bool
{
    $lower = strtolower($key);

    return in_array($lower, [
        'sort_key',
        'storage_key',
        'translation_key',
        'field_key',
        'route_key',
        'widget_key',
        'meta_key',
        'session_key',
        'publishable_key',
        'public_key',
    ], true);
}

function birkly_settings_key_is_secret(string $key): bool
{
    $lower = strtolower($key);
    foreach (birkly_settings_secret_exact_keys() as $exact) {
        if ($lower === strtolower($exact)) {
            return true;
        }
    }

    if (birkly_settings_key_is_allowlisted($key)) {
        return false;
    }

    foreach (['secret', 'token', 'password', 'api_key'] as $needle) {
        if (str_contains($lower, $needle)) {
            return true;
        }
    }

    if (str_ends_with($lower, '_encrypted')) {
        return true;
    }

    if (str_ends_with($lower, '_key')) {
        return true;
    }

    return false;
}

/**
 * @param array<string, mixed> $node
 * @return array<string, mixed>
 */
function birkly_redact_settings_node_recursive(array $node, ?string $parentKey = null): array
{
    foreach ($node as $key => $value) {
        if (!is_string($key)) {
            continue;
        }
        if (is_array($value)) {
            $node[$key] = birkly_redact_settings_node_recursive($value, $key);
            continue;
        }
        if (!birkly_settings_key_is_secret($key)) {
            continue;
        }
        if ($value !== '' && $value !== null) {
            $node[$key] = '[redacted]';
        }
    }

    return $node;
}

/**
 * @param array<string, mixed> $settings Category => fields
 * @return array<string, mixed>
 */
function birkly_redact_settings_for_response(array $settings): array
{
    return birkly_redact_settings_node_recursive($settings);
}

/**
 * @param array<string, mixed> $user
 * @return array<string, mixed>
 */
function birkly_redact_user_for_admin_response(array $user): array
{
    unset(
        $user['password'],
        $user['api_key_encrypted'],
        $user['mcp_api_key']
    );

    if (isset($user['2fa']) && is_array($user['2fa'])) {
        unset($user['2fa']['secret'], $user['2fa']['backup_codes']);
    }

    foreach (['mcp_sessions', 'byoai_connections'] as $listKey) {
        if (!isset($user[$listKey]) || !is_array($user[$listKey])) {
            continue;
        }
        foreach ($user[$listKey] as &$row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (array_keys($row) as $k) {
                if (is_string($k) && birkly_settings_key_is_secret($k)) {
                    unset($row[$k]);
                }
            }
        }
        unset($row);
    }

    return $user;
}