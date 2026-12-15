<?php
/**
 * Sanitize slugs/ids for entry save (core — no api/validate.php).
 */
declare(strict_types=1);

/**
 * @return string|false
 */
function birkly_sanitize_content_identifier(mixed $identifier)
{
    if (!is_string($identifier)) {
        return false;
    }

    $identifier = preg_replace('/[^a-zA-Z0-9_-]/', '', $identifier);
    if ($identifier === '') {
        return false;
    }

    return $identifier;
}