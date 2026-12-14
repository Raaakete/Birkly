<?php
/**
 * Admin password reset tokens and mail (CMS human accounts in users/ only).
 */

declare(strict_types=1);

require_once __DIR__ . '/birkly_users.php';
require_once __DIR__ . '/birkly_paths.php';
require_once __DIR__ . '/../api/storage.php';
require_once __DIR__ . '/../api/rate_limit.php';
require_once __DIR__ . '/../api/log.php';
require_once __DIR__ . '/../api/validate.php';
require_once __DIR__ . '/connections/registry.php';
require_once __DIR__ . '/mail/birkly_send_mail.php';

define('BIRKLY_PASSWORD_RESET_TTL_SECONDS', 3600);
define('BIRKLY_PASSWORD_RESET_IP_LIMIT', 10);
define('BIRKLY_PASSWORD_RESET_IP_WINDOW', 3600);
define('BIRKLY_PASSWORD_RESET_EMAIL_LIMIT', 3);
define('BIRKLY_PASSWORD_RESET_EMAIL_WINDOW', 3600);

function birkly_password_reset_storage(): Storage
{
    return new Storage(birkly_project_root() . '/settings');
}

function birkly_password_reset_is_local_dev(): bool
{
    return function_exists('birkly_is_local_dev_request') && birkly_is_local_dev_request();
}

/**
 * Saved CMS base URL from settings/hosting.json only (never request Host).
 */
function birkly_password_reset_saved_cms_base_url(): string
{
    $path = birkly_project_root() . '/settings/hosting.json';
    if (!is_readable($path)) {
        return '';
    }

    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        return '';
    }

    $url = trim((string) ($decoded['cms_base_url'] ?? ''));
    if ($url === '') {
        return '';
    }

    if (!preg_match('#^https?://#i', $url)) {
        return '';
    }

    return rtrim($url, '/');
}

/** Whether outbound email can deliver reset messages (connection + saved CMS URL). */
function birkly_password_reset_email_available(): bool
{
    if (birkly_password_reset_saved_cms_base_url() === '') {
        return false;
    }

    if (birkly_password_reset_is_local_dev()) {
        return true;
    }

    return birkly_connection_get_default('email', false) !== null;
}

/** CLI recovery script name for login help when email is not configured. */
function birkly_password_reset_cli_script_name(): string
{
    $root = birkly_project_root();
    if (is_file($root . '/scripts/reset-admin-password.php')) {
        return 'scripts/reset-admin-password.php';
    }

    return 'scripts/create-default-user.php';
}

/**
 * Full CLI example shown on the login page when email reset is unavailable.
 */
function birkly_password_reset_cli_hint_command(): string
{
    if (birkly_password_reset_cli_script_name() === 'scripts/reset-admin-password.php') {
        return "BIRKLY_RESET_PASSWORD='…' php scripts/reset-admin-password.php --email=you@example.com";
    }

    return 'php ' . birkly_password_reset_cli_script_name();
}

function birkly_password_reset_load_tokens(): array
{
    $storage = birkly_password_reset_storage();
    $data = $storage->read('password_reset_tokens.json');
    if (!is_array($data)) {
        return ['tokens' => []];
    }
    if (!isset($data['tokens']) || !is_array($data['tokens'])) {
        $data['tokens'] = [];
    }

    return $data;
}

function birkly_password_reset_save_tokens(array $store): bool
{
    return (bool) birkly_password_reset_storage()->write('password_reset_tokens.json', $store);
}

function birkly_password_reset_purge_expired(array &$store): void
{
    $now = time();
    foreach ($store['tokens'] as $hash => $row) {
        if (!is_array($row)) {
            unset($store['tokens'][$hash]);
            continue;
        }
        if ((int) ($row['expires_at'] ?? 0) < $now) {
            unset($store['tokens'][$hash]);
        }
    }
}

function birkly_password_reset_invalidate_for_user(array &$store, string $userId): void
{
    foreach ($store['tokens'] as $hash => $row) {
        if (is_array($row) && ($row['user_id'] ?? '') === $userId) {
            unset($store['tokens'][$hash]);
        }
    }
}

/**
 * Absolute reset URL from saved CMS address, or empty if none is saved.
 */
function birkly_password_reset_url(string $token): string
{
    $base = birkly_password_reset_saved_cms_base_url();
    if ($base === '') {
        return '';
    }

    return $base . '/admin/reset-password.php?token=' . rawurlencode($token);
}

function birkly_password_reset_neutral_message(): string
{
    return 'If an account exists for that email, we sent a link to reset your password. The link expires in one hour.';
}

/**
 * @return array{ok: bool, message: string, rate_limited?: bool}
 */
function birkly_password_reset_request(string $email, string $ip): array
{
    $email = strtolower(trim($email));
    $message = birkly_password_reset_neutral_message();

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => true, 'message' => $message];
    }

    $ipLimiter = new RateLimiter('pwd_reset_ip_' . md5($ip), BIRKLY_PASSWORD_RESET_IP_LIMIT, BIRKLY_PASSWORD_RESET_IP_WINDOW);
    if (!$ipLimiter->check()) {
        log_security_event('rate_limited', ['action' => 'password_reset_request', 'ip' => $ip, 'email' => $email]);
        return ['ok' => true, 'message' => $message, 'rate_limited' => true];
    }

    $emailLimiter = new RateLimiter(
        'pwd_reset_email_' . md5($email),
        BIRKLY_PASSWORD_RESET_EMAIL_LIMIT,
        BIRKLY_PASSWORD_RESET_EMAIL_WINDOW
    );
    if (!$emailLimiter->check()) {
        log_security_event('rate_limited', ['action' => 'password_reset_request', 'ip' => $ip, 'email' => $email, 'scope' => 'email']);
        return ['ok' => true, 'message' => $message, 'rate_limited' => true];
    }

    $user = birkly_load_user_account($email);
    if ($user === null || !birkly_is_human_user_record($user)) {
        usleep(random_int(100_000, 350_000));
        return ['ok' => true, 'message' => $message];
    }

    if (!birkly_password_reset_email_available()) {
        return ['ok' => true, 'message' => $message];
    }

    if (birkly_password_reset_saved_cms_base_url() === '') {
        // No saved CMS URL — never send a relative or Host-derived link.
        return ['ok' => true, 'message' => $message];
    }

    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $userId = (string) ($user['id'] ?? birkly_user_id_from_email($email));

    $store = birkly_password_reset_load_tokens();
    birkly_password_reset_purge_expired($store);
    birkly_password_reset_invalidate_for_user($store, $userId);
    $store['tokens'][$tokenHash] = [
        'user_id' => $userId,
        'email' => $email,
        'created_at' => date('c'),
        'expires_at' => time() + BIRKLY_PASSWORD_RESET_TTL_SECONDS,
    ];
    birkly_password_reset_save_tokens($store);

    $resetUrl = birkly_password_reset_url($token);
    $subject = 'Reset your admin password';
    $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
    $html = '<p>Reset link: ' . $safeUrl . '</p>'
        . '<p>You requested a password reset for your admin account.</p>'
        . '<p><a href="' . $safeUrl . '">Reset your password</a></p>'
        . '<p>This link expires in one hour. If you did not request this, you can ignore this email.</p>';

    $sendResult = birkly_send_mail([
        'to' => $email,
        'subject' => $subject,
        'html' => $html,
        'text' => "Reset your admin password:\n{$resetUrl}\n\nThis link expires in one hour.",
        'tags' => ['password_reset'],
    ]);

    $sent = in_array($sendResult['status'] ?? '', ['queued', 'accepted', 'logged'], true);
    log_security_event('password_reset_requested', [
        'email' => $email,
        'sent' => $sent,
        'send_status' => $sendResult['status'] ?? 'unknown',
    ]);

    return ['ok' => true, 'message' => $message];
}

/**
 * @return array{valid: bool, email?: string, error?: string}
 */
function birkly_password_reset_validate_token(string $token): array
{
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return ['valid' => false, 'error' => 'This reset link is invalid or has expired.'];
    }

    $store = birkly_password_reset_load_tokens();
    birkly_password_reset_purge_expired($store);
    birkly_password_reset_save_tokens($store);

    $row = $store['tokens'][hash('sha256', $token)] ?? null;
    if (!is_array($row) || (int) ($row['expires_at'] ?? 0) < time()) {
        return ['valid' => false, 'error' => 'This reset link is invalid or has expired.'];
    }

    return ['valid' => true, 'email' => (string) ($row['email'] ?? '')];
}

/**
 * @return array{ok: bool, message: string}
 */
function birkly_password_reset_complete(string $token, string $newPassword): array
{
    $check = birkly_password_reset_validate_token($token);
    if (!$check['valid']) {
        return ['ok' => false, 'message' => $check['error'] ?? 'This reset link is invalid or has expired.'];
    }

    $validation = validate_password_strength($newPassword);
    if (!($validation['valid'] ?? false)) {
        return ['ok' => false, 'message' => (string) ($validation['message'] ?? 'Password does not meet requirements.')];
    }

    $email = strtolower(trim((string) ($check['email'] ?? '')));
    $path = birkly_user_account_path($email);
    if ($path === null || !is_file($path)) {
        return ['ok' => false, 'message' => 'This reset link is invalid or has expired.'];
    }

    $user = json_decode((string) file_get_contents($path), true);
    if (!is_array($user) || !birkly_is_human_user_record($user)) {
        return ['ok' => false, 'message' => 'This reset link is invalid or has expired.'];
    }

    $user['password'] = password_hash($newPassword, PASSWORD_DEFAULT);
    $user['password_reset_at'] = date('c');
    if (function_exists('birkly_bump_user_session_version')) {
        birkly_bump_user_session_version($user);
    } else {
        $user['session_version'] = (int) ($user['session_version'] ?? 0) + 1;
    }
    file_put_contents($path, json_encode($user, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    $store = birkly_password_reset_load_tokens();
    unset($store['tokens'][hash('sha256', $token)]);
    birkly_password_reset_invalidate_for_user($store, (string) ($user['id'] ?? ''));
    birkly_password_reset_save_tokens($store);

    log_security_event('password_reset_completed', ['email' => $email]);

    return [
        'ok' => true,
        'message' => 'Your password was updated. Sign in with your new password.',
    ];
}