<?php
/**
 * The OpsGate screen: menu, page shell and the things an administrator can do on it.
 *
 * Opening the page contacts nobody until this site has been checked or connected. Every request to OpsGate runs in the
 * background after the page is shown, so a slow answer never holds up WordPress.
 *
 * @package OpsGate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Screen and actions.
 */
final class OpsGate_Admin {

	const PAGE = 'opsgate';

	/** A public check normally takes seconds. After this many seconds without a result the screen says so. */
	const CHECK_LIMIT = 180;

	/** A scan that has not finished after this many seconds is no longer followed on this screen. */
	const SCAN_LIMIT = 1800;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'moved_export_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPSGATE_PLUGIN_FILE ), array( __CLASS__, 'action_link' ) );
		foreach ( array( 'state', 'check', 'pair', 'scan', 'signin', 'same' ) as $do ) {
			add_action( 'wp_ajax_opsgate_' . $do, array( __CLASS__, 'do_' . $do ) );
		}
	}

	/**
	 * Earlier versions kept the support export, with the site ID and an email address, in the public uploads folder. Nothing
	 * uses these files any more. It is tried until none is left there; then files of these names are never touched again.
	 *
	 * @return void
	 */
	public static function remove_old_export() {
		if ( get_option( 'opsgate_old_export_removed' ) ) {
			return;
		}
		if ( self::delete_old_export() ) {
			update_option( 'opsgate_old_export_removed', 1, true );
		} elseif ( current_user_can( 'manage_options' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'old_export_notice' ) );
		}
	}

	/**
	 * Delete the old support export, only files with exactly its names. A file that the server does not let go is emptied. Where
	 * it refuses that too, the folder gets a hidden name that nobody can guess, which needs no right on the files themselves.
	 *
	 * @return bool Whether nothing of it is left at a public address.
	 */
	public static function delete_old_export() {
		$uploads = wp_upload_dir( null, false );
		$folder  = empty( $uploads['basedir'] ) ? '' : trailingslashit( $uploads['basedir'] ) . 'opsgate/';
		if ( ! $folder || ! is_dir( $folder ) ) {
			return true;
		}
		$names = is_readable( $folder ) ? scandir( $folder ) : false;
		$clean = is_array( $names );
		foreach ( $clean ? $names : array( 'snapshot.json', 'opsgate.log' ) as $name ) {
			$file = $folder . $name;
			if ( ! preg_match( '/^(snapshot\.json|opsgate\.log|opsgate_export_\d{8}_\d{6}\.zip)$/D', $name ) || ! is_file( $file ) ) {
				continue;
			}
			wp_delete_file( $file );
			clearstatcache( true, $file );
			if ( is_file( $file ) && ! is_link( $file ) && wp_is_writable( $file ) ) {
				file_put_contents( $file, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem can need a password here.
				clearstatcache( true, $file );
			}
			$clean = $clean && ( ! is_file( $file ) || 0 === filesize( $file ) );
		}
		if ( ! $clean && wp_is_writable( $uploads['basedir'] ) ) {
			$hidden = '.opsgate-' . strtolower( wp_generate_password( 32, false ) );
			$clean  = @rename( untrailingslashit( $folder ), trailingslashit( $uploads['basedir'] ) . $hidden ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- refused is an answer; WP_Filesystem can need a password here.
			if ( $clean ) {
				update_option( 'opsgate_old_export_moved', $hidden, false );
			}
		}
		return $clean;
	}

	/**
	 * On the OpsGate screen, while the moved folder exists: where an administrator finds it.
	 *
	 * @return void
	 */
	public static function moved_export_notice() {
		$name    = (string) get_option( 'opsgate_old_export_moved', '' );
		$uploads = wp_upload_dir( null, false );
		if ( '' === $name || ! current_user_can( 'manage_options' ) || 'toplevel_page_' . self::PAGE !== get_current_screen()->id || ! is_dir( trailingslashit( $uploads['basedir'] ) . $name ) ) {
			return;
		}
		/* translators: %s: folder name. */
		echo '<div class="notice notice-info"><p>' . esc_html( sprintf( __( 'The server did not let OpsGate delete old support files of an earlier version. They are no longer at a public address. You find them in your WordPress uploads folder, in the hidden folder %s, and can delete it there.', 'opsgate' ), $name ) ) . '</p></div>';
	}

	/**
	 * The server refuses: only a person can delete the files now.
	 *
	 * @return void
	 */
	public static function old_export_notice() {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'OpsGate could not delete old support files of an earlier version. They hold your OpsGate site ID and an email address, and can be public. Please delete the folder "opsgate" in your WordPress uploads folder, or ask your host to do it.', 'opsgate' ) . '</p></div>';
	}

	/**
	 * Menu entry.
	 *
	 * @return void
	 */
	public static function menu() {
		add_menu_page( 'OpsGate', 'OpsGate', 'manage_options', self::PAGE, array( __CLASS__, 'page' ), self::menu_icon(), 58 );
	}

	/**
	 * The OpsGate mark for the menu, coloured by WordPress.
	 *
	 * @return string
	 */
	private static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M10 1.2a5 5 0 0 1 5 5v7.6a5 5 0 0 1-10 0V6.2a5 5 0 0 1 5-5Zm0 1.9a3.1 3.1 0 0 0-3.1 3.1v7.6a3.1 3.1 0 0 0 6.2 0V6.2A3.1 3.1 0 0 0 10 3.1Zm0 4.8a2.1 2.1 0 1 1 0 4.2 2.1 2.1 0 0 1 0-4.2Z"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the format add_menu_page() documents for SVG icons.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Open', 'opsgate' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles and script, on the OpsGate screen only.
	 *
	 * @param string $hook Current screen.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'opsgate', plugins_url( 'assets/opsgate.css', OPSGATE_PLUGIN_FILE ), array(), OPSGATE_VERSION );
		wp_enqueue_script( 'opsgate', plugins_url( 'assets/opsgate.js', OPSGATE_PLUGIN_FILE ), array(), OPSGATE_VERSION, true );
		wp_localize_script(
			'opsgate',
			'opsgateScreen',
			array(
				'url'     => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'opsgate' ),
				'ended'   => __( 'Your WordPress session has ended. Reload this page and sign in again.', 'opsgate' ),
				'offline' => __( 'WordPress did not answer. Check your internet connection, then try again.', 'opsgate' ),
				'empty'   => __( 'Paste the pairing code first.', 'opsgate' ),
			)
		);
	}

	/**
	 * The page: what this site already knows, at once, without waiting for anybody.
	 *
	 * @return void
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$waiting = OpsGate_Client::is_connected() || self::was_checked();
		echo '<div class="wrap opsgate"><h1 class="screen-reader-text">OpsGate</h1><hr class="wp-header-end">';
		echo '<noscript><div class="og-sheet og-alone"><h2>' . esc_html__( 'JavaScript is needed on this screen.', 'opsgate' ) . '</h2><p>' . esc_html__( 'Turn it on for this WordPress admin, or open OpsGate in a new tab.', 'opsgate' ) . '</p><p><a class="og-btn og-ghost" href="' . esc_url( OpsGate_Client::console_base() . '/console' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open OpsGate', 'opsgate' ) . '</a></p></div></noscript>';
		echo '<div id="opsgate-view" data-wait="' . ( $waiting ? '1' : '0' ) . '">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- OpsGate_View escapes every value where it writes it.
		echo $waiting ? OpsGate_View::waiting() : self::first_view();
		echo '</div><div id="opsgate-say" class="screen-reader-text" role="status" aria-live="polite"></div></div>';
	}

	/**
	 * Whether a public check of this site has been started from this plugin.
	 *
	 * @return bool
	 */
	private static function was_checked() {
		return '' !== OpsGate_Client::account_id() && '' !== OpsGate_Client::site_id();
	}

	/**
	 * First screen, made from local facts only.
	 *
	 * @param string $error Sentence shown at the check form.
	 * @return string
	 */
	private static function first_view( $error = '' ) {
		return OpsGate_View::first( wp_get_current_user()->user_email, $error );
	}

	/**
	 * Every action asks for the right, the nonce and a POST.
	 *
	 * @return void
	 */
	private static function guard() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a fixed word only.
		$post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( ! $post || ! check_ajax_referer( 'opsgate', 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'reason' => 'session' ), 403 );
		}
		nocache_headers();
	}

	/**
	 * Answer with a view.
	 *
	 * @param string $html View.
	 * @param int    $poll Ask again after this many seconds; 0 when the view is final.
	 * @param string $say  Sentence for screen readers.
	 * @return void
	 */
	private static function show( $html, $poll = 0, $say = '' ) {
		wp_send_json_success(
			array(
				'html' => $html,
				'poll' => $poll,
				'say'  => $say,
			)
		);
	}

	/**
	 * A sentence that belongs next to the control that was used.
	 *
	 * @param string $text Sentence.
	 * @return void
	 */
	private static function refuse( $text ) {
		wp_send_json_error( array( 'text' => $text ) );
	}

	/**
	 * Action: the current state of this site.
	 *
	 * @return void
	 */
	public static function do_state() {
		self::guard();
		if ( OpsGate_Client::is_connected() ) {
			self::connected();
		}
		if ( OpsGate_Client::credential_unreadable() ) {
			self::show( OpsGate_View::refused( 'unreadable' ) );
		}
		if ( self::was_checked() ) {
			self::checked();
		}
		self::show( self::first_view() );
	}

	/**
	 * State of a site that was checked from the outside.
	 *
	 * @return void
	 */
	private static function checked() {
		$started = (int) get_option( OpsGate_Client::CHECK, 0 );
		$answer  = OpsGate_Client::ask(
			'GET',
			'/v1/sites/' . rawurlencode( OpsGate_Client::site_id() ) . '/public-checks',
			array( 'account_id' => OpsGate_Client::account_id() ),
			false
		);
		$facts   = isset( $answer['data']['data'] ) && is_array( $answer['data']['data'] ) ? $answer['data']['data'] : array();
		$at      = isset( $facts['checked_at_utc'] ) ? (int) strtotime( (string) $facts['checked_at_utc'] ) : 0;
		$over    = time() - $started > self::CHECK_LIMIT;

		if ( 200 !== $answer['status'] ) {
			// While a check runs, one missed answer is not yet news: ask again until the time limit.
			if ( $started && ! $over ) {
				self::show( OpsGate_View::checking(), 5 );
			}
			self::show( OpsGate_View::no_answer( false ) );
		}
		if ( $started && $at < $started - 5 ) {
			if ( ! $over ) {
				self::show( OpsGate_View::checking(), 3 );
			}
			delete_option( OpsGate_Client::CHECK );
			self::show( self::first_view( __( 'OpsGate did not record a result for the last check. You can run it again.', 'opsgate' ) ) );
		}
		delete_option( OpsGate_Client::CHECK );
		if ( ! $facts ) {
			self::show( self::first_view() );
		}
		self::show( OpsGate_View::check_result( $facts ), 0, $started ? __( 'The public check is complete.', 'opsgate' ) : '' );
	}

	/**
	 * The site OpsGate holds for this connection. Shows the reason instead, and ends, when OpsGate does not confirm the
	 * connection or when it belongs to another website: a copied WordPress keeps the connection of the original, and it must
	 * not show results or start scans for it.
	 *
	 * @return array
	 */
	private static function own_site() {
		$answer = OpsGate_Client::ask( 'GET', '/v1/sites/connection', OpsGate_Client::scope() );
		if ( OpsGate_Client::refused( $answer ) ) {
			self::show( OpsGate_View::refused( 'refused' ) );
		}
		$site = isset( $answer['data']['site'] ) && is_array( $answer['data']['site'] ) ? $answer['data']['site'] : array();
		if ( 200 !== $answer['status'] || ! $site ) {
			self::show( OpsGate_View::no_answer( true ) );
		}
		$address = (string) ( $site['site_url'] ?? '' );
		$identity = OpsGate_Client::identity( $address );
		if ( 'same' !== $identity ) {
			self::show( OpsGate_View::refused( 'other' === $identity ? 'copy' : 'unsure', $address ) );
		}
		return $site;
	}

	/**
	 * State of a connected site.
	 *
	 * @return void
	 */
	private static function connected() {
		$site   = self::own_site();
		$status = $site['connection_status'] ?? '';
		$taken  = in_array( $status, array( 'connected', 'disconnected' ), true ) && 'accepted' === self::report( $site );
		if ( 'disconnected' === $status ) {
			// OpsGate has just accepted the credential, so the connection exists: the site did not answer OpsGate.
			// Only OpsGate's own check, minutes later, says that it answers again; an address it has just taken does not.
			$why = 0 !== stripos( OpsGate_Client::endpoint(), 'https://' ) ? 'https' : ( $taken ? 'address' : '' );
			self::show( get_transient( 'opsgate_moved' ) === OpsGate_Client::endpoint() ? OpsGate_View::refused( 'moved' ) : OpsGate_View::unreachable( $why ) );
		}
		if ( 'connected' !== $status ) {
			self::show( OpsGate_View::refused( 'ended' ) );
		}

		$scan   = self::followed_scan(); // before the result: a scan that is said to be complete is then always in it
		$run    = OpsGate_Client::ask( 'GET', '/v1/sites/latest-run', OpsGate_Client::scope() + array( 'include_previous' => 'false' ), true, 12 );
		$latest = 200 === $run['status'] ? $run['data'] : null;
		self::show( OpsGate_View::connected( $site, $latest, $scan ), 'running' === $scan ? 5 : 0, 'done' === $scan ? __( 'The scan is complete.', 'opsgate' ) : '' );
	}

	/**
	 * Tell OpsGate where it can read this site when that has changed: after an update of this plugin, and after a change of
	 * the permalink structure, which moves the address. OpsGate says which address and version it holds, and it accepts only
	 * an address of the connected site itself. A report that was not accepted is not repeated within the hour, and
	 * at most ten are sent in an hour.
	 *
	 * @param array $site Site as OpsGate holds it. The caller has made sure that it is this website.
	 * @return string 'accepted' when OpsGate has taken a new address, otherwise ''.
	 */
	private static function report( $site ) {
		$address = OpsGate_Client::endpoint();
		$moved   = isset( $site['inventory_endpoint'] ) && $address !== $site['inventory_endpoint'];
		$report  = OPSGATE_VERSION . ' ' . $address;
		$sent    = array_filter( (array) get_transient( 'opsgate_reports' ) );
		if ( ( ! $moved && OPSGATE_VERSION === ( $site['connector_version'] ?? '' ) ) || end( $sent ) === $report || count( $sent ) >= 10 ) {
			return '';
		}
		set_transient( 'opsgate_reports', array_merge( $sent, array( $report ) ), HOUR_IN_SECONDS );
		$answer = OpsGate_Client::ask(
			'POST',
			'/v1/sites/connectors/register',
			OpsGate_Client::scope() + array(
				'credential'                => OpsGate_Client::credential(),
				'connector_version'         => OPSGATE_VERSION,
				'connector_installation_id' => OpsGate_Client::installation_id(),
				'inventory_endpoint'        => $address,
				'site_url'                  => OpsGate_Client::site_url(),
			),
			false
		);
		$insecure = 0 === stripos( (string) ( $site['site_url'] ?? '' ), 'https://' ) && 0 !== stripos( $address, 'https://' );
		if ( 'site_registration_address_mismatch' === $answer['code'] && ! $insecure ) {
			// OpsGate does not follow the site to another place without a new code, and the screen says so. An address
			// without HTTPS is a setting of this WordPress, which no code changes: the screen for no answer names it.
			set_transient( 'opsgate_moved', $address, HOUR_IN_SECONDS );
		}
		return $moved && 200 === $answer['status'] ? 'accepted' : '';
	}

	/**
	 * The scan started from this screen: '', running, done or failed, as OpsGate records it.
	 *
	 * @return string
	 */
	private static function followed_scan() {
		$scan = get_option( OpsGate_Client::SCAN, array() );
		if ( ! is_array( $scan ) || empty( $scan['id'] ) ) {
			return '';
		}
		$answer = OpsGate_Client::ask( 'GET', '/v1/jobs/' . rawurlencode( (string) $scan['id'] ) );
		$state  = strtolower( (string) ( $answer['data']['state'] ?? '' ) );
		if ( in_array( $state, array( 'completed', 'succeeded' ), true ) ) {
			delete_option( OpsGate_Client::SCAN );
			return 'done';
		}
		if ( in_array( $state, array( 'failed', 'cancelled', 'canceled', 'dead' ), true ) ) {
			delete_option( OpsGate_Client::SCAN );
			return 'failed';
		}
		if ( time() - (int) ( $scan['at'] ?? 0 ) > self::SCAN_LIMIT ) {
			delete_option( OpsGate_Client::SCAN );
			return 'late';
		}
		return 'running';
	}

	/**
	 * Action: start the free public check, or repeat it.
	 *
	 * @return void
	 */
	public static function do_check() {
		self::guard();
		if ( OpsGate_Client::is_connected() || OpsGate_Client::credential_unreadable() ) {
			// The form came from a page opened before the site was connected. A free check would replace the connection.
			self::do_state();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		if ( '' !== $email || ! self::was_checked() ) {
			if ( ! is_email( $email ) ) {
				self::refuse( __( 'Enter a complete email address, such as name@example.com.', 'opsgate' ) );
			}
			$answer = OpsGate_Client::ask(
				'POST',
				'/v1/onboarding/free-site',
				array(
					'site_label'     => OpsGate_Client::site_name(),
					'site_url'       => OpsGate_Client::site_url(),
					'contact_email'  => $email,
					'source'         => 'wordpress_plugin',
					'plugin_version' => OPSGATE_VERSION,
				),
				false,
				15
			);
			$account = (string) ( $answer['data']['account_id'] ?? '' );
			$site    = (string) ( $answer['data']['site']['site_id'] ?? '' );
			if ( 200 !== $answer['status'] || '' === $account || '' === $site ) {
				self::refuse( self::check_problem( $answer ) );
			}
			OpsGate_Client::store_site( $account, $site );
		}

		update_option( OpsGate_Client::CHECK, time(), false );
		$answer = OpsGate_Client::ask(
			'POST',
			'/v1/sites/' . rawurlencode( OpsGate_Client::site_id() ) . '/public-checks/run',
			array( 'account_id' => OpsGate_Client::account_id() ),
			false,
			15
		);
		if ( 200 !== $answer['status'] ) {
			delete_option( OpsGate_Client::CHECK );
			if ( 404 === $answer['status'] && OpsGate_Client::refused( $answer ) ) {
				delete_option( OpsGate_Client::ACCOUNT );
				delete_option( OpsGate_Client::SITE );
			}
			self::refuse( self::check_problem( $answer ) );
		}
		self::show( OpsGate_View::checking(), 3, __( 'The public check has started.', 'opsgate' ) );
	}

	/**
	 * Why a public check did not start.
	 *
	 * @param array $answer Answer of OpsGate_Client::ask().
	 * @return string
	 */
	private static function check_problem( $answer ) {
		$code = $answer['code'];
		if ( 0 === $answer['status'] || $answer['status'] >= 500 ) {
			return __( 'OpsGate did not answer, so the check did not start. Wait a minute, then try again.', 'opsgate' );
		}
		if ( 'site_limit_reached_for_plan' === $code ) {
			return __( 'This email address has already checked three sites, the limit of the free check. You can check those sites again, or connect this one with an OpsGate plan.', 'opsgate' );
		}
		if ( false !== strpos( $code, 'email' ) ) {
			return __( 'OpsGate did not accept this email address. Check it for typing mistakes.', 'opsgate' );
		}
		if ( 429 === $answer['status'] ) {
			return __( 'Too many checks were started in a short time. Wait a few minutes, then try again.', 'opsgate' );
		}
		if ( 404 === $answer['status'] ) {
			return __( 'OpsGate no longer holds the earlier check of this site. Reload this page to start a new one.', 'opsgate' );
		}
		if ( 'site_retired' === $code ) {
			return __( 'This site was retired in OpsGate. Reactivate it there first.', 'opsgate' );
		}
		return __( 'OpsGate cannot check this address. The site must open on the public internet with its own domain name.', 'opsgate' );
	}

	/**
	 * Action: connect this site with a pairing code. It runs only when an administrator submits the form.
	 *
	 * @return void
	 */
	public static function do_pair() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$code = isset( $_POST['code'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : '';
		if ( strlen( $code ) < 8 || strlen( $code ) > 255 ) {
			self::refuse( __( 'This is not a complete pairing code. Copy the whole code from OpsGate and paste it again.', 'opsgate' ) );
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			self::refuse( __( 'This server lacks the PHP OpenSSL extension, which protects the connection. Ask your hosting provider to turn it on. The code was not used.', 'opsgate' ) );
		}
		$answer = OpsGate_Client::ask(
			'POST',
			'/v1/sites/pairing/complete',
			array(
				'pairing_code'              => $code,
				'site_url'                  => OpsGate_Client::site_url(),
				'site_label'                => OpsGate_Client::site_name(),
				'connector_version'         => OPSGATE_VERSION,
				'connector_installation_id' => OpsGate_Client::installation_id(),
				'inventory_endpoint'        => OpsGate_Client::endpoint(),
				'contact_email'             => (string) get_option( 'admin_email' ),
			),
			false,
			20
		);
		$site       = isset( $answer['data']['site'] ) && is_array( $answer['data']['site'] ) ? $answer['data']['site'] : array();
		$credential = (string) ( $answer['data']['credential']['credential'] ?? '' );
		if ( 200 !== $answer['status'] || empty( $site['account_id'] ) || empty( $site['site_id'] ) || '' === $credential ) {
			self::refuse( self::pair_problem( $answer ) );
		}
		if ( ! OpsGate_Client::store_credential( $credential ) ) {
			self::refuse( __( 'WordPress could not store the connection safely. Create a new code in OpsGate, then try again.', 'opsgate' ) );
		}
		OpsGate_Client::store_site( (string) $site['account_id'], (string) $site['site_id'] );
		$me = OpsGate_REST::choice( get_current_user_id() );
		update_option( OpsGate_Client::SIGN_IN, '' !== $me ? $me : 'none', false );
		if ( ! empty( $site['site_url'] ) ) {
			// The code was made for this website and works once, so it answers the question that a different folder would raise.
			OpsGate_Client::confirm( (string) $site['site_url'] );
		}
		delete_transient( 'opsgate_reports' );
		delete_transient( 'opsgate_moved' );
		delete_option( OpsGate_Client::CHECK );
		delete_option( OpsGate_Client::SCAN );
		self::connected();
	}

	/**
	 * Why a pairing code did not connect this site.
	 *
	 * @param array $answer Answer of OpsGate_Client::ask().
	 * @return string
	 */
	private static function pair_problem( $answer ) {
		switch ( $answer['code'] ) {
			case 'pairing_code_invalid':
				return __( 'OpsGate does not recognise this code. Copy the whole code again, or create a new one.', 'opsgate' );
			case 'site_pairing_session_expired':
				return __( 'This code has expired. Create a new one in OpsGate and paste it here.', 'opsgate' );
			case 'site_pairing_session_not_pending':
				return __( 'This code has already been used or replaced. Create a new one in OpsGate and paste it here. If OpsGate shows this site as connected, end that connection in its settings first.', 'opsgate' );
			case 'site_pairing_address_mismatch':
				return sprintf(
					/* translators: %s: address of this WordPress site. */
					__( 'This code was created for another website. Create one for %s.', 'opsgate' ),
					OpsGate_Client::site_host()
				);
			case 'secure_connection_required':
				return __( 'OpsGate connects only over HTTPS, and this site does not use it yet. Set up HTTPS with your hosting provider, change both addresses in Settings > General to https://, then enter the same code again.', 'opsgate' );
			case 'site_retired':
				return __( 'This site was retired in OpsGate. Reactivate it there, then create a new code.', 'opsgate' );
			case 'site_connection_mode_not_allowed_for_plan':
				return __( 'The OpsGate plan of this site does not include a connection. Choose Starter, Pro or Agency in OpsGate, then create a new code.', 'opsgate' );
		}
		if ( 0 === $answer['status'] || $answer['status'] >= 500 ) {
			return __( 'OpsGate did not answer, so it is not certain that the site was connected. Wait a minute and try the same code again.', 'opsgate' );
		}
		if ( 429 === $answer['status'] ) {
			return __( 'Too many attempts in a short time. Wait a few minutes, then try again.', 'opsgate' );
		}
		return __( 'OpsGate did not accept this code. Create a new one in OpsGate and paste it here.', 'opsgate' );
	}

	/**
	 * Action: ask OpsGate to scan this site.
	 *
	 * @return void
	 */
	public static function do_scan() {
		self::guard();
		if ( ! OpsGate_Client::is_connected() ) {
			self::show( OpsGate_View::refused( 'refused' ) );
		}
		self::own_site();
		if ( 'running' === self::followed_scan() ) {
			self::connected();
		}
		$answer = OpsGate_Client::ask(
			'POST',
			'/v1/jobs/dispatch',
			OpsGate_Client::scope() + array( 'job_type' => 'portfolio_triage' ),
			true,
			15
		);
		$job    = (string) ( $answer['data']['job_id'] ?? '' );
		if ( 401 === $answer['status'] && OpsGate_Client::refused( $answer ) ) {
			self::show( OpsGate_View::refused( 'refused' ) );
		}
		if ( 200 !== $answer['status'] || '' === $job ) {
			if ( 0 === $answer['status'] || $answer['status'] >= 500 ) {
				self::refuse( __( 'OpsGate did not answer, so the scan may not have started. Wait a minute, then try again.', 'opsgate' ) );
			}
			self::refuse( __( 'OpsGate did not start the scan. Open OpsGate to see what this account can run.', 'opsgate' ) );
		}
		update_option(
			OpsGate_Client::SCAN,
			array(
				'id' => sanitize_text_field( $job ),
				'at' => time(),
			),
			false
		);
		self::connected();
	}

	/**
	 * Action: an administrator states that the connected website and this WordPress are the same one. It holds for this pair
	 * of addresses only, so a later copy at another address asks again. It changes nothing at OpsGate.
	 *
	 * @return void
	 */
	public static function do_same() {
		self::guard();
		if ( ! OpsGate_Client::is_connected() ) {
			self::do_state();
		}
		$answer  = OpsGate_Client::ask( 'GET', '/v1/sites/connection', OpsGate_Client::scope() );
		$address = 200 === $answer['status'] ? (string) ( $answer['data']['site']['site_url'] ?? '' ) : '';
		if ( '' !== $address && 'unsure' === OpsGate_Client::identity( $address ) ) {
			OpsGate_Client::confirm( $address );
		}
		self::connected();
	}

	/**
	 * Action: choose the administrator that OpsGate signs in, or nobody.
	 *
	 * @return void
	 */
	public static function do_signin() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$choice = isset( $_POST['user'] ) ? sanitize_key( wp_unslash( $_POST['user'] ) ) : '';
		$choice = 'none' === $choice ? 'none' : OpsGate_REST::choice( (int) $choice );
		if ( '' === $choice ) {
			self::refuse( __( 'Choose an administrator of this site who has no more rights than you.', 'opsgate' ) );
		}
		update_option( OpsGate_Client::SIGN_IN, $choice, false );
		wp_send_json_success( array( 'text' => __( 'Saved.', 'opsgate' ) ) );
	}
}
