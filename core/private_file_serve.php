<?php
/**
 * Stream private files with safe download headers.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';
require_once __DIR__ . '/media_storage.php';

/**
 * @return list<string>
 */
function birkly_private_file_force_attachment_mimes(): array
{
    return [
        'text/html',
        'image/svg+xml',
        'application/javascript',
        'text/javascript',
        'application/xhtml+xml',
    ];
}

function birkly_private_file_normalize_download_mime(string $mime): string
{
    $mime = strtolower(trim($mime));
    if (in_array($mime, birkly_private_file_force_attachment_mimes(), true)) {
        return 'application/octet-stream';
    }

    return $mime !== '' ? $mime : 'application/octet-stream';
}

function birkly_private_file_send_not_found(): void
{
    http_response_code(404);
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo 'Not found';
}

function birkly_private_file_stream_response(string $path, string $mime, string $downloadName): void
{
    $real = realpath($path);
    if ($real === false || !is_file($real)) {
        birkly_private_file_send_not_found();

        return;
    }

    $mime = birkly_private_file_normalize_download_mime($mime);
    $size = filesize($real);

    if (!headers_sent()) {
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . birkly_media_content_disposition_attachment($downloadName));
        if ($size !== false) {
            header('Content-Length: ' . (string) $size);
        }
        header('Cache-Control: private, no-store');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
    }

    $in = fopen($real, 'rb');
    if ($in === false) {
        return;
    }
    $out = fopen('php://output', 'wb');
    if ($out === false) {
        fclose($in);

        return;
    }
    stream_copy_to_stream($in, $out, 1024 * 1024);
    fclose($in);
    fclose($out);
}