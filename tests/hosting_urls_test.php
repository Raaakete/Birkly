<?php
/**
 * Hosting URL resolver tests (P43 / P61-M1).
 */

declare(strict_types=1);

// Session must start before any assert output (trusted-persist checks use $_SESSION).
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once dirname(__DIR__) . '/core/hosting_urls.php';
require_once dirname(__DIR__) . '/core/hosting_redirects.php';
require_once dirname(__DIR__) . '/core/project_site.php';
require_once dirname(__DIR__) . '/core/project_settings.php';
require_once dirname(__DIR__) . '/core/birkly_users.php';

$failures = 0;
/** @var list<string> */
$hostingTestUserFiles = [];
$hostingFile = birkly_hosting_settings_path();
$backup = is_readable($hostingFile) ? file_get_contents($hostingFile) : null;
$projectFile = birkly_project_root() . '/settings/project.json';
$projectBackup = is_readable($projectFile) ? file_get_contents($projectFile) : null;
$projectIndexFile = birkly_public_site_path() . '/index.html';
$projectIndexExistedAtStart = is_file($projectIndexFile);
$projectIndexBackup = $projectIndexExistedAtStart ? (string) file_get_contents($projectIndexFile) : null;
$projectStylesFile = birkly_public_site_path() . '/styles.css';
$projectStylesBackup = is_file($projectStylesFile) ? (string) file_get_contents($projectStylesFile) : null;

function assert_true(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo $name . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
        if ($detail !== '') {
            echo '  ' . $detail . "\n";
        }
    }
}

/**
 * Install a real CMS account file so may_persist can verify the session.
 *
 * @return array{id: string, email: string, role: string, name: string}
 */
