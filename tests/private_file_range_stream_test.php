<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/private_file_serve.php';
require_once $root . '/core/private_file_shares.php';

$errors = [];

$dir = sys_get_temp_dir() . '/pf-range-' . bin2hex(random_bytes(4));
mkdir($dir, 0755, true);
$GLOBALS['__birkly_data_root'] = $dir;
birkly_private_files_ensure_storage();

$fileId = birkly_private_file_generate_id();
$body = str_repeat('X', 300_116);
file_put_contents(birkly_private_file_blob_path($fileId), $body);

$shareToken = bin2hex(random_bytes(32));
$shareId = birkly_private_file_generate_id();
birkly_private_file_share_save($shareId, [
    'share_id' => $shareId,
    'file_id' => $fileId,
    'token_hash' => hash('sha256', $shareToken),
    'expires_at' => time() + 3600,
    'max_downloads' => 5,
    'download_count' => 0,
    'revoked_at' => null,
    'created_at' => gmdate('c'),
    'created_by' => 'test',
    'note' => '',
]);

$claim1 = birkly_private_file_share_claim_download($shareToken);
if (!($claim1['ok'] ?? false)) {
    $errors[] = 'initial share claim should succeed';
}
$afterClaim = birkly_private_file_share_resolve_token($shareToken);
if (!birkly_private_file_share_download_session_allows_range($afterClaim['record'] ?? [])) {
    $errors[] = 'counted download should open a range resume session';
}

$_SERVER['HTTP_RANGE'] = 'bytes=100000-';
ob_start();
birkly_private_file_stream_response(
    birkly_private_file_blob_path($fileId),
    'application/octet-stream',
    'big.bin'
);
$partial = ob_get_clean();
unset($_SERVER['HTTP_RANGE']);
if (strlen($partial) !== 200_116) {
    $errors[] = 'range from 100000 should return 200116 bytes, got ' . strlen($partial);
}

$after = birkly_private_file_share_resolve_token($shareToken);
$countAfterResume = (int) (($after['record']['download_count'] ?? -1));
if ($countAfterResume !== 1) {
    $errors[] = 'range resume must not increment share download count (expected 1, got ' . $countAfterResume . ')';
}

$_SERVER['HTTP_RANGE'] = 'bytes=-100';
ob_start();
birkly_private_file_stream_response(
    birkly_private_file_blob_path($fileId),
    'application/octet-stream',
    'big.bin'
);
$suffix = ob_get_clean();
unset($_SERVER['HTTP_RANGE']);
if (strlen($suffix) !== 100) {
    $errors[] = 'suffix range -100 should return 100 bytes, got ' . strlen($suffix);
}
if ($suffix !== substr($body, -100)) {
    $errors[] = 'suffix range should be last 100 bytes of file';
}

$_SERVER['HTTP_RANGE'] = 'bytes=500000-';
ob_start();
birkly_private_file_stream_response(
    birkly_private_file_blob_path($fileId),
    'application/octet-stream',
    'big.bin'
);
$bad = ob_get_clean();
unset($_SERVER['HTTP_RANGE']);
// 416 sends body via function — capture headers with nested call check on resolve
$_SERVER['HTTP_RANGE'] = 'bytes=500000-';
$resolved = birkly_private_file_resolve_range_for_file(strlen($body));
if ($resolved !== 'unsatisfiable') {
    $errors[] = 'range past EOF should be unsatisfiable';
}

$limitToken = bin2hex(random_bytes(32));
$limitShareId = birkly_private_file_generate_id();
birkly_private_file_share_save($limitShareId, [
    'share_id' => $limitShareId,
    'file_id' => $fileId,
    'token_hash' => hash('sha256', $limitToken),
    'expires_at' => time() + 3600,
    'max_downloads' => 1,
    'download_count' => 0,
    'revoked_at' => null,
    'created_at' => gmdate('c'),
    'created_by' => 'test',
    'note' => '',
]);
$limitClaims = 0;
for ($i = 0; $i < 5; $i++) {
    $_SERVER['HTTP_RANGE'] = 'bytes=1-';
    $preview = birkly_private_file_share_lookup_token($limitToken);
    if (empty($preview['ok'])) {
        $errors[] = 'limit share lookup should stay valid during range abuse test';
        break;
    }
    $rec = is_array($preview['record'] ?? null) ? $preview['record'] : [];
    $parsed = birkly_private_file_parse_range_header(strlen($body));
    $continuation = is_array($parsed)
        && $parsed['start'] > 0
        && birkly_private_file_share_download_session_allows_range($rec);
    if ($continuation) {
        continue;
    }
    $c = birkly_private_file_share_claim_download($limitToken);
    if ($c['ok'] ?? false) {
        $limitClaims++;
    }
}
unset($_SERVER['HTTP_RANGE']);
$limitLookup = birkly_private_file_share_lookup_token($limitToken);
$limitCount = (int) (($limitLookup['record']['download_count'] ?? -1));
if ($limitClaims !== 1 || $limitCount !== 1) {
    $errors[] = 'limit-1 share: repeated bytes=1- without session should claim once only (claims=' . $limitClaims . ' count=' . $limitCount . ')';
}
$limitStrict = birkly_private_file_share_resolve_token($limitToken);
if (!empty($limitStrict['ok'])) {
    $errors[] = 'strict resolve should deny new downloads once limit reached';
}

if ($errors === []) {
    echo "private_file_range_stream_test: OK\n";
    exit(0);
}
echo "private_file_range_stream_test: FAIL\n";
foreach ($errors as $e) {
    echo "  - $e\n";
}
exit(1);