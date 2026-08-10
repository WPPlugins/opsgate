<?php
/**
 * OpsGate admin notice codes — controlled codes in, translated copy out.
 *
 * WordPress.org review (T4) flagged this dataflow:
 *
 *     query string -> arbitrary decoded text -> sanitized text -> admin notice
 *
 * Sanitizing that text is not the fix. `sanitize_text_field()` happily returns clean
 * attacker-chosen prose, so anyone able to get an administrator to open a crafted URL
 * could put an arbitrary sentence inside OpsGate's own error styling — a convincing
 * place to stage a phishing instruction. The reviewer's third rule is the one that was
 * missing: VALIDATE. A notice is not free text; it is one of a fixed set of outcomes.
 *
 * The corrected dataflow:
 *
 *     query string carries a CODE -> sanitize_key() -> validated against this
 *     allowlist -> mapped server-side to translated copy -> escaped at output
 *
 * Consequences that make this permanent rather than patched:
 *
 *   - An unknown code produces NO notice. Arbitrary text cannot be displayed at all.
 *   - Remote API error strings never reach the browser as UI copy. They were the
 *     original reason free text existed here, and they are exactly what must not be
 *     rendered: OpsGate does not control their content.
 *   - URLs carry short stable codes, so a notice cannot be forged by editing a URL.
 *
 * Scope discipline (bounded extraction, 2026-08-05): this class owns notice-code
 * mapping only. `class-opsgate-admin.php` remains a protected surface under the
 * standing surgical-only rule.
 *
 * @package OpsGate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OpsGate_Admin_Notices' ) ) {

	/**
	 * Maps validated notice codes to translated, customer-facing copy.
	 */
	class OpsGate_Admin_Notices {

		/**
		 * Query argument that carries the error code.
		 */
		const ERROR_QUERY_ARG = 'opsgate_settings_error';

		/**
		 * Shown when an operation failed but the specific cause has no dedicated code.
		 *
		 * Deliberately generic: it must never imply a cause the plugin did not verify.
		 */
		const GENERIC_ERROR = 'operation_failed';

		/**
		 * Every error code OpsGate may display, mapped to its copy.
		 *
		 * Adding a case means adding a code here. That is the point — it keeps the set
		 * of things OpsGate can say to a customer finite, reviewable and translatable.
		 *
		 * @return array<string,string>
		 */
		private static function error_messages(): array {
			return array(
				self::GENERIC_ERROR             => esc_html__( 'That action could not be completed. Open OpsGate to check the current state, or try again in a moment.', 'opsgate' ),
				'site_required'                 => esc_html__( 'Select a canonical site before running Operator Soft Reset.', 'opsgate' ),
				'soft_reset_failed'             => esc_html__( 'Operator Soft Reset did not complete. Open OpsGate to check the current state before retrying.', 'opsgate' ),
				'handoff_site_url_missing'      => esc_html__( 'No site URL provided for this handoff.', 'opsgate' ),
				'handoff_failed'                => esc_html__( 'That handoff could not be completed. Try again from OpsGate.', 'opsgate' ),
				'sync_failed'                   => esc_html__( 'This site could not be synced with OpsGate right now. Try again in a moment.', 'opsgate' ),
				'public_check_failed'           => esc_html__( 'OpsGate could not start the free public check right now. Try again in a moment.', 'opsgate' ),
				'public_check_queue_failed'     => esc_html__( 'OpsGate could not queue the free public check right now. Open OpsGate or try again in a moment.', 'opsgate' ),
				'account_required'              => esc_html__( 'Connect this site to an OpsGate account to continue.', 'opsgate' ),
				'site_save_required'            => esc_html__( 'Save this site before creating connection material.', 'opsgate' ),
				'pairing_material_failed'       => esc_html__( 'Could not create pairing material. Try again in a moment.', 'opsgate' ),
				'credential_site_required'      => esc_html__( 'Select a canonical site before rotating its connector credential.', 'opsgate' ),
				'credential_rotate_failed'      => esc_html__( 'Could not rotate the connector credential. Try again in a moment.', 'opsgate' ),
				'credential_revoke_site_required' => esc_html__( 'Select a canonical site before revoking its connector credential.', 'opsgate' ),
				'credential_revoke_failed'      => esc_html__( 'Could not revoke the connector credential. Try again in a moment.', 'opsgate' ),
				'legacy_link_proof_retired'     => esc_html__( 'Legacy local link proof is retired. Use canonical pairing and connector credential controls instead.', 'opsgate' ),
				'legacy_link_proof_absent'      => esc_html__( 'Legacy local link proof is retired. There is no active proof record to clear.', 'opsgate' ),
			);
		}

		/**
		 * Codes for the other notice channels that also carried free text.
		 *
		 * `opsgate_settings_error` was the reviewer's example; these five parameters had
		 * the identical dataflow, and ten of their producers interpolated RAW REMOTE API
		 * error strings straight into a URL. Fixing only the cited parameter would have
		 * left the category open, which is what the review email explicitly warns about.
		 *
		 * @return array<string,string>
		 */
		private static function channel_messages(): array {
			return array(
				// Pairing.
				'pairing_code_required'        => esc_html__( 'Enter a pairing code.', 'opsgate' ),
				'pairing_failed'               => esc_html__( 'That pairing code could not be used. Check the code in OpsGate and try again.', 'opsgate' ),
				'pairing_limit_reached'        => esc_html__( 'This account has reached its connected-site limit. Upgrade the plan in OpsGate to connect another site.', 'opsgate' ),

				// Alert routes and destinations.
				'alerts_update_failed'         => esc_html__( 'That alert route could not be updated. Open OpsGate to check the current state, or try again in a moment.', 'opsgate' ),
				'alert_destination_failed'     => esc_html__( 'That alert destination could not be saved. Check the destination details and try again.', 'opsgate' ),

				// Validation remediation.
				'validation_scope_required'    => esc_html__( 'Validation remediation requires a canonical account, site and run before it can be queued.', 'opsgate' ),
				'validation_queue_failed'      => esc_html__( 'That remediation could not be queued. Open OpsGate to check the current state, or try again in a moment.', 'opsgate' ),
				'validation_queued'            => esc_html__( 'Remediation queued through canonical OpsGate execution.', 'opsgate' ),
				'validation_revert_scope_required' => esc_html__( 'Validation remediation revert requires a canonical account, site and run before it can be queued.', 'opsgate' ),
				'validation_revert_queued'     => esc_html__( 'Remediation revert queued through canonical OpsGate execution.', 'opsgate' ),
			);
		}

		/**
		 * Read, validate and translate a notice code from any OpsGate notice parameter.
		 *
		 * @param string $query_arg Query argument carrying the code.
		 * @return string Translated message, or '' when absent/invalid.
		 */
		public static function channel_message( string $query_arg ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice display; the value is validated against a fixed allowlist below and never rendered as free text.
			if ( ! isset( $_GET[ $query_arg ] ) || is_array( $_GET[ $query_arg ] ) ) {
				return '';
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice display; sanitize_key() + allowlist on this line.
			$code     = sanitize_key( (string) wp_unslash( $_GET[ $query_arg ] ) );
			$messages = array_merge( self::error_messages(), self::channel_messages() );

			return $messages[ $code ] ?? '';
		}

		/**
		 * True when the code is one OpsGate is allowed to display.
		 *
		 * @param string $code Candidate code.
		 * @return bool
		 */
		public static function is_valid_error_code( string $code ): bool {
			return array_key_exists( sanitize_key( $code ), self::error_messages() );
		}

		/**
		 * Translated copy for a validated code.
		 *
		 * Returns '' for anything not on the allowlist, so an unrecognised or forged
		 * code renders no notice rather than an attacker-supplied sentence.
		 *
		 * @param string $code Candidate code.
		 * @return string Translated message, or '' when the code is unknown.
		 */
		public static function error_message( string $code ): string {
			$messages = self::error_messages();
			$code     = sanitize_key( $code );

			return $messages[ $code ] ?? '';
		}

		/**
		 * Read, sanitize and validate the error code from the current request.
		 *
		 * The complete boundary in one call: presence -> unslash -> sanitize_key ->
		 * allowlist -> translated copy. A caller receives display-ready text or ''.
		 *
		 * @return string Translated message, or '' when absent/invalid.
		 */
		public static function current_error_message(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice display; the value is validated against a fixed allowlist below and never rendered as free text.
			if ( ! isset( $_GET[ self::ERROR_QUERY_ARG ] ) || is_array( $_GET[ self::ERROR_QUERY_ARG ] ) ) {
				return '';
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice display; sanitize_key() + allowlist on this line.
			$code = sanitize_key( (string) wp_unslash( $_GET[ self::ERROR_QUERY_ARG ] ) );

			return self::error_message( $code );
		}
	}
}
