<?php
/**
 * Hub CMS update — filesystem checks and Docker vs zip hosting guidance.
 */

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';

/**
 * True when this instance is the official Docker image layout (Dokploy, etc.).
 */
function birkly_is_docker_deployment(?string $projectRoot = null): bool
{
    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    if (getenv('BIRKLY_DATA') !== false && trim((string) getenv('BIRKLY_DATA')) !== '') {
        return true;
    }

    if (is_file($root . '/BUILD_REVISION')) {
        return true;
    }

    return is_file($root . '/.birkly-docker');
}

/**
 * Program directories Hub must write during in-app install.
 *
 * @return list<string>
 */
function birkly_hub_update_program_dir_names(): array
{
    return ['core', 'admin', 'api', 'fieldtypes'];
}

/**
 * @return array<string, array{exists: bool, writable: bool}>
 */
function birkly_hub_update_program_dir_status(?string $projectRoot = null): array
{
    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');
    $out = [];

    foreach (birkly_hub_update_program_dir_names() as $dir) {
        $path = $root . '/' . $dir;
        $out[$dir] = [
            'exists' => is_dir($path),
            'writable' => is_dir($path) && birkly_path_is_writable($path),
        ];
    }

    return $out;
}

function birkly_hub_update_program_dirs_writable(?string $projectRoot = null): bool
{
    foreach (birkly_hub_update_program_dir_status($projectRoot) as $row) {
        if (!empty($row['exists']) && empty($row['writable'])) {
            return false;
        }
    }

    return true;
}

/**
 * Preferred update path for this install.
 *
 * @return 'in_app'|'docker_redeploy'
 */
function birkly_hub_update_install_mode(?string $projectRoot = null): string
{
    if (birkly_is_docker_deployment($projectRoot)) {
        return 'docker_redeploy';
    }

    return 'in_app';
}

function birkly_hub_update_docker_image_reference(?string $version = null): string
{
    $image = 'ghcr.io/raaakete/birkly';
    if ($version === null || $version === '') {
        return $image;
    }

    $version = trim($version);
    if (preg_match('/^\d+\.\d+\.\d+/', $version) === 1) {
        return $image . ':' . $version;
    }

    return $image;
}

/**
 * @param null|string $targetVersion Available CMS update version, if any.
 * @param null|string $currentVersion Running CMS version (for rollback image tag).
 */
function birkly_hub_update_docker_redeploy_message(?string $targetVersion = null, ?string $currentVersion = null): string
{
    $targetRef = birkly_hub_update_docker_image_reference($targetVersion);

    $message = 'This Birkly instance runs in Docker. Update the CMS by redeploying the container image — Hub Install does not replace program files baked into the image. ';
    if ($targetVersion !== null && $targetVersion !== '') {
        $message .= 'Redeploy: (1) Set the image to ' . $targetRef . ' in your host (Dokploy, docker compose, etc.). '
            . '(2) Rebuild or redeploy the application. (3) Reload admin and confirm the version.';
    } else {
        $message .= 'Redeploy: pull and run ' . $targetRef . ' with the tag that matches the available CMS version, then reload admin.';
    }
    $message .= ' Content, media, settings, and plugins on the data volume are not replaced.';

    if ($currentVersion !== null && $currentVersion !== '' && preg_match('/^\d+\.\d+\.\d+/', trim($currentVersion)) === 1) {
        $message .= ' To undo, redeploy the previous image tag ' . birkly_hub_update_docker_image_reference($currentVersion) . '.';
    }

    return $message;
}

function birkly_hub_update_host_permission_message(string $dir): string
{
    return 'Cannot update Birkly: the server cannot write to ' . $dir . '/. '
        . 'Hub updates need PHP to update program folders (core/, admin/, api/), not only content/ and media/. '
        . 'Ask your hosting provider to allow the web server user to replace files under those folders.';
}

/**
 * @return null|string User-facing error, or null when in-app install may proceed.
 */
function birkly_hub_update_preflight_error(?string $projectRoot = null, ?string $targetVersion = null, ?string $currentVersion = null): ?string
{
    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    if (birkly_is_docker_deployment($root)) {
        return birkly_hub_update_docker_redeploy_message($targetVersion, $currentVersion);
    }

    if (birkly_hub_update_program_dirs_writable($root)) {
        require_once __DIR__ . '/update_staging.php';
        $stagingRoot = birkly_update_offload_staging_root($root);
        if (!is_dir($stagingRoot) && !@mkdir($stagingRoot, 0755, true)) {
            return 'Cannot update Birkly: the server cannot write to data/cms_update_staging/. '
                . 'Ask your hosting provider to allow PHP to write under data/.';
        }

        return null;
    }

    foreach (birkly_hub_update_program_dir_status($root) as $dir => $row) {
        if (!empty($row['exists']) && empty($row['writable'])) {
            return birkly_hub_update_host_permission_message($dir);
        }
    }

    return birkly_hub_update_host_permission_message('core');
}
