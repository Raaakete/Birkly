<?php
/**
 * Test double for sandbox api/webhooks.php — records triggerWebhook calls only.
 */
declare(strict_types=1);

if (!function_exists('triggerWebhook')) {
    function triggerWebhook($event, $data = [])
    {
        $logFile = getenv('BIRKLY_PSP_OBS_LOG') ?: '';
        if ($logFile === '') {
            return [];
        }
        $state = json_decode((string) @file_get_contents($logFile), true);
        if (!is_array($state)) {
            $state = ['hooks' => [], 'birkly_entry_saved' => [], 'enqueue' => [], 'webhooks' => []];
        }
        if (!isset($state['webhooks']) || !is_array($state['webhooks'])) {
            $state['webhooks'] = [];
        }
        $state['webhooks'][] = [
            'event' => (string) $event,
            'data' => $data,
        ];
        file_put_contents($logFile, json_encode($state));

        return [];
    }
}