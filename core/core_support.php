<?php
/**
 * Core capability probes for plugins (Automation A8, entry save, C3-3 rights cap).
 */
declare(strict_types=1);

require_once __DIR__ . '/entry_save_support.php';

function birkly_core_supports(string $feature): bool
{
    return match ($feature) {
        'rights_cap_hooks' => true,
        default => birkly_entry_save_supports($feature),
    };
}