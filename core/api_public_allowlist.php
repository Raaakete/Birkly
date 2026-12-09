<?php

declare(strict_types=1);

/**
 * Explicit allowlist for API entrypoints that may return data without an admin session.
 * Every other api/*.php action must reject anonymous access once the install has users.
 *
 * @return list<string>
 */
function birkly_api_support_includes(): array
{
    return [
        'auth.php',
        'session.php',
        'storage.php',
        'validate.php',
        'log.php',
        'rate_limit.php',
        'csrf.php',
        'ai_helpers.php',
        'admin_content_helpers.php',
        'index.php',
    ];
}

/**
 * Entire file is treated as a public HTTP entrypoint (all actions / no action).
 *
 * @return list<string> basenames
 */
function birkly_api_public_files(): array
{
    return [
        'public.php',
        'secure_public.php',
        'secure_forms.php',
        'public_submit.php',
        'public_sub_entry.php',
        'feed_xml.php',
        'sitemap_xml.php',
        'llms_txt.php',
        'llms_full_txt.php',
        'for_agents.php',
        'for_agents_json.php',
        'for_agents_md.php',
        'well_known_agent_guide.php',
        'well_known_agent_manifest.php',
        'well_known_brand_context.php',
        'oauth_authorization_server.php',
        'oauth_authorize.php',
        'oauth_protected_resource.php',
        'oauth_register.php',
        'oauth_token.php',
        'health.php',
        'private_file_download.php',
        'page_bundle.php',
        'studio_public.php',
        'build_info.php',
        'automation_webhook.php',
        'smart404.php',
        'guide.php',
        'help_manifest.php',
        'help_offline_manifest.php',
        'discovery.php',
        'domain_auth.php',
        'community_auth.php',
        'fetch-metadata.php',
        'avatar.php',
        '2fa.php',
        'csrf.php',
        'demo.php',
        'feedback.php',
        'mcp_server.php',
        'webmcp.php',
    ];
}

/**
 * Per-file action allowlist (only these actions may succeed anonymously).
 *
 * @return array<string, list<string>>
 */
function birkly_api_public_actions_by_file(): array
{
    return [
        'users.php' => ['login', 'logout', 'check_auth'],
        'settings.php' => ['get'],
        'analytics.php' => ['track', 'public_config'],
        'onboarding.php' => [
            'status',
            'create_first_user',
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
        ],
        'hosting.php' => ['get', 'status', 'probe', 'detect', 'suggest_domain_role'],
        'platform.php' => ['public_config'],
        'studio_view.php' => ['public'],
        'process_scheduled.php' => ['run'],
        'invitations.php' => ['accept', 'preview', 'validate'],
        'marketplace.php' => ['catalog', 'offer', 'search', 'categories'],
        'updates.php' => ['check'],
    ];
}

/**
 * Extra GET constraints for allowlisted actions (all keys must match).
 *
 * @return array<string, array<string, string>>
 */
function birkly_api_public_action_get_constraints(): array
{
    return [
        'settings.php|get' => ['category' => 'branding'],
    ];
}

function birkly_api_action_is_public(string $basename, string $action, array $query = []): bool
{
    if (in_array($basename, birkly_api_public_files(), true)) {
        return true;
    }

    $map = birkly_api_public_actions_by_file();
    if (!isset($map[$basename])) {
        return false;
    }

    if ($action === '' && count($map[$basename]) === 1) {
        $action = $map[$basename][0];
    }

    if (!in_array($action, $map[$basename], true)) {
        return false;
    }

    $constraintKey = $basename . '|' . $action;
    $constraints = birkly_api_public_action_get_constraints();
    if (!isset($constraints[$constraintKey])) {
        return true;
    }

    foreach ($constraints[$constraintKey] as $key => $expected) {
        if ((string) ($query[$key] ?? '') !== $expected) {
            return false;
        }
    }

    return true;
}

/**
 * When true, anonymous access is expected to be blocked (install already has users).
 */
function birkly_api_guard_expects_auth_block(): bool
{
    require_once __DIR__ . '/api_setup_gate.php';

    return birkly_api_has_admin_users();
}

/**
 * Whether an unauthenticated request may return status=ok after the install has users.
 */
function birkly_api_anonymous_ok_when_has_users(string $basename, string $action, array $query = []): bool
{
    if (!birkly_api_guard_expects_auth_block()) {
        return birkly_api_action_is_public($basename, $action, $query);
    }

    if ($basename === 'setup_probe.php') {
        return false;
    }

    $blockedWhenHasUsers = [
        'hosting.php' => ['get', 'status', 'probe', 'detect', 'suggest_domain_role'],
        'users.php' => ['count'],
        'onboarding.php' => true,
        'admin_templates.php' => true,
    ];

    if ($basename === 'admin_templates.php') {
        return false;
    }

    if (isset($blockedWhenHasUsers[$basename])) {
        $rules = $blockedWhenHasUsers[$basename];
        if ($rules === true) {
            return false;
        }
        if (in_array($action, $rules, true)) {
            return false;
        }
    }

    return birkly_api_action_is_public($basename, $action, $query);
}

/**
 * @return list<string>
 */
function birkly_api_discover_actions(string $filePath): array
{
    $content = file_get_contents($filePath);
    if (!is_string($content)) {
        return [''];
    }

    $actions = [];
    if (preg_match_all('/\$action\s*===\s*\'([^\']+)\'/', $content, $m)) {
        $actions = array_merge($actions, $m[1]);
    }
    if (preg_match_all("/case\s+'([^']+)'/", $content, $m2)) {
        $actions = array_merge($actions, $m2[1]);
    }

    $actions = array_values(array_unique($actions));
    sort($actions);

    return $actions !== [] ? $actions : [''];
}

/**
 * @return array{ok: bool, body: string}
 */
function birkly_api_probe_anonymous(string $root, string $basename, string $action, string $method = 'GET'): array
{
    $script = tempnam(sys_get_temp_dir(), 'api_probe');
    if ($script === false) {
        return ['ok' => false, 'body' => 'tempnam failed'];
    }
    $runner = $script . '.php';
    rename($script, $runner);

    $get = $action !== '' ? ['action' => $action] : [];
    if ($basename === 'admin_templates.php' && $action === 'get_page_data') {
        $get['page'] = 'settings';
    }
    if ($basename === 'settings.php' && $action === 'get') {
        $get['category'] = 'all';
    }
    $getExport = var_export($get, true);
    $rootExport = var_export($root, true);
    $baseExport = var_export($basename, true);
    $methodExport = var_export($method, true);

    file_put_contents($runner, <<<PHP
<?php
\$_GET = {$getExport};
\$_POST = [];
\$_SERVER['REQUEST_METHOD'] = {$methodExport};
\$_SERVER['SCRIPT_NAME'] = '/api/' . {$baseExport};
require_once {$rootExport} . '/api/session.php';
haru_secure_session_start();
require {$rootExport} . '/api/' . {$baseExport};
PHP);

    $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $runner], $descriptors, $pipes, $root);
    if (!is_resource($proc)) {
        @unlink($runner);
        return ['ok' => false, 'body' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($runner);

    return ['ok' => true, 'body' => is_string($body) ? $body : ''];
}

/**
 * State-changing API actions covered by the viewer-without-CSRF regression pass.
 *
 * @return array<string, list<string>>
 */
function birkly_api_mutation_actions_by_file(): array
{
    require_once __DIR__ . '/api_mutation_guard.php';

    return [
        'onboarding.php' => birkly_api_onboarding_write_actions(),
        'demo.php' => ['delete', 'install_starter', 'keep'],
        'plugin_activity.php' => ['clear_nav', 'mark_read', 'clear_hub_updates'],
        'admin_templates.php' => ['create_template', 'save_template', 'delete_template'],
        'settings.php' => [
            'rotate_instance_secrets',
            'upload_logo',
            'save_all',
            'update',
            'set_language',
            'rebuild_system',
            'reset',
            'test_database',
            'migrate_storage',
        ],
        'hosting.php' => [
            'apply_proposal',
            'set_domain_role',
            'set_alias_redirect',
            'set_public_primary',
            'save',
        ],
        'users.php' => [
            'create_user',
            'update_user',
            'delete_user',
            'update_profile',
            'change_password',
            'revoke_mcp_sessions',
        ],
    ];
}

function birkly_api_action_is_mutation(string $basename, string $action): bool
{
    $map = birkly_api_mutation_actions_by_file();

    return isset($map[$basename]) && in_array($action, $map[$basename], true);
}

/**
 * @return array{ok: bool, body: string}
 */
function birkly_api_probe_viewer_post(string $root, string $basename, string $action): array
{
    $script = tempnam(sys_get_temp_dir(), 'api_viewer');
    if ($script === false) {
        return ['ok' => false, 'body' => 'tempnam failed'];
    }
    $runner = $script . '.php';
    rename($script, $runner);

    $get = $action !== '' ? ['action' => $action] : [];
    $getExport = var_export($get, true);
    $rootExport = var_export($root, true);
    $baseExport = var_export($basename, true);

    file_put_contents($runner, <<<PHP
<?php
\$_GET = {$getExport};
\$_POST = [];
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['SCRIPT_NAME'] = '/api/' . {$baseExport};
require_once {$rootExport} . '/api/session.php';
haru_secure_session_start();
\$_SESSION['user'] = [
    'id' => 'viewer-probe',
    'role' => 'viewer',
    'permissions' => ['read', 'read_media'],
    'email' => 'viewer-probe@test.local',
];
\$_SESSION['csrf_token'] = 'probe-csrf-token';
\$_SESSION['last_activity'] = time();
require {$rootExport} . '/api/' . {$baseExport};
PHP);

    $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $runner], $descriptors, $pipes, $root);
    if (!is_resource($proc)) {
        @unlink($runner);
        return ['ok' => false, 'body' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($runner);

    return ['ok' => true, 'body' => is_string($body) ? $body : ''];
}

function birkly_api_response_is_anonymous_success(string $body): bool
{
    if ($body === '') {
        return false;
    }
    if (stripos($body, 'Unauthorized') !== false || stripos($body, 'Forbidden') !== false) {
        return false;
    }
    if (stripos($body, 'Session expired') !== false || stripos($body, 'Not authenticated') !== false) {
        return false;
    }

    $json = json_decode($body, true);
    if (!is_array($json)) {
        return false;
    }

    return ($json['status'] ?? '') === 'ok';
}