#!/usr/bin/env bash
# Build CMS release zip using scripts/cms-release-manifest.json (P10-M1).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MANIFEST="$ROOT/scripts/cms-release-manifest.json"
OUT="${OUT:-/tmp/birkly-release.zip}"

if [[ ! -f "$MANIFEST" ]]; then
  echo "[build-cms-release] FAIL: missing manifest $MANIFEST" >&2
  exit 1
fi

STAGING="$(mktemp -d)"
trap 'rm -rf "$STAGING"' EXIT

export ROOT STAGING MANIFEST OUT
php <<'PHP'
<?php
$root = getenv('ROOT');
$staging = getenv('STAGING');
$manifestPath = getenv('MANIFEST');
$out = getenv('OUT') ?: '/tmp/birkly-release.zip';

$manifest = json_decode(file_get_contents($manifestPath), true);
if (!is_array($manifest)) {
    fwrite(STDERR, "[build-cms-release] FAIL: invalid manifest JSON\n");
    exit(1);
}

$excludes = $manifest['excludes'] ?? [];
$shippedPluginFiles = $manifest['plugins_dir_shipped_files'] ?? ['plugins/README.md', 'plugins/.gitkeep'];
$runtimeSkeletonFiles = $manifest['runtime_skeleton_files'] ?? [];
$executableFiles = $manifest['executable_files'] ?? ['start-server.sh'];
$launcherReleaseFiles = $manifest['launcher_release_files'] ?? [];
$launcherReleaseDirs = $manifest['launcher_release_dirs'] ?? [];

$copyTree = function (string $srcDir, string $destDir) use (&$copyTree): void {
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }
    $items = scandir($srcDir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $from = $srcDir . '/' . $item;
        $to = $destDir . '/' . $item;
        if (is_dir($from)) {
            $copyTree($from, $to);
        } else {
            $parent = dirname($to);
            if (!is_dir($parent)) {
                mkdir($parent, 0755, true);
            }
            copy($from, $to);
        }
    }
};

$excludeRules = [];
$includeExceptions = [];
foreach ($excludes as $rule) {
    if (str_starts_with($rule, '!')) {
        $includeExceptions[] = substr($rule, 1);
    } else {
        $excludeRules[] = $rule;
    }
}

$relMatchesPattern = function (string $rel, string $pattern): bool {
    $rel = str_replace('\\', '/', $rel);
    $pattern = str_replace('\\', '/', $pattern);
    if (str_ends_with($pattern, '/**')) {
        $prefix = substr($pattern, 0, -3);
        return $rel === $prefix || str_starts_with($rel, $prefix . '/');
    }
    if (str_ends_with($pattern, '/*')) {
        $prefix = substr($pattern, 0, -2);
        if ($rel === $prefix) {
            return true;
        }
        if (!str_starts_with($rel, $prefix . '/')) {
            return false;
        }
        $rest = substr($rel, strlen($prefix) + 1);
        return strpos($rest, '/') === false;
    }
    if (str_ends_with($pattern, '/')) {
        return str_starts_with($rel, $pattern);
    }
    return fnmatch($pattern, $rel) || fnmatch($pattern, basename($rel));
};

$isExcluded = function (string $rel) use ($excludeRules, $includeExceptions, $relMatchesPattern): bool {
    foreach ($includeExceptions as $exception) {
        if ($relMatchesPattern($rel, $exception)) {
            return false;
        }
    }
    foreach ($excludeRules as $rule) {
        if ($relMatchesPattern($rel, $rule)) {
            return true;
        }
    }
    return false;
};

$shouldPruneDirectoryTree = function (string $rel) use ($excludeRules, $includeExceptions, $relMatchesPattern): bool {
    foreach ($includeExceptions as $exception) {
        if ($relMatchesPattern($rel, $exception)) {
            return false;
        }
    }
    foreach ($excludeRules as $rule) {
        // One-level rules (scripts/*, plugins/*) skip files/dirs during copy; never delete a whole subtree.
        if (str_ends_with($rule, '/*')) {
            continue;
        }
        if ($relMatchesPattern($rel, $rule)) {
            return true;
        }
    }

    return false;
};

$commit = getenv('GIT_COMMIT');
if (!is_string($commit) || trim($commit) === '') {
    $head = shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null');
    $commit = is_string($head) ? trim($head) : '';
}
if ($commit === '') {
    fwrite(STDERR, "[build-cms-release] FAIL: cannot resolve git commit for reproducible archive\n");
    exit(1);
}

$archiveCmd = 'git -C ' . escapeshellarg($root) . ' archive ' . escapeshellarg($commit)
    . ' | tar -x -C ' . escapeshellarg($staging);
exec($archiveCmd, $archiveOut, $archiveCode);
if ($archiveCode !== 0) {
    fwrite(STDERR, "[build-cms-release] FAIL: git archive failed for $commit\n");
    exit(1);
}

$prunePluginsAndExcludes = function (string $dir, string $relPrefix = '') use (
    &$prunePluginsAndExcludes,
    $staging,
    $isExcluded,
    $shouldPruneDirectoryTree,
    $shippedPluginFiles
): void {
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        $rel = $relPrefix === '' ? $item : $relPrefix . '/' . $item;
        $rel = str_replace('\\', '/', $rel);
        if (is_dir($path)) {
            if (str_starts_with($rel, 'plugins/') || $rel === 'plugins') {
                if ($rel !== 'plugins' && !in_array($rel . '/README.md', $shippedPluginFiles, true)) {
                    $rii = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($rii as $child) {
                        $childPath = $child->getPathname();
                        if ($child->isDir()) {
                            @rmdir($childPath);
                        } else {
                            @unlink($childPath);
                        }
                    }
                    @rmdir($path);
                    continue;
                }
            } elseif ($shouldPruneDirectoryTree($rel)) {
                $rii = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($rii as $child) {
                    $childPath = $child->getPathname();
                    if ($child->isDir()) {
                        @rmdir($childPath);
                    } else {
                        @unlink($childPath);
                    }
                }
                @rmdir($path);
                continue;
            }
            $prunePluginsAndExcludes($path, $rel);
            if (is_dir($path) && scandir($path) === ['.', '..']) {
                @rmdir($path);
            }
            continue;
        }
        if (str_starts_with($rel, 'plugins/')) {
            if (!in_array($rel, $shippedPluginFiles, true)) {
                @unlink($path);
            }
            continue;
        }
        if ($isExcluded($rel)) {
            @unlink($path);
        }
    }
};

$prunePluginsAndExcludes($staging);

foreach ($shippedPluginFiles as $rel) {
    $src = $root . '/' . $rel;
    if (!is_file($src)) {
        continue;
    }
    $dest = $staging . '/' . $rel;
    $destDir = dirname($dest);
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }
    if (!is_file($dest)) {
        copy($src, $dest);
    }
}

foreach ($launcherReleaseFiles as $rel) {
    $rel = str_replace('\\', '/', $rel);
    $src = $root . '/' . $rel;
    if (!is_file($src)) {
        fwrite(STDERR, "[build-cms-release] WARN: launcher file missing (skip): $rel\n");
        continue;
    }
    $dest = $staging . '/' . $rel;
    $destDir = dirname($dest);
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }
    copy($src, $dest);
}

foreach ($launcherReleaseDirs as $rel) {
    $rel = str_replace('\\', '/', $rel);
    $src = $root . '/' . $rel;
    if (!is_dir($src)) {
        fwrite(STDERR, "[build-cms-release] WARN: launcher dir missing (skip): $rel\n");
        continue;
    }
    $dest = $staging . '/' . $rel;
    $copyTree($src, $dest);
}

foreach ($runtimeSkeletonFiles as $rel) {
    $dest = $staging . '/' . $rel;
    $destDir = dirname($dest);
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }
    $src = $root . '/' . $rel;
    if (is_file($src)) {
        if (!is_file($dest)) {
            copy($src, $dest);
        }
    } elseif (!is_file($dest)) {
        touch($dest);
    }
}

foreach ($executableFiles as $rel) {
    $rel = str_replace('\\', '/', $rel);
    $dest = $staging . '/' . $rel;
    if (is_file($dest)) {
        @chmod($dest, 0755);
    }
}

$revision = getenv('BIRKLY_BUILD_REVISION');
if (!is_string($revision) || trim($revision) === '') {
    $revision = $commit;
}
if ($revision !== '') {
    file_put_contents($staging . '/BUILD_REVISION', $revision . "\n");
}

$zipUnixExecAttrs = static function (int $mode): int {
    return ($mode & 0xFFFF) << 16;
};

$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "[build-cms-release] FAIL: cannot create $out\n");
    exit(1);
}

$stageIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($stageIterator as $file) {
    /** @var SplFileInfo $file */
    $path = $file->getPathname();
    $rel = substr($path, strlen($staging) + 1);
    $rel = str_replace('\\', '/', $rel);
    if ($file->isDir()) {
        $zip->addEmptyDir($rel);
    } else {
        $zip->addFile($path, $rel);
        if (in_array($rel, $executableFiles, true)) {
            $zip->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, $zipUnixExecAttrs(0755));
        }
    }
}

$zip->close();
echo "[build-cms-release] wrote $out\n";
PHP

echo "[build-cms-release] OK"
