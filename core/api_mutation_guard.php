<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/api/auth.php';
require_once __DIR__ . '/csrf.php';

/**
 * @return list<string>
 */
function birkly_api_onboarding_read_actions(): array
{
    return ['status', 'create_first_user'];
}

/**
 * @return list<string>
 */
function birkly_api_onboarding_write_actions(): array
{
    return [
        'start',
        'save_site_info',
        'install_starter',
        'update_progress',
        'complete',
        'skip',
        'set_install_path',
        'dismiss_checklist_item',
        'hide_checklist',
        'dismiss_welcome_modal',
    ];
}

/**
 * @return list<string>
 */
function birkly_api_onboarding_manage_settings_actions(): array
{
    return ['install_starter', 'save_site_info', 'set_install_path'];
}

function birkly_api_require_post_method(string $method): void
{
    if (strtoupper($method) !== 'POST') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }
}

function birkly_api_require_csrf_from_input(array $input): void
{
    haru_secure_session_start();
    $csrf = (string) ($input['_csrf'] ?? $_POST['_csrf'] ?? '');
    if (!validate_csrf_token($csrf)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
}

function birkly_api_require_manage_settings(): void
{
    if (!isset($_SESSION['user']) || !checkPermission($_SESSION['user'], 'manage_settings')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
        exit;
    }
}

/**
 * @return list<string>
 */
function birkly_api_discovery_read_actions(): array
{
    return ['get'];
}

/**
 * @return list<string>
 */
function birkly_api_webmcp_read_actions(): array
{
    return ['get'];
}