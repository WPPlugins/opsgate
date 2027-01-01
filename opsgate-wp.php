<?php
/**
 * Plugin Name: OpsGate
 * Plugin URI: https://opsgate.ca/plugin
 * Description: WordPress Operational Intelligence. Check this site from the outside, or connect it to OpsGate to see known vulnerabilities, pending updates and what needs attention first.
 * Version: 0.10.10
 * Author: OpsGate
 * Author URI: https://opsgate.ca
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: opsgate
 *
 * @package OpsGate
 */

// WordPress.org is the sole update authority: this plugin contains no updater of its own.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OPSGATE_VERSION', '0.10.10' );
define( 'OPSGATE_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-opsgate-client.php';
require_once __DIR__ . '/includes/class-opsgate-rest.php';

OpsGate_REST::init();

if ( ! get_option( 'opsgate_old_export_removed' ) ) { // at the first visit of anybody after an update, also an automatic one
	require_once __DIR__ . '/includes/class-opsgate-admin.php';
	add_action( 'init', array( 'OpsGate_Admin', 'remove_old_export' ) );
}

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-opsgate-view.php';
	require_once __DIR__ . '/includes/class-opsgate-admin.php';
	OpsGate_Admin::init();
}

/*
 * Activation contacts nobody and schedules nothing. Deactivation clears the one scheduled hook that
 * versions before 0.10.10 could leave behind. Deleting the plugin runs uninstall.php.
 */
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'opsgate_scheduled_tick' );
	}
);
