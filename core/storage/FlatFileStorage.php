<?php
/**
 * Flat File Storage Driver for Birkly
 * 
 * Implements StorageInterface using JSON files in directories.
 * This is the default storage driver and maintains backward compatibility.
 */

require_once __DIR__ . '/StorageInterface.php';
require_once __DIR__ . '/file_lock.php';
require_once __DIR__ . '/safe_path.php';

class FlatFileStorage implements StorageInterface {
    public $basePath;
    
    public function __construct($basePath = '../content') {
        $this->basePath = rtrim($basePath, '/');
        if (!file_exists($this->basePath)) {
            mkdir($this->basePath, 0755, true);
        }
    }

    /** @return string|null */
    private function resolveFullPath(string $relativePath): ?string
    {
        return birkly_storage_resolve_relative_path($this->basePath, $relativePath);
    }
    
    public function read($path) {
        $fullPath = $this->resolveFullPath((string) $path);
        if ($fullPath === null) {
            return null;
        }
        if (!file_exists($fullPath)) {
            return null;
        }
        // Avoid warnings/notices when attempting to read a directory
        if (is_dir($fullPath)) {
            return null;
        }
        $content = file_get_contents($fullPath);
        return json_decode($content, true);
    }
    
    public function write($path, $data) {
        $fullPath = $this->resolveFullPath((string) $path);
        if ($fullPath === null) {
            return false;
        }
        $dir = dirname($fullPath);
        if (!file_exists($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmpPath = $fullPath . '.tmp';
        birkly_storage_cleanup_stale_write_tmp($tmpPath);
        $json = json_encode($data, JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }
        $fp = fopen($tmpPath, 'c');
        if (!$fp) {
            return false;
        }
        if (!birkly_storage_flock_acquire_exclusive($fp, 5000)) {
            fclose($fp);
            return false;
        }
        ftruncate($fp, 0);
        fwrite($fp, $json);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        if (!rename($tmpPath, $fullPath)) {
            @unlink($tmpPath);
            return false;
        }
        return true;
    }
    
    public function delete($path) {
        $fullPath = $this->resolveFullPath((string) $path);
        if ($fullPath === null) {
            return false;
        }
        if (file_exists($fullPath)) {
            return unlink($fullPath);
        }
        return false;
    }
    
    public function list($path) {
        $path = (string) $path;
        // Empty / "." means the storage root itself (not a relative child path).
        // Path sanitize rejects "" intentionally for file reads/writes; list needs the base dir.
        if ($path === '' || $path === '.') {
            $baseReal = realpath($this->basePath);
            $fullPath = $baseReal !== false ? $baseReal : $this->basePath;
        } else {
            $fullPath = $this->resolveFullPath($path);
            if ($fullPath === null) {
                return [];
            }
        }
        if (!file_exists($fullPath) || !is_dir($fullPath)) {
            return [];
        }
        $files = scandir($fullPath);
        return array_filter($files, function($file) {
            return $file !== '.' && $file !== '..';
        });
    }
    
    public function exists($path) {
        $fullPath = $this->resolveFullPath((string) $path);
        if ($fullPath === null) {
            return false;
        }
        return file_exists($fullPath);
    }
    
    public function query($collection, $filters = [], $options = []) {
        require_once dirname(__DIR__) . '/entry_slug.php';
        if (!birkly_validate_content_slug((string) $collection)) {
            return [];
        }
        // For flat-file storage, we need to scan the collection directory
        $collectionPath = $this->basePath . '/collections/' . $collection . '/entries';
        if (!file_exists($collectionPath)) {
            return [];
        }
        
        $entries = [];
        $files = $this->list('collections/' . $collection . '/entries');
        
        foreach ($files as $file) {
            if (substr($file, -5) !== '.json') {
                continue;
            }
            
            $entryPath = 'collections/' . $collection . '/entries/' . $file;
            $entry = $this->read($entryPath);
            
            if ($entry === null) {
                continue;
            }
            
            // Apply filters
            $matches = true;
            foreach ($filters as $field => $filter) {
                $operator = '=';
                $value = $filter;
                
                // Support advanced filter format: ['operator' => '=', 'value' => value]
                if (is_array($filter) && isset($filter['operator']) && isset($filter['value'])) {
                    $operator = $filter['operator'];
                    $value = $filter['value'];
                }
                
                $fieldValue = $entry[$field] ?? null;
                
                switch ($operator) {
                    case '=':
                        $matches = ($fieldValue === $value);
                        break;
                    case '!=':
                        $matches = ($fieldValue !== $value);
                        break;
                    case '>':
                        $matches = ($fieldValue > $value);
                        break;
                    case '>=':
                        $matches = ($fieldValue >= $value);
                        break;
                    case '<':
                        $matches = ($fieldValue < $value);
                        break;
                    case '<=':
                        $matches = ($fieldValue <= $value);
                        break;
                    case 'contains':
                        $matches = (is_string($fieldValue) && strpos($fieldValue, $value) !== false);
                        break;
                    case 'in':
                        $matches = (is_array($value) && in_array($fieldValue, $value));
                        break;
                    default:
                        $matches = ($fieldValue === $value);
                }
                
                if (!$matches) {
                    break;
                }
            }
            
            if ($matches) {
                $entries[] = $entry;
            }
        }
        
        // Apply sorting
        if (isset($options['sort'])) {
            $sortField = $options['sort'];
            $sortOrder = $options['order'] ?? 'asc';
            usort($entries, function($a, $b) use ($sortField, $sortOrder) {
                $aVal = $a[$sortField] ?? '';
                $bVal = $b[$sortField] ?? '';
                $result = $aVal <=> $bVal;
                return $sortOrder === 'desc' ? -$result : $result;
            });
        }
        
        // Apply pagination
        if (isset($options['offset'])) {
            $entries = array_slice($entries, $options['offset']);
        }
        if (isset($options['limit'])) {
            $entries = array_slice($entries, 0, $options['limit']);
        }
        
        return $entries;
    }
    
    /**
     * Transactions are not supported in flat-file storage
     * These methods are no-ops for backward compatibility
     */
    public function beginTransaction() {
        return true; // No-op for flat-file storage
    }
    
    public function commit() {
        return true; // No-op for flat-file storage
    }
    
    public function rollback() {
        return true; // No-op for flat-file storage
    }
    
    public function getDriverName() {
        return 'flatfile';
    }
    
    public function getMetadata() {
        return [
            'driver' => 'flatfile',
            'version' => '1.0.0',
            'capabilities' => [
                'transactions' => false,
                'queries' => true,
                'indexing' => false
            ],
            'base_path' => $this->basePath
        ];
    }
}

// Backward compatibility: Create alias for old Storage class name
if (!class_exists('Storage')) {
    class Storage extends FlatFileStorage {
        // This maintains backward compatibility with existing code
    }
}
