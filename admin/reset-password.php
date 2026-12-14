<?php
// admin/reset-password.php — set new password from email link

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

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';
$success = '';
$tokenCheck = birkly_password_reset_validate_token($token);

generate_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tokenCheck['valid']) {
    $csrf = $_POST['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        generate_csrf_token();
        $error = __('admin.auth_invalid_csrf');
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        if ($password === '' || $confirm === '') {
            $error = __('admin.auth_reset_fill_fields');
        } elseif ($password !== $confirm) {
            $error = __('admin.auth_reset_passwords_mismatch');
        } else {
            $result = birkly_password_reset_complete($token, $password);
            if ($result['ok']) {
                $success = $result['message'];
                $tokenCheck = ['valid' => false];
            } else {
                $error = $result['message'];
            }
        }
    }
} elseif (!$tokenCheck['valid'] && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $error = $tokenCheck['error'] ?? __('admin.auth_reset_invalid_link');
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
    <title><?= htmlspecialchars(__('admin.auth_reset_title', ['project' => $projectName])) ?></title>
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
                    <h1 class="auth-title"><?= htmlspecialchars(__('admin.auth_reset_heading')) ?></h1>
                    <?php if ($tokenCheck['valid']): ?>
                        <p class="auth-subtitle"><?= htmlspecialchars(__('admin.auth_reset_subtitle')) ?></p>
                    <?php endif; ?>
                </div>

                <?php if ($error): ?>
                    <div class="callout callout-danger" role="alert">
                        <div class="callout-body"><p><?= htmlspecialchars($error) ?></p></div>
                    </div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="callout callout-success" role="status">
                        <div class="callout-body"><p><?= htmlspecialchars($success) ?></p></div>
                    </div>
                    <p class="u-text-center"><a class="button is-main" href="<?= htmlspecialchars($loginUrl) ?>"><?= htmlspecialchars(__('admin.auth_sign_in')) ?></a></p>
                <?php elseif ($tokenCheck['valid']): ?>
                <form class="auth-form u-stack-4" method="POST" action="<?= htmlspecialchars(birkly_url('/admin/reset-password.php')) ?>">
                    <input type="hidden" name="_csrf" value="<?= get_csrf_token() ?>">
                    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                    <div class="field">
                        <label class="field-label" for="password"><?= htmlspecialchars(__('admin.auth_new_password')) ?></label>
                        <input class="input" type="password" id="password" name="password" required autocomplete="new-password">
                    </div>
                    <div class="field">
                        <label class="field-label" for="confirm_password"><?= htmlspecialchars(__('admin.auth_confirm_password')) ?></label>
                        <input class="input" type="password" id="confirm_password" name="confirm_password" required autocomplete="new-password">
                    </div>
                    <button type="submit" class="button is-main btn-full"><?= htmlspecialchars(__('admin.auth_save_password')) ?></button>
                </form>
                <?php endif; ?>

                <?php if (!$success): ?>
                <p class="u-text-sm u-text-center u-m-0">
                    <a href="<?= htmlspecialchars($loginUrl) ?>"><?= htmlspecialchars(__('admin.auth_back_to_sign_in')) ?></a>
                </p>
                <?php endif; ?>
            </div>
        </section>
    </main>
</body>
</html>
<?php
ob_end_flush();