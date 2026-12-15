<?php
/**
 * Origin metadata for birkly_entry_save (server options only).
 */
declare(strict_types=1);

/**
 * @param array<string, mixed> $origin
 * @return array<string, mixed>|null
 */
function birkly_entry_save_sanitize_origin_for_event(?array $origin): ?array
{
    if (!is_array($origin) || ($origin['type'] ?? '') === '') {
        return null;
    }

    $out = [];
    $type = trim((string) ($origin['type'] ?? ''));
    if ($type !== '') {
        $out['type'] = $type;
    }

    foreach (['run_id', 'automation_id', 'automation_name'] as $scalarKey) {
        if (!array_key_exists($scalarKey, $origin)) {
            continue;
        }
        $value = $origin[$scalarKey];
        if (is_scalar($value) && trim((string) $value) !== '') {
            $out[$scalarKey] = (string) $value;
        }
    }

    if (array_key_exists('legacy', $origin)) {
        $out['legacy'] = (bool) $origin['legacy'];
    }

    if (isset($origin['chain']) && is_array($origin['chain'])) {
        $chain = [];
        foreach ($origin['chain'] as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $chain[] = (string) $item;
            }
        }
        if ($chain !== []) {
            $out['chain'] = $chain;
        }
    }

    return $out === [] ? null : $out;
}

/**
 * @param array<string, mixed> $actor
 * @param array<string, mixed> $options
 */
function birkly_entry_save_version_history_author(array $actor, array $options): string
{
    $origin = is_array($options['origin'] ?? null) ? $options['origin'] : null;
    $originType = is_array($origin) ? trim((string) ($origin['type'] ?? '')) : '';

    if ($originType !== 'automation') {
        return (string) ($actor['email'] ?? $actor['name'] ?? 'Unknown');
    }

    $automationName = trim((string) ($origin['automation_name'] ?? 'automation'));
    if ($automationName === '') {
        $automationName = 'automation';
    }
    $userLabel = trim((string) ($actor['email'] ?? $actor['name'] ?? ''));
    $legacy = !empty($origin['legacy']);
    if ($userLabel === '' || $legacy) {
        return 'via automation ' . $automationName;
    }

    return $userLabel . ' via automation ' . $automationName;
}

/**
 * Merge a patch payload into an existing stored entry (Automation set_field parity).
 *
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $patch
 * @return array<string, mixed>
 */
function birkly_entry_merge_patch_into_existing(array $existing, array $patch): array
{
    $merged = $existing;
    foreach ($patch as $key => $value) {
        if (is_array($value) && isset($merged[$key]) && is_array($merged[$key]) && !array_is_list($value)) {
            $merged[$key] = array_merge($merged[$key], $value);
        } else {
            $merged[$key] = $value;
        }
    }

    return $merged;
}

/**
 * @param list<array<string, mixed>> $fields
 * @return list<string>
 */
function birkly_entry_save_patch_blocked_keys(array $fields): array
{
    $blocked = [
        'id',
        'slug',
        'version',
        'created_at',
        'updated_at',
        'collection',
        'author_id',
        'author_user_id',
        'created_by',
        'updated_by',
        'submitted_by',
        'submitted_at',
        'deleted_at',
    ];

    require_once __DIR__ . '/entry_ownership.php';
    $ownerField = birkly_get_owner_field_config(['fields' => $fields]);
    if ($ownerField !== null) {
        $ownerName = trim((string) ($ownerField['name'] ?? 'owner'));
        if ($ownerName !== '') {
            $blocked[] = $ownerName;
        }
    }

    return $blocked;
}

/**
 * @param array<string, mixed> $patchPayload
 * @param list<array<string, mixed>> $fields
 * @return array<string, mixed>
 */
function birkly_entry_save_sanitize_patch_payload(array $patchPayload, array $fields): array
{
    $blocked = array_fill_keys(birkly_entry_save_patch_blocked_keys($fields), true);
    $out = [];
    foreach ($patchPayload as $key => $value) {
        if (!is_string($key) || $key === '' || isset($blocked[$key])) {
            continue;
        }
        $out[$key] = $value;
    }

    return $out;
}

/**
 * @param array<string, mixed> $patchPayload
 * @param list<string> $languageCodes
 * @return array<string, true> map of field names to validate (lang blocks expand to per-lang field keys)
 */
/**
 * @param array<string, mixed> $patchPayload sanitized/folded patch
 * @param array<string, mixed> $patchPayloadRaw client patch before sanitize
 * @param list<string> $languageCodes
 */
function birkly_entry_patch_touches_field(
    string $fieldName,
    array $patchPayload,
    array $patchPayloadRaw,
    array $languageCodes
): bool {
    if ($fieldName === '') {
        return false;
    }
    if (array_key_exists($fieldName, $patchPayload) || array_key_exists($fieldName, $patchPayloadRaw)) {
        return true;
    }
    foreach ($languageCodes as $langCode) {
        if (!is_string($langCode) || $langCode === '') {
            continue;
        }
        if (isset($patchPayload[$langCode][$fieldName]) || isset($patchPayloadRaw[$langCode][$fieldName])) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $patchPayload
 * @param list<string> $languageCodes
 * @return array<string, true> map of field names to validate (lang blocks expand to per-lang field keys)
 */
function birkly_entry_patch_touched_field_keys(array $patchPayload, array $languageCodes): array
{
    $touched = [];
    $languageMap = array_fill_keys($languageCodes, true);

    foreach ($patchPayload as $key => $value) {
        if (isset($languageMap[$key]) && is_array($value)) {
            foreach (array_keys($value) as $fieldName) {
                if (is_string($fieldName) && $fieldName !== '') {
                    $touched[$fieldName . ':' . $key] = true;
                }
            }
            continue;
        }
        if (is_string($key) && $key !== '' && !in_array($key, ['id', 'slug', 'status', 'created_at', 'updated_at', 'version'], true)) {
            $touched[$key] = true;
        }
    }

    return $touched;
}