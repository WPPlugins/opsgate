<?php
/**
 * The only place that talks to OpsGate and the only place that reads or writes the connection.
 *
 * @package OpsGate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * API client and connection store. OpsGate is the authority: nothing here decides a plan, a limit or a score.
 */
final class OpsGate_Client {

	const API     = 'https://api.opsgate.ca';
	const CONSOLE = 'https://opsgate.ca';

	/* Option names are those of earlier versions, so a connected site stays connected after an update. */
	const ACCOUNT    = 'opsgate_account_id';
	const SITE       = 'opsgate_active_site_id';
	const SITE_OLD   = 'opsgate_site_id';
	const CREDENTIAL = 'opsgate_connector_site_credential';
	const INSTALL    = 'opsgate_connector_installation_id';
	const CHECK      = 'opsgate_check_started';
	const SCAN       = 'opsgate_scan_job';
	const SIGN_IN    = 'opsgate_admin_session_user_id';
	const SAME       = 'opsgate_confirmed_address';

	/**
	 * API address. The constant is for OpsGate's own test environments.
	 *
	 * @return string
	 */
	public static function api_base() {
		$base = defined( 'OPSGATE_MCP_BASE_URL' ) ? trim( (string) OPSGATE_MCP_BASE_URL ) : '';
		$base = '' !== $base ? $base : trim( (string) get_option( 'opsgate_api_base_url', '' ) );
		return self::https_base( $base, self::API );
	}

	/**
	 * Console address, for links the administrator clicks.
	 *
	 * @return string
	 */
	public static function console_base() {
		$base = trim( (string) get_option( 'opsgate_console_base_url', '' ) );
		if ( '' === $base && self::API !== self::api_base() ) {
			$base = preg_replace( '#^https://api\.#', 'https://', self::api_base() );
		}
		return self::https_base( $base, self::CONSOLE );
	}

	/**
	 * An address is used only when it is HTTPS: the site credential never travels in the clear.
	 *
	 * @param string $base     Candidate.
	 * @param string $fallback Used when the candidate is empty or not HTTPS.
	 * @return string
	 */
	private static function https_base( $base, $fallback ) {
		return 0 === stripos( (string) $base, 'https://' ) ? untrailingslashit( $base ) : $fallback;
	}

	/**
	 * Address of this WordPress site.
	 *
	 * @return string
	 */
	public static function site_url() {
		return (string) home_url();
	}

	/**
	 * Address as people read it.
	 *
	 * @return string
	 */
	public static function site_host() {
		return (string) preg_replace( '#^https?://#', '', untrailingslashit( self::site_url() ) );
	}

	/**
	 * Whether two addresses name the same website: same host and port. "www.", the scheme and the path do not count.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 * @return bool
	 */
	public static function same_host( $a, $b ) {
		return self::host_key( $a ) === self::host_key( $b );
	}

	/**
	 * Host, unusual port and folder of an address.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function place( $url ) {
		return self::host_key( $url ) . rtrim( (string) wp_parse_url( false === strpos( $url, '://' ) ? 'https://' . $url : $url, PHP_URL_PATH ), '/' );
	}

	/**
	 * Whether this WordPress is the website a connection was made for. A copy holds the connection of the original, so holding
	 * it proves nothing; the address does. Three answers are possible, because one website can also answer under several
	 * addresses (a domain or a folder for each language) and a copy can still carry the stored address of the original.
	 *
	 * @param string $connected Address of the connected website.
	 * @return string 'same'; 'unsure' when only a part of the address agrees and nobody has confirmed it here; 'other'.
	 */
	public static function identity( $connected ) {
		$here   = self::site_url();
		$stored = (string) get_option( 'home' );
		if ( '' === $connected || self::place( $connected ) === self::place( $here ) || in_array( self::pair( $connected ), (array) get_option( self::SAME, array() ), true ) ) {
			return 'same';
		}
		return self::same_host( $connected, $here ) || self::same_host( $connected, $stored ) ? 'unsure' : 'other';
	}

