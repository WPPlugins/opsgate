<?php
/**
 * OpsGate uninstall cleanup (14-J / G2-02).
 *
 * Deactivation leaves all opsgate_* options in wp_options — including the connector
 * site credential, the inbound token, the license JSON, and third-party provider
 * secrets (Stripe/Twilio/Telegram/AWS keys). That is both a WordPress.org
 * submission-guideline gap and a privacy-hygiene gap: a stale connector credential
 * must not survive a real uninstall.
 *
 * This file runs ONLY on a real uninstall (WordPress loads uninstall.php when the
 * plugin is deleted). It removes every opsgate_* option and the plugin's transients,
 * on single-site and every site of a multisite network. It does NOT change
 * deactivation behavior.
 */

// Guard: only ever run in the real WordPress uninstall context.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/**
 * Remove every opsgate_* option + plugin transients for the CURRENT site.
 *
 * Uses a prefix wipe so no option key is missed (the plugin writes ~48 distinct
 * opsgate_* keys, some dynamically named), plus an explicit pass over the known
 * sensitive option constants as defense-in-depth, plus the transient rows
 * (stored as _transient_opsgate_* / _transient_timeout_opsgate_*).
 */
function opsgate_uninstall_cleanup_current_site() {
    global $wpdb;

    // 1) All options whose name starts with 'opsgate_'. LIKE wildcards in the value
    //    are escaped so '_' is a literal underscore, not a single-char match.
    $like = $wpdb->esc_like( 'opsgate_' ) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; prepared, must hit DB directly, cannot be cached.
    $wpdb->query(
        $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
    );

    // 2) Transients the plugin sets (option rows are _transient_<key> and
    //    _transient_timeout_<key>). Covers opsgate_err_relay_* and
    //    opsgate_audit_run_token_*.
    $transient_like         = $wpdb->esc_like( '_transient_opsgate_' ) . '%';
    $transient_timeout_like = $wpdb->esc_like( '_transient_timeout_opsgate_' ) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; prepared, must hit DB directly, cannot be cached.
    $wpdb->query(
        $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $transient_like )
    );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; prepared, must hit DB directly, cannot be cached.
    $wpdb->query(
        $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $transient_timeout_like )
    );

    // 3) Defense-in-depth: explicitly delete the known sensitive keys by name, in case
    //    any were stored outside the opsgate_ prefix convention in a future change.
    $explicit = array(
        'opsgate_connector_site_credential',
        'opsgate_connector_pairing_token',
        // The plugin no longer reads, writes, or renders this option (its UI, save
        // handler, and resolver were removed). It is KEPT here deliberately: sites
        // that ran an earlier version still carry the row, and uninstall must clean
        // it up. Removing this line would strand it in their DB forever.
        'opsgate_inbound_token',
        'opsgate_account_id',
        'opsgate_active_site_id',
        'opsgate_license_json',
        'opsgate_stripe_publishable_key',
        'opsgate_telegram_bot_token',
        'opsgate_twilio_account_sid',
        'opsgate_aws_access_key_id',
    );
    foreach ( $explicit as $option_name ) {
        delete_option( $option_name );
    }
}

if ( is_multisite() ) {
    // Clean every site in the network, then any network-level options.
    // Prefixed locals: uninstall.php runs in the global scope, so PrefixAllGlobals
    // treats bare locals as globals. Prefixing them keeps the namespace clean.
    $opsgate_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
    foreach ( (array) $opsgate_site_ids as $opsgate_site_id ) {
        switch_to_blog( (int) $opsgate_site_id );
        opsgate_uninstall_cleanup_current_site();
        restore_current_blog();
    }
    // Network options (multisite stores these separately from per-site options).
    global $wpdb;
    if ( isset( $wpdb->sitemeta ) && $wpdb->sitemeta ) {
        $opsgate_meta_like = $wpdb->esc_like( 'opsgate_' ) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; prepared, must hit DB directly, cannot be cached.
        $wpdb->query(
            $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $opsgate_meta_like )
        );
    }
} else {
    opsgate_uninstall_cleanup_current_site();
}