function hosting_test_install_cms_user(string $email, string $role = 'admin'): array
{
    global $hostingTestUserFiles;
    $id = md5(strtolower(trim($email)));
    $user = [
        'id' => $id,
        'email' => strtolower(trim($email)),
        'role' => $role,
        'name' => 'Hosting Test',
    ];
    $dir = birkly_users_write_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $path = $dir . '/' . $id . '.json';
    file_put_contents($path, json_encode($user, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $hostingTestUserFiles[] = $path;
    return $user;
}

function hosting_test_write(array $config): void
{
    birkly_hosting_reset_cache();
    $merged = birkly_hosting_normalize_config(array_merge(birkly_hosting_defaults(), $config));
    $dir = dirname(birkly_hosting_settings_path());
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $merged['_updated_at'] = date('c');
    file_put_contents(
        birkly_hosting_settings_path(),
        json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
    birkly_hosting_reset_cache();
    if (function_exists('birkly_hosting_sync_project_hosting_type')) {
        birkly_hosting_sync_project_hosting_type((string) ($merged['public_site_mode'] ?? 'none'));
    }
}

try {
    if (!is_file($projectIndexFile)) {
        @mkdir(dirname($projectIndexFile), 0755, true);
        file_put_contents($projectIndexFile, '<!doctype html><title>Visit URL fixture</title>');
    }

    hosting_test_write([
        'cms_base_url' => 'https://cms.birkly.cloud',
        'public_site_mode' => 'project',
        'public_site_url' => 'https://birkly.cloud',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);

    $_SERVER['HTTP_HOST'] = 'cms.birkly.cloud';
    assert_true('cms host role', birkly_request_host_role() === 'cms');
    assert_true('cms host parsed', birkly_hosting_cms_host() === 'cms.birkly.cloud');
    assert_true('public host parsed', birkly_hosting_public_host() === 'birkly.cloud');

    $_SERVER['HTTP_HOST'] = 'birkly.cloud';
    assert_true('public host role', birkly_request_host_role() === 'public');
    assert_true('clean public url', birkly_public_site_url('/about.html') === 'https://birkly.cloud/about.html');
    assert_true(
        'auto visit home uses public root on clean URL host',
        birkly_public_site_visit_url(['visit_url_format' => 'auto']) === 'https://birkly.cloud/'
    );
    assert_true(
        'explicit index visit url keeps index.html',
        birkly_public_site_visit_url(['visit_url_format' => 'index']) === 'https://birkly.cloud/index.html'
    );
    assert_true('admin redirect on public host', birkly_hosting_should_redirect_admin() === true);
    assert_true(
        'admin canonical url',
        str_starts_with(birkly_hosting_admin_url('dashboard'), 'https://cms.birkly.cloud')
    );

    hosting_test_write([
        'cms_base_url' => 'https://cms.example.test',
        'public_site_mode' => 'none',
        'public_site_url' => '',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    $_SERVER['HTTP_HOST'] = 'cms.example.test';
    assert_true('mode none root is admin', str_contains(birkly_hosting_root_redirect_url() ?? '', '/admin'));

    hosting_test_write([
        'cms_base_url' => 'https://mycompany.com',
        'public_site_mode' => 'project',
        'public_site_url' => 'https://mycompany.com',
        'same_host_landing' => 'public',
        'strict_admin_host' => true,
    ]);
    $_SERVER['HTTP_HOST'] = 'mycompany.com';
    assert_true('same host detected', birkly_hosting_same_host() === true);
    assert_true(
        'same host public landing',
        birkly_hosting_root_redirect_url() === 'https://mycompany.com/'
    );

    assert_true('normalize url strips slash', birkly_hosting_normalize_url('https://cms.test/') === 'https://cms.test');
    assert_true('clean project path', birkly_hosting_clean_public_url('/project/index.html') === '/index.html');

    $_SERVER['HTTP_HOST'] = 'localhost:8080';
    $_SERVER['HTTPS'] = 'off';
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    assert_true(
        'request origin keeps non-default port',
        birkly_hosting_request_origin_url() === 'http://localhost:8080'
    );
    assert_true(
        'build url from request keeps port',
        birkly_hosting_build_url_from_request() === 'http://localhost:8080'
    );
    [$repaired, $changed] = birkly_hosting_repair_local_dev_urls([
        'cms_base_url' => 'http://localhost',
        'public_site_mode' => 'project',
        'public_site_url' => 'http://localhost',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    assert_true('local port repair changes config', $changed === true);
    assert_true(
        'local port repair fixes public_site_url',
        ($repaired['public_site_url'] ?? '') === 'http://localhost:8080'
    );
    assert_true(
        'local port repair fixes cms_base_url',
        ($repaired['cms_base_url'] ?? '') === 'http://localhost:8080'
    );

    assert_true(
        'same-origin admin redirect path is relative',
        str_starts_with(birkly_hosting_admin_redirect_path('dashboard'), '/admin/index.php')
            && str_contains(birkly_hosting_admin_redirect_path('dashboard'), 'page=dashboard')
    );
    assert_true(
        'install-admin detector matches absolute admin URL',
        birkly_hosting_redirect_targets_install_admin('http://localhost/admin/index.php?page=dashboard')
    );
    assert_true(
        'install-admin detector rejects foreign path',
        !birkly_hosting_redirect_targets_install_admin('https://cms.birkly.cloud/project/index.html')
    );

    hosting_test_write([
        'cms_base_url' => 'https://cms.birkly.cloud',
        'public_site_mode' => 'none',
        'public_site_url' => '',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    $_SERVER['HTTP_HOST'] = 'cms.birkly.cloud:9999';
    $_SERVER['HTTPS'] = 'on';
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    birkly_hosting_reset_cache();
    assert_true(
        'Host header spoof port does not alter cms_base_url',
        birkly_cms_base_url() === 'https://cms.birkly.cloud',
        birkly_cms_base_url()
    );

    $_SERVER['HTTP_HOST'] = 'localhost:8080';
    $_SERVER['HTTPS'] = 'off';
    birkly_hosting_reset_cache();

    // P61-B10: external mode must not rewrite public_site_url to the local CMS port
    [$externalRepaired] = birkly_hosting_repair_local_dev_urls([
        'cms_base_url' => 'http://localhost',
        'public_site_mode' => 'external',
        'public_site_url' => 'https://www.example.com',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    assert_true(
        'external mode still repairs cms_base_url',
        ($externalRepaired['cms_base_url'] ?? '') === 'http://localhost:8080'
    );
    assert_true(
        'external mode skips public_site_url port repair',
        ($externalRepaired['public_site_url'] ?? '') === 'https://www.example.com'
    );

    [$externalLocal] = birkly_hosting_repair_local_dev_urls([
        'cms_base_url' => 'http://localhost',
        'public_site_mode' => 'external',
        'public_site_url' => 'http://localhost:5173',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    assert_true(
        'external repair leaves local public port alone',
        ($externalLocal['public_site_url'] ?? '') === 'http://localhost:5173'
    );

    // P61-B1: persist syncs project.json hosting_type from public_site_mode
    birkly_save_project_settings(['hosting_type' => 'birkly']);
    hosting_test_write([
        'cms_base_url' => 'https://cms.example.test',
        'public_site_mode' => 'external',
        'public_site_url' => 'https://www.example.test',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    $afterExternal = birkly_load_project_settings();
    assert_true(
        'persist external syncs hosting_type=external',
        ($afterExternal['hosting_type'] ?? '') === 'external'
    );
    hosting_test_write([
        'cms_base_url' => 'https://cms.example.test',
        'public_site_mode' => 'project',
        'public_site_url' => 'https://www.example.test',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    $afterProject = birkly_load_project_settings();
    assert_true(
        'persist project syncs hosting_type=birkly',
        ($afterProject['hosting_type'] ?? '') === 'birkly'
    );

    // P61-B3: client snippet includes data-cms-url + absolute CMS URL
    hosting_test_write([
        'cms_base_url' => 'https://cms.example.test',
        'public_site_mode' => 'external',
        'public_site_url' => 'https://www.example.test',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    $snippet = birkly_hosting_client_snippet();
    assert_true('client snippet non-empty', $snippet !== '');
    assert_true('client snippet has data-cms-url', str_contains($snippet, 'data-cms-url="https://cms.example.test"'));
    assert_true(
        'client snippet has data-tracking-id for public host',
        str_contains($snippet, 'data-tracking-id="www.example.test"')
    );
    assert_true(
        'client snippet absolute script src',
        str_contains($snippet, 'https://cms.example.test') && str_contains($snippet, 'birkly-client.js')
    );

    putenv('BIRKLY_TRUST_REQUEST_HOST=true');
    putenv('BIRKLY_CMS_BASE_URL=https://test.birkly.cloud');
    birkly_hosting_reset_cache();
    $_SERVER['HTTP_HOST'] = 'test.birkly.cloud';
    assert_true('trust request host treats staging as cms', birkly_request_host_role() === 'cms');
    assert_true(
        'env cms base url override',
        birkly_hosting_cms_host() === 'test.birkly.cloud'
    );
    assert_true(
        'unknown host does not redirect to prod cms',
        str_contains(birkly_hosting_admin_url('dashboard'), 'test.birkly.cloud')
    );
    putenv('BIRKLY_TRUST_REQUEST_HOST');
    putenv('BIRKLY_CMS_BASE_URL');
    birkly_hosting_reset_cache();

    $_SERVER['HTTP_HOST'] = 'cms.legacy.test';
    $_SERVER['HTTPS'] = 'on';
    birkly_hosting_reset_cache();
    if (is_file($hostingFile)) {
        unlink($hostingFile);
    }
    $adminFile = dirname(__DIR__) . '/settings/admin.json';
    $adminBackup = is_readable($adminFile) ? file_get_contents($adminFile) : null;
    if (is_readable($adminFile)) {
        $adminData = json_decode((string) file_get_contents($adminFile), true);
        if (is_array($adminData)) {
            unset($adminData['cms_url']);
            file_put_contents($adminFile, json_encode($adminData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }
    $sessionBackupTrust = $_SESSION;
    $_SESSION = [];
    $migrated = birkly_hosting_migrate_legacy();
    assert_true('legacy cms.* migration infers cms url', str_contains((string) ($migrated['cms_base_url'] ?? ''), 'cms.legacy.test'));
    assert_true(
        'legacy cms.* inference does not persist without trusted session',
        !is_file($hostingFile)
    );
    $adminAfterUntrusted = is_readable($adminFile)
        ? (json_decode((string) file_get_contents($adminFile), true) ?: [])
        : [];
    assert_true(
        'legacy cms.* inference does not write admin cms_url without trusted session',
        empty($adminAfterUntrusted['cms_url'])
    );

    echo "\n[host header persist trust]\n";
    // Empty settings + foreign Host must not write hosting.json / admin.json.
    if (is_file($hostingFile)) {
        unlink($hostingFile);
    }
    if (is_readable($adminFile)) {
        $adminData = json_decode((string) file_get_contents($adminFile), true);
        if (is_array($adminData)) {
            unset($adminData['cms_url']);
            file_put_contents($adminFile, json_encode($adminData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }
    $_SESSION = [];
    birkly_hosting_reset_cache();
    $_SERVER['HTTP_HOST'] = 'evil.example';
    $_SERVER['HTTPS'] = '';
    $inferred = birkly_hosting_load();
    assert_true(
        'untrusted request still infers host for this response',
        str_contains((string) ($inferred['cms_base_url'] ?? ''), 'evil.example')
    );
    $hostingAfterEvil = is_readable($hostingFile) ? (string) file_get_contents($hostingFile) : '';
    assert_true(
        'untrusted foreign Host does not write hosting.json',
        $hostingAfterEvil === '' || !str_contains($hostingAfterEvil, 'evil.example')
    );
    $adminAfterEvil = is_readable($adminFile)
        ? (json_decode((string) file_get_contents($adminFile), true) ?: [])
        : [];
    assert_true(
        'untrusted foreign Host does not write admin cms_url',
        empty($adminAfterEvil['cms_url']) || !str_contains((string) $adminAfterEvil['cms_url'], 'evil.example')
    );

    // Role name alone is not enough — session must map to a CMS account file.
    if (is_file($hostingFile)) {
        unlink($hostingFile);
    }
    $_SESSION = [
        'user' => [
            'id' => 'site-member-editor',
            'email' => 'member-editor@example.test',
            'role' => 'editor',
        ],
    ];
    birkly_hosting_reset_cache();
    $_SERVER['HTTP_HOST'] = 'member-poison.example';
    $_SERVER['HTTPS'] = '';
    $memberInferred = birkly_hosting_load();
    assert_true(
        'site member with editor role still infers for this response',
        str_contains((string) ($memberInferred['cms_base_url'] ?? ''), 'member-poison.example')
    );
    $hostingAfterMember = is_readable($hostingFile) ? (string) file_get_contents($hostingFile) : '';
    assert_true(
        'site member with editor role does not write hosting.json',
        $hostingAfterMember === '' || !str_contains($hostingAfterMember, 'member-poison.example')
    );
    assert_true(
        'may_persist rejects member session without CMS account',
        birkly_hosting_request_may_persist() === false
    );

    // Member session that reuses the owner's email must not match by email.
    $cmsAdmin = hosting_test_install_cms_user('admin@example.test', 'admin');
    if (is_file($hostingFile)) {
        unlink($hostingFile);
    }
    $_SESSION = [
        'user' => [
            'id' => 'member-spoof-' . bin2hex(random_bytes(4)),
            'email' => 'admin@example.test',
            'role' => 'editor',
        ],
    ];
    birkly_hosting_reset_cache();
    $_SERVER['HTTP_HOST'] = 'email-spoof.example';
    $_SERVER['HTTPS'] = '';
    $spoofInferred = birkly_hosting_load();
    assert_true(
        'email-spoof member still infers for this response',
        str_contains((string) ($spoofInferred['cms_base_url'] ?? ''), 'email-spoof.example')
    );
    $hostingAfterSpoof = is_readable($hostingFile) ? (string) file_get_contents($hostingFile) : '';
    assert_true(
        'member with owner email does not write hosting.json',
        $hostingAfterSpoof === '' || !str_contains($hostingAfterSpoof, 'email-spoof.example')
    );
    assert_true(
        'may_persist rejects member id even when email matches CMS account',
        birkly_hosting_request_may_persist() === false
    );

    // Trusted signed-in CMS admin request with the real host saves the URL.
    if (is_file($hostingFile)) {
        unlink($hostingFile);
    }
    $_SESSION = ['user' => $cmsAdmin];
    birkly_hosting_reset_cache();
    $_SERVER['HTTP_HOST'] = '127.0.0.1:8791';
    $_SERVER['HTTPS'] = '';
    $trusted = birkly_hosting_load();
    assert_true(
        'trusted admin request saves cms_base_url',
        str_contains((string) ($trusted['cms_base_url'] ?? ''), '127.0.0.1:8791')
    );
    $hostingAfterTrusted = is_readable($hostingFile) ? (string) file_get_contents($hostingFile) : '';
    assert_true(
        'trusted admin request writes hosting.json',
        str_contains($hostingAfterTrusted, '127.0.0.1:8791')
    );
    $adminAfterTrusted = is_readable($adminFile)
        ? (json_decode((string) file_get_contents($adminFile), true) ?: [])
        : [];
    assert_true(
        'trusted admin request syncs admin cms_url',
        str_contains((string) ($adminAfterTrusted['cms_url'] ?? ''), '127.0.0.1:8791')
    );

    // Cleared address + signed-in CMS admin (ensure_captured) saves again.
    // Keep public_site_mode=project with empty URLs (the cleared-settings case).
    file_put_contents($hostingFile, json_encode([
        'schema_version' => 2,
        'cms_base_url' => '',
        'public_site_mode' => 'project',
        'public_site_url' => '',
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    if (is_readable($adminFile)) {
        $adminData = json_decode((string) file_get_contents($adminFile), true);
        if (is_array($adminData)) {
            unset($adminData['cms_url']);
            file_put_contents($adminFile, json_encode($adminData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }
    $_SESSION = ['user' => $cmsAdmin];
    $_SERVER['HTTP_HOST'] = '127.0.0.1:8792';
    $_SERVER['HTTPS'] = '';
    birkly_hosting_reset_cache();
    birkly_hosting_ensure_captured_from_trusted_request();
    $clearedCapture = is_readable($hostingFile) ? (string) file_get_contents($hostingFile) : '';
    assert_true(
        'empty address + signed-in admin capture writes hosting.json',
        str_contains($clearedCapture, '127.0.0.1:8792')
    );
    $adminAfterCapture = is_readable($adminFile)
        ? (json_decode((string) file_get_contents($adminFile), true) ?: [])
        : [];
    assert_true(
        'empty address + signed-in admin capture syncs admin cms_url',
        str_contains((string) ($adminAfterCapture['cms_url'] ?? ''), '127.0.0.1:8792')
    );

    // Existing saved URL must stay untouched by a later foreign Host.
    $savedSnapshot = $clearedCapture;
    $_SESSION = [];
    birkly_hosting_reset_cache();
    $_SERVER['HTTP_HOST'] = 'evil.example';
    $unchanged = birkly_hosting_load();
    assert_true(
        'saved install ignores foreign Host for cms_base_url',
        str_contains((string) ($unchanged['cms_base_url'] ?? ''), '127.0.0.1:8792')
        && !str_contains((string) ($unchanged['cms_base_url'] ?? ''), 'evil.example')
    );
    $hostingAfterForeign = is_readable($hostingFile) ? (string) file_get_contents($hostingFile) : '';
    assert_true(
        'saved hosting.json untouched by foreign Host',
        $hostingAfterForeign === $savedSnapshot
    );

    // Docker-style Host without port + X-Forwarded-Port keeps the published port.
    $_SERVER['HTTP_HOST'] = '127.0.0.1';
    $_SERVER['HTTP_X_FORWARDED_PORT'] = '8797';
    $_SERVER['HTTPS'] = '';
    assert_true(
        'forwarded port is kept in request origin',
        birkly_hosting_request_origin_url() === 'http://127.0.0.1:8797'
    );
    unset($_SERVER['HTTP_X_FORWARDED_PORT']);

    $_SESSION = $sessionBackupTrust;
    if ($adminBackup !== null) {
        file_put_contents($adminFile, $adminBackup);
    }

    echo "\n[P66] multi-domain aliases\n";
    hosting_test_write([
        'schema_version' => 2,
        'cms_base_url' => 'https://cms.example.com',
        'cms_host_aliases' => ['cms-alt.example.com'],
        'public_site_mode' => 'project',
        'public_site_url' => 'https://www.example.com',
        'public_host_aliases' => ['example.com'],
        'alias_redirect_to_primary' => true,
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);

    $_SERVER['HTTP_HOST'] = 'cms-alt.example.com';
    assert_true('cms alias host role', birkly_request_host_role() === 'cms');
    assert_true('cms alias match helper', birkly_hosting_host_matches_cms('cms-alt.example.com') === true);
    assert_true('cms alias detected', birkly_hosting_is_cms_alias_host('cms-alt.example.com') === true);

    $_SERVER['HTTP_HOST'] = 'example.com';
    assert_true('public alias host role', birkly_request_host_role() === 'public');
    assert_true('public alias match helper', birkly_hosting_host_matches_public('example.com') === true);
    require_once dirname(__DIR__) . '/core/project_site.php';
    $rewritten = birkly_project_rewrite_cross_host_urls(
        '<link rel="icon" href="https://www.example.com/media/logo.png">'
    );
    assert_true(
        'cross-host rewrite makes favicon relative',
        str_contains($rewritten, 'href="/media/logo.png"')
    );

    $_SERVER['HTTP_HOST'] = 'unknown.example.com';
    assert_true('unknown host role with aliases configured', birkly_request_host_role() === 'unknown');

    require_once dirname(__DIR__) . '/core/hosting_probe.php';
    $probe = birkly_delivery_probe(['deep' => false]);
    assert_true('delivery probe returns overall status', in_array($probe['overall'] ?? '', ['green', 'yellow', 'red'], true));
    assert_true('delivery probe includes checks', is_array($probe['checks'] ?? null) && count($probe['checks']) > 0);

    echo "\n[same-host alias overlap]\n";
    hosting_test_write([
        'schema_version' => 2,
        'cms_base_url' => 'https://site.example.com',
        'cms_host_aliases' => ['www.site.example.com'],
        'public_site_mode' => 'project',
        'public_site_url' => 'https://site.example.com',
        'public_host_aliases' => ['www.site.example.com'],
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    $overlap = birkly_hosting_overlapping_delivery_aliases();
    assert_true('detect overlapping aliases', $overlap === ['www.site.example.com']);
    $probeOverlap = birkly_delivery_probe(['deep' => false]);
    $overlapCodes = array_column($probeOverlap['checks'] ?? [], 'code');
    assert_true('probe warns on alias overlap', in_array('ALIAS_ON_BOTH_ROLES', $overlapCodes, true));
    [$deduped, $changed, $removed] = birkly_hosting_deduplicate_overlapping_aliases(birkly_hosting_load());
    assert_true('dedupe removes overlap from public aliases', $changed === true && $removed === ['www.site.example.com']);
    assert_true(
        'public aliases empty after dedupe',
        birkly_hosting_public_alias_hosts($deduped) === []
    );

    require_once dirname(__DIR__) . '/core/project_site.php';
    echo "\n[bundled demo detection]\n";
    $detectRoot = sys_get_temp_dir() . '/birkly_hosting_urls_detect_' . getmypid();
    @mkdir($detectRoot . '/project', 0755, true);
    $prevProjectRoot = $GLOBALS['__birkly_project_root'] ?? null;
    $GLOBALS['__birkly_project_root'] = $detectRoot;
    $demoIndex = birkly_public_site_path() . '/index.html';
    file_put_contents($demoIndex, '<!doctype html><title>Birkly - Demo Website</title>');
    assert_true(
        'bundled demo site detected',
        birkly_project_is_bundled_demo_site() === true
    );
    if ($prevProjectRoot !== null) {
        $GLOBALS['__birkly_project_root'] = $prevProjectRoot;
    } else {
        unset($GLOBALS['__birkly_project_root']);
    }
    require_once dirname(__DIR__) . '/core/demo_starter_templates.php';
    birkly_demo_remove_tree($detectRoot);

    echo "\n[repair bundled demo + redirects]\n";
    $repairRoot = sys_get_temp_dir() . '/birkly_hosting_urls_repair_' . getmypid();
    @mkdir($repairRoot . '/project', 0755, true);
    $prevProjectRoot = $GLOBALS['__birkly_project_root'] ?? null;
    $GLOBALS['__birkly_project_root'] = $repairRoot;
    $demoIndex = birkly_public_site_path() . '/index.html';
    $demoStyles = birkly_public_site_path() . '/styles.css';
    file_put_contents($demoIndex, '<!doctype html><title>Birkly - Demo Website</title>');
    file_put_contents($demoStyles, '/* Modern Demo Website Styles */');
    $bundledRepair = birkly_project_repair_bundled_demo_site(true);
    assert_true('repair removes bundled demo html', !is_file($demoIndex));
    assert_true('repair removes bundled demo css', !is_file($demoStyles));
    assert_true('repair reports bundled demo files', ($bundledRepair['changed'] ?? false) === true);
    if ($prevProjectRoot !== null) {
        $GLOBALS['__birkly_project_root'] = $prevProjectRoot;
    } else {
        unset($GLOBALS['__birkly_project_root']);
    }
    if (is_dir($repairRoot)) {
        require_once dirname(__DIR__) . '/core/demo_starter_templates.php';
        birkly_demo_remove_tree($repairRoot);
    }

    $redirectsFile = birkly_redirects_settings_path();
    $redirectsBackup = is_readable($redirectsFile) ? file_get_contents($redirectsFile) : null;
    hosting_test_write([
        'schema_version' => 2,
        'cms_base_url' => 'https://site.example.com',
        'cms_host_aliases' => ['www.site.example.com'],
        'public_site_mode' => 'project',
        'public_site_url' => 'https://site.example.com',
        'public_host_aliases' => [],
        'same_host_landing' => 'admin',
        'strict_admin_host' => true,
    ]);
    file_put_contents($redirectsFile, json_encode([[
        'id' => 'bad-project-redirect',
        'from_path' => '/project',
        'to_path' => 'https://www.site.example.com/project',
        'type' => 301,
        'enabled' => true,
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    require_once dirname(__DIR__) . '/core/hosting_redirects.php';
    assert_true('detect harmful /project redirect', count(birkly_hosting_harmful_project_redirects()) === 1);
    $redirectRepair = birkly_hosting_repair_harmful_redirects(true);
    assert_true('repair disables harmful redirect', ($redirectRepair['changed'] ?? false) === true);
    $redirectRules = birkly_load_redirects();
    assert_true('redirect rule disabled', ($redirectRules[0]['enabled'] ?? true) === false);
    if ($redirectsBackup !== null) {
        file_put_contents($redirectsFile, $redirectsBackup);
    } elseif (is_file($redirectsFile)) {
        unlink($redirectsFile);
    }

    echo "\n[repair SSR cache]\n";
    require_once dirname(__DIR__) . '/core/project_ssr.php';
    $cacheDir = birkly_project_ssr_cache_dir();
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }
    $cacheMarker = $cacheDir . '/repair-test.html';
    file_put_contents($cacheMarker, '<html>stale</html>');
    $repair = birkly_hosting_repair_delivery(true, false);
    assert_true('repair clears SSR cache', !is_file($cacheMarker));
    assert_true('repair reports SSR invalidation', ($repair['ssr_invalidated'] ?? false) === true);

    $_SERVER['QUERY_STRING'] = 'collection=blog&slug=hello';
    assert_true(
        'redirect appends query string',
        birkly_hosting_redirect_with_request_query('https://www.example.com/blog-post.html')
            === 'https://www.example.com/blog-post.html?collection=blog&slug=hello'
    );
    unset($_SERVER['QUERY_STRING']);
} finally {
    birkly_hosting_reset_cache();
    foreach ($hostingTestUserFiles as $userFile) {
        if (is_file($userFile)) {
            @unlink($userFile);
        }
    }
    if ($backup !== null) {
        file_put_contents($hostingFile, $backup);
    } elseif (is_file($hostingFile)) {
        unlink($hostingFile);
    }
    if ($projectBackup !== null) {
        file_put_contents($projectFile, $projectBackup);
    }
    if ($projectIndexBackup !== null) {
        @mkdir(dirname($projectIndexFile), 0755, true);
        file_put_contents($projectIndexFile, $projectIndexBackup);
    } elseif (!$projectIndexExistedAtStart && is_file($projectIndexFile)) {
        @unlink($projectIndexFile);
    }
    if ($projectStylesBackup !== null) {
        file_put_contents($projectStylesFile, $projectStylesBackup);
    } elseif (is_file($projectStylesFile)) {
        @unlink($projectStylesFile);
    }
}

echo "\nhosting_urls_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