	/**
	 * A connected address and the address of this WordPress, as one entry.
	 *
	 * @param string $connected Address of the connected website.
	 * @return string
	 */
	private static function pair( $connected ) {
		return self::place( $connected ) . ' ' . self::place( self::site_url() );
	}

	/**
	 * Remember that the connected website is this one. A website with several languages has one entry for each address.
	 *
	 * @param string $connected Address of the connected website.
	 * @return void
	 */
	public static function confirm( $connected ) {
		$pairs = array_diff( array_filter( (array) get_option( self::SAME, array() ) ), array( self::pair( $connected ) ) );
		update_option( self::SAME, array_merge( array_slice( array_values( $pairs ), -19 ), array( self::pair( $connected ) ) ), false );
	}

	/**
	 * Address at which OpsGate reads this site. Translation plugins can add the language of the current user to it. A renamed
	 * /wp-json/ looks like a folder from the outside, so the form that WordPress always answers is used then.
	 *
	 * @return string
	 */
	public static function endpoint() {
		$url = 'wp-json' === rest_get_url_prefix() ? rest_url( 'opsgate/v1/inventory' ) : home_url( '/index.php?rest_route=/opsgate/v1/inventory' );
		return 1 === preg_match( '/[?&]lang=/', $url ) ? remove_query_arg( 'lang', $url ) : $url;
	}

	/**
	 * Host and unusual port of an address, an international name in the form DNS uses.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function host_key( $url ) {
		$parts = wp_parse_url( false === strpos( $url, '://' ) ? 'https://' . $url : $url );
		$host  = is_array( $parts ) ? rtrim( (string) ( $parts['host'] ?? '' ), '.' ) : '';
		$host  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $host, 'UTF-8' ) : strtolower( $host );
		if ( preg_match( '/[^\x20-\x7e]/', $host ) ) {
			try {
				$host = \WpOrg\Requests\IdnaEncoder::encode( $host );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		$port = (int) ( is_array( $parts ) ? $parts['port'] ?? 0 : 0 );
		return preg_replace( '/^www\./', '', $host ) . ( in_array( $port, array( 0, 80, 443 ), true ) ? '' : ':' . $port );
	}

	/**
	 * Name of this site, or its address when it has none.
	 *
	 * @return string
	 */
	public static function site_name() {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return '' !== $name ? $name : self::site_host();
	}

	/**
	 * OpsGate account that holds this site.
	 *
	 * @return string
	 */
	public static function account_id() {
		return trim( (string) get_option( self::ACCOUNT, '' ) );
	}

	/**
	 * Identifier OpsGate gave this site. Earlier versions also kept a locally made identifier in the older option,
	 * which OpsGate never issued, so that option is read only when it holds one of OpsGate's own.
	 *
	 * @return string
	 */
	public static function site_id() {
		$id = trim( (string) get_option( self::SITE, '' ) );
		if ( '' !== $id ) {
			return $id;
		}
		$old = trim( (string) get_option( self::SITE_OLD, '' ) );
		return 0 === strpos( $old, 'site_' ) ? $old : '';
	}

	/**
	 * Credential of this site, decrypted.
	 *
	 * @return string
	 */
	public static function credential() {
		return self::decrypt( (string) get_option( self::CREDENTIAL, '' ) );
	}

	/**
	 * Whether this site holds everything a connected site needs.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::account_id() && '' !== self::site_id() && '' !== self::credential();
	}

	/**
	 * Whether a credential was stored but can no longer be read, as happens when the WordPress security keys change.
	 *
	 * @return bool
	 */
	public static function credential_unreadable() {
		return '' !== trim( (string) get_option( self::CREDENTIAL, '' ) ) && '' === self::credential();
	}

	/**
	 * Identifier of this installation, made on the first connection.
	 *
	 * @return string
	 */
	public static function installation_id() {
		$id = trim( (string) get_option( self::INSTALL, '' ) );
		if ( '' === $id ) {
			$id = wp_generate_uuid4();
			update_option( self::INSTALL, $id, false );
		}
		return $id;
	}

	/**
	 * Ask OpsGate. The site credential is sent only when $signed is true and the site is connected.
	 *
	 * @param string $method  GET or POST.
	 * @param string $path    Path with its leading slash.
	 * @param array  $data    Query values for GET, JSON body for POST.
	 * @param bool   $signed  Send the site credential.
	 * @param int    $timeout Seconds.
	 * @return array{status:int,data:array,code:string} Status 0 means that no answer arrived.
	 */
	public static function ask( $method, $path, $data = array(), $signed = true, $timeout = 8 ) {
		$url  = self::api_base() . $path;
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array( 'Accept' => 'application/json' ),
		);
		if ( $signed ) {
			$args['headers']['X-OpsGate-Site-Credential'] = self::credential();
		}
		if ( 'GET' === $method ) {
			$url = add_query_arg( array_map( 'rawurlencode', $data ), $url );
		} else {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $data );
		}

		$answer = wp_remote_request( $url, $args );
		if ( is_wp_error( $answer ) ) {
			return array(
				'status' => 0,
				'data'   => array(),
				'code'   => '',
			);
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$body = is_array( $body ) ? $body : array();
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $answer ),
			'data'   => $body,
			'code'   => isset( $body['detail'] ) && is_string( $body['detail'] ) ? $body['detail'] : '',
		);
	}

	/**
	 * Whether OpsGate itself refused the call. A firewall or proxy on the way can answer 401, 403 or 404 too, and its
	 * page says nothing about the connection: OpsGate always names its reason.
	 *
	 * @param array $answer Answer of ask().
	 * @return bool
	 */
	public static function refused( $answer ) {
		return in_array( $answer['status'], array( 401, 403, 404 ), true ) && 1 === preg_match( '/^[a-z0-9_]+$/', $answer['code'] );
	}

	/**
	 * Both identifiers, as every site call needs them.
	 *
	 * @return array{account_id:string,site_id:string}
	 */
	public static function scope() {
		return array(
			'account_id' => self::account_id(),
			'site_id'    => self::site_id(),
		);
	}

	/**
	 * Remember which OpsGate site this is.
	 *
	 * @param string $account_id Account.
	 * @param string $site_id    Site.
	 * @return void
	 */
	public static function store_site( $account_id, $site_id ) {
		update_option( self::ACCOUNT, sanitize_text_field( $account_id ), false );
		update_option( self::SITE, sanitize_text_field( $site_id ), false );
		update_option( self::SITE_OLD, sanitize_text_field( $site_id ), false );
	}

	/**
	 * Keep the credential, encrypted with this site's own security keys.
	 *
	 * @param string $credential Plain credential.
	 * @return bool False when it could not be protected; nothing is stored then.
	 */
	public static function store_credential( $credential ) {
		$protected = self::encrypt( $credential );
		if ( '' === $protected ) {
			return false;
		}
		update_option( self::CREDENTIAL, $protected, false );
		return true;
	}

	/**
	 * Encryption key made from the WordPress security keys.
	 *
	 * @return string
	 */
	private static function key() {
		return hash( 'sha256', (string) wp_salt( 'auth' ), true );
	}

	/**
	 * AES-256-CBC, the format of earlier versions, so existing connections stay readable.
	 *
	 * @param string $plain Plain text.
	 * @return string Empty when it cannot be encrypted.
	 */
	private static function encrypt( $plain ) {
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- stores encrypted bytes as text.
		return false === $cipher ? '' : base64_encode( $iv . $cipher );
	}

	/**
	 * Read what encrypt() wrote.
	 *
	 * @param string $stored Stored text.
	 * @return string Empty when it cannot be read.
	 */
	private static function decrypt( $stored ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads encrypted bytes stored as text.
		$raw = base64_decode( trim( $stored ), true );
		if ( ! is_string( $raw ) || strlen( $raw ) < 17 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return is_string( $plain ) && preg_match( '/^[\x21-\x7e]+$/', trim( $plain ) ) ? trim( $plain ) : '';
	}
}
