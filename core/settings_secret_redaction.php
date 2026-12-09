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
    ];
}

function birkly_settings_key_is_secret(string $key): bool
{
    $lower = strtolower($key);
    foreach (birkly_settings_secret_exact_keys() as $exact) {
        if ($lower === strtolower($exact)) {
            return true;
        }
    }

    foreach (['secret', 'token', 'password', 'api_key'] as $needle) {
        if (str_contains($lower, $needle)) {
            return true;
        }
    }

    return str_ends_with($lower, '_encrypted');
}

/**
 * @param array<string, mixed> $settings Category => fields
 * @return array<string, mixed>
 */
function birkly_redact_settings_for_response(array $settings): array
{
    foreach ($settings as $category => &$fields) {
        if (!is_array($fields)) {
            continue;
        }
        foreach (array_keys($fields) as $key) {
            if (!is_string($key) || !birkly_settings_key_is_secret($key)) {
                continue;
            }
            if (($fields[$key] ?? '') !== '' && ($fields[$key] ?? null) !== null) {
                $fields[$key] = '[redacted]';
            }
        }
    }
    unset($fields);

    return $settings;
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