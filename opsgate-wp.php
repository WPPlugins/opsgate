<?php
/**
 * Plugin Name: OpsGate
 * Description: OpsGate connects WordPress sites to the OpsGate platform for evidence-backed site triage, reports, alerts, and operational visibility.
 * Version: 0.10.9
 * Author: OpsGate
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: opsgate
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'OPSGATE_VERSION' ) ) {
    define( 'OPSGATE_VERSION', '0.10.9' );
}

if ( ! defined( 'OPSGATE_PLUGIN_FILE' ) ) {
    define( 'OPSGATE_PLUGIN_FILE', __FILE__ );
}

if ( ! defined( 'OPSGATE_PLUGIN_BASENAME' ) ) {
    define( 'OPSGATE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}

// Option keys for structured settings.
define( 'OPSGATE_OPTION_SERVICES',  'opsgate_services' );
define( 'OPSGATE_OPTION_SCHEDULES', 'opsgate_schedules' );
define( 'OPSGATE_OPTION_CONNECTOR_PAIRING_TOKEN', 'opsgate_connector_pairing_token' );
define( 'OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL', 'opsgate_connector_site_credential' );
define( 'OPSGATE_OPTION_SITE_ID', 'opsgate_active_site_id' );
define( 'OPSGATE_OPTION_ACCOUNT_ID', 'opsgate_account_id' );

function opsgate_connector_secret_key() {
    $salt = wp_salt( 'auth' );
    return is_string( $salt ) ? hash( 'sha256', $salt, true ) : '';
}

function opsgate_encrypt_connector_secret( $secret ) {
    $secret = is_string( $secret ) ? trim( $secret ) : '';
    if ( '' === $secret ) {
        return '';
    }
    if ( ! function_exists( 'openssl_encrypt' ) ) {
        return base64_encode( $secret );
    }
    $key = opsgate_connector_secret_key();
    if ( '' === $key ) {
        return '';
    }
    $iv = random_bytes( 16 );
    $ciphertext = openssl_encrypt( $secret, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
    if ( false === $ciphertext ) {
        return '';
    }
    return base64_encode( $iv . $ciphertext );
}

function opsgate_decrypt_connector_secret( $encoded ) {
    $encoded = is_string( $encoded ) ? trim( $encoded ) : '';
    if ( '' === $encoded ) {
        return '';
    }
    $decoded = base64_decode( $encoded, true );
    if ( false === $decoded ) {
        return '';
    }
    if ( ! function_exists( 'openssl_decrypt' ) ) {
        return is_string( $decoded ) ? $decoded : '';
    }
    $key = opsgate_connector_secret_key();
    if ( '' === $key || ! is_string( $decoded ) || strlen( $decoded ) < 17 ) {
        return '';
    }
    $iv = substr( $decoded, 0, 16 );
    $ciphertext = substr( $decoded, 16 );
    $secret = openssl_decrypt( $ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
    return is_string( $secret ) ? trim( $secret ) : '';
}

/**
 * Default service settings (per-service, per-plan).
 *
 * Keep this in sync with docs/services.md and docs/settings-architecture.md.
 */
function opsgate_default_services_settings() {
    return [
        'wordpress_security_audit' => [
            'enabled'       => false,
            'plan'          => 'free',
            'last_scan_id'  => null,
            'last_scan_at'  => null,
            'last_output'   => [
                'json' => null,
                'csv'  => null,
                'pdf'  => null,
            ],
        ],
    ];
}

/**
 * Default schedule settings (per-service).
 *
 * Keep this in sync with docs/settings-architecture.md.
 */
function opsgate_default_schedules_settings() {
    return [
        'wordpress_security_audit' => [
            'mode'         => 'off',   // off|daily|weekly|monthly
            'time'         => '02:00', // HH:MM in site timezone
            'dow'          => null,    // 0-6 (for weekly)
            'dom'          => null,    // 1-31 (for monthly)
            'last_run_at'  => null,
            'last_scan_id' => null,
        ],
    ];
}

/**
 * Get merged service settings: defaults + stored.
 *
 * @return array
 */
function opsgate_get_services_settings() {
    $defaults = opsgate_default_services_settings();
    $stored   = get_option( OPSGATE_OPTION_SERVICES, [] );

    if ( ! is_array( $stored ) ) {
        $stored = [];
    }

    // Merge shallow: stored overrides defaults per service key.
    return array_merge( $defaults, $stored );
}

/**
 * Persist service settings.
 *
 * @param array $value
 * @return void
 */
function opsgate_update_services_settings( $value ) {
    if ( ! is_array( $value ) ) {
        return;
    }
    update_option( OPSGATE_OPTION_SERVICES, $value );
}

/**
 * Get merged schedule settings: defaults + stored.
 *
 * @return array
 */
function opsgate_get_schedules_settings() {
    $defaults = opsgate_default_schedules_settings();
    $stored   = get_option( OPSGATE_OPTION_SCHEDULES, [] );

    if ( ! is_array( $stored ) ) {
        $stored = [];
    }

    return array_merge( $defaults, $stored );
}

/**
 * Persist schedule settings.
 *
 * @param array $value
 * @return void
 */
function opsgate_update_schedules_settings( $value ) {
    if ( ! is_array( $value ) ) {
        return;
    }
    update_option( OPSGATE_OPTION_SCHEDULES, $value );
}

// === MCP integration constants and helpers ==================================

// The inbound-token option, its constant, and the opsgate_get_api_token()
// resolver were removed with the last of the token UI. A real customer site
// authenticates with its own per-site credential (X-OpsGate-Site-Credential),
// issued at pairing — never with a shared token pasted by the user.

// WordPress.org is the sole update authority for this plugin. It ships no third-party
// update library and contacts no external server for release metadata, per Guideline 3.

// Load classes.
require_once __DIR__ . '/includes/class-opsgate-admin-assets.php';
require_once __DIR__ . '/includes/class-opsgate-admin-request-input.php';
require_once __DIR__ . '/includes/class-opsgate-admin-notices.php';
require_once __DIR__ . '/includes/class-opsgate-admin.php';
require_once __DIR__ . '/includes/class-opsgate-rest.php';
require_once __DIR__ . '/includes/class-opsgate-logger.php';

/**
 * Activation: seed base options (but do not overwrite existing installs).
 */
register_activation_hook(
    __FILE__,
    function () {
        // Existing telemetry + badges.
        if ( get_option( 'opsgate_last_scan', null ) === null ) {
            add_option( 'opsgate_last_scan', '' );
        }
        // opsgate_last_backup seed removed with the local backup feature.
        if ( get_option( 'opsgate_ssl_days_remaining', null ) === null ) {
            add_option( 'opsgate_ssl_days_remaining', '' );
        }
        if ( get_option( 'opsgate_telemetry_enabled', null ) === null ) {
            add_option( 'opsgate_telemetry_enabled', '0' );
        }
        if ( get_option( 'opsgate_telemetry_counts', null ) === null ) {
            add_option(
                'opsgate_telemetry_counts',
                [
                    'scans_triggered'   => 0,
                    'reports_generated' => 0,
                    'applies_executed'  => 0,
                ]
            );
        }
        // New structured settings (only seed if not present).
        if ( get_option( OPSGATE_OPTION_SERVICES, null ) === null ) {
            add_option( OPSGATE_OPTION_SERVICES, opsgate_default_services_settings() );
        }
        if ( get_option( OPSGATE_OPTION_SCHEDULES, null ) === null ) {
            add_option( OPSGATE_OPTION_SCHEDULES, opsgate_default_schedules_settings() );
        }
        if ( get_option( OPSGATE_OPTION_CONNECTOR_PAIRING_TOKEN, null ) === null ) {
            add_option( OPSGATE_OPTION_CONNECTOR_PAIRING_TOKEN, '' );
        }
        if ( get_option( OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, null ) === null ) {
            add_option( OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, '' );
        }

	// Day 19.4 (Option B): Scheduling is available but OFF by default.
	// WP.org compliance: do not schedule background jobs automatically.
	// When the admin explicitly enables scheduling, the Schedules screen will provision cron safely.
    }
);

register_deactivation_hook(
    __FILE__,
    function () {
        $hook = 'opsgate_scheduled_tick';
        wp_clear_scheduled_hook( $hook );
    }
);

/**
 * Bootstrap plugin on load.
 */
add_action(
    'plugins_loaded',
    function () {
        // Translations: WordPress.org auto-loads them for directory-hosted plugins
        // since WP 4.6, so load_plugin_textdomain() is not needed and Plugin Check
        // flags it as discouraged. Removed per the WordPress.org review.
        OpsGate_Logger::init();
        OpsGate_Admin::init();
        OpsGate_REST::init();
    }
);
