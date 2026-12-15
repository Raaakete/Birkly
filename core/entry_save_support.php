<?php
/**
 * Entry save capability probes for plugins (Automation A7).
 */
declare(strict_types=1);

function birkly_entry_save_supports(string $feature): bool
{
    return match ($feature) {
        'automation_origin' => true,
        default => false,
    };
}