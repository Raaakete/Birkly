<?php
/**
 * Resolve automation origin_channel for CMS enqueue call sites (P0 A2).
 *
 * Never infer visitor vs admin from “session exists” alone — site members use $_SESSION['user'] too.
 */

declare(strict_types=1);

function birkly_automation_origin_channel_for_request(): string
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['public_submit.php', 'public_sub_entry.php'], true)) {
        return 'visitor';
    }

    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return 'visitor';
    }

    $role = strtolower((string) ($_SESSION['user']['role'] ?? ''));
    if (in_array($role, ['admin', 'superadmin'], true)) {
        return 'admin';
    }

    $caps = $_SESSION['user']['capabilities'] ?? [];
    if (is_array($caps) && in_array('manage_content', $caps, true)) {
        return 'admin';
    }

    return 'visitor';
}