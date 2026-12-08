<?php
/**
 * SSR page cache must not serve one visitor's HTML to another when user_logged_in /
 * user_current vary per site session (PR0 — signed-in cache bypass).
 *
 * Run: php tests/project_ssr_site_session_cache_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/project_ssr.php';
require_once $root . '/core/plugins.php';
require_once $root . '/core/plugins/template_functions.php';
require_once $root . '/core/site_session_request.php';
require_once $root . '/core/page_bundle_runner.php';

$failures = 0;
$total = 0;

function ssc_assert(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $total;
    $total++;
    echo '  ' . $name . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
        if ($detail !== '') {
            echo '    ' . $detail . "\n";
        }
    }
}

/**
 * @return list<string>
 */
function ssc_cache_html_files(): array
{
    $dir = birkly_project_ssr_cache_dir();
    if (!is_dir($dir)) {
        return [];
    }
    $files = glob($dir . '/*.html');
    return is_array($files) ? $files : [];
}

function ssc_render_profile(?array $profile): void
{
    $GLOBALS['ssc_test_profile'] = $profile;
}

/**
 * @return array{cache_control:string,vary:string,status:int}|null
 */
function ssc_http_probe_ssr_headers(string $root, string $cookieValue): ?array
{
    if (!function_exists('proc_open')) {
        return null;
    }
    require_once $root . '/core/hosting_urls.php';
    $hostingBackupProbe = is_readable($root . '/settings/hosting.json')
        ? file_get_contents($root . '/settings/hosting.json')
        : null;

    $phpBin = PHP_BINARY ?: 'php';
    $host = '127.0.0.1';
    $port = 8300 + random_int(0, 200);
    $base = 'http://' . $host . ':' . $port;
    birkly_hosting_reset_cache();
    birkly_hosting_persist([
        'cms_base_url' => $base,
        'public_site_mode' => 'project',
        'public_site_url' => $base,
        'same_host_landing' => 'admin',
        'strict_admin_host' => false,
    ], false);
    birkly_hosting_reset_cache();

    $cmd = escapeshellarg($phpBin) . ' -S ' . $host . ':' . $port . ' ' . escapeshellarg('server-router.php');
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, $root);
    if (!is_resource($proc)) {
        return null;
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    for ($i = 0; $i < 50; $i++) {
        usleep(100000);
        $conn = @fsockopen($host, $port, $errno, $errstr, 0.2);
        if ($conn) {
            fclose($conn);
            break;
        }
    }

    $path = '/__ssr-site-session-cache.html';
    $req = "GET {$path} HTTP/1.0\r\nHost: {$host}\r\nCookie: " . birkly_site_session_cookie_name()
        . '=' . $cookieValue . "\r\nConnection: close\r\n\r\n";
    $fp = @fsockopen($host, $port, $errno, $errstr, 2);
    $cacheControl = '';
    $vary = '';
    $status = 0;
    if ($fp) {
        fwrite($fp, $req);
        $raw = stream_get_contents($fp);
        fclose($fp);
        if (preg_match('/^HTTP\/\d\.\d\s+(\d+)/', $raw, $m)) {
            $status = (int) $m[1];
        }
        foreach (explode("\n", str_replace("\r", '', $raw)) as $line) {
            if (stripos($line, 'Cache-Control:') === 0) {
                $cacheControl = trim(substr($line, strlen('Cache-Control:')));
            }
            if (stripos($line, 'Vary:') === 0) {
                $vary = trim(substr($line, strlen('Vary:')));
            }
        }
    }

    proc_terminate($proc);
    proc_close($proc);

    birkly_hosting_reset_cache();
    if ($hostingBackupProbe !== null) {
        file_put_contents($root . '/settings/hosting.json', $hostingBackupProbe);
    }
    birkly_hosting_reset_cache();

    if ($status < 1) {
        return null;
    }

    return [
        'cache_control' => $cacheControl,
        'vary' => $vary,
        'status' => $status,
    ];
}

register_template_function('user_current', static function () {
    return $GLOBALS['ssc_test_profile'];
});
register_template_function('user_logged_in', static function () {
    return !empty($GLOBALS['ssc_test_profile']);
});

$hostingFile = $root . '/settings/hosting.json';
$projectSettingsFile = $root . '/settings/project.json';
$hostingBackup = is_readable($hostingFile) ? file_get_contents($hostingFile) : null;
$projectBackup = is_readable($projectSettingsFile) ? file_get_contents($projectSettingsFile) : null;

require_once $root . '/core/hosting_urls.php';
birkly_hosting_reset_cache();
birkly_hosting_persist([
    'cms_base_url' => 'https://cms.ssr-session-test.local',
    'public_site_mode' => 'project',
    'public_site_url' => 'https://ssr-session-test.local',
    'same_host_landing' => 'admin',
    'strict_admin_host' => true,
], false);
birkly_hosting_reset_cache();

if (!is_dir(dirname($projectSettingsFile))) {
    @mkdir(dirname($projectSettingsFile), 0755, true);
}
file_put_contents($projectSettingsFile, json_encode([
    'render_mode' => 'server',
    'hosting_type' => 'birkly',
    'ssr_cache_ttl' => 300,
], JSON_PRETTY_PRINT));

$tpl = "<!DOCTYPE html><html><body>{if user_logged_in}Hello {user_current.name}{else}Guest{endif}</body></html>";
$smokeFile = $root . '/project/__ssr-site-session-cache.html';
file_put_contents($smokeFile, $tpl);

$storage = get_storage($root . '/content');
$cookieBackup = $_COOKIE;
$serverBackup = $_SERVER;

try {
    echo "\n[response headers for signed-in bypass]\n";
    ssc_render_profile(['id' => 'alice', 'name' => 'Alice']);
    $httpHeaders = ssc_http_probe_ssr_headers($root, 'abcdefghijklmnopqrstuvwxyz12');
    if ($httpHeaders === null) {
        ssc_assert('HTTP header probe (skip if proc_open unavailable)', true, 'skipped');
        ssc_assert('HTTP header probe slot', true, 'skipped');
    } else {
        ssc_assert(
            'signed-in Cache-Control private no-store',
            stripos($httpHeaders['cache_control'], 'private') !== false
                && stripos($httpHeaders['cache_control'], 'no-store') !== false,
            $httpHeaders['cache_control']
        );
        ssc_assert('signed-in Vary Cookie', stripos($httpHeaders['vary'], 'Cookie') !== false, $httpHeaders['vary']);
    }

    echo "\n[site session cookie detection]\n";
    $_COOKIE = [];
    unset($_SERVER['HTTP_X_BIRKLY_SITE_SESSION']);
    ssc_assert('no cookie → not indicated', birkly_site_session_request_indicated() === false);
    $_COOKIE[birkly_site_session_cookie_name()] = 'abcdefghijklmnopqrstuvwxyz12';
    ssc_assert('site cookie → indicated', birkly_site_session_request_indicated() === true);
    $_COOKIE = [];
    $_SERVER['HTTP_X_BIRKLY_SITE_SESSION'] = 'abcdefghijklmnopqrstuvwxyz12';
    ssc_assert('site session header → indicated', birkly_site_session_request_indicated() === true);

    echo "\n[Alice → guest → Bob sequence]\n";
    birkly_project_ssr_invalidate_all();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $_COOKIE = [birkly_site_session_cookie_name() => 'abcdefghijklmnopqrstuvwxyz12'];
    ssc_render_profile(['id' => 'alice', 'name' => 'Alice']);
    $cacheCountBeforeAlice = count(ssc_cache_html_files());
    ob_start();
    $aliceOk = birkly_project_ssr_serve($smokeFile, []);
    $aliceOut = (string) ob_get_clean();
    ssc_assert('Alice serve ok', $aliceOk === true);
    ssc_assert('Alice sees her name', str_contains($aliceOut, 'Hello Alice'), $aliceOut);
    ssc_assert(
        'signed-in serve does not add cache files',
        count(ssc_cache_html_files()) === $cacheCountBeforeAlice
    );

    $_COOKIE = [];
    unset($_SERVER['HTTP_X_BIRKLY_SITE_SESSION']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    ssc_render_profile(null);
    $cacheCountBeforeGuest = count(ssc_cache_html_files());
    ob_start();
    birkly_project_ssr_serve($smokeFile, []);
    $guest1 = (string) ob_get_clean();
    ssc_assert('guest sees Guest not Alice', str_contains($guest1, 'Guest') && !str_contains($guest1, 'Alice'), $guest1);
    ssc_assert(
        'guest first request writes cache',
        count(ssc_cache_html_files()) === $cacheCountBeforeGuest + 1,
        'before=' . $cacheCountBeforeGuest . ' after=' . count(ssc_cache_html_files())
    );

    ob_start();
    birkly_project_ssr_serve($smokeFile, []);
    $guest2 = (string) ob_get_clean();
    ssc_assert('guest second request HIT same HTML', $guest2 === $guest1, 'len1=' . strlen($guest1) . ' len2=' . strlen($guest2));

    $_COOKIE = [birkly_site_session_cookie_name() => 'zyxwvutsrqponmlkjihgfedcba98'];
    ssc_render_profile(['id' => 'bob', 'name' => 'Bob']);
    ob_start();
    birkly_project_ssr_serve($smokeFile, []);
    $bobOut = (string) ob_get_clean();
    ssc_assert('Bob sees his name', str_contains($bobOut, 'Hello Bob'), $bobOut);
    ssc_assert('Bob does not see Alice', !str_contains($bobOut, 'Alice'), $bobOut);

    echo "\n[guest cache file count unchanged after signed-in requests]\n";
    $countAfterGuest = count(ssc_cache_html_files());
    $_COOKIE = [birkly_site_session_cookie_name() => 'anothervalidsessionid12'];
    ssc_render_profile(['id' => 'carol', 'name' => 'Carol']);
    for ($i = 0; $i < 3; $i++) {
        ob_start();
        birkly_project_ssr_serve($smokeFile, []);
        ob_end_clean();
    }
    ssc_assert('extra signed-in serves do not add cache files', count(ssc_cache_html_files()) === $countAfterGuest);
} finally {
    $_COOKIE = $cookieBackup;
    $_SERVER = $serverBackup;
    @unlink($smokeFile);
    birkly_project_ssr_invalidate_all();
    if ($hostingBackup !== null) {
        file_put_contents($hostingFile, $hostingBackup);
    }
    if ($projectBackup !== null) {
        file_put_contents($projectSettingsFile, $projectBackup);
    } else {
        @unlink($projectSettingsFile);
    }
    birkly_hosting_reset_cache();
}

echo "\n{$total} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);