<?php
/**
 * Stream private files with safe download headers.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';
require_once __DIR__ . '/media_storage.php';
require_once __DIR__ . '/birkly_paths.php';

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

function birkly_private_file_send_download_headers(string $path, string $mime, string $downloadName): void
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
        header('Accept-Ranges: bytes');
    }
}

function birkly_private_file_send_range_not_satisfiable(int $fileSize): void
{
    if (!headers_sent()) {
        http_response_code(416);
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Range: bytes */' . (string) $fileSize);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo 'Range not satisfiable';
}

function birkly_private_file_share_send_landing(string $downloadName, string $token): void
{
    $safeName = htmlspecialchars($downloadName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $params = ['t' => $token, 'download' => '1'];
    $downloadPath = birkly_url('/download/file?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Private file</title></head><body style="font-family:system-ui,sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem;">';
    echo '<h1 style="font-size:1.25rem;">Private file</h1>';
    echo '<p>' . $safeName . '</p>';
    echo '<p><a href="' . htmlspecialchars($downloadPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" rel="nofollow" style="display:inline-block;padding:0.5rem 1rem;background:#111;color:#fff;text-decoration:none;border-radius:4px;">Download</a></p>';
    echo '</body></html>';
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

/**
 * Parse a Range header for a file of known size.
 *
 * @return array{start: int, end: int}|null Full-file when no Range; null when header invalid/unparseable.
 */
function birkly_private_file_parse_range_header(int $fileSize): ?array
{
    if ($fileSize <= 0) {
        return null;
    }
    $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
    if ($range === '' || !preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
        return null;
    }

    $startPart = $m[1];
    $endPart = $m[2];
    $hasStart = $startPart !== '';
    $hasEnd = $endPart !== '';

    if (!$hasStart && !$hasEnd) {
        return null;
    }

    if (!$hasStart && $hasEnd) {
        $suffixLen = (int) $endPart;
        if ($suffixLen <= 0) {
            return null;
        }
        $start = max(0, $fileSize - $suffixLen);
        $end = $fileSize - 1;
    } elseif ($hasStart && !$hasEnd) {
        $start = (int) $startPart;
        $end = $fileSize - 1;
    } else {
        $start = (int) $startPart;
        $end = (int) $endPart;
    }

    if ($start < 0 || $start >= $fileSize || $end < $start) {
        return null;
    }
    $end = min($end, $fileSize - 1);

    return ['start' => $start, 'end' => $end];
}

/**
 * @return array{start: int, end: int}|null|'unsatisfiable'
 */
function birkly_private_file_resolve_range_for_file(int $fileSize): array|string|null
{
    $parsed = birkly_private_file_parse_range_header($fileSize);
    if ($parsed === null) {
        $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
        if ($range !== '' && preg_match('/^bytes=/', $range)) {
            return 'unsatisfiable';
        }

        return null;
    }

    return $parsed;
}

/**
 * @param resource $in
 * @param resource $out
 */
function birkly_private_file_stream_handle_range($in, $out, int $start, int $end): void
{
    fseek($in, $start);
    $remaining = $end - $start + 1;
    $chunk = 65536;
    while ($remaining > 0 && !feof($in)) {
        $read = (int) min($chunk, $remaining);
        $buf = fread($in, $read);
        if ($buf === false || $buf === '') {
            break;
        }
        fwrite($out, $buf);
        $remaining -= strlen($buf);
    }
}

function birkly_private_file_stream_response(string $path, string $mime, string $downloadName): void
{
    birkly_private_file_stream_response_impl($path, $mime, $downloadName);
}

function birkly_private_file_stream_response_with_range(string $path, string $mime, string $downloadName): void
{
    birkly_private_file_stream_response_impl($path, $mime, $downloadName);
}

function birkly_private_file_stream_response_impl(string $path, string $mime, string $downloadName): void
{
    $real = realpath($path);
    if ($real === false || !is_file($real)) {
        birkly_private_file_send_not_found();

        return;
    }

    $mime = birkly_private_file_normalize_download_mime($mime);
    $size = filesize($real);
    if ($size === false) {
        birkly_private_file_send_not_found();

        return;
    }

    $fileSize = (int) $size;
    $range = birkly_private_file_resolve_range_for_file($fileSize);
    if ($range === 'unsatisfiable') {
        birkly_private_file_send_range_not_satisfiable($fileSize);

        return;
    }

    $isPartial = is_array($range);

    if (!headers_sent()) {
        http_response_code($isPartial ? 206 : 200);
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . birkly_media_content_disposition_attachment($downloadName));
        header('Accept-Ranges: bytes');
        if ($isPartial) {
            $len = $range['end'] - $range['start'] + 1;
            header('Content-Length: ' . (string) $len);
            header(sprintf('Content-Range: bytes %d-%d/%d', $range['start'], $range['end'], $fileSize));
        } else {
            header('Content-Length: ' . (string) $fileSize);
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
    if ($isPartial) {
        birkly_private_file_stream_handle_range($in, $out, $range['start'], $range['end']);
    } else {
        stream_copy_to_stream($in, $out);
    }
    fclose($in);
    fclose($out);
}