<?php

declare(strict_types=1);

/**
 * Allowlist sanitization for HTML submitted from public / site-user write paths (not admin editors).
 */
function birkly_is_public_html_field_type(string $type): bool
{
    return in_array($type, ['wysiwyg', 'editor', 'contenteditor'], true);
}

function birkly_sanitize_public_html(string $html): string
{
    if ($html === '') {
        return '';
    }

    $allowed = '<p><br><strong><b><em><i><u><a><ul><ol><li><h1><h2><h3><h4><h5><h6>'
        . '<blockquote><code><pre><span><img><hr><table><thead><tbody><tr><th><td><div>';
    $out = strip_tags($html, $allowed);
    $out = preg_replace('#<(script|style|iframe|object|embed)[^>]*>.*?</\1>#is', '', $out) ?? $out;
    $out = preg_replace('/\s+on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/iu', '', $out) ?? $out;
    $out = preg_replace_callback(
        '/\s(href|src|xlink:href)\s*=\s*(\'|")([^\'"]*)(\2)/iu',
        static function (array $m): string {
            $url = trim($m[3]);
            if ($url === '') {
                return $m[0];
            }
            if (preg_match('/^(javascript:|data:)/i', $url)) {
                return '';
            }

            return ' ' . $m[1] . '=' . $m[2] . $url . $m[4];
        },
        $out
    ) ?? $out;

    return $out;
}