<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/birkly_paths.php';
if (!function_exists('birkly_mail_result')) {
    function birkly_mail_result(string $status, string $provider, ?string $connectionId, ?string $alias, ?string $messageId, ?array $details = null): array
    {
        return [
            'status' => $status,
            'provider' => $provider,
            'connection_id' => $connectionId,
            'connection_alias' => $alias,
            'message_id' => $messageId,
            'error' => null,
            'details' => $details ?? [],
        ];
    }
}
require_once __DIR__ . '/../core/mail/transports/log.php';

$root = sys_get_temp_dir() . '/birkly_mail_log_test_' . getmypid();
mkdir($root . '/logs', 0775, true);

$prevRoot = $GLOBALS['__birkly_project_root'] ?? null;
$GLOBALS['__birkly_project_root'] = $root;

$ja = str_repeat('あ', 200);
$result = birkly_mail_transport_log([
    'to' => ['u@example.com'],
    'from' => 'from@example.com',
    'subject' => 'Sub',
    'html' => '<p>' . $ja . '</p>',
], ['id' => 'log', 'alias' => 'log']);

if (($result['status'] ?? '') !== 'logged') {
    fwrite(STDERR, "FAIL: expected logged status\n");
    exit(1);
}

$line = file_get_contents($root . '/logs/mail.jsonl');
if ($line === false || $line === '') {
    fwrite(STDERR, "FAIL: missing log line\n");
    exit(1);
}

$decoded = json_decode($line, true);
if (!is_array($decoded)) {
    fwrite(STDERR, "FAIL: invalid JSON: " . json_last_error_msg() . "\n");
    exit(1);
}

$preview = (string) ($decoded['body_preview'] ?? '');
if ($preview === '' || str_contains($preview, "\0")) {
    fwrite(STDERR, "FAIL: body_preview not valid UTF-8 text\n");
    exit(1);
}

if ($prevRoot === null) {
    unset($GLOBALS['__birkly_project_root']);
} else {
    $GLOBALS['__birkly_project_root'] = $prevRoot;
}

echo "PASS mail log utf8 body_preview\n";