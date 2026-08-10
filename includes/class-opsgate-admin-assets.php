<?php
/**
 * OpsGate admin asset lifecycle — the single, page-scoped WordPress asset boundary.
 *
 * WordPress.org review (T4) found raw `<style>` output in the admin controller. The
 * permanent correction is not to relocate those strings: it is to give the plugin ONE
 * obvious asset lifecycle that a reviewer can read in a single file.
 *
 *     register handles once  ->  identify the current OpsGate admin page
 *     ->  enqueue only that page's handles  ->  attach configuration to a registered
 *     handle  ->  attach genuinely dynamic CSS with wp_add_inline_style()
 *
 * Rules this class exists to make locally obvious:
 *
 *   - OpsGate assets load on OpsGate admin pages ONLY. Nothing is printed globally.
 *   - No PHP renderer emits <style> or <script>. If CSS must vary at runtime it is
 *     attached to an ENQUEUED handle via wp_add_inline_style(), never echoed.
 *   - The AJAX endpoint is resolved in PHP with admin_url() and handed to JavaScript.
 *     wp-admin is not guaranteed to live at /wp-admin/, so a hardcoded path breaks
 *     subdirectory installs, a relocated admin directory, and sites where home_url()
 *     and site_url() differ.
 *   - Dependencies and load order are DECLARED, never assumed.
 *
 * Scope discipline (bounded extraction, 2026-08-05): this class owns asset registration
 * and enqueueing and nothing else. It deliberately does not absorb page rendering,
 * product logic, onboarding, settings or report behaviour — `class-opsgate-admin.php`
 * remains a protected surface under the standing surgical-only rule.
 *
 * @package OpsGate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OpsGate_Admin_Assets' ) ) {

	/**
	 * Registers and enqueues every asset the OpsGate admin surface uses.
	 */
	class OpsGate_Admin_Assets {

		/**
		 * Style handle for the admin stylesheet.
		 */
		const STYLE_ADMIN = 'opsgate-admin';

		/**
		 * Script handle for the admin runtime. Carries the localized configuration.
		 */
		const SCRIPT_RUNTIME = 'opsgate-admin-runtime';

		/**
		 * Script handle for static admin UI behaviour.
		 */
		const SCRIPT_UI = 'opsgate-admin-ui';

		/**
		 * True once handles have been registered for this request.
		 *
		 * @var bool
		 */
		private static $registered = false;

		/**
		 * Absolute URL to a shipped asset, resolved from the PLUGIN ROOT.
		 *
		 * This file lives in includes/, so resolving against __FILE__ would emit a
		 * literal ".../includes/../assets/admin.css". That loads, but a traversal
		 * segment in a public URL is exactly the kind of thing a reviewer flags.
		 *
		 * @param string $relative_path Path relative to the plugin root.
		 * @return string
		 */
		private static function asset_url( string $relative_path ): string {
			return plugins_url( ltrim( $relative_path, '/' ), dirname( __DIR__ ) . '/opsgate-wp.php' );
		}

		/**
		 * File modification time, used as the cache-busting version.
		 *
		 * Returns null when the file is missing so WordPress falls back to its own
		 * version rather than emitting "?ver=".
		 *
		 * @param string $relative_path Path relative to the plugin root.
		 * @return string|null
		 */
		private static function asset_version( string $relative_path ) {
			$absolute = dirname( __DIR__ ) . '/' . ltrim( $relative_path, '/' );

			return file_exists( $absolute ) ? (string) filemtime( $absolute ) : null;
		}

		/**
		 * Register every OpsGate handle. Registration alone prints nothing.
		 *
		 * Separating registration from enqueueing is what lets a preview screen pull in
		 * one stylesheet without dragging the whole admin bundle along with it.
		 */
		public static function register(): void {
			if ( self::$registered ) {
				return;
			}
			self::$registered = true;

			wp_register_style(
				self::STYLE_ADMIN,
				self::asset_url( 'assets/admin.css' ),
				array(),
				self::asset_version( 'assets/admin.css' )
			);

			wp_register_script(
				self::SCRIPT_RUNTIME,
				self::asset_url( 'assets/admin-live.js' ),
				array(),
				self::asset_version( 'assets/admin-live.js' ),
				true
			);

			// Static application code with no PHP interpolation. It previously shipped
			// as ~118 KB printed through wp_add_inline_script(); as a registered file it
			// is cacheable and matches the WordPress.org enqueue guidance. The declared
			// dependency guarantees the runtime configuration exists before it runs.
			wp_register_script(
				self::SCRIPT_UI,
				self::asset_url( 'assets/admin-ui.js' ),
				array( self::SCRIPT_RUNTIME ),
				self::asset_version( 'assets/admin-ui.js' ),
				true
			);
		}

		/**
		 * Configuration handed from PHP to JavaScript.
		 *
		 * @return array<string,string>
		 */
		private static function runtime_configuration(): array {
			return array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			);
		}

		/**
		 * Enqueue the OpsGate admin bundle. Call only for OpsGate admin screens.
		 */
		public static function enqueue_admin_bundle(): void {
			self::register();

			wp_enqueue_style( self::STYLE_ADMIN );
			wp_enqueue_script( self::SCRIPT_RUNTIME );
			wp_enqueue_script( self::SCRIPT_UI );

			wp_localize_script( self::SCRIPT_RUNTIME, 'opsgateAjax', self::runtime_configuration() );
		}

		/**
		 * Attach genuinely dynamic CSS to an already-enqueued handle.
		 *
		 * The ONLY supported route for runtime-computed CSS. It exists so that a future
		 * change needing dynamic styling has a compliant path and no reason to reach for
		 * `echo '<style>'`. Silently does nothing when the CSS is empty or the handle is
		 * not enqueued, so a caller can never half-apply styling.
		 *
		 * @param string $handle Enqueued style handle.
		 * @param string $css    CSS to attach.
		 * @return bool True when the CSS was attached.
		 */
		public static function add_dynamic_style( string $handle, string $css ): bool {
			$css = trim( $css );
			if ( '' === $css || ! wp_style_is( $handle, 'enqueued' ) ) {
				return false;
			}

			return (bool) wp_add_inline_style( $handle, $css );
		}
	}
}
