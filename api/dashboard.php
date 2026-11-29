<?php
// api/dashboard.php - Dashboard statistics API

// CRITICAL: Suppress ALL errors and warnings FIRST, before anything else
// Use 0 to completely suppress all error output
error_reporting(0);
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');

// CRITICAL: Start output buffering IMMEDIATELY to catch any stray output
ob_start();

require_once __DIR__ . '/../core/birkly_paths.php';

// Helper function for directory size (define early)
if (!function_exists('getDirectorySize')) {
    function getDirectorySize($directory) {
        $size = 0;
        if (!is_dir($directory)) {
            return 0;
        }
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                }
            }
        } catch (Exception $e) {
            error_log("Error calculating directory size: " . $e->getMessage());
            return 0;
        }
        return $size;
    }
}

// Suppress errors again after includes (in case included files changed settings)
error_reporting(0);
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

// Wrap includes in try-catch to prevent fatal errors from breaking JSON
// Use @ to suppress any warnings during require
try {
    // Clear any output that might have been generated
    if (ob_get_level() > 0) {
        ob_clean();
    }
    
    @require_once __DIR__ . '/../core/plugins.php';
    
    // Clear output again after each include
    if (ob_get_level() > 0) {
        ob_clean();
    }
    
    @require_once 'auth.php';
    
    // Clear output again
    if (ob_get_level() > 0) {
        ob_clean();
    }
    
    @require_once 'validate.php';
    
    // Final clear
    if (ob_get_level() > 0) {
        ob_clean();
    }
    
    @require_once __DIR__ . '/../core/csrf.php';
} catch (Throwable $e) {
    // Suppress any output from included files
    if (ob_get_level() > 0) {
        ob_clean();
    }
    error_log("Error loading dashboard dependencies: " . $e->getMessage());
    if (ob_get_level() > 0) {
        ob_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => 'error',
        'message' => 'Failed to load dashboard dependencies'
    ]);
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    exit;
}

// Suppress errors one more time after all includes
error_reporting(0);
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

// Clear any output before setting headers
if (ob_get_level() > 0) {
    ob_clean();
}

// Set headers before authentication check
if (!headers_sent()) {
    header('Content-Type: application/json');
    http_response_code(200);
}

// Check authentication - requireAuth exits on failure, so we just call it
// If it fails, it will exit with 401/403, so we only get here if auth succeeds
requireAuth('view_dashboard');

$rawInput = file_get_contents('php://input');
$input = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : [];
if (!is_array($input)) {
    $input = [];
}

$action = trim((string) ($_GET['action'] ?? $input['action'] ?? ''));

// Start performance tracking
$startTime = microtime(true);

if ($action === 'pending_review') {
    try {
        require_once __DIR__ . '/../core/dashboard_widgets.php';
        $limit = intval($_GET['limit'] ?? 12);
        $assignedTo = trim((string) ($_GET['assigned_to'] ?? 'all'));
        $currentUserId = (string) ($_SESSION['user']['id'] ?? '');
        $entries = birkly_collect_pending_review_entries($limit, $assignedTo, $currentUserId);

        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'entries' => $entries,
                'total' => count($entries),
            ],
        ]);
        ob_end_flush();
        exit;
    } catch (Exception $e) {
        error_log('Error in dashboard pending_review: ' . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'entries' => [],
                'total' => 0,
            ],
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'layout') {
    try {
        require_once __DIR__ . '/../core/dashboard_widgets.php';
        $widgets = birkly_merge_dashboard_widgets([]);
        $widgets = birkly_filter_dashboard_widgets_for_user($widgets);
        $widgetIds = array_column($widgets, 'id');
        $userId = (string) ($_SESSION['user']['id'] ?? '');
        $layout = birkly_load_user_dashboard_layout($userId, $widgetIds, (string) ($_SESSION['user']['email'] ?? ''));

        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'layout' => $layout,
            ],
        ]);
        ob_end_flush();
        exit;
    } catch (Exception $e) {
        error_log('Error in dashboard layout: ' . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to load dashboard layout',
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'save_layout') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        ob_clean();
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        ob_end_flush();
        exit;
    }

    $csrf = (string) ($input['_csrf'] ?? '');
    if (!validate_csrf_token($csrf)) {
        ob_clean();
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        ob_end_flush();
        exit;
    }

    try {
        require_once __DIR__ . '/../core/dashboard_widgets.php';
        $widgets = birkly_merge_dashboard_widgets([]);
        $widgets = birkly_filter_dashboard_widgets_for_user($widgets);
        $widgetIds = array_column($widgets, 'id');
        $userId = (string) ($_SESSION['user']['id'] ?? '');
        $layoutInput = $input['layout'] ?? null;

        if ($layoutInput === null && isset($input['reset']) && $input['reset'] === true) {
            $layoutInput = birkly_default_dashboard_layout();
        }

        if (!is_array($layoutInput)) {
            ob_clean();
            echo json_encode(['status' => 'error', 'message' => 'Invalid layout format']);
            ob_end_flush();
            exit;
        }

        $saved = birkly_save_user_dashboard_layout($userId, $layoutInput, $widgetIds, (string) ($_SESSION['user']['email'] ?? ''));
        $layout = birkly_load_user_dashboard_layout($userId, $widgetIds, (string) ($_SESSION['user']['email'] ?? ''));

        ob_clean();
        echo json_encode([
            'status' => $saved ? 'ok' : 'error',
            'message' => $saved ? 'Dashboard layout saved' : 'Failed to save dashboard layout',
            'data' => [
                'layout' => $layout,
            ],
        ]);
        ob_end_flush();
        exit;
    } catch (Exception $e) {
        error_log('Error in dashboard save_layout: ' . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to save dashboard layout',
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'metrics') {
    try {
        require_once __DIR__ . '/../core/dashboard_metrics.php';
        $bar = birkly_dashboard_metrics(is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : []);
        ob_clean();
        echo json_encode(['status' => 'ok', 'data' => $bar]);
    } catch (Throwable $e) {
        error_log('Error in dashboard metrics: ' . $e->getMessage());
        ob_clean();
        echo json_encode(['status' => 'error', 'message' => 'Failed to load metrics']);
    }
    ob_end_flush();
    exit;
}

if ($action === 'save_metrics') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        ob_clean();
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        ob_end_flush();
        exit;
    }
    if (!validate_csrf_token((string) ($input['_csrf'] ?? ''))) {
        ob_clean();
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        ob_end_flush();
        exit;
    }
    try {
        require_once __DIR__ . '/../core/dashboard_metrics.php';
        $user = is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : [];
        $availableIds = array_column(birkly_dashboard_metrics($user)['available'], 'id');
        $pins = is_array($input['pinned'] ?? null) ? $input['pinned'] : [];
        $saved = birkly_save_dashboard_metric_pins($user, $pins, $availableIds);
        $bar = birkly_dashboard_metrics(is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : []);
        ob_clean();
        echo json_encode(['status' => $saved ? 'ok' : 'error', 'data' => $bar]);
    } catch (Throwable $e) {
        error_log('Error in dashboard save_metrics: ' . $e->getMessage());
        ob_clean();
        echo json_encode(['status' => 'error', 'message' => 'Failed to save metrics']);
    }
    ob_end_flush();
    exit;
}

if ($action === 'stats') {
    try {
        require_once __DIR__ . '/../core/dashboard_metrics.php';
        $stats = birkly_dashboard_content_stats();

        // Collect additional stats from plugins
    $active_plugins = get_active_plugins();
    foreach ($active_plugins as $plugin_id => $plugin) {
        if (isset($plugin['dashboard_stats_callback'])) {
            $plugin_stats = call_user_func($plugin['dashboard_stats_callback']);
            if (is_array($plugin_stats)) {
                $stats = array_merge($stats, $plugin_stats);
            }
        }
    }
    
    ob_clean();
    echo json_encode([
        'status' => 'ok',
        'data' => [
            'stats' => $stats
        ]
    ]);
    ob_end_flush();
    exit;
    } catch (Exception $e) {
        error_log("Error collecting dashboard stats: " . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'stats' => [
                    'collections' => 0,
                    'total_entries' => 0,
                    'published' => 0,
                    'drafts' => 0
                ]
            ]
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'activity') {
    try {
        $limit = intval($_GET['limit'] ?? 20);
        $filter = $_GET['filter'] ?? 'all';

        require_once __DIR__ . '/../core/activity_format.php';
        $activity = birkly_activity_read_security_log($limit, 0, $filter, 'all');

        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'activity' => $activity,
                'total' => count($activity),
            ],
        ]);
        ob_end_flush();
        exit;
    } catch (Exception $e) {
        error_log("Error in dashboard activity: " . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'activity' => [],
                'total' => 0
            ]
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'notifications') {
    try {
        $notifications = [];
        
        // Check for pending AI approvals
        $approvalsDir = __DIR__ . '/../data/ai_approvals';
        if (is_dir($approvalsDir)) {
            $approvalFiles = glob($approvalsDir . '/*.json');
            if ($approvalFiles !== false) {
                $pendingCount = 0;
                foreach ($approvalFiles as $file) {
                    $approval = json_decode(file_get_contents($file), true);
                    if ($approval && ($approval['status'] ?? '') === 'pending') {
                        $pendingCount++;
                    }
                }
                if ($pendingCount > 0) {
                    $notifications[] = [
                        'id' => 'ai_approvals',
                        'type' => 'info',
                        'title' => 'Pending AI approvals',
                        'message' => "You have {$pendingCount} pending AI action" . ($pendingCount > 1 ? 's' : '') . " requiring approval",
                        'link' => birkly_admin_url('settings', ['tab' => 'ai_approvals']),
                        'icon' => '🤖',
                        'priority' => 'medium'
                    ];
                }
            }
        }
        
        // Check for system errors
        $errorLog = __DIR__ . '/../logs/php_errors.log';
        if (file_exists($errorLog)) {
            $errorLines = file($errorLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($errorLines !== false) {
                $recentErrors = array_slice($errorLines, -10);
                $errorCount = 0;
                foreach ($recentErrors as $line) {
                    if (stripos($line, 'error') !== false || stripos($line, 'fatal') !== false) {
                        $errorCount++;
                    }
                }
                if ($errorCount > 0) {
                    $notifications[] = [
                        'id' => 'system_errors',
                        'type' => 'warning',
                        'title' => 'System errors detected',
                        'message' => "{$errorCount} recent error" . ($errorCount > 1 ? 's' : '') . " found in logs",
                        'link' => birkly_admin_url('settings', ['tab' => 'logs']),
                        'icon' => '⚠️',
                        'priority' => 'high'
                    ];
                }
            }
        }
        
        // Check storage usage
        $mediaDir = __DIR__ . '/../media';
        if (is_dir($mediaDir) && function_exists('getDirectorySize')) {
            $storageUsed = getDirectorySize($mediaDir);
            $storageUsedMB = round($storageUsed / 1024 / 1024, 2);
            
            // Warn if storage is getting high (over 500MB)
            if ($storageUsedMB > 500) {
                $notifications[] = [
                    'id' => 'storage_warning',
                    'type' => 'warning',
                    'title' => 'High storage usage',
                    'message' => "Media storage is using {$storageUsedMB}MB. Consider cleaning up unused files.",
                    'link' => birkly_admin_url('media'),
                    'icon' => '💾',
                    'priority' => 'low'
                ];
            }
        }
        
        // Check for updates (if update system exists)
        // This could be expanded later
        
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'notifications' => $notifications,
                'count' => count($notifications)
            ]
        ]);
        ob_end_flush();
        exit;
    } catch (Exception $e) {
        error_log("Error in dashboard notifications: " . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'notifications' => [],
                'count' => 0
            ]
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'performance') {
    try {
        $performance = [];
        
        // Calculate API response time
        $responseTime = (microtime(true) - $startTime) * 1000; // Convert to milliseconds
    
    // Get cache stats
    $cacheDir = __DIR__ . '/../cache';
    $cacheStats = [
        'enabled' => is_dir($cacheDir),
        'size' => 0,
        'files' => 0
    ];
    
    if (is_dir($cacheDir)) {
        try {
            $cacheStats['size'] = getDirectorySize($cacheDir);
            $cacheFiles = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($cacheDir, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($cacheFiles as $file) {
                if ($file->isFile()) {
                    $cacheStats['files']++;
                }
            }
        } catch (Exception $e) {
            error_log("Error reading cache directory: " . $e->getMessage());
        }
    }
    
    // Get media stats
    $mediaDir = __DIR__ . '/../media';
    $mediaStats = [
        'count' => 0,
        'size' => 0
    ];
    
    if (is_dir($mediaDir)) {
        try {
            $mediaStats['size'] = getDirectorySize($mediaDir);
        $metadataFile = $mediaDir . '/.metadata.json';
        if (file_exists($metadataFile)) {
            $metadata = json_decode(file_get_contents($metadataFile), true);
            $mediaStats['count'] = is_array($metadata) ? count($metadata) : 0;
        } else {
            // Fallback: count files
            $mediaFiles = glob($mediaDir . '/*.{jpg,jpeg,png,gif,pdf,svg,mp4,webm}', GLOB_BRACE);
            $mediaStats['count'] = $mediaFiles !== false ? count($mediaFiles) : 0;
        }
        } catch (Exception $e) {
            error_log("Error reading media directory: " . $e->getMessage());
        }
    }
    
    // Get database size (if SQLite)
    $dbPath = __DIR__ . '/../database/birkly.db';
    $dbSize = 0;
    if (file_exists($dbPath)) {
        $dbSize = filesize($dbPath);
    }
    
    // Get PHP memory usage
    $memoryUsage = memory_get_usage(true);
    $memoryPeak = memory_get_peak_usage(true);
    
    $performance = [
        'api_response_time' => round($responseTime, 2),
        'cache' => [
            'enabled' => $cacheStats['enabled'],
            'size_mb' => round($cacheStats['size'] / 1024 / 1024, 2),
            'files' => $cacheStats['files']
        ],
        'media' => [
            'count' => $mediaStats['count'],
            'size_mb' => round($mediaStats['size'] / 1024 / 1024, 2)
        ],
        'database' => [
            'size_mb' => round($dbSize / 1024 / 1024, 2),
            'exists' => file_exists($dbPath)
        ],
        'memory' => [
            'current_mb' => round($memoryUsage / 1024 / 1024, 2),
            'peak_mb' => round($memoryPeak / 1024 / 1024, 2)
        ],
        'timestamp' => date('c')
    ];
    
    ob_clean();
    echo json_encode([
        'status' => 'ok',
        'data' => $performance
    ]);
    ob_end_flush();
    exit;
    } catch (Exception $e) {
        error_log("Error in dashboard performance: " . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'api_response_time' => 0,
                'cache' => ['enabled' => false, 'size_mb' => 0, 'files' => 0],
                'media' => ['count' => 0, 'size_mb' => 0],
                'database' => ['size_mb' => 0, 'exists' => false],
                'memory' => ['current_mb' => 0, 'peak_mb' => 0],
                'timestamp' => date('c')
            ]
        ]);
        ob_end_flush();
        exit;
    }
}

if ($action === 'analytics') {
    // Clear ALL output buffers first
    while (ob_get_level() > 0) {
        ob_end_clean();
        }
    ob_start();
    
    // Set response code and headers immediately - before any output
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json');
        }
    
    // Clear output buffer again after setting headers
    ob_clean();
    
    // Default empty response
    $response = [
        'status' => 'ok',
        'data' => [
            'total_page_views' => 0,
            'total_visitors' => 0,
            'websites' => [],
            'tracking_count' => 0,
            'has_domains' => false,
            'has_analytics' => false,
            'analytics_preset' => 'off',
            'analytics_collecting' => false,
            'analytics_consent_required' => false,
            'insights' => [
                'entrance_pages' => [],
                'exit_pages' => [],
                'devices' => [],
                'countries' => [],
                'browsers' => [],
                'traffic_sources' => [],
            ],
        ]
    ];

    if (is_file(__DIR__ . '/../core/analytics_presets.php')) {
        require_once __DIR__ . '/../core/analytics_presets.php';
        $response['data']['analytics_preset'] = (string) (birkly_analytics_active_preset()['id'] ?? 'off');
        $response['data']['analytics_collecting'] = birkly_analytics_collecting();
        $response['data']['analytics_consent_required'] = birkly_analytics_consent_required();
    }
    if (is_file(__DIR__ . '/../core/analytics_config.php')) {
        require_once __DIR__ . '/../core/analytics_config.php';
        $trackingIds = birkly_analytics_load_tracking_ids();
        $enabledIds = 0;
        foreach ($trackingIds as $row) {
            if (is_array($row) && !empty($row['enabled'])) {
                $enabledIds++;
            }
        }
        if ($enabledIds > 0) {
            $response['data']['has_analytics'] = true;
            $response['data']['has_domains'] = true;
            $response['data']['tracking_count'] = max((int) $response['data']['tracking_count'], $enabledIds);
        }
    }
    
    // Check if files exist
    $analyticsFile = __DIR__ . '/analytics.php';
    $domainAuthFile = __DIR__ . '/domain_auth.php';
    
    if (file_exists($analyticsFile) && file_exists($domainAuthFile)) {
        // Set a flag to prevent analytics.php from executing its default response
        // when included (it checks for direct execution)
        $GLOBALS['__HARU_INTERNAL_CALL'] = true;
        
        // Use output buffering to prevent analytics.php from outputting anything
        // analytics.php has code at the bottom that executes when included
        ob_start();
        @require_once $analyticsFile;
        $output = ob_get_clean(); // Get and discard any output from analytics.php
        
        // Now require domain_auth.php
        ob_start();
        @require_once $domainAuthFile;
        ob_end_clean(); // Discard any output from domain_auth.php
        
        // Clear any remaining output
        if (ob_get_level() > 0) {
            ob_clean();
        }
        
        // Unset the flag
        unset($GLOBALS['__HARU_INTERNAL_CALL']);
        
        if (function_exists('getAnalyticsData') && class_exists('DomainAuth')) {
            try {
                require_once __DIR__ . '/../core/analytics_enrich.php';
                require_once __DIR__ . '/../core/analytics_config.php';
                birkly_analytics_purge_expired();

                $range = strtolower(trim((string) ($_GET['range'] ?? '30')));
                if (!in_array($range, ['24h', '7', '30'], true)) {
                    $range = '30';
                }
                $endDate = date('Y-m-d');
                $now = time();
                $reportOptions = [];
                if ($range === '24h') {
                    $reportOptions['since_timestamp'] = $now - 86400;
                    $startDate = date('Y-m-d', $reportOptions['since_timestamp']);
                } elseif ($range === '7') {
                    $startDate = date('Y-m-d', strtotime('-7 days'));
                } else {
                    $startDate = date('Y-m-d', strtotime('-30 days'));
                }

                $combined = birkly_analytics_get_combined_report($startDate, $endDate, $reportOptions);
                $health = birkly_analytics_collection_health();

                $websites = [];
                foreach ($combined['domains'] ?? [] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $domain = (string) ($row['domain'] ?? $row['id'] ?? '');
                    $data = is_array($row['report'] ?? null) ? $row['report'] : [];
                    $websites[] = [
                        'name' => $domain,
                        'domain' => $domain,
                        'page_views' => $data['page_views'] ?? 0,
                        'visitors' => $data['unique_visitors'] ?? 0,
                        'top_pages' => array_slice($data['top_pages'] ?? [], 0, 5),
                        'entrance_pages' => array_slice($data['entrance_pages'] ?? [], 0, 5),
                        'exit_pages' => array_slice($data['exit_pages'] ?? [], 0, 5),
                        'devices' => array_slice($data['devices'] ?? [], 0, 5),
                        'countries' => array_slice($data['countries'] ?? [], 0, 5),
                        'browsers' => array_slice($data['browsers'] ?? [], 0, 5),
                        'traffic_sources' => array_slice($data['traffic_sources'] ?? [], 0, 5),
                    ];
                }

                $data = $combined;
                $mergedInsights = [
                    'entrance_pages' => array_slice($data['entrance_pages'] ?? [], 0, 5),
                    'exit_pages' => array_slice($data['exit_pages'] ?? [], 0, 5),
                    'devices' => array_slice($data['devices'] ?? [], 0, 5),
                    'countries' => array_slice($data['countries'] ?? [], 0, 5),
                    'browsers' => array_slice($data['browsers'] ?? [], 0, 5),
                    'traffic_sources' => array_slice($data['traffic_sources'] ?? [], 0, 5),
                ];

                $response['data']['total_page_views'] = $data['page_views'] ?? 0;
                $response['data']['total_visitors'] = $data['unique_visitors'] ?? 0;
                $response['data']['websites'] = $websites;
                $response['data']['analytics_range'] = $range;
                $response['data']['chart_granularity'] = $range === '24h' ? 'hour' : 'day';

                if ($range === '24h') {
                    $rawEvents = birkly_analytics_load_events_for_scope('all', $startDate, $endDate);
                    $rawEvents = birkly_analytics_filter_events_time_window($rawEvents, $now - 86400, $now);
                    $rawEvents = birkly_analytics_exclude_bot_events($rawEvents);
                    $response['data']['daily'] = birkly_analytics_hourly_series($rawEvents, $now - 86400, $now);

                    $prevRaw = birkly_analytics_load_events_for_scope(
                        'all',
                        date('Y-m-d', $now - 172800),
                        $endDate
                    );
                    $prevRaw = birkly_analytics_filter_events_time_window($prevRaw, $now - 172800, $now - 86400);
                    $prevRaw = birkly_analytics_exclude_bot_events($prevRaw);
                    $response['data']['daily_previous'] = birkly_analytics_hourly_series($prevRaw, $now - 172800, $now - 86400);
                } else {
                    $historyDays = $range === '7' ? 14 : 60;
                    $combinedDaily = birkly_analytics_get_combined_report(
                        date('Y-m-d', strtotime('-' . $historyDays . ' days')),
                        $endDate
                    );
                    $daily = [];
                    $dailySource = is_array($combinedDaily['daily_stats'] ?? null) ? $combinedDaily['daily_stats'] : [];
                    foreach ($dailySource as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $daily[] = [
                            'date' => (string) ($row['date'] ?? ''),
                            'views' => (int) ($row['views'] ?? 0),
                            'visitors' => (int) ($row['visitors'] ?? 0),
                            'interactions' => (int) ($row['interactions'] ?? 0),
                        ];
                    }
                    $response['data']['daily'] = array_slice($daily, -$historyDays);
                    $response['data']['daily_previous'] = [];
                }
                $response['data']['insights'] = $mergedInsights;
                $response['data']['tracking_count'] = count($combined['tracking_ids'] ?? []);
                $response['data']['has_domains'] = $response['data']['tracking_count'] > 0;
                $response['data']['has_analytics'] = $response['data']['tracking_count'] > 0;
                $response['data']['collection_health'] = $health;
            } catch (Throwable $e) {
                error_log("Error in analytics handler: " . $e->getMessage());
                // Use default empty response
            }
        }
    }
    
    // Always return valid JSON with 200 status
    echo json_encode($response);
        ob_end_flush();
        exit;
}

if ($action === 'widgets') {
    try {
        // Get widgets from plugins
        $widgets = [];
        $active_plugins = function_exists('get_active_plugins') ? get_active_plugins() : [];
    
    // Track which plugins we've already processed to avoid duplicates
    $processedPlugins = [];
    
    foreach ($active_plugins as $plugin_id => $plugin) {
        // Skip if we've already processed this plugin
        if (isset($processedPlugins[$plugin_id])) {
            continue;
        }
        
        // Check for dashboard_widgets_callback in plugin array first
        if (isset($plugin['dashboard_widgets_callback']) && is_callable($plugin['dashboard_widgets_callback'])) {
            $pluginWidgets = call_user_func($plugin['dashboard_widgets_callback']);
            if (is_array($pluginWidgets)) {
                foreach ($pluginWidgets as $widget) {
                    if (!is_array($widget)) {
                        continue;
                    }
                    $widget['plugin_id'] = $plugin_id;
                    $widgets[] = $widget;
                }
            }
            $processedPlugins[$plugin_id] = true;
        } else {
            // Also check global plugin registry if not found in plugin array
            global $birkly_plugins;
            if (isset($birkly_plugins[$plugin_id]['dashboard_widgets_callback'])
                && is_callable($birkly_plugins[$plugin_id]['dashboard_widgets_callback'])) {
                $pluginWidgets = call_user_func($birkly_plugins[$plugin_id]['dashboard_widgets_callback']);
                if (is_array($pluginWidgets)) {
                    foreach ($pluginWidgets as $widget) {
                        if (!is_array($widget)) {
                            continue;
                        }
                        $widget['plugin_id'] = $plugin_id;
                        $widgets[] = $widget;
                    }
                }
                $processedPlugins[$plugin_id] = true;
            }
        }
    }
    
    // Also check for widgets registered via hooks (but skip if already processed)
    global $haru_hooks;
    if (isset($haru_hooks['dashboard_widgets'])) {
        foreach ($haru_hooks['dashboard_widgets'] as $hook_data) {
            $hookPluginId = $hook_data['plugin_id'] ?? 'unknown';
            // Skip if this plugin was already processed
            if (isset($processedPlugins[$hookPluginId])) {
                continue;
            }
            $callback = $hook_data['callback'] ?? null;
            if (!is_callable($callback)) {
                continue;
            }
            $pluginWidgets = call_user_func($callback);
            if (is_array($pluginWidgets)) {
                foreach ($pluginWidgets as $widget) {
                    if (!is_array($widget)) {
                        continue;
                    }
                    $widget['plugin_id'] = $hookPluginId;
                    $widgets[] = $widget;
                }
            }
            $processedPlugins[$hookPluginId] = true;
        }
    }
    
    // Don't add analytics widget here - it has its own dedicated section at the top

    require_once __DIR__ . '/../core/dashboard_widgets.php';
    $widgets = birkly_merge_dashboard_widgets($widgets);
    $widgets = birkly_filter_dashboard_widgets_for_user($widgets);
    $widgetIds = array_column($widgets, 'id');
    $userId = (string) ($_SESSION['user']['id'] ?? '');
    $layout = birkly_load_user_dashboard_layout($userId, $widgetIds, (string) ($_SESSION['user']['email'] ?? ''));
    $widgets = birkly_apply_dashboard_layout($widgets, $layout);

        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'widgets' => $widgets,
                'layout' => $layout,
            ]
        ]);
        ob_end_flush();
        exit;
    } catch (Exception $e) {
        error_log("Error in dashboard widgets: " . $e->getMessage());
        ob_clean();
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'widgets' => []
            ]
        ]);
        ob_end_flush();
        exit;
    }
}

// Helper function to get directory size
function getDirectorySize($directory) {
    $size = 0;
    if (is_dir($directory)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $size += $file->getSize();
            }
        }
    }
    return $size;
}

// Default response - handle unknown actions gracefully
ob_clean();
http_response_code(200); // Return 200 even for invalid actions
echo json_encode([
    'status' => 'ok',
    'data' => null,
    'message' => 'Invalid or unsupported action'
]);
ob_end_flush();
exit; 