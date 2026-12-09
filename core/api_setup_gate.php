<?php

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';

function birkly_api_has_admin_users(): bool
{
    $GLOBALS['__HARU_INTERNAL_CALL'] = true;
    require_once dirname(__DIR__) . '/api/onboarding.php';

    return hasUsers();
}

function birkly_api_require_admin_session(string $permission = 'read'): void
{
    require_once dirname(__DIR__) . '/api/auth.php';
    requireAuth($permission);
}