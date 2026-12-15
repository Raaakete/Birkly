<?php
/**
 * Resolve automation origin_channel for CMS enqueue call sites (P0 A2).
 *
 * Never infer visitor vs admin from “session exists” alone — site members use $_SESSION['user'] too.
 */

declare(strict_types=1);

function birkly_automation_origin_channel_for_request(): string
{
    if (PHP_SAPI === 'cli') {
        return 'cli';
    }

    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return 'visitor';
    }

    if (!function_exists('checkPermission')) {
        $authPhp = dirname(__DIR__) . '/api/auth.php';
        if (is_file($authPhp)) {
            require_once $authPhp;
        }
    }

    if (function_exists('checkPermission') && checkPermission($_SESSION['user'], 'manage_content')) {
        return 'admin';
    }

    return 'visitor';
}