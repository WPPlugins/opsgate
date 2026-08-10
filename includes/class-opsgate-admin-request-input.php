<?php
/**
 * OpsGate request-input boundary — sanitize and validate WHERE data enters.
 *
 * WordPress.org review (T4) found external values read in one function and sanitized
 * in another. That pattern is not merely a sniff complaint: it makes the trust
 * boundary non-local, so neither a reviewer nor a future maintainer can tell from the
 * read site whether a value is safe. The suppression comments saying "sanitized in
 * <other method>" were themselves the defect.
 *
 * Every helper here performs the complete boundary in one place:
 *
 *     presence check -> wp_unslash() -> context-specific sanitizer
 *     -> strict validation / allowlist -> typed, normalized value
 *
 * A caller therefore never holds a raw superglobal value, and never has to look
 * elsewhere to find out what happened to it. Invalid input collapses to a safe empty
 * or default value at the boundary rather than travelling onward to be judged later.
 *
 * These helpers deliberately do NOT check nonces or capabilities. Authorization is a
 * separate concern that must stay visible in the handler a reviewer is reading; hiding
 * it inside an input helper would recreate exactly the non-local problem this class
 * exists to remove.
 *
 * Scope discipline (bounded extraction, 2026-08-05): this class owns request-input
 * sanitization and validation only. `class-opsgate-admin.php` remains a protected
 * surface under the standing surgical-only rule.
 *
 * @package OpsGate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OpsGate_Admin_Request_Input' ) ) {

	/**
	 * Sanitizes and validates external request input at its entry point.
	 */
	class OpsGate_Admin_Request_Input {

		/**
		 * Upper bound for any single free-text request value.
		 *
		 * Nothing OpsGate reads from a request is legitimately longer than this, and a
		 * bound stops an oversized value reaching an option, a log line or a notice.
		 */
		const MAX_TEXT_LENGTH = 500;

		/**
		 * Upper bound for a URL. Comfortably above any real site URL.
		 */
		const MAX_URL_LENGTH = 2048;

		/**
		 * Read one raw scalar from a request array without trusting it.
		 *
		 * Returns '' for absent keys AND for arrays, so a caller expecting a scalar can
		 * never be handed an array by a crafted `?x[]=1` request — a classic way to make
		 * a downstream sanitizer misbehave.
		 *
		 * @param array<string,mixed> $source Superglobal array.
		 * @param string              $key    Key to read.
		 * @return string Unslashed raw scalar, or '' when absent/non-scalar.
		 */
		private static function raw_scalar( array $source, string $key ): string {
			if ( ! isset( $source[ $key ] ) || is_array( $source[ $key ] ) || is_object( $source[ $key ] ) ) {
				return '';
			}

			return (string) wp_unslash( $source[ $key ] );
		}

		/**
		 * Plain text from a request: sanitized and length-bounded at entry.
		 *
		 * @param array<string,mixed> $source Superglobal array.
		 * @param string              $key    Key to read.
		 * @param int                 $max    Maximum length.
		 * @return string
		 */
		public static function text( array $source, string $key, int $max = self::MAX_TEXT_LENGTH ): string {
			$value = sanitize_text_field( self::raw_scalar( $source, $key ) );

			return '' === $value ? '' : substr( $value, 0, max( 1, $max ) );
		}

		/**
		 * Sanitize and length-bound an already-extracted text value.
		 *
		 * The counterpart to text() for values that arrive inside a nested array rather
		 * than directly from a superglobal key, so both are held to identical rules.
		 *
		 * @param string $value Raw, already-unslashed value.
		 * @param int    $max   Maximum length.
		 * @return string
		 */
		public static function bounded_text( string $value, int $max = self::MAX_TEXT_LENGTH ): string {
			$value = sanitize_text_field( $value );

			return '' === $value ? '' : substr( $value, 0, max( 1, $max ) );
		}

		/**
		 * A lowercase key (slug/action/family) from a request.
		 *
		 * @param array<string,mixed> $source Superglobal array.
		 * @param string              $key    Key to read.
		 * @return string
		 */
		public static function key( array $source, string $key ): string {
			return sanitize_key( self::raw_scalar( $source, $key ) );
		}

		/**
		 * A key that MUST be one of a fixed set. Anything else becomes the default.
		 *
		 * This is the validation half the reviewer asked for: sanitizing 'dog' produces
		 * a clean 'dog', which is still wrong when the only valid values are numbers.
		 *
		 * @param array<string,mixed> $source  Superglobal array.
		 * @param string              $key     Key to read.
		 * @param array<int,string>   $allowed Permitted values.
		 * @param string              $default Value used when input is not permitted.
		 * @return string Always a member of $allowed, or $default.
		 */
		public static function enum( array $source, string $key, array $allowed, string $default = '' ): string {
			$value = sanitize_key( self::raw_scalar( $source, $key ) );

			return in_array( $value, $allowed, true ) ? $value : $default;
		}

		/**
		 * A bounded integer from a request.
		 *
		 * @param array<string,mixed> $source  Superglobal array.
		 * @param string              $key     Key to read.
		 * @param int                 $min     Minimum accepted value.
		 * @param int                 $max     Maximum accepted value.
		 * @param int                 $default Value used when input is absent/invalid.
		 * @return int
		 */
		public static function int( array $source, string $key, int $min, int $max, int $default = 0 ): int {
			$raw = trim( self::raw_scalar( $source, $key ) );
			if ( '' === $raw || ! preg_match( '/^-?\d+$/', $raw ) ) {
				return $default;
			}

			$value = (int) $raw;

			return ( $value < $min || $value > $max ) ? $default : $value;
		}

		/**
		 * An email address from a request: sanitized AND validated.
		 *
		 * @param array<string,mixed> $source Superglobal array.
		 * @param string              $key    Key to read.
		 * @return string Valid address, or '' when the value is not a real address.
		 */
		public static function email( array $source, string $key ): string {
			$value = sanitize_email( self::raw_scalar( $source, $key ) );
			if ( '' === $value || strlen( $value ) > self::MAX_TEXT_LENGTH || ! is_email( $value ) ) {
				return '';
			}

			return $value;
		}

		/**
		 * Validate an already-extracted URL string against OpsGate's URL policy.
		 *
		 * Separated from url() so values arriving from a nested config array can be held
		 * to the identical rules without re-reading a superglobal.
		 *
		 * Rejects, in order: over-long input, anything esc_url_raw() will not accept,
		 * schemes other than http/https, missing host, embedded credentials
		 * (`https://user:pass@host` — a phishing and SSRF-adjacent shape), and control
		 * characters. Returns a normalized, lowercase-host, untrailingslashed URL.
		 *
		 * @param string $raw            Raw URL value.
		 * @param bool   $require_https  Require the https scheme.
		 * @return string Normalized URL, or '' when invalid.
		 */
		public static function validate_url( string $raw, bool $require_https = false ): string {
			$raw = trim( $raw );
			if ( '' === $raw || strlen( $raw ) > self::MAX_URL_LENGTH ) {
				return '';
			}

			// Control characters are never legitimate in a URL and are a common way to
			// smuggle a payload past a naive check.
			if ( preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
				return '';
			}

			// Percent-encoding must be well formed. esc_url_raw() passes both `%zz`
			// (not hex) and `%00` (an encoded NUL) through untouched, so a malformed or
			// NUL-bearing escape would survive into a stored value and be decoded later
			// by whatever consumes it. Reject any '%' not followed by two hex digits,
			// and reject an encoded NUL outright.
			if ( preg_match( '/%(?![0-9a-fA-F]{2})/', $raw ) || preg_match( '/%00/i', $raw ) ) {
				return '';
			}

			$candidate = esc_url_raw( $raw );
			if ( '' === $candidate ) {
				return '';
			}

			$parts = wp_parse_url( $candidate );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}

			$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
			if ( ! in_array( $scheme, $require_https ? array( 'https' ) : array( 'http', 'https' ), true ) ) {
				return '';
			}

			// Credentials in a URL are never expected here and let an attacker disguise
			// the real host from a human reading the link.
			if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return '';
			}

			$normalized = $scheme . '://' . strtolower( (string) $parts['host'] );
			if ( isset( $parts['port'] ) ) {
				$normalized .= ':' . (int) $parts['port'];
			}
			if ( ! empty( $parts['path'] ) ) {
				$normalized .= (string) $parts['path'];
			}
			if ( ! empty( $parts['query'] ) ) {
				$normalized .= '?' . (string) $parts['query'];
			}

			return untrailingslashit( $normalized );
		}

		/**
		 * A URL from a request: sanitized and validated at entry.
		 *
		 * @param array<string,mixed> $source        Superglobal array.
		 * @param string              $key           Key to read.
		 * @param bool                $require_https Require the https scheme.
		 * @return string Normalized URL, or '' when invalid.
		 */
		public static function url( array $source, string $key, bool $require_https = false ): string {
			return self::validate_url( self::raw_scalar( $source, $key ), $require_https );
		}

		/**
		 * A URL that a request will later be sent to (a webhook destination).
		 *
		 * Requires https and rejects internal targets, so a destination cannot be aimed
		 * at loopback, link-local or private-range infrastructure.
		 *
		 * Deliberately NOT wp_http_validate_url(): that function resolves the host via
		 * DNS and rejects anything the WORDPRESS SERVER cannot look up. Destinations
		 * here are called by the OpsGate platform, not by this site, so making validity
		 * depend on this server's DNS would silently reject legitimate webhooks — it
		 * rejected `https://hooks.example.com/abc` during testing purely because the
		 * host did not resolve locally. The literal-IP checks below give the SSRF
		 * protection that actually applies, without that false negative.
		 *
		 * @param string $raw Raw URL value.
		 * @return string Normalized URL safe to store as a destination, or ''.
		 */
		public static function validate_outbound_url( string $raw ): string {
			$normalized = self::validate_url( $raw, true );
			if ( '' === $normalized ) {
				return '';
			}

			$host = (string) wp_parse_url( $normalized, PHP_URL_HOST );
			if ( '' === $host ) {
				return '';
			}

			$host = strtolower( rtrim( $host, '.' ) );
			if ( '' === $host ) {
				return '';
			}

			// Named internal targets.
			if ( 'localhost' === $host || '.localhost' === substr( $host, -10 )
				|| '.local' === substr( $host, -6 ) || '.internal' === substr( $host, -9 )
				|| '.lan' === substr( $host, -4 ) || '.home.arpa' === substr( $host, -10 ) ) {
				return '';
			}

			// A single-label name (no dot) can only resolve inside a private network —
			// "intranet", "router", a container/service name. A public webhook always
			// has a registrable domain.
			if ( false === strpos( $host, '.' ) && ! self::host_is_ip_literal( $host ) ) {
				return '';
			}

			// Obfuscated IP forms. A bare decimal ("2130706433") or hex ("0x7f000001")
			// host is not a valid IP to filter_var(), so a range check never sees it —
			// but gethostbyname() resolves 2130706433 to 127.0.0.1, so it WOULD reach
			// loopback. Any all-numeric or 0x-prefixed host is refused outright; no
			// legitimate webhook uses one.
			if ( preg_match( '/^(0x[0-9a-f]+|\d+)$/i', $host ) ) {
				return '';
			}

			// Literal IPs must not be loopback, private or reserved. A hostname is left
			// to resolve wherever the platform calls it from.
			$literal = trim( $host, '[]' );

			// An IPv4-mapped IPv6 address wraps an IPv4 address inside IPv6 notation
			// (`::ffff:127.0.0.1`). PHP validates it as IPv6, so the IPv4 private/reserved
			// ranges are never applied and loopback slips through. Unwrap it first and
			// judge the address it actually denotes.
			if ( preg_match( '/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $literal, $mapped ) ) {
				$literal = $mapped[1];
			}

			if ( filter_var( $literal, FILTER_VALIDATE_IP )
				&& ! filter_var( $literal, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return '';
			}

			return $normalized;
		}

		/**
		 * True when the host is a bracketed or bare IP literal.
		 *
		 * @param string $host Lowercased host.
		 * @return bool
		 */
		private static function host_is_ip_literal( string $host ): bool {
			return (bool) filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP );
		}
	}
}
