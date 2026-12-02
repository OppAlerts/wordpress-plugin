<?php
declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/Store.php';

$oppalerts_store = new OppAlerts_Store();
$oppalerts_store->DropTable();

wp_clear_scheduled_hook('oppalerts_cron_sync');

