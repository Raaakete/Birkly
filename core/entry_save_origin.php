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