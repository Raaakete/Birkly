<?php
/**
 * Loaded by run_public_submit_isolated.php before public_submit.php (same PHP process).
 */
declare(strict_types=1);

$logFile = getenv('BIRKLY_PSP_OBS_LOG') ?: '';
if ($logFile === '') {
    return;
}

$projectRoot = getenv('BIRKLY_PSP_PROJECT_ROOT') ?: dirname(__DIR__, 2);
require_once $projectRoot . '/core/plugins.php';

$state = [
    'hooks' => [],
    'birkly_entry_saved' => [],
    'enqueue' => [],
    'webhooks' => [],
    'http_status' => 200,
];

if (!function_exists('enqueue_automation')) {
    function enqueue_automation($event, $payload = []): void
    {
        $logFile = getenv('BIRKLY_PSP_OBS_LOG') ?: '';
        if ($logFile === '') {
            return;
        }
        $state = json_decode((string) @file_get_contents($logFile), true) ?: ['hooks' => [], 'birkly_entry_saved' => [], 'enqueue' => [], 'webhooks' => [], 'http_status' => 200];
        $state['enqueue'][] = ['event' => (string) $event, 'payload' => $payload];
        file_put_contents($logFile, json_encode($state));
    }
}

$writeState = static function () use (&$state, $logFile): void {
    file_put_contents($logFile, json_encode($state));
};

$logHook = static function (string $name) use (&$state, $writeState) {
    return static function (...$args) use (&$state, $name, $writeState) {
        $state['hooks'][] = ['name' => $name, 'args' => $args];
        $writeState();
    };
};

register_hook('before_entry_create', $logHook('before_entry_create'), 1);
register_hook('after_entry_save', $logHook('after_entry_save'), 1);
register_hook('birkly_entry_saved', static function ($payload) use (&$state, $writeState) {
    $state['birkly_entry_saved'][] = $payload;
    if (function_exists('enqueue_automation')) {
        $channel = is_array($payload) ? (string) ($payload['origin_channel'] ?? 'system') : 'system';
        enqueue_automation('entry_saved', [
            'collection' => is_array($payload) ? ($payload['collection'] ?? '') : '',
            'origin_channel' => $channel,
            'is_new' => is_array($payload) ? (bool) ($payload['is_new'] ?? false) : false,
        ]);
    }
    $writeState();
}, 1);

add_filter('before_entry_create', static function ($data, string $collection) {
    if ($collection === 'psp_members') {
        $plainPassword = is_string($data['password'] ?? null) ? trim((string) $data['password']) : '';
        if ($plainPassword === '' || str_starts_with($plainPassword, '$2y$') || str_starts_with($plainPassword, '$argon2')) {
            throw new Exception('Password is required');
        }
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $data['account'] = [
            'member_id' => 'mem_' . substr(hash('sha256', $email . $plainPassword), 0, 12),
            'email' => $email,
            'password' => password_hash($plainPassword, PASSWORD_DEFAULT),
        ];
        unset($data['password']);

        return $data;
    }
    if ($collection !== 'psp_signup') {
        return $data;
    }
    $email = strtolower(trim((string) ($data['email'] ?? '')));
    if ($email === '') {
        throw new Exception('Signup email is required');
    }
    $data['email'] = $email;
    $data['membership_tier'] = 'free';

    return $data;
}, 5);

add_filter('before_entry_create', static function ($data, string $collection) use ($projectRoot) {
    if ($collection !== 'psp_signup') {
        return $data;
    }
    $email = strtolower(trim((string) ($data['email'] ?? '')));
    if ($email === '') {
        return $data;
    }
    $entriesDir = $projectRoot . '/content/collections/psp_signup/entries';
    foreach (glob($entriesDir . '/*.json') ?: [] as $file) {
        $row = json_decode((string) file_get_contents($file), true);
        if (!is_array($row)) {
            continue;
        }
        if (strtolower(trim((string) ($row['email'] ?? ''))) === $email) {
            throw new Exception('An account with this email already exists');
        }
    }

    return $data;
}, 20);

file_put_contents($logFile, json_encode($state));