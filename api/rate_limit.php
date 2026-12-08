<?php
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');
// Simple file-based rate limiting for Birkly

class RateLimiter {
    private $key;
    private $limit;
    private $window;
    private $storageDir;

    public function __construct($key, $limit = 10, $window = 60) {
        $this->key = preg_replace('/[^a-zA-Z0-9_\-]/', '', $key);
        $this->limit = $limit;
        $this->window = $window; // seconds
        $this->storageDir = sys_get_temp_dir() . '/birkly_rate_limit';
        if (!file_exists($this->storageDir)) {
            mkdir($this->storageDir, 0755, true);
        }
    }

    private function getFilePath() {
        return $this->storageDir . '/' . $this->key . '.json';
    }

    /**
     * @return array{count:int,start:int}
     */
    private function loadWindowData(): array
    {
        $file = $this->getFilePath();
        $now = time();
        $data = ['count' => 0, 'start' => $now];
        if (file_exists($file)) {
            $data = json_decode((string) file_get_contents($file), true) ?: $data;
            if ($now - (int) ($data['start'] ?? $now) > $this->window) {
                $data = ['count' => 0, 'start' => $now];
            }
        }

        return $data;
    }

    /**
     * @param array{count:int,start:int} $data
     */
    private function saveWindowData(array $data): void
    {
        file_put_contents($this->getFilePath(), json_encode($data));
    }

    public function isAllowed(): bool
    {
        $data = $this->loadWindowData();

        return (int) ($data['count'] ?? 0) < $this->limit;
    }

    /** Record one failed attempt (does not run on successful operations). */
    public function recordFailure(): void
    {
        $data = $this->loadWindowData();
        if ((int) ($data['count'] ?? 0) >= $this->limit) {
            return;
        }
        $data['count'] = (int) ($data['count'] ?? 0) + 1;
        $this->saveWindowData($data);
    }

    public function check() {
        if (!$this->isAllowed()) {
            return false;
        }
        $data = $this->loadWindowData();
        $data['count'] = (int) ($data['count'] ?? 0) + 1;
        $this->saveWindowData($data);
        return true;
    }

    public function getRetryAfter() {
        $file = $this->getFilePath();
        $now = time();
        if (file_exists($file)) {
            $data = json_decode(file_get_contents($file), true);
            if ($data && $now - $data['start'] < $this->window) {
                return $this->window - ($now - $data['start']);
            }
        }
        return 0;
    }
} 