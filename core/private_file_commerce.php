<?php

declare(strict_types=1);

/**
 * In-process private file streaming for trusted plugins (e.g. Commerce digital delivery).
 */

require_once __DIR__ . '/private_file_storage.php';
require_once __DIR__ . '/private_file_serve.php';
require_once __DIR__ . '/plugins/capabilities.php';

const BIRKLY_PRIVATE_FILE_COMMERCE_CAPABILITY = 'stream_private_files_for_orders';

/**
 * Stream a private file for an order-fulfillment context. Fails closed (404) when denied.
 *
 * The plugin_id in $context is trusted (in-process callers only). Capability checks guard
 * mis-wiring and mistakes between co-installed plugins, not a security boundary against hostile code.
 *
 * @param array{plugin_id?: string, order_id?: string, line_id?: string, customer_email?: string, source?: string} $context
 */
function birkly_private_file_stream_for_context(string $fileId, array $context = []): void
{
    $pluginId = trim((string) ($context['plugin_id'] ?? ''));
    if ($pluginId === '' || !birkly_validate_private_file_id($fileId)) {
        birkly_private_file_send_not_found();
        return;
    }

    global $birkly_plugins;
    if (!isset($birkly_plugins[$pluginId]) || empty($birkly_plugins[$pluginId]['active'])) {
        birkly_private_file_send_not_found();
        return;
    }

    if (!has_plugin_capability($pluginId, BIRKLY_PRIVATE_FILE_COMMERCE_CAPABILITY)) {
        birkly_private_file_send_not_found();
        return;
    }

    $blob = birkly_private_file_resolve_blob($fileId);
    if ($blob === null) {
        birkly_private_file_send_not_found();
        return;
    }

    birkly_private_file_stream_response_with_range(
        $blob['path'],
        $blob['mime'],
        $blob['filename']
    );
}