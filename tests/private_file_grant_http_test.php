<?php
/**
 * End-to-end private file grants over PHP built-in server with User Management plugin.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$pluginUser = getenv('BIRKLY_PLUGIN_USER_ROOT');
if (!is_string($pluginUser) || $pluginUser === '') {
    $pluginUser = dirname(__DIR__, 2) . '/Birkly-Plugin-User';
}
$errors = [];

function pfgh_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pfgh_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pfgh_fail($msg);
    }
}

function pfgh_normalize_local_url(string $url, string $base): string
{
    if ($url === '') {
        return '';
    }
    if (str_starts_with($url, '/')) {
        return $base . $url;
    }
    $parts = parse_url($url);
    if (is_array($parts) && isset($parts['path'])) {
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return $base . $parts['path'] . $query;
    }

    return $url;
}

function pfgh_http(string $url, array $extraHeaders = []): array
{
    if ($url === '') {
        return [0, ''];
    }
    $headers = implode("\r\n", array_merge(['Accept: */*'], $extraHeaders));
    $context = stream_context_create([
        'http' => [
            'ignore_errors' => true,
            'timeout' => 15,
            'header' => $headers,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#HTTP/\S+\s+(\d+)#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return [$status, is_string($body) ? $body : ''];
}

function pfgh_site_session_payload(string $userId, string $name = 'Owner'): string
{
    return 'user|a:2:{s:2:"id";s:' . strlen($userId) . ':"' . $userId . '";s:4:"name";s:' . strlen($name) . ':"' . $name . '";}';
}

function pfgh_recursive_remove(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        pfgh_recursive_remove($path . '/' . $entry);
    }
    @rmdir($path);
}

if (!is_dir($pluginUser) || !is_file($pluginUser . '/plugin.php')) {
    echo 'SKIP private_file_grant_http_test: Birkly-Plugin-User not alongside core ('
        . $pluginUser . "). Set BIRKLY_PLUGIN_USER_ROOT or clone the repo for the HTTP grant test.\n";
    exit(0);
}

$collectionDir = $root . '/content/collections/member-assets';
$settingsFile = $root . '/settings/plugins.json';
$pluginDir = $root . '/plugins/user_management';
$settingsBackup = is_readable($settingsFile) ? file_get_contents($settingsFile) : null;
$hadPluginDir = is_dir($pluginDir);
$pluginDirWasCopiedForTest = false;

putenv('BIRKLY_HEALTH_SKIP_MARKETPLACE=1');
require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/private_file_grant_secret.php';

$collectionApiKey = 'pf-grant-http-test-key';
$publicFileId = birkly_private_file_generate_id();
$ownerFileId = birkly_private_file_generate_id();
$publicEntryId = str_repeat('1', 32);
$ownerEntryId = str_repeat('2', 32);
$ownerUserId = 'owner-user-001';
$otherUserId = 'other-user-002';

@mkdir($collectionDir . '/entries', 0775, true);
@mkdir($root . '/private-files/files', 0750, true);
if (!$hadPluginDir) {
    pfgh_assert(
        shell_exec('cp -a ' . escapeshellarg($pluginUser) . ' ' . escapeshellarg($pluginDir)) === null
            || is_dir($pluginDir),
        'copied User plugin into plugins/user_management for HTTP test'
    );
    $pluginDirWasCopiedForTest = is_dir($pluginDir);
}
file_put_contents($settingsFile, json_encode([
    'user_management' => ['active' => true, 'settings' => []],
], JSON_THROW_ON_ERROR));

$userDir = $root . '/data/plugins/user_management/users';
@mkdir($userDir, 0775, true);
foreach ([$ownerUserId => 'Owner', $otherUserId => 'Other'] as $siteUserId => $name) {
    file_put_contents($userDir . '/' . $siteUserId . '.json', json_encode([
        'id' => $siteUserId,
        'email' => $siteUserId . '@pf-http.test',
        'name' => $name,
        'status' => 'active',
        'deleted' => false,
        'role' => 'member',
        'tier' => 'all',
        'verified' => true,
        'approved' => true,
        'created_at' => gmdate('c'),
        'updated_at' => gmdate('c'),
    ], JSON_THROW_ON_ERROR));
}

file_put_contents(birkly_private_file_blob_path($publicFileId), '%PDF-public');
file_put_contents(birkly_private_file_blob_path($ownerFileId), '%PDF-owner');
$meta = birkly_private_file_load_metadata();
$meta[$publicFileId] = ['original_name' => 'public.pdf', 'size' => 11, 'uploaded_at' => gmdate('c')];
$meta[$ownerFileId] = ['original_name' => 'owner.pdf', 'size' => 10, 'uploaded_at' => gmdate('c')];
birkly_private_file_save_metadata($meta);

file_put_contents($collectionDir . '/collection.json', json_encode([
    'slug' => 'member-assets',
    'id' => 'member-assets',
    'allow_public_read' => true,
    'api_key' => $collectionApiKey,
], JSON_THROW_ON_ERROR));
file_put_contents($collectionDir . '/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
        ['name' => 'attachment', 'type' => 'privatefile', 'label' => 'Attachment'],
    ],
], JSON_THROW_ON_ERROR));
file_put_contents($collectionDir . '/entries/' . $publicEntryId . '.json', json_encode([
    'id' => $publicEntryId,
    'slug' => 'public-brochure',
    'title' => 'Public brochure',
    'status' => 'published',
    'visibility' => 'public',
    'attachment' => $publicFileId,
], JSON_THROW_ON_ERROR));
file_put_contents($collectionDir . '/entries/' . $ownerEntryId . '.json', json_encode([
    'id' => $ownerEntryId,
    'slug' => 'owner-memo',
    'title' => 'Owner memo',
    'status' => 'published',
    'visibility' => 'private',
    'author_id' => $ownerUserId,
    'attachment' => $ownerFileId,
], JSON_THROW_ON_ERROR));

$sessionPath = sys_get_temp_dir() . '/birkly-pf-http-sess-' . getmypid();
@mkdir($sessionPath, 0700, true);
$ownerSessionId = 'ownerpfhttpsession0001';
$otherSessionId = 'otherpfhttpsession002';
file_put_contents($sessionPath . '/sess_' . $ownerSessionId, pfgh_site_session_payload($ownerUserId, 'Owner'));
file_put_contents($sessionPath . '/sess_' . $otherSessionId, pfgh_site_session_payload($otherUserId, 'Other'));

$port = 8767;
$server = proc_open(
    [
        PHP_BINARY,
        '-d',
        'session.save_path=' . $sessionPath,
        '-S',
        '127.0.0.1:' . $port,
        '-t',
        $root,
        $root . '/server-router.php',
    ],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root,
    ['BIRKLY_HEALTH_SKIP_MARKETPLACE' => '1']
);

$base = 'http://127.0.0.1:' . $port;

try {
    if (!is_resource($server)) {
        pfgh_fail('could not start built-in server');
    } else {
        $ready = false;
        for ($i = 0; $i < 60; $i++) {
            [$st] = pfgh_http($base . '/birkly-client.js');
            if ($st === 200) {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        pfgh_assert($ready, 'built-in server became ready');

        $apiGet = static function (string $slug, array $headers = []) use ($base, $collectionApiKey): ?array {
            $url = $base . '/api/public.php?action=get_entry&collection=member-assets&slug=' . rawurlencode($slug)
                . '&api_key=' . rawurlencode($collectionApiKey);
            [$status, $body] = pfgh_http($url, $headers);
            if ($status !== 200) {
                return null;
            }
            $json = json_decode($body, true);

            return is_array($json) ? $json : null;
        };

        $guestPublic = $apiGet('public-brochure');
        pfgh_assert(($guestPublic['status'] ?? '') === 'ok', 'guest get_entry public status');
        $guestPublicUrl = (string) ($guestPublic['data']['entry']['attachment']['url'] ?? '');
        pfgh_assert($guestPublicUrl !== '', 'guest public entry has grant url');
        pfgh_assert(!str_contains($guestPublicUrl, $publicFileId), 'grant url does not contain raw file id');

        pfgh_assert($guestPublicUrl !== '', 'guest public grant url is non-empty before download');
        [$dlStatus, $dlBody] = pfgh_http(pfgh_normalize_local_url($guestPublicUrl, $base));
        pfgh_assert($dlStatus === 200 && str_contains($dlBody, '%PDF-public'), 'guest downloads public file');

        $ownerPublic = $apiGet('public-brochure', ['Cookie: birkly_site_sid=' . $ownerSessionId]);
        $ownerPublicUrl = (string) ($ownerPublic['data']['entry']['attachment']['url'] ?? '');
        [$ownDlStatus] = pfgh_http(pfgh_normalize_local_url($ownerPublicUrl, $base), ['Cookie: birkly_site_sid=' . $ownerSessionId]);
        pfgh_assert($ownDlStatus === 200, 'owner downloads her file on public entry');

        $ownerPrivate = $apiGet('owner-memo', ['Cookie: birkly_site_sid=' . $ownerSessionId]);
        $ownerPrivateUrl = (string) ($ownerPrivate['data']['entry']['attachment']['url'] ?? '');
        pfgh_assert($ownerPrivateUrl !== '', 'owner receives grant on private entry');
        [$ownerPrivDl] = pfgh_http(pfgh_normalize_local_url($ownerPrivateUrl, $base), ['Cookie: birkly_site_sid=' . $ownerSessionId]);
        pfgh_assert($ownerPrivDl === 200, 'owner downloads private attachment');

        $otherPrivate = $apiGet('owner-memo', ['Cookie: birkly_site_sid=' . $otherSessionId]);
        pfgh_assert(($otherPrivate['data']['entry']['attachment'] ?? null) === null, 'other user sees no grant on owner entry');
        [$otherOnOwnerGrant] = pfgh_http(pfgh_normalize_local_url($ownerPrivateUrl, $base), ['Cookie: birkly_site_sid=' . $otherSessionId]);
        pfgh_assert($otherOnOwnerGrant === 404, 'other user gets 404 on owner grant url');

        [$guestOnOwnerGrant] = pfgh_http(pfgh_normalize_local_url($ownerPrivateUrl, $base));
        pfgh_assert($guestOnOwnerGrant === 404, 'guest gets 404 on owner-bound grant');

        [$signedOutOwner] = pfgh_http(pfgh_normalize_local_url($ownerPrivateUrl, $base));
        pfgh_assert($signedOutOwner === 404, 'owner after sign-out gets 404 on owner-bound grant');

        $listUrl = $base . '/api/public.php?action=list_entries&collection=member-assets&api_key=' . rawurlencode($collectionApiKey);
        [$listStatus, $listBody] = pfgh_http($listUrl);
        pfgh_assert($listStatus === 200, 'list_entries status');
        $listJson = json_decode($listBody, true);
        $firstAtt = null;
        foreach (($listJson['data']['entries'] ?? []) as $row) {
            if (($row['slug'] ?? '') === 'public-brochure') {
                $firstAtt = $row['attachment'] ?? null;
                break;
            }
        }
        pfgh_assert(is_array($firstAtt) && isset($firstAtt['url']), 'list_entries hydrates attachment');
        pfgh_assert(!is_string($firstAtt) || !preg_match('/^[a-f0-9]{32}$/', (string) $firstAtt), 'list_entries does not expose raw id');

        proc_terminate($server);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($server);
        $server = null;
    }
} finally {
    if (is_resource($server ?? null)) {
        proc_terminate($server);
        proc_close($server);
    }
    pfgh_recursive_remove($collectionDir);
    foreach ([$ownerUserId, $otherUserId] as $siteUserId) {
        @unlink($root . '/data/plugins/user_management/users/' . $siteUserId . '.json');
    }
    if (is_file(birkly_private_file_blob_path($publicFileId))) {
        @unlink(birkly_private_file_blob_path($publicFileId));
    }
    if (is_file(birkly_private_file_blob_path($ownerFileId))) {
        @unlink(birkly_private_file_blob_path($ownerFileId));
    }
    $meta = birkly_private_file_load_metadata();
    unset($meta[$publicFileId], $meta[$ownerFileId]);
    birkly_private_file_save_metadata($meta);
    if ($settingsBackup !== null) {
        file_put_contents($settingsFile, $settingsBackup);
    } elseif (is_file($settingsFile)) {
        @unlink($settingsFile);
    }
    if ($pluginDirWasCopiedForTest) {
        pfgh_recursive_remove($pluginDir);
    }
    pfgh_recursive_remove($sessionPath);
}

echo count($errors) === 0 ? "private_file_grant_http_test: PASS\n" : "private_file_grant_http_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}