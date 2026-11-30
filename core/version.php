<?php
// core/version.php - Birkly Version Management System

require_once __DIR__ . '/outbound_http.php';

class BirklyVersion {
    private static $currentVersion = '0.0.1';
    private static $versionFile = __DIR__ . '/../VERSION';
    private static ?string $lastMoveError = null;

    /** @var list<string> */
    private static array $stagedUpdateRelativePaths = [];
    private static string $updateInstallCmsRoot = '';
    // GitHub repository for update checks and downloads
    private static $githubRepo = 'Raaakete/Birkly';
    private static $updateCheckUrl = 'https://api.github.com/repos/Raaakete/Birkly/releases/latest';
    
    /**
     * Get download URL for a specific version
     */
    private static function getDownloadUrl(string $version): string {
        $tag = 'v' . ltrim($version, 'v');
        return 'https://github.com/' . self::$githubRepo . '/archive/refs/tags/' . $tag . '.zip';
    }

    /**
     * Whether a GitHub token is configured for private-repo update checks.
     */
    private static function hasGithubToken(): bool
    {
        return self::resolveGithubToken() !== '';
    }

    /**
     * @return array{data:?array,http_code:int}
     */
    private static function fetchGithubJson(string $url): array
    {
        if (isset($GLOBALS['birkly_fetch_github_json_override']) && is_callable($GLOBALS['birkly_fetch_github_json_override'])) {
            return ($GLOBALS['birkly_fetch_github_json_override'])($url);
        }

        $headers = self::getGithubHeaders('Birkly/' . self::getCurrentVersion());
        $headerLines = $headers;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            birkly_outbound_curl_apply_transport_defaults($ch);
            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (!is_string($response) || $response === '') {
                return ['data' => null, 'http_code' => $httpCode > 0 ? $httpCode : 0];
            }

            $data = json_decode($response, true);
            return [
                'data' => is_array($data) ? $data : null,
                'http_code' => $httpCode,
            ];
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 15,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headerLines),
            ],
        ]);

        $response = @file_get_contents($url, false, $context);
        $httpCode = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $m)) {
                    $httpCode = (int) $m[1];
                    break;
                }
            }
        }

        if ($response === false) {
            return ['data' => null, 'http_code' => $httpCode];
        }

        $data = json_decode($response, true);
        if (is_array($data) && $httpCode > 0 && !isset($data['status'])) {
            $data['status'] = $httpCode;
        }

        return [
            'data' => is_array($data) ? $data : null,
            'http_code' => $httpCode,
        ];
    }

    private static function isGithubApiError(?array $data): bool
    {
        if (!is_array($data)) {
            return true;
        }

        if (isset($data['message']) && !isset($data['tag_name'])) {
            return true;
        }

        return false;
    }

    private static function isGithubTagList(?array $data): bool
    {
        return is_array($data) && $data !== [] && array_is_list($data);
    }

    private static function githubStatusCode(?array $data, int $httpCode = 0): int
    {
        if (is_array($data) && isset($data['status']) && is_numeric($data['status'])) {
            return (int) $data['status'];
        }

        return $httpCode;
    }

    private static function githubApiErrorMessage(?array $release, int $releaseCode, ?array $tags, int $tagsCode): string
    {
        $status = $releaseCode > 0 ? $releaseCode : $tagsCode;
        if ($status === 0 && is_array($release)) {
            $status = self::githubStatusCode($release);
        }
        if ($status === 0 && is_array($tags)) {
            $status = self::githubStatusCode($tags);
        }

        if (($status === 401 || $status === 403) || ($status === 404 && !self::hasGithubToken())) {
            return 'GitHub requires authentication for this repository. Add a personal access token in settings/security.json as {"github_token":"..."} or set env BIRKLY_GITHUB_TOKEN (repo read scope).';
        }

        if ($status === 404) {
            return 'No published releases or tags found on GitHub. Publish a non-draft release or push a version tag (e.g. v1.0.4).';
        }

        if ($status === 403) {
            return 'GitHub API rate limit exceeded. Add a personal access token in settings/security.json or set env BIRKLY_GITHUB_TOKEN.';
        }

        $message = '';
        if (is_array($release) && isset($release['message'])) {
            $message = (string) $release['message'];
        } elseif (is_array($tags) && isset($tags['message'])) {
            $message = (string) $tags['message'];
        }

        if ($message !== '') {
            return 'GitHub API error: ' . $message;
        }

        return 'Unable to check for updates. Repository may be private or unreachable.';
    }

    /**
     * Resolve latest release metadata (formal release or newest git tag).
     */
    private static function fetchLatestReleaseMeta(): array
    {
        $releaseResponse = self::fetchGithubJson(self::$updateCheckUrl);
        $release = $releaseResponse['data'];
        $releaseCode = $releaseResponse['http_code'];

        if (is_array($release) && isset($release['tag_name']) && !self::isGithubApiError($release)) {
            return $release;
        }

        // Fallback: tags work without a published GitHub Release asset
        $tagsResponse = self::fetchGithubJson('https://api.github.com/repos/' . self::$githubRepo . '/tags');
        $tags = $tagsResponse['data'];
        $tagsCode = $tagsResponse['http_code'];

        if (self::isGithubTagList($tags)) {
            usort($tags, static function ($a, $b) {
                return version_compare(ltrim((string) ($b['name'] ?? '0'), 'v'), ltrim((string) ($a['name'] ?? '0'), 'v'));
            });

            $tagName = (string) ($tags[0]['name'] ?? '');
            if ($tagName !== '') {
                return [
                    'tag_name' => $tagName,
                    'body' => '',
                    'zipball_url' => self::getDownloadUrl(ltrim($tagName, 'v')),
                    'published_at' => '',
                    'prerelease' => false,
                ];
            }
        }

        return [
            'error' => self::githubApiErrorMessage($release, $releaseCode, $tags, $tagsCode),
        ];
    }

    /**
     * Locate CMS root prefix inside a GitHub source archive (e.g. "Birkly-1.0.3/").
     */
    private static function normalizeZipEntryPath(string $name): string
    {
        return str_replace('\\', '/', $name);
    }

    private static function findZipCmsPrefix(ZipArchive $zip): ?string
    {
        require_once __DIR__ . '/storage/safe_path.php';
        if (!birkly_zip_archive_entries_safe($zip)) {
            return null;
        }

        if ($zip->locateName('index.php') !== false && $zip->locateName('admin/index.php') !== false) {
            return '';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || !birkly_zip_entry_name_is_safe($name)) {
                return null;
            }
            $name = self::normalizeZipEntryPath($name);
            if (!preg_match('#^([^/]+)/index\.php$#', $name, $m)) {
                continue;
            }
            $prefix = $m[1] . '/';
            if ($zip->locateName($prefix . 'admin/index.php') !== false
                && $zip->locateName($prefix . 'core/version.php') !== false) {
                return $prefix;
            }
        }

        return null;
    }

    private static function sanitizeUpdateVersionForFilename(string $version): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $version);
        return $safe !== '' ? $safe : 'unknown';
    }

    public static function updatePackageBasename(string $version): string
    {
        return 'birkly-update-' . self::sanitizeUpdateVersionForFilename($version) . '.zip';
    }

    /**
     * Writable storage for downloaded CMS update zips (survives between download + install clicks).
     */
    public static function updatePackageStorageDir(): string
    {
        return dirname(__DIR__) . '/data/cms_updates';
    }

    public static function updatePackagePath(string $version): string
    {
        return self::updatePackageStorageDir() . '/' . self::updatePackageBasename($version);
    }

    /**
     * Resolve a downloaded update package on disk (data/cms_updates first, then system temp).
     */
    public static function resolveDownloadedUpdatePath(string $version, string $tempBasename): ?string
    {
        $expected = self::updatePackageBasename($version);
        if ($tempBasename !== $expected && $tempBasename !== basename($expected)) {
            return null;
        }

        $candidates = [
            self::updatePackagePath($version),
            sys_get_temp_dir() . DIRECTORY_SEPARATOR . $expected,
            sys_get_temp_dir() . '/' . $expected,
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private static function ensureUpdateStorageDir(): bool
    {
        $dir = self::updatePackageStorageDir();
        if (is_dir($dir)) {
            return is_writable($dir);
        }

        return mkdir($dir, 0750, true) && is_writable($dir);
    }

    /**
     * @return list<string>
     */
    private static function updateInstallExcludePrefixes(): array
    {
        return [
            'users/',
            'content/',
            'media/',
            'logs/',
            'settings/',
            'backups/',
            'project/',
            'data/',
            'runtime/',
            // Marketplace-owned; release zip only ships README/.gitkeep (P10 grandfather policy).
            'plugins/',
            'themes/',
            'cache/',
            'temp/',
            '.env',
            'config.php',
            'VERSION',
        ];
    }

    private static function updatePathIsExcluded(string $relativePath, array $excludeFiles): bool
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        foreach ($excludeFiles as $exclude) {
            $exclude = str_replace('\\', '/', (string) $exclude);
            if ($exclude === '') {
                continue;
            }
            if (str_ends_with($exclude, '/')) {
                if ($relativePath === rtrim($exclude, '/') || str_starts_with($relativePath, $exclude)) {
                    return true;
                }
                continue;
            }
            if ($relativePath === $exclude || str_starts_with($relativePath, $exclude . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHP entrypoints that must not be replaced mid-request on Windows (install runs through updates.php).
     *
     * @return list<string>
     */
    private static function updateInstallDeferredApiPaths(): array
    {
        require_once __DIR__ . '/update_staging.php';

        return birkly_update_deferred_self_replace_paths();
    }

    private static function updateInstallPathPriority(string $relativePath): int
    {
        require_once __DIR__ . '/update_staging.php';

        return birkly_update_install_path_priority($relativePath);
    }

    private static function copyFileForUpdate(string $source, string $target, string $relativePath = '', bool $deferSwap = false): bool
    {
        $targetDir = dirname($target);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
            return false;
        }

        $normalizedRelative = str_replace('\\', '/', $relativePath);
        if (PHP_OS_FAMILY === 'Windows' && in_array($normalizedRelative, self::updateInstallDeferredApiPaths(), true)) {
            $stagingPath = self::persistUpdateStagingFile($source, $target, $normalizedRelative);
            if ($stagingPath === null) {
                return false;
            }
            self::$stagedUpdateRelativePaths[] = $normalizedRelative;

            return true;
        }

        $stagingPath = self::persistUpdateStagingFile($source, $target, $normalizedRelative);
        if ($stagingPath === null) {
            return false;
        }

        if ($deferSwap) {
            self::$stagedUpdateRelativePaths[] = $normalizedRelative;

            return true;
        }

        clearstatcache(true, $target);

        return self::finalizeStagedUpdateFile($stagingPath, $target, $normalizedRelative);
    }

    /**
     * Write package file bytes to a staging path beside the target or under data/cms_update_staging/.
     */
    private static function persistUpdateStagingFile(string $source, string $target, string $relativePath): ?string
    {
        $normalized = str_replace('\\', '/', $relativePath);
        $cmsRoot = self::$updateInstallCmsRoot !== ''
            ? self::$updateInstallCmsRoot
            : rtrim(dirname(dirname($target)), '/\\');

        require_once __DIR__ . '/update_staging.php';

        $candidates = [
            $target . '.birkly-staged',
            birkly_update_offload_staging_path($normalized, $cmsRoot),
        ];

        foreach ($candidates as $stagingPath) {
            if (self::writeStagingContents($source, $stagingPath)) {
                return $stagingPath;
            }
        }

        return null;
    }

    private static function writeStagingContents(string $source, string $stagingPath): bool
    {
        $dir = dirname($stagingPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }

        if (is_file($stagingPath)) {
            @unlink($stagingPath);
        }

        if (@copy($source, $stagingPath)) {
            return is_file($stagingPath);
        }

        $data = @file_get_contents($source);
        if ($data === false) {
            return false;
        }

        return @file_put_contents($stagingPath, $data) !== false && is_file($stagingPath);
    }

    /**
     * Replace a live file with staged content, deferring the swap when overwrite is blocked.
     */
    private static function finalizeStagedUpdateFile(string $stagingPath, string $target, string $relativePath): bool
    {
        require_once __DIR__ . '/update_staging.php';
        if (birkly_promote_staged_file($stagingPath, $target)) {
            return true;
        }

        if (is_file($stagingPath)) {
            if ($relativePath !== '') {
                self::$stagedUpdateRelativePaths[] = $relativePath;
            }

            return true;
        }

        @unlink($stagingPath);

        return false;
    }

    /**
     * Verify Hub can overwrite CMS program directories before applying an update package.
     */
    private static function checkUpdateInstallFilesystem(string $cmsRoot, ?string $targetVersion = null): ?string
    {
        require_once __DIR__ . '/hub_update_filesystem.php';

        return birkly_hub_update_preflight_error(
            $cmsRoot,
            $targetVersion,
            self::getCurrentVersion(),
        );
    }

    private static function updateInstallFailureMessage(string $cmsRoot, ?string $relativePath): string
    {
        require_once __DIR__ . '/hub_update_filesystem.php';
        $preflight = birkly_hub_update_preflight_error($cmsRoot);
        if ($preflight !== null && !birkly_hub_update_program_dirs_writable($cmsRoot)) {
            return $preflight;
        }

        $detail = $relativePath !== null && $relativePath !== '' ? ' (' . $relativePath . ')' : '';
        $hint = PHP_OS_FAMILY === 'Windows'
            ? ' On Windows, fully stop the Birkly server, then try Install again.'
            : ' Reload the admin page and try Install again. If it keeps failing, ask your host to allow PHP to replace files under core/, admin/, and api/.';

        return 'Failed to install update files' . $detail . '.' . $hint;
    }

    /**
     * Build common HTTP headers for GitHub requests. Supports private repos via token.
     * Token sources (first found wins):
     *  - env BIRKLY_GITHUB_TOKEN
     *  - settings/security.json key "github_token"
     */
    private static function resolveGithubToken(): string
    {
        $token = getenv('BIRKLY_GITHUB_TOKEN');
        if (is_string($token) && $token !== '') {
            return $token;
        }

        $securityFile = __DIR__ . '/../settings/security.json';
        if (file_exists($securityFile)) {
            $sec = json_decode(@file_get_contents($securityFile), true) ?: [];
            if (!empty($sec['github_token']) && is_string($sec['github_token'])) {
                return $sec['github_token'];
            }
        }

        return '';
    }

    private static function getGithubHeaders(string $userAgent): array {
        $headers = [
            'User-Agent: ' . $userAgent,
            'Accept: application/vnd.github+json'
        ];

        $token = self::resolveGithubToken();
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return $headers;
    }
    
    /**
     * Get current CMS version
     */
    public static function getCurrentVersion(): string {
        if (file_exists(self::$versionFile)) {
            $version = trim(file_get_contents(self::$versionFile));
            if (preg_match('/^\d+\.\d+\.\d+/', $version)) {
                if ($version !== '0.0.1' || !self::shouldPreferDeployRevision()) {
                    return $version;
                }
            }
        }

        $revision = self::deployRevisionDisplayVersion();
        if ($revision !== null) {
            return $revision;
        }

        return self::$currentVersion;
    }

    private static function shouldPreferDeployRevision(): bool
    {
        require_once __DIR__ . '/hub_update_filesystem.php';

        return birkly_is_docker_deployment();
    }

    /**
     * Docker images bake BUILD_REVISION at build time; use it when VERSION is still the dev label.
     */
    private static function deployRevisionDisplayVersion(): ?string
    {
        if (!function_exists('birkly_deploy_revision')) {
            require_once __DIR__ . '/birkly_data_paths.php';
        }

        $revision = birkly_deploy_revision();
        if ($revision === null || $revision === '' || $revision === 'unknown') {
            return null;
        }
        if (preg_match('/^v?(\d+\.\d+\.\d+)/', $revision, $m) === 1) {
            return $m[1];
        }

        return null;
    }
    
    /**
     * Check GitHub for available updates.
     */
    private static function checkGithubForUpdates(string $currentVersion): array
    {
        try {
            $release = self::fetchLatestReleaseMeta();

            if (isset($release['error'])) {
                return ['error' => $release['error']];
            }

            $latestVersion = ltrim((string) ($release['tag_name'] ?? ''), 'v');
            if ($latestVersion === '' || !preg_match('/^\d+\.\d+\.\d+/', $latestVersion)) {
                return ['error' => 'Latest GitHub release has an invalid version tag.'];
            }

            $isUpdateAvailable = version_compare($latestVersion, $currentVersion, '>');

            return [
                'current_version' => $currentVersion,
                'latest_version' => $latestVersion,
                'update_available' => $isUpdateAvailable,
                'release_notes' => $release['body'] ?? '',
                'download_url' => $release['zipball_url'] ?? self::getDownloadUrl($latestVersion),
                'published_at' => $release['published_at'] ?? '',
                'prerelease' => $release['prerelease'] ?? false,
                'source' => 'github',
            ];
        } catch (Exception $e) {
            return ['error' => 'Update check failed: ' . $e->getMessage()];
        }
    }

    /**
     * Whether Ops is the configured update source (no per-site GitHub token needed).
     */
    private static function opsUpdatesEnabled(): bool
    {
        if (!is_file(__DIR__ . '/platform_ops.php')) {
            return false;
        }
        require_once __DIR__ . '/platform_ops.php';
        return birkly_ops_updates_check_url() !== '';
    }

    /**
     * @return array{download_url:string,checksum_sha256:string}|null
     */
    private static function resolveOpsDownloadMeta(string $version): ?array
    {
        if (!self::opsUpdatesEnabled()) {
            return null;
        }

        require_once __DIR__ . '/platform_ops.php';
        $ops = birkly_ops_check_updates(self::getCurrentVersion());
        if (!is_array($ops) || empty($ops['ok'])) {
            return null;
        }

        $latest = (string) ($ops['latest_version'] ?? '');
        if ($latest !== $version) {
            return null;
        }

        $url = trim((string) ($ops['download_url'] ?? ''));
        if ($url === '') {
            return null;
        }

        return [
            'download_url' => $url,
            'checksum_sha256' => strtolower(trim((string) ($ops['checksum_sha256'] ?? ''))),
        ];
    }

    private static function fetchRemoteBytes(string $url, array $extraHeaders = []): ?string
    {
        $headers = array_merge(['User-Agent: Birkly/' . self::getCurrentVersion()], $extraHeaders);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            birkly_outbound_curl_apply_transport_defaults($ch);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (!is_string($body) || $code < 200 || $code >= 300) {
                return null;
            }
            return $body;
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 300,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headers),
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        return is_string($body) && $body !== '' ? $body : null;
    }

    /**
     * Check for available updates
     */
    public static function checkForUpdates(): array {
        $currentVersion = self::getCurrentVersion();

        if (self::opsUpdatesEnabled()) {
            require_once __DIR__ . '/platform_ops.php';
            $ops = birkly_ops_check_updates($currentVersion);
            if (is_array($ops) && !empty($ops['ok'])) {
                return [
                    'current_version' => (string) ($ops['current_version'] ?? $currentVersion),
                    'latest_version' => (string) ($ops['latest_version'] ?? $currentVersion),
                    'update_available' => !empty($ops['update_available']),
                    'release_notes' => (string) ($ops['release_notes'] ?? ''),
                    'download_url' => (string) ($ops['download_url'] ?? ''),
                    'checksum_sha256' => (string) ($ops['checksum_sha256'] ?? ''),
                    'published_at' => '',
                    'prerelease' => birkly_ops_release_channel() !== 'stable',
                    'source' => 'ops',
                ];
            }

            $github = self::checkGithubForUpdates($currentVersion);
            if (!isset($github['error'])) {
                return $github;
            }

            $detail = (string) ($github['error'] ?? 'GitHub update check failed.');
            return ['error' => 'Update check failed. Ops could not be reached and GitHub fallback failed: ' . $detail];
        }

        return self::checkGithubForUpdates($currentVersion);
    }
    
    /**
     * Download and verify update package
     */
    public static function downloadUpdate(string $version): array {
        if (!class_exists('ZipArchive')) {
            return ['error' => 'PHP zip extension is required for CMS updates. On Windows, run install-php.ps1 or enable extension=zip in php.ini.'];
        }
        if (!self::ensureUpdateStorageDir()) {
            return ['error' => 'Could not create data/cms_updates for the update package. Check folder permissions.'];
        }
        $tempFile = self::updatePackagePath($version);
        $opsMeta = self::resolveOpsDownloadMeta($version);
        $downloadUrl = $opsMeta['download_url'] ?? self::getDownloadUrl($version);
        $expectedChecksum = $opsMeta['checksum_sha256'] ?? '';
        
        try {
            $extraHeaders = $opsMeta === null ? self::getGithubHeaders('Birkly/' . self::getCurrentVersion()) : [];
            $zipContent = self::fetchRemoteBytes($downloadUrl, $extraHeaders);
            if ($zipContent === null) {
                if ($opsMeta !== null) {
                    return ['error' => 'Failed to download update from Ops. Check that the release artifact is published.'];
                }
                return ['error' => 'Failed to download update. For private repos set BIRKLY_GITHUB_TOKEN or settings/security.json github_token.'];
            }
            
            if (file_put_contents($tempFile, $zipContent) === false) {
                return ['error' => 'Failed to save update file'];
            }

            if ($expectedChecksum !== '') {
                $actual = hash_file('sha256', $tempFile);
                if (!is_string($actual) || !hash_equals($expectedChecksum, strtolower($actual))) {
                    unlink($tempFile);
                    return ['error' => 'Update checksum verification failed'];
                }
            }
            
            if (!self::verifyUpdateIntegrity($tempFile, $version)) {
                unlink($tempFile);
                return ['error' => 'Update integrity verification failed'];
            }
            
            return [
                'success' => true,
                'temp_file' => $tempFile,
                'version' => $version,
                'size' => filesize($tempFile)
            ];
            
        } catch (Exception $e) {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
            return ['error' => 'Download failed: ' . $e->getMessage()];
        }
    }
    
    /**
     * Verify update package integrity
     */
    private static function verifyUpdateIntegrity(string $filePath, string $version): bool {
        $fileSize = filesize($filePath);
        // Reject empty/corrupt downloads; GitHub archives vary in size
        if ($fileSize < 10 * 1024 || $fileSize > 100 * 1024 * 1024) {
            return false;
        }
        
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== TRUE) {
            return false;
        }

        require_once __DIR__ . '/storage/safe_path.php';
        if (!birkly_zip_archive_entries_safe($zip)) {
            $zip->close();
            return false;
        }

        $prefix = self::findZipCmsPrefix($zip);
        if ($prefix === null) {
            $zip->close();
            return false;
        }
        
        $requiredFiles = [
            'index.php',
            'admin/index.php',
            'core/version.php',
        ];
        
        foreach ($requiredFiles as $file) {
            if ($zip->locateName($prefix . $file) === false) {
                $zip->close();
                return false;
            }
        }
        
        $zip->close();
        return true;
    }
    
    /**
     * Install update package
     */
    public static function installUpdate(string $tempFile, string $version): array {
        if (!class_exists('ZipArchive')) {
            return ['error' => 'PHP zip extension is required for CMS updates. On Windows, run install-php.ps1 or enable extension=zip in php.ini.'];
        }

        @set_time_limit(600);
        self::$lastMoveError = null;
        self::$stagedUpdateRelativePaths = [];

        $cmsRoot = dirname(__DIR__);
        $backupDir = self::allocatePreUpdateBackupDir($cmsRoot);
        
        try {
            require_once __DIR__ . '/update_staging.php';

            if ($backupDir === null) {
                return ['error' => self::preUpdateBackupFailedMessage()];
            }

            require_once __DIR__ . '/update_undo.php';
            $fromVersion = self::getCurrentVersion();
            $undoCapture = birkly_update_undo_attempt_capture_before_install($cmsRoot, $fromVersion);
            $undoSkipNotice = null;
            $undoSkipReason = null;
            if ($undoCapture['status'] === 'blocked') {
                return ['error' => $undoCapture['reason']];
            }
            if ($undoCapture['status'] === 'skipped') {
                birkly_update_undo_record_install_skip($cmsRoot, $undoCapture['reason']);
                $undoSkipReason = $undoCapture['reason'];
                $undoSkipNotice = birkly_update_undo_format_skip_notice($undoCapture['reason']);
            }

            // Create backup
            if (!self::createBackup($cmsRoot, $backupDir)) {
                birkly_update_undo_wipe_storage($cmsRoot);
                return ['error' => self::preUpdateBackupFailedMessage()];
            }
            
            // Extract update
            $zip = new ZipArchive();
            if ($zip->open($tempFile) !== TRUE) {
                return ['error' => 'Failed to open update package'];
            }
            
            // GitHub zipball extracts to a subdirectory (Birkly-1.0.3/)
            $prefix = self::findZipCmsPrefix($zip);
            if ($prefix === null) {
                $zip->close();
                return ['error' => 'CMS files not found in update package'];
            }

            require_once __DIR__ . '/storage/safe_path.php';
            if (!birkly_zip_archive_entries_safe($zip)) {
                $zip->close();
                return ['error' => 'Unsafe path in update package'];
            }

            $tempExtractDir = sys_get_temp_dir() . '/birkly-extract-' . uniqid();
            if (!$zip->extractTo($tempExtractDir)) {
                $zip->close();
                return ['error' => 'Failed to extract update'];
            }
            $zip->close();

            $actualCmsRoot = $prefix === '' ? $tempExtractDir : $tempExtractDir . '/' . rtrim($prefix, '/');
            if (!file_exists($actualCmsRoot . '/index.php')) {
                return ['error' => 'CMS files not found in update package'];
            }
            
            $excludeFiles = self::updateInstallExcludePrefixes();

            $filesystemError = self::checkUpdateInstallFilesystem($cmsRoot, $version);
            if ($filesystemError !== null) {
                self::restoreBackup($backupDir, $cmsRoot);
                return ['error' => $filesystemError];
            }
            
            if (!self::moveUpdateFiles($actualCmsRoot, $cmsRoot, $excludeFiles, true)) {
                self::restoreBackup($backupDir, $cmsRoot);
                if (function_exists('birkly_update_undo_wipe_storage')) {
                    birkly_update_undo_wipe_storage($cmsRoot);
                }
                birkly_purge_update_staging($cmsRoot);
                return ['error' => self::updateInstallFailureMessage($cmsRoot, self::$lastMoveError)];
            }

            // Do not promote staged files in this request (updates.php / version.php are running).
            // The next admin request applies staging via api/session.php — same as a manual reload.
            file_put_contents(self::$versionFile, $version);

            self::cleanupTempFiles($tempFile, $tempExtractDir);

            $staged = array_values(array_unique(self::$stagedUpdateRelativePaths));
            birkly_update_staging_manifest_write($staged, $cmsRoot);

            if (function_exists('birkly_update_undo_finalize_install')) {
                birkly_update_undo_finalize_install($cmsRoot, $version);
            }

            return [
                'success' => true,
                'version' => $version,
                'backup_location' => $backupDir,
                'staged_files' => $staged,
                'restart_recommended' => true,
                'finish_on_reload' => self::installHasPendingStagedFiles($cmsRoot),
                'undo_skip_notice' => $undoSkipNotice,
                'undo_skip_reason' => $undoSkipReason,
            ];
            
        } catch (Exception $e) {
            // Restore backup on any error
            if (is_dir($backupDir)) {
                self::restoreBackup($backupDir, $cmsRoot);
            }
            if (function_exists('birkly_update_undo_wipe_storage')) {
                birkly_update_undo_wipe_storage($cmsRoot);
            }
            if (is_file(__DIR__ . '/update_staging.php')) {
                require_once __DIR__ . '/update_staging.php';
                if (function_exists('birkly_purge_update_staging')) {
                    birkly_purge_update_staging($cmsRoot);
                }
            }
            return ['error' => 'Installation failed: ' . $e->getMessage()];
        }
    }
    
    private static function installHasPendingStagedFiles(string $cmsRoot): bool
    {
        require_once __DIR__ . '/update_staging.php';
        if (!function_exists('birkly_count_pending_staged_update_files')) {
            return false;
        }

        return birkly_count_pending_staged_update_files($cmsRoot) > 0;
    }

    /**
     * User-facing message when no writable pre-update backup location is available.
     */
    private static function preUpdateBackupFailedMessage(): string
    {
        return 'Could not create a pre-update safety backup. Check that the server has free disk space. '
            . 'If this keeps happening, ask your hosting provider to allow PHP to write to the CMS folder '
            . '(for example backups/ or data/).';
    }

    /**
     * Candidate base directories for pre-update core backups (first writable wins).
     *
     * @return list<string>
     */
    private static function preUpdateBackupBaseCandidates(string $cmsRoot): array
    {
        $cmsRoot = rtrim($cmsRoot, '/\\');
        $hash = substr(hash('sha256', $cmsRoot), 0, 12);

        return [
            $cmsRoot . '/backups',
            $cmsRoot . '/data/pre_update_backups',
            rtrim(sys_get_temp_dir(), '/\\') . '/birkly-pre-update-' . $hash,
        ];
    }

    private static function ensureBackupBaseDir(string $base): bool
    {
        if (!is_dir($base)) {
            if (!@mkdir($base, 0755, true) && !is_dir($base)) {
                return false;
            }
        }

        if (is_dir($base) && !is_writable($base)) {
            @chmod($base, 0755);
        }

        if (function_exists('birkly_path_is_writable')) {
            return birkly_path_is_writable($base);
        }

        return is_dir($base) && is_writable($base);
    }

    /**
     * Pick a writable directory for this install's pre-update backup (creates the timestamp folder).
     */
    private static function allocatePreUpdateBackupDir(string $cmsRoot): ?string
    {
        require_once __DIR__ . '/birkly_paths.php';
        birkly_ensure_runtime_dirs($cmsRoot);

        $stamp = 'pre-update-' . date('Y-m-d-H-i-s');

        foreach (self::preUpdateBackupBaseCandidates($cmsRoot) as $base) {
            if (!self::ensureBackupBaseDir($base)) {
                continue;
            }

            $backupDir = $base . '/' . $stamp;
            if (is_dir($backupDir)) {
                return $backupDir;
            }

            if (@mkdir($backupDir, 0755, true) || is_dir($backupDir)) {
                $writable = function_exists('birkly_path_is_writable')
                    ? birkly_path_is_writable($backupDir)
                    : is_writable($backupDir);
                if ($writable) {
                    return $backupDir;
                }
            }
        }

        return null;
    }
    
    /**
     * Create backup before update
     */
    private static function createBackup(string $sourceDir, string $backupDir): bool {
        if (!is_dir($sourceDir)) {
            return false;
        }
        
        // Create backup directory
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true)) {
            return false;
        }
        
        // Copy core files (exclude user data)
        $coreFiles = [
            'admin/',
            'api/',
            'core/',
            'fieldtypes/',
            'plugins/',
            'index.php',
            'VERSION',
        ];

        $requiredAfterCopy = ['admin', 'api', 'core', 'fieldtypes', 'index.php', 'VERSION'];
        
        foreach ($coreFiles as $file) {
            $sourcePath = $sourceDir . '/' . $file;
            $backupPath = $backupDir . '/' . $file;
            
            if (is_file($sourcePath)) {
                if (!copy($sourcePath, $backupPath)) {
                    return false;
                }
            } elseif (is_dir($sourcePath)) {
                if (!self::copyDirectory($sourcePath, $backupPath)) {
                    return false;
                }
            } elseif (str_ends_with($file, '/')) {
                // Required program tree missing before update — abort rather than an empty backup.
                return false;
            }
        }

        foreach ($requiredAfterCopy as $component) {
            $path = $backupDir . '/' . $component;
            if (!is_file($path) && !is_dir($path)) {
                return false;
            }
        }

        if (!is_file($backupDir . '/core/version.php')) {
            return false;
        }
        
        return true;
    }
    
    /**
     * Copy directory recursively
     */
    private static function copyDirectory(string $source, string $destination): bool {
        if (!is_dir($source)) {
            return false;
        }
        
        if (!mkdir($destination, 0755, true)) {
            return false;
        }
        
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        
        foreach ($iterator as $item) {
            $targetPath = $destination . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
            
            if ($item->isDir()) {
                if (!mkdir($targetPath, 0755, true)) {
                    return false;
                }
            } else {
                if (!copy($item, $targetPath)) {
                    return false;
                }
            }
        }
        
        return true;
    }
    
    /**
     * Move update files to CMS root
     */
    private static function moveUpdateFiles(string $sourceDir, string $targetDir, array $excludeFiles, bool $deferSwap = false): bool {
        self::$lastMoveError = null;
        self::$updateInstallCmsRoot = $targetDir;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        $dirs = [];
        $files = [];

        foreach ($iterator as $item) {
            $relativePath = str_replace('\\', '/', $iterator->getSubPathName());
            if (self::updatePathIsExcluded($relativePath, $excludeFiles)) {
                continue;
            }
            if (str_ends_with($relativePath, '.gitkeep')) {
                continue;
            }

            $targetPath = $targetDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            if ($item->isDir()) {
                $dirs[] = ['relative' => $relativePath, 'target' => $targetPath];
            } else {
                $files[] = [
                    'relative' => $relativePath,
                    'target' => $targetPath,
                    'source' => $item->getPathname(),
                ];
            }
        }

        usort($dirs, static function (array $a, array $b): int {
            return BirklyVersion::updateInstallPathPriority($a['relative'])
                <=> BirklyVersion::updateInstallPathPriority($b['relative']);
        });

        foreach ($dirs as $dir) {
            if (!is_dir($dir['target']) && !mkdir($dir['target'], 0755, true)) {
                self::$lastMoveError = $dir['relative'];
                return false;
            }
        }

        usort($files, static function (array $a, array $b): int {
            return BirklyVersion::updateInstallPathPriority($a['relative'])
                <=> BirklyVersion::updateInstallPathPriority($b['relative']);
        });

        foreach ($files as $file) {
            if (!self::copyFileForUpdate($file['source'], $file['target'], $file['relative'], $deferSwap)) {
                self::$lastMoveError = $file['relative'];
                return false;
            }
        }

        return true;
    }
    
    /**
     * Restore backup over an existing CMS tree (merge — do not mkdir over live root).
     */
    private static function restoreBackup(string $backupDir, string $targetDir): bool {
        return self::mergeDirectoryInto($backupDir, $targetDir);
    }

    private static function mergeDirectoryInto(string $sourceDir, string $targetDir): bool {
        if (!is_dir($sourceDir)) {
            return false;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = str_replace('\\', '/', $iterator->getSubPathName());
            $targetPath = $targetDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

            if ($item->isDir()) {
                if (!is_dir($targetPath) && !mkdir($targetPath, 0755, true)) {
                    return false;
                }
                continue;
            }

            $parent = dirname($targetPath);
            if (!is_dir($parent) && !mkdir($parent, 0755, true)) {
                return false;
            }

            if (!@copy($item->getPathname(), $targetPath)) {
                return false;
            }
        }

        return true;
    }
    
    /**
     * Clean up temporary files
     */
    private static function cleanupTempFiles(string $tempFile, string $tempExtractDir): void {
        if (file_exists($tempFile)) {
            unlink($tempFile);
        }
        
        if (is_dir($tempExtractDir)) {
            self::removeDirectory($tempExtractDir);
        }
    }
    
    /**
     * Remove directory recursively
     */
    private static function removeDirectory(string $dir): bool {
        if (!is_dir($dir)) {
            return false;
        }
        
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item);
            } else {
                unlink($item);
            }
        }
        
        return rmdir($dir);
    }
    
    /**
     * @internal Used by tests to validate update ZIP layout.
     */
    public static function validateUpdatePackageForTest(string $filePath, string $version): bool
    {
        return self::verifyUpdateIntegrity($filePath, $version);
    }

    /**
     * @internal Used by tests to validate GitHub API error handling.
     */
    public static function githubApiErrorMessageForTest(?array $release, int $releaseCode, ?array $tags, int $tagsCode, bool $hasToken): string
    {
        $original = getenv('BIRKLY_GITHUB_TOKEN');
        if ($hasToken) {
            putenv('BIRKLY_GITHUB_TOKEN=test-token');
        } else {
            putenv('BIRKLY_GITHUB_TOKEN');
        }

        try {
            return self::githubApiErrorMessage($release, $releaseCode, $tags, $tagsCode);
        } finally {
            if ($original === false) {
                putenv('BIRKLY_GITHUB_TOKEN');
            } else {
                putenv('BIRKLY_GITHUB_TOKEN=' . $original);
            }
        }
    }

    /**
     * @internal Used by tests to validate GitHub tag list detection.
     */
    public static function isGithubTagListForTest(?array $data): bool
    {
        return self::isGithubTagList($data);
    }
    
    /**
     * Get update status for admin panel
     */
    private static function sanitizeUpdateText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (function_exists('api_utf8_sanitize')) {
            return api_utf8_sanitize($text);
        }

        if (function_exists('mb_convert_encoding')) {
            $clean = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
            if (is_string($clean)) {
                return $clean;
            }
        }

        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        return is_string($clean) ? $clean : '';
    }

    private static function hubUpdateInstallNotice(
        string $installMode,
        string $currentVersion,
        ?string $targetVersion,
    ): string {
        if ($installMode !== 'docker_redeploy') {
            return '';
        }

        require_once __DIR__ . '/hub_update_filesystem.php';

        return birkly_hub_update_docker_redeploy_message($targetVersion, $currentVersion);
    }

    public static function getUpdateStatus(): array {
        $currentVersion = self::getCurrentVersion();
        $updateInfo = self::checkForUpdates();

        require_once __DIR__ . '/hub_update_filesystem.php';
        $installMode = birkly_hub_update_install_mode();

        if (isset($updateInfo['error'])) {
            return [
                'status' => 'ok',
                'current_version' => $currentVersion,
                'latest_version' => $currentVersion,
                'update_available' => false,
                'release_notes' => '',
                'published_at' => '',
                'prerelease' => false,
                'update_check_error' => self::sanitizeUpdateText((string) $updateInfo['error']),
                'install_mode' => $installMode,
                'install_notice' => self::hubUpdateInstallNotice($installMode, $currentVersion, null),
            ];
        }

        $latestVersion = (string) ($updateInfo['latest_version'] ?? $currentVersion);
        $targetForNotice = !empty($updateInfo['update_available']) ? $latestVersion : null;

        $status = [
            'status' => 'ok',
            'current_version' => (string) ($updateInfo['current_version'] ?? $currentVersion),
            'latest_version' => $latestVersion,
            'update_available' => !empty($updateInfo['update_available']),
            'release_notes' => self::sanitizeUpdateText((string) ($updateInfo['release_notes'] ?? '')),
            'published_at' => (string) ($updateInfo['published_at'] ?? ''),
            'prerelease' => !empty($updateInfo['prerelease']),
            'source' => $updateInfo['source'] ?? null,
            'install_mode' => $installMode,
            'install_notice' => self::hubUpdateInstallNotice(
                $installMode,
                (string) ($updateInfo['current_version'] ?? $currentVersion),
                $targetForNotice,
            ),
        ];

        if (is_file(__DIR__ . '/update_undo.php')) {
            require_once __DIR__ . '/update_undo.php';
            $status['undo'] = birkly_update_undo_status(dirname(__DIR__));
        }

        return $status;
    }
}
