<?php
declare(strict_types=1);

/**
 * Plugin Name:       OppAlerts Link Building Tools
 * Plugin URI:        https://github.com/OppAlerts/wordpress-plugin
 * Description:       OppAlerts is link building tools for AI search visibility and SEO. Monitor PageRank history, new backlinks, unlinked brand mentions, link prospects, and competitor link gaps right in WordPress.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            OppAlerts
 * Author URI:        https://oppalerts.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       oppalerts-link-building-tools
 */

defined('ABSPATH') || exit;

define('OPPALERTS_VERSION', '0.1.0');
define('OPPALERTS_PLUGIN_FILE', __FILE__);
define('OPPALERTS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('OPPALERTS_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once OPPALERTS_PLUGIN_DIR . 'includes/Store.php';
require_once OPPALERTS_PLUGIN_DIR . 'includes/ApiClient.php';
require_once OPPALERTS_PLUGIN_DIR . 'includes/Sync.php';
require_once OPPALERTS_PLUGIN_DIR . 'includes/Admin.php';

//------------------------------------------------------------------------------
function oppalerts_activate(): void
{
	$store = new OppAlerts_Store();
	$store->CreateTable();

	$sync = new OppAlerts_Sync($store, new OppAlerts_ApiClient($store));
	$sync->EnsureSchedule();
}

//------------------------------------------------------------------------------
function oppalerts_deactivate(): void
{
	$sync = new OppAlerts_Sync(
		new OppAlerts_Store(),
		new OppAlerts_ApiClient(new OppAlerts_Store())
	);
	$sync->ClearSchedule();
}

register_activation_hook(__FILE__, 'oppalerts_activate');
register_deactivation_hook(__FILE__, 'oppalerts_deactivate');

//------------------------------------------------------------------------------
function oppalerts_boot(): void
{
	$store  = new OppAlerts_Store();
	$client = new OppAlerts_ApiClient($store);
	$sync   = new OppAlerts_Sync($store, $client);

	$sync->RegisterCron();

	if (is_admin()) {
		$admin = new OppAlerts_Admin($store, $client, $sync);
		$admin->Register();
	}
}

add_action('plugins_loaded', 'oppalerts_boot');

