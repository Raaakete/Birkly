<?php
/**
 * Test double for api/webhooks.php — records triggerWebhook calls only.
 */
declare(strict_types=1);

if (!function_exists('triggerWebhook')) {
    function triggerWebhook($event, $data = [])
    {
        if (!isset($GLOBALS['__esp_webhook_log']) || !is_array($GLOBALS['__esp_webhook_log'])) {
            $GLOBALS['__esp_webhook_log'] = [];
        }
        $GLOBALS['__esp_webhook_log'][] = [
            'event' => (string) $event,
            'data' => $data,
        ];

        return [];
    }
}