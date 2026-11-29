<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/public_html_sanitize.php';

$failures = 0;

function phs_assert(string $name, bool $ok, string $detail = ''): void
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

$dirty = '<p>Hi</p><script>alert(1)</script><img src=x onerror=alert(1)><a href="javascript:alert(1)">x</a>';
$clean = birkly_sanitize_public_html($dirty);
phs_assert('strips script tag', !str_contains($clean, '<script'));
phs_assert('strips onerror', !str_contains($clean, 'onerror'));
phs_assert('strips javascript href', !str_contains(strtolower($clean), 'javascript:'));
phs_assert('keeps safe paragraph', str_contains($clean, '<p>Hi</p>'));

exit($failures > 0 ? 1 : 0);