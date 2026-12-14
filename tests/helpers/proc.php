<?php
/**
 * Shared process helpers for CLI tests (especially Windows php -S cleanup).
 */

declare(strict_types=1);

function birkly_test_is_windows(): bool
{
    return DIRECTORY_SEPARATOR === '\\'
        || (defined('PHP_OS_FAMILY') && PHP_OS_FAMILY === 'Windows');
}

/**
 * Stop a process started with proc_open.
 * On Windows, proc_terminate often only kills a cmd.exe wrapper; taskkill /T
 * ends the whole tree. Prefer starting PHP with the array form of proc_open.
 *
 * @param resource $proc
 * @param list<resource|null>|array<int, resource|null> $pipes
 * @return int Process exit code from proc_close, or -1
 */
function birkly_test_proc_stop($proc, array $pipes = []): int
{
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    if (!is_resource($proc)) {
        return -1;
    }

    $status = @proc_get_status($proc);
    $pid = is_array($status) ? (int) ($status['pid'] ?? 0) : 0;
    $running = is_array($status) ? (bool) ($status['running'] ?? false) : true;

    if (birkly_test_is_windows()) {
        if ($pid > 0) {
            // /T = kill child tree; /F = force. Suppress output.
            @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
            usleep(100000);
        }
        // After an external kill, proc_close can block for a long time on Windows.
        // The process is already gone; close the handle without waiting on pipes.
        $code = @proc_close($proc);
        return is_int($code) ? $code : 0;
    }

    if ($running) {
        @proc_terminate($proc);
    }
    if ($pid > 0 && function_exists('posix_kill')) {
        @posix_kill($pid, 15);
        usleep(50000);
        @posix_kill($pid, 9);
    }

    $code = @proc_close($proc);
    return is_int($code) ? $code : -1;
}

/**
 * Start the CMS built-in server with the array form of proc_open (no shell).
 *
 * @return array{proc: resource, pipes: array<int, resource>, host: string, port: int}|null
 */
function birkly_test_php_server_start(
    string $root,
    ?string $routerRel = 'server-router.php',
    ?int $port = null,
    array $env = [],
): ?array {
    if (!function_exists('proc_open')) {
        return null;
    }

    $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $host = '127.0.0.1';
    $port = $port ?? (8100 + random_int(0, 400));
    $router = $routerRel ?? 'server-router.php';

    $cmd = [$phpBin, '-S', $host . ':' . $port];
    // Keep router relative when possible so cwd $root resolves it.
    if ($router !== '') {
        $cmd[] = $router;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $inherit = getenv();
    $procEnv = $env !== []
        ? array_merge(is_array($inherit) ? $inherit : [], $env)
        : null;
    $proc = @proc_open($cmd, $descriptors, $pipes, $root, $procEnv);
    if (!is_resource($proc)) {
        return null;
    }

    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
        $pipes[0] = null;
    }
    if (isset($pipes[1]) && is_resource($pipes[1])) {
        stream_set_blocking($pipes[1], false);
    }
    if (isset($pipes[2]) && is_resource($pipes[2])) {
        stream_set_blocking($pipes[2], false);
    }

    $up = false;
    for ($i = 0; $i < 50; $i++) {
        usleep(100000);
        $conn = @fsockopen($host, $port, $errno, $errstr, 0.2);
        if ($conn) {
            fclose($conn);
            $up = true;
            break;
        }
    }
    if (!$up) {
        birkly_test_proc_stop($proc, $pipes);
        return null;
    }

    return [
        'proc' => $proc,
        'pipes' => $pipes,
        'host' => $host,
        'port' => $port,
    ];
}
