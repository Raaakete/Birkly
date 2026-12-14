<?php
// admin/forgot-password.php — request admin password reset email

if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
}

ob_start();

require_once __DIR__ . '/../core/birkly_paths.php';
require_once __DIR__ . '/../api/session.php';
haru_secure_session_start();
require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/../core/i18n.php';
require_once __DIR__ . '/../core/password_reset.php';
I18n::init();

require_once __DIR__ . '/../api/validate.php';
require_once __DIR__ . '/../core/csp.php';
if (!headers_sent()) {
    birkly_set_admin_csp_headers();
}
$__birklyNonceAttr = birkly_csp_nonce_attr();

$message = '';
$error = '';

if (!birkly_password_reset_email_available()) {
    if (ob_get_level() > 0) {
        ob_clean();
    }
    if (!headers_sent()) {
        http_response_code(302);
        header('Location: ' . birkly_url('/admin/login.php'));
    }
    exit;
}

generate_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        generate_csrf_token();
        $error = __('admin.auth_invalid_csrf');
    } else {
        $email = trim((string) ($_POST['email'] ?? ''));
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $result = birkly_password_reset_request($email, $ip);
        $message = $result['message'];
    }
}

require_once __DIR__ . '/../api/storage.php';
$storage = new Storage(__DIR__ . '/../settings');
$adminSettings = $storage->read('admin.json') ?? [];
$brandingSettings = $storage->read('branding.json') ?? [];
$projectName = $adminSettings['project_name'] ?? 'Birkly';
$logoPath = $brandingSettings['logoPath'] ?? '';
$logoUrl = !empty($logoPath) ? $logoPath : birkly_url('/admin/assets/birkly-icon.svg');
$loginUrl = birkly_url('/admin/login.php');
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(getCurrentLanguage()) ?>">
<head>
    <meta charset="UTF-8">
    <?php $__birklyScriptNonceAttr = ''; require __DIR__ . '/partials/theme_early_init.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__('admin.auth_forgot_title', ['project' => $projectName])) ?></title>
    <?php require_once __DIR__ . '/../core/build_info.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(birkly_admin_main_stylesheet_url()) ?>">
    <link rel="shortcut icon" href="<?= htmlspecialchars($logoUrl) ?>">
</head>
<body class="auth-page" data-birch>
    <main class="auth-shell">
        <section class="card auth-card">
            <div class="card-body u-stack-6">
                <div class="u-center-col u-stack-2">
                    <img class="auth-logo" src="<?= htmlspecialchars($logoUrl) ?>" alt="<?= htmlspecialchars($projectName) ?> logo">
                    <h1 class="auth-title"><?= htmlspecialchars(__('admin.auth_forgot_heading')) ?></h1>
                    <p class="auth-subtitle"><?= htmlspecialchars(__('admin.auth_forgot_subtitle')) ?></p>
                </div>

                <?php if ($error): ?>
                    <div class="callout callout-danger" role="alert">
                        <div class="callout-body"><p><?= htmlspecialchars($error) ?></p></div>
                    </div>
                <?php endif; ?>

                <?php if ($message): ?>
                    <div class="callout callout-success" role="status">
                        <div class="callout-body"><p><?= htmlspecialchars($message) ?></p></div>
                    </div>
                <?php endif; ?>

                <?php if (!$message): ?>
                <form class="auth-form u-stack-4" method="POST" action="<?= htmlspecialchars(birkly_url('/admin/forgot-password.php')) ?>">
                    <input type="hidden" name="_csrf" value="<?= get_csrf_token() ?>">
                    <div class="field">
                        <label class="field-label" for="email"><?= htmlspecialchars(__('admin.auth_email_address')) ?></label>
                        <input class="input" type="email" id="email" name="email" required autocomplete="email"
                            value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" placeholder="admin@example.com">
                    </div>
                    <button type="submit" class="button is-main btn-full"><?= htmlspecialchars(__('admin.auth_send_reset_link')) ?></button>
                </form>
                <?php endif; ?>

                <p class="u-text-sm u-text-center u-m-0">
                    <a href="<?= htmlspecialchars($loginUrl) ?>"><?= htmlspecialchars(__('admin.auth_back_to_sign_in')) ?></a>
                </p>
            </div>
        </section>
    </main>
</body>
</html>
<?php
ob_end_flush();