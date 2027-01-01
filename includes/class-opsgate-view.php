<?php
/**
 * What the OpsGate screen shows. Every method returns HTML whose values are escaped where they are written.
 *
 * Nothing here judges the site. The condition, the score, its areas and its reasons are printed as OpsGate returned
 * them; a fact that OpsGate did not record is named as not recorded.
 *
 * @package OpsGate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Views.
 */
final class OpsGate_View {

	/** Days after which OpsGate itself no longer treats a scan as current. */
	const FRESH_DAYS = 14;

	/* ---------- parts ---------- */

	/**
	 * Head of the screen: product, site, state of the connection.
	 *
	 * @param string $state Sentence, already plain text.
	 * @param string $tone  ok, warn, bad or none.
	 * @param string $more  Escaped HTML after the state.
	 * @return string
	 */
	private static function head( $state, $tone, $more = '' ) {
		return '<div class="og-head"><div><p class="og-brand">' . self::mark() . 'OpsGate</p><h2 class="og-site">' . esc_html( OpsGate_Client::site_name() ) . '</h2>'
			. '<p class="og-facts"><span class="og-dot og-' . esc_attr( $tone ) . '">' . esc_html( $state ) . '</span><span>' . esc_html( OpsGate_Client::site_host() ) . '</span>' . $more . '</p></div></div>';
	}

	/**
	 * The mark.
	 *
	 * @return string
	 */
	private static function mark() {
		return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6.5" y="2.5" width="11" height="19" rx="5.5"/><circle cx="12" cy="12" r="2.5"/></svg>';
	}

	/**
	 * Small links at the end of the screen.
	 *
	 * @return string
	 */
	private static function foot() {
		$to   = array(
			'docs'    => __( 'Documentation', 'opsgate' ),
			'privacy' => __( 'Privacy policy', 'opsgate' ),
			'contact' => __( 'Contact support', 'opsgate' ),
		);
		$html = '';
		foreach ( $to as $path => $text ) {
			$html .= self::link( OpsGate_Client::CONSOLE . '/' . $path, $text, 'og-link' );
		}
		return '<div class="og-foot">' . $html . '<span>' . esc_html(
			sprintf(
				/* translators: %s: plugin version. */
				__( 'Plugin version %s', 'opsgate' ),
				OPSGATE_VERSION
			)
		) . '</span></div>';
	}

	/**
	 * Link that opens in a new tab and says so.
	 *
	 * @param string $url  Address.
	 * @param string $text Text.
	 * @param string $css  Class.
	 * @return string
	 */
	private static function link( $url, $text, $css = 'og-btn og-ghost' ) {
		return '<a class="' . esc_attr( $css ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'opsgate' ) . '</span></a>';
	}

	/**
	 * Button that runs one of the actions of assets/opsgate.js.
	 *
	 * @param string $do   Action.
	 * @param string $text Text.
	 * @param bool   $main Main action of the view.
	 * @return string
	 */
	private static function button( $do, $text, $main = false ) {
		return '<button type="button" class="og-btn ' . ( $main ? 'og-main' : 'og-ghost' ) . '" data-do="' . esc_attr( $do ) . '">' . esc_html( $text ) . '</button>';
	}

	/**
	 * Tinted condition label.
	 *
	 * @param string $text Text.
	 * @param string $tone ok, warn, bad or none.
	 * @return string
	 */
	private static function chip( $text, $tone ) {
		return '<p class="og-chip og-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Page of the console for this site.
	 *
	 * @param string $page dashboard, scan or settings.
	 * @return string
	 */
	private static function console( $page ) {
		return OpsGate_Client::console_base() . '/console/sites/' . rawurlencode( OpsGate_Client::site_id() ) . '/' . $page;
	}

	/**
	 * Where OpsGate makes a pairing code. The site address and name travel only when this link is opened.
	 *
	 * @param string $css Class.
	 * @return string
	 */
	private static function code_link( $css = 'og-btn og-ghost' ) {
		$url = add_query_arg(
			array(
				'opsgate_source'           => 'wordpress',
				'opsgate_scope_site_url'   => rawurlencode( OpsGate_Client::site_url() ),
				'opsgate_scope_site_label' => rawurlencode( OpsGate_Client::site_name() ),
			),
			OpsGate_Client::console_base() . '/console/connect'
		);
		return self::link( $url, __( 'Get a code in OpsGate', 'opsgate' ), $css );
	}

	/**
	 * Dialog for the pairing code.
	 *
	 * @return string
	 */
	private static function pairing() {
		$sent = sprintf(
			/* translators: 1: site address, 2: email address, 3: WordPress user name. */
			__( 'Completing sends OpsGate this site’s address (%1$s) and name, the plugin version and the site’s administration email address (%2$s). From then on, OpsGate reads the site’s software list and health facts when it runs a scan, and “Open WordPress admin” in OpsGate signs in as %3$s. You can change that person here.', 'opsgate' ),
			OpsGate_Client::site_host(),
			(string) get_option( 'admin_email' ),
			wp_get_current_user()->user_login
		);
		return '<dialog class="og-dialog" id="og-pair" aria-labelledby="og-pair-t"><form data-do="pair" novalidate><h2 id="og-pair-t">' . esc_html__( 'Connect this site', 'opsgate' ) . '</h2>'
			. '<p>' . esc_html__( 'Paste the pairing code from your OpsGate account.', 'opsgate' ) . '</p>'
			. '<label for="og-code">' . esc_html__( 'Pairing code', 'opsgate' ) . '</label><input id="og-code" name="code" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="og-pair-e og-pair-n">'
			. '<p class="og-error" id="og-pair-e" role="alert" hidden></p><p class="og-small og-nocode">' . esc_html__( 'No code yet?', 'opsgate' ) . ' ' . self::code_link( 'og-link' ) . '. ' . esc_html__( 'It works once and expires after 30 minutes.', 'opsgate' ) . '</p><p class="og-small" id="og-pair-n">' . esc_html( $sent ) . ' ' . self::link( OpsGate_Client::CONSOLE . '/privacy', __( 'Privacy policy', 'opsgate' ), 'og-link' ) . '</p>'
			. '<div class="og-acts"><button type="submit" class="og-btn og-main" data-busy="' . esc_attr__( 'Connecting', 'opsgate' ) . '">' . esc_html__( 'Complete Pairing', 'opsgate' ) . '</button><button type="button" class="og-btn og-ghost" data-do="close">' . esc_html__( 'Cancel', 'opsgate' ) . '</button></div></form></dialog>';
	}

	/**
	 * What a connection adds.
	 *
	 * @return string
	 */
	private static function connect_side() {
		$adds = array(
			__( 'Known vulnerabilities in the installed plugins', 'opsgate' ),
			__( 'Pending WordPress, plugin and theme updates', 'opsgate' ),
			__( 'Scan history, reports and alerts in OpsGate', 'opsgate' ),
		);
		$list = '';
		foreach ( $adds as $add ) {
			$list .= '<li>' . esc_html( $add ) . '</li>';
		}
		return '<section class="og-side">' . self::unlit() . '<h3>' . esc_html__( 'Connect this site', 'opsgate' ) . '</h3><p>' . esc_html__( 'A connection adds what cannot be seen from outside.', 'opsgate' ) . '</p><ul class="og-adds">' . $list . '</ul>'
			. '<div class="og-acts">' . self::code_link() . self::button( 'open-pair', __( 'Connect with Pairing Code', 'opsgate' ) ) . '</div>'
			. '<p class="og-small">' . esc_html__( 'Requires a Starter, Pro or Agency plan.', 'opsgate' ) . ' ' . self::link( OpsGate_Client::CONSOLE . '/pricing', __( 'See plans', 'opsgate' ), 'og-link' ) . '</p></section>';
	}

	/* ---------- before a connection ---------- */

	/**
	 * First screen. Nothing has been sent.
	 *
	 * @param string $email Address offered in the form.
	 * @param string $error Sentence shown at the form.
	 * @return string
	 */
	public static function first( $email, $error = '' ) {
		return self::head( __( 'Not connected', 'opsgate' ), 'none' )
			. '<div class="og-sheet og-split"><section class="og-lead"><h2>' . esc_html__( 'See what the public internet sees.', 'opsgate' ) . '</h2>'
			. '<p>' . esc_html__( 'The free check reads this site from outside, as a visitor would: whether it responds, its HTTPS certificate, security headers, DNS, CDN and domain registration. It needs no account.', 'opsgate' ) . '</p>'
			. '<form class="og-form" data-do="check" novalidate><label for="og-email">' . esc_html__( 'Your email address', 'opsgate' ) . '</label><input id="og-email" name="email" type="email" autocomplete="email" value="' . esc_attr( $email ) . '" aria-describedby="og-check-n og-check-e">'
			. '<p class="og-error" id="og-check-e" role="alert"' . ( '' === $error ? ' hidden' : '' ) . '>' . esc_html( $error ) . '</p>'
			. '<button type="submit" class="og-btn og-main" data-busy="' . esc_attr__( 'Starting the check', 'opsgate' ) . '">' . esc_html__( 'Run free check', 'opsgate' ) . '</button>'
			. '<p class="og-small" id="og-check-n">' . esc_html(
				sprintf(
					/* translators: %s: address of this site. */
					__( 'Nothing is sent before you press the button. It then sends your email address, this site’s address (%s) and name, and the plugin version to OpsGate. Each email address can check three sites.', 'opsgate' ),
					OpsGate_Client::site_host()
				)
			) . ' ' . self::link( OpsGate_Client::CONSOLE . '/privacy', __( 'Privacy policy', 'opsgate' ), 'og-link' ) . '</p></form></section>'
			. self::connect_side() . '</div>' . self::pairing() . self::foot();
	}

	/**
	 * Names of the six public facts, in the order of the OpsGate website.
	 *
	 * @return string[]
	 */
	private static function fact_names() {
		return array(
			__( 'Reachability', 'opsgate' ),
			__( 'HTTPS certificate', 'opsgate' ),
			__( 'Security headers', 'opsgate' ),
			__( 'DNS', 'opsgate' ),
			__( 'CDN or edge', 'opsgate' ),
			__( 'Domain registration', 'opsgate' ),
		);
	}

	/**
	 * A public check that has not reported yet.
	 *
	 * @return string
	 */
	public static function checking() {
		$rows = array();
		foreach ( self::fact_names() as $name ) {
			$rows[] = array( $name, 'wait', __( 'Checking', 'opsgate' ), '' );
		}
		return self::head( __( 'Not connected', 'opsgate' ), 'none' )
			. '<div class="og-sheet og-split"><section class="og-lead">' . self::chip( __( 'Public check in progress', 'opsgate' ), 'data' ) . '<h2>' . esc_html__( 'OpsGate is reading this site from outside.', 'opsgate' ) . '</h2>'
			. '<p>' . esc_html__( 'This normally takes less than a minute. You can leave this page and come back; the result will be here.', 'opsgate' ) . '</p></section>'
			. '<section class="og-side og-list"><h3>' . esc_html__( 'What is being checked', 'opsgate' ) . '</h3>' . self::rows( $rows ) . '</section></div>' . self::foot();
	}

	/**
	 * List of facts.
	 *
	 * @param array $rows Each: name, tone, fact, explanation.
	 * @return string
	 */
	private static function rows( $rows ) {
		$html = '';
		foreach ( $rows as $row ) {
			$html .= '<div class="og-row og-' . esc_attr( $row[1] ) . '"><dt>' . esc_html( $row[0] ) . '</dt><dd>' . ( 'warn' === $row[1] ? '<b>' . esc_html__( 'Needs attention.', 'opsgate' ) . '</b> ' : '' ) . esc_html( $row[2] )
				. ( '' !== $row[3] ? '<span>' . esc_html( $row[3] ) . '</span>' : '' ) . '</dd></div>';
		}
		return '<dl class="og-rows">' . $html . '</dl>';
	}

	/**
	 * The six facts of a public check, in the words of the OpsGate website. Tones: ok, warn, un (not recorded), info.
	 *
	 * @param array $c Recorded facts.
	 * @return array
	 */
	private static function facts( $c ) {
		$part  = static function ( $key ) use ( $c ) {
			return isset( $c[ $key ] ) && is_array( $c[ $key ] ) ? $c[ $key ] : array();
		};
		$reach = $part( 'reachability' );
		$ssl   = $part( 'ssl' );
		$heads = $part( 'security_headers' );
		$dns   = $part( 'dns' );
		$cdn   = $part( 'cdn' );
		$dom   = $part( 'domain' );
		$names = self::fact_names();
		$rows  = array();
		$said  = (string) ( $ssl['error'] ?? '' );

		// The server answered but its certificate was refused, as a browser refuses it: an observation, not a silent site.
		$refused = empty( $ssl['ok'] ) && preg_match( '/certificate/i', $said ) && preg_match( '/verify failed|expired|self.signed|mismatch|not valid for/i', $said );
		$up      = ! empty( $reach['ok'] );
		$silent  = $refused ? __( 'Not recorded: the secure connection was refused because of the certificate.', 'opsgate' ) : __( 'Not recorded: the site did not answer.', 'opsgate' );

		if ( $up ) {
			/* translators: %s: HTTP status number. */
			$rows[] = array( $names[0], 'ok', sprintf( __( 'Responding, HTTP %s.', 'opsgate' ), $reach['status'] ?? __( 'status not recorded', 'opsgate' ) ), __( 'The site answered at the time of this check. Uptime over time needs a monitor in OpsGate.', 'opsgate' ) );
		} elseif ( $refused ) {
			$rows[] = array( $names[0], 'un', __( 'The server answered, but its certificate was refused.', 'opsgate' ), __( 'The page could not be opened securely, so its response was not read.', 'opsgate' ) );
		} else {
			$rows[] = array( $names[0], 'un', __( 'No response.', 'opsgate' ), __( 'OpsGate received no usable answer from this address. This is one observation, not a record of past availability.', 'opsgate' ) );
		}

		if ( ! empty( $ssl['ok'] ) && ! empty( $ssl['valid'] ) ) {
			$days = isset( $ssl['days_to_expiry'] ) && is_numeric( $ssl['days_to_expiry'] ) ? (int) $ssl['days_to_expiry'] : null;
			$ends = self::day( $ssl['not_after'] ?? '' );
			/* translators: %s: number of days. */
			$left = null === $days ? '' : sprintf( _n( '%s day left', '%s days left', $days, 'opsgate' ), number_format_i18n( $days ) );
			/* translators: %s: date, or number of days left. */
			$text   = '' !== $ends ? sprintf( __( 'Valid until %s.', 'opsgate' ), $ends . ( $left ? ', ' . $left : '' ) ) : ( $left ? sprintf( __( 'Valid, %s.', 'opsgate' ), $left ) : __( 'Valid.', 'opsgate' ) );
			$soon   = null !== $days && $days <= 30;
			$rows[] = array( $names[1], $soon ? 'warn' : 'ok', $text, $soon ? __( 'Confirm that automatic renewal is active. Visitors see a browser warning once it expires.', 'opsgate' ) : '' );
		} elseif ( $refused ) {
			$why    = preg_match( '/mismatch|not valid for/i', $said ) ? __( 'The certificate does not cover this address.', 'opsgate' ) : ( preg_match( '/expired/i', $said ) ? __( 'The certificate has expired.', 'opsgate' ) : __( 'The certificate could not be verified.', 'opsgate' ) );
			$rows[] = array( $names[1], 'warn', $why, __( 'Browsers can warn visitors before they open the site. Renew the certificate or correct its installation.', 'opsgate' ) );
		} else {
			$rows[] = array( $names[1], 'un', __( 'Not recorded: the certificate could not be read.', 'opsgate' ), '' );
		}

		if ( ! empty( $heads['ok'] ) && ! empty( $heads['grade'] ) ) {
			$missing = isset( $heads['missing'] ) && is_array( $heads['missing'] ) ? array_filter( $heads['missing'], 'is_string' ) : array();
			$present = isset( $heads['present'] ) && is_array( $heads['present'] ) ? count( $heads['present'] ) : 0;
			/* translators: 1: grade letter, 2: headers present, 3: headers looked for. */
			$text   = sprintf( __( 'Grade %1$s: %2$d of %3$d present.', 'opsgate' ), (string) $heads['grade'], $present, $present + count( $missing ) );
			$rows[] = array(
				$names[2],
				in_array( $heads['grade'], array( 'C', 'D', 'F' ), true ) ? 'warn' : 'ok',
				$text,
				/* translators: %s: names of HTTP headers. */
				$missing ? sprintf( __( 'Absent: %s. These headers tell browsers how to handle your pages safely, and can usually be added in the server or CDN configuration.', 'opsgate' ), implode( ', ', $missing ) ) : '',
			);
		} else {
			$rows[] = array( $names[2], 'un', $silent, '' );
		}

		$rows[] = ! empty( $dns['ok'] )
			? array( $names[3], 'ok', __( 'The domain name resolves to a server address.', 'opsgate' ), '' )
			: array( $names[3], 'un', __( 'Not recorded: the name could not be resolved.', 'opsgate' ), __( 'Check the domain’s DNS settings.', 'opsgate' ) );

		if ( ! $up ) {
			$rows[] = array( $names[4], 'un', $silent, '' );
		} elseif ( ! empty( $cdn['detected'] ) ) {
			/* translators: %s: name of a CDN provider. */
			$rows[] = array( $names[4], 'ok', empty( $cdn['provider'] ) ? __( 'Edge provider detected.', 'opsgate' ) : sprintf( __( 'Edge provider detected: %s.', 'opsgate' ), (string) $cdn['provider'] ), '' );
		} else {
			$rows[] = array( $names[4], 'info', __( 'No CDN fingerprint in the response headers.', 'opsgate' ), __( 'A CDN may still be in use without identifying itself.', 'opsgate' ) );
		}

		$ends = self::day( $dom['expiry_utc'] ?? '' );
		if ( ! empty( $dom['ok'] ) && '' !== $ends ) {
			$soon = isset( $dom['days_to_expiry'] ) && is_numeric( $dom['days_to_expiry'] ) && $dom['days_to_expiry'] <= 30;
			/* translators: %s: date. */
			$rows[] = array( $names[5], $soon ? 'warn' : 'ok', sprintf( __( 'Registered until %s.', 'opsgate' ), $ends ), $soon ? __( 'Confirm that automatic renewal is active with your domain registrar.', 'opsgate' ) : '' );
		} else {
			$rows[] = array( $names[5], 'un', __( 'Not recorded: the registry lookup returned no expiry date.', 'opsgate' ), '' );
		}
		return $rows;
	}

	/**
	 * Result of the public check. It carries no score: six outside facts do not make one.
	 *
	 * @param array $c Recorded facts.
	 * @return string
	 */
	public static function check_result( $c ) {
		$rows  = self::facts( $c );
		$count = array_count_values( array_column( $rows, 1 ) );
		$warn  = $count['warn'] ?? 0;
		$un    = $count['un'] ?? 0;
		$all   = count( $rows );
		if ( 1 === $warn ) {
			$name = $rows[ array_search( 'warn', array_column( $rows, 1 ), true ) ][0];
			/* translators: %s: name of a public fact, for example Security headers. */
			$title = sprintf( __( 'To review: %s', 'opsgate' ), $name );
			if ( self::fact_names()[2] === $name ) {
				$title = __( 'Security headers need attention.', 'opsgate' );
			} elseif ( self::fact_names()[1] === $name ) {
				$title = __( 'The HTTPS certificate needs attention.', 'opsgate' );
			} elseif ( self::fact_names()[5] === $name ) {
				$title = __( 'The domain registration needs attention.', 'opsgate' );
			}
		} elseif ( $warn ) {
			/* translators: 1: number of facts that need attention, 2: number of facts checked. */
			$title = sprintf( __( '%1$d of %2$d public facts need attention.', 'opsgate' ), $warn, $all );
		} elseif ( $un ) {
			/* translators: 1: number of facts not recorded, 2: number of facts checked. */
			$title = sprintf( _n( '%1$d of %2$d public facts could not be recorded.', '%1$d of %2$d public facts could not be recorded.', $un, 'opsgate' ), $un, $all );
		} else {
			$title = __( 'Nothing to correct in these public facts.', 'opsgate' );
		}
		$at = self::moment( $c['checked_at_utc'] ?? '' );
		/* translators: %s: date and time. */
		$when = '' !== $at ? sprintf( __( 'Checked from outside on %s.', 'opsgate' ), $at ) : __( 'Checked from outside. The time was not recorded.', 'opsgate' );

		$parts = array();
		foreach ( array(
			/* translators: %d: number of facts. */
			'ok'   => __( '%d fine', 'opsgate' ),
			/* translators: %d: number of facts. */
			'warn' => _n( '%d needs attention', '%d need attention', $warn, 'opsgate' ),
			/* translators: %d: number of facts. */
			'info' => __( '%d for information', 'opsgate' ),
			/* translators: %d: number of facts. */
			'un'   => __( '%d not recorded', 'opsgate' ),
		) as $tone => $text ) {
			if ( ! empty( $count[ $tone ] ) ) {
				$parts[] = sprintf( $text, $count[ $tone ] );
			}
		}
		/* translators: 1: number of facts, 2: list such as "3 fine, 1 needs attention". */
		$sum = sprintf( __( '%1$d facts: %2$s.', 'opsgate' ), $all, implode( ', ', $parts ) );

		return self::head( __( 'Not connected', 'opsgate' ), 'none' )
			. '<div class="og-sheet og-split"><section class="og-lead">' . self::chip( __( 'Public check complete', 'opsgate' ), 'none' ) . '<h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $sum ) . '</p><p class="og-small">' . esc_html( $when ) . ' <button type="button" class="og-text og-link" data-do="check">' . esc_html__( 'Check again', 'opsgate' ) . '</button></p>'
			. '<div class="og-unseen"><h3>' . esc_html__( 'Not part of this check', 'opsgate' ) . '</h3><p>' . esc_html__( 'The installed plugins and themes, the WordPress version, known vulnerabilities and pending updates. They can only be read on a connected site, so this result says nothing about them.', 'opsgate' ) . '</p></div>'
			. '<div class="og-acts">' . self::code_link( 'og-btn og-main' ) . self::button( 'open-pair', __( 'Connect with Pairing Code', 'opsgate' ) ) . '</div><p class="og-error" role="alert" hidden></p>'
			. '<p class="og-small">' . esc_html__( 'A connection requires a Starter, Pro or Agency plan.', 'opsgate' ) . ' ' . self::link( OpsGate_Client::CONSOLE . '/pricing', __( 'See plans', 'opsgate' ), 'og-link' ) . '</p></section>'
			. '<section class="og-side og-list"><h3>' . esc_html__( 'What was checked', 'opsgate' ) . '</h3>' . self::rows( $rows ) . '<p class="og-small">' . esc_html__( '“Not recorded” means that OpsGate could not establish the fact. It does not mean that the area is healthy.', 'opsgate' ) . '</p></section></div>'
			. self::pairing() . self::foot();
	}

	/* ---------- waiting and problems ---------- */

	/**
	 * Shown at once while the browser asks for the current state.
	 *
	 * @return string
	 */
	public static function waiting() {
		return self::head( __( 'Reading from OpsGate', 'opsgate' ), 'none' ) . '<div class="og-sheet og-alone og-still" aria-busy="true"><span class="og-bar"></span><span class="og-bar"></span><span class="og-bar"></span></div>';
	}

	/**
	 * OpsGate did not answer. Nothing is claimed about the site.
	 *
	 * @param bool $connected Whether this site holds a connection.
	 * @return string
	 */
	public static function no_answer( $connected ) {
		return self::head( __( 'OpsGate did not answer', 'opsgate' ), 'warn' )
			. '<div class="og-sheet og-alone">' . self::chip( __( 'No answer', 'opsgate' ), 'warn' ) . '<h2>' . esc_html__( 'The latest results could not be read.', 'opsgate' ) . '</h2><p>'
			. esc_html( $connected ? __( 'This says nothing about the condition of your site, and the connection has not been changed. Try again in a minute. If it continues, ask your hosting provider whether this server may contact api.opsgate.ca over HTTPS.', 'opsgate' ) : __( 'This says nothing about the condition of your site. Try again in a minute. If it continues, ask your hosting provider whether this server may contact api.opsgate.ca over HTTPS.', 'opsgate' ) )
			. '</p><div class="og-acts">' . self::button( 'state', __( 'Try again', 'opsgate' ), true ) . self::link( $connected ? self::console( 'dashboard' ) : OpsGate_Client::CONSOLE, __( 'Open OpsGate', 'opsgate' ) ) . '</div></div>' . ( $connected ? self::sign_in_sheet() : '' ) . self::foot();
	}

	/**
	 * The connection no longer works. The way forward is a new code, never a reload.
	 *
	 * @param string $why     refused, ended, unreadable, copy or unsure.
	 * @param string $address Address that the connection belongs to, for copy and unsure.
	 * @return string
	 */
	public static function refused( $why, $address = '' ) {
		$text = array(
			/* translators: %s: address of another website. */
			'copy'       => array( sprintf( __( 'This connection belongs to %s.', 'opsgate' ), preg_replace( '#^https?://#', '', untrailingslashit( $address ) ) ), __( 'This WordPress is at another address, as happens when a site is copied or moved. Nothing was changed for the connected site, and its results are not shown here.', 'opsgate' ) ),
			/* translators: %s: address of another website. */
			'unsure'     => array( sprintf( __( 'Is this WordPress the website %s?', 'opsgate' ), preg_replace( '#^https?://#', '', untrailingslashit( $address ) ) ), sprintf( /* translators: %s: address of this WordPress site. */ __( 'The connection was made for that address, but this WordPress answers at %s. That happens on a copy, and also when one website has several addresses, for example one for each language. Results are not shown until you decide.', 'opsgate' ), OpsGate_Client::site_host() ) ),
			'refused'    => array( __( 'OpsGate no longer accepts this connection.', 'opsgate' ), __( 'It was replaced or ended in OpsGate, so scans cannot read this site from the inside. Earlier results stay in your OpsGate account.', 'opsgate' ) ),
			'ended'      => array( __( 'This site is not connected any more.', 'opsgate' ), __( 'Its connection is no longer valid in OpsGate. Earlier results stay in your OpsGate account.', 'opsgate' ) ),
			'moved'      => array( __( 'This WordPress is no longer where OpsGate reads it.', 'opsgate' ), __( 'It now answers at another address of the same website. OpsGate does not follow such a change by itself, because a copy looks the same. Earlier results stay in your OpsGate account.', 'opsgate' ) ),
			'unreadable' => array( __( 'This site can no longer read its own connection.', 'opsgate' ), __( 'This happens when the WordPress security keys change or the site is copied to another server. Earlier results stay in your OpsGate account.', 'opsgate' ) ),
		);
		if ( 'unsure' === $why ) {
			return self::head( __( 'Confirmation needed', 'opsgate' ), 'warn' )
				. '<div class="og-sheet og-alone">' . self::chip( __( 'Two addresses', 'opsgate' ), 'warn' ) . '<h2>' . esc_html( $text[ $why ][0] ) . '</h2><p>' . esc_html( $text[ $why ][1] ) . '</p>'
				. '<p>' . esc_html__( 'If this is a copy, leave it as it is, or add its own address in OpsGate and enter the new pairing code here.', 'opsgate' ) . '</p><div class="og-acts">'
				. self::button( 'same', __( 'It is the same website', 'opsgate' ), true ) . self::button( 'open-pair', __( 'Connect with Pairing Code', 'opsgate' ) ) . '</div></div>'
				. self::pairing() . self::foot();
		}
		return self::head( __( 'Not connected', 'opsgate' ), 'bad' )
			. '<div class="og-sheet og-alone">' . self::chip( __( 'Connection needed', 'opsgate' ), 'bad' ) . '<h2>' . esc_html( $text[ $why ][0] ) . '</h2><p>' . esc_html( $text[ $why ][1] ) . '</p>'
			. '<p>' . esc_html( 'copy' === $why ? __( 'If this is the same website, open WordPress at that address. To connect this WordPress, add its address in OpsGate and enter the new pairing code here.', 'opsgate' ) : __( 'To reconnect, get a new pairing code in OpsGate and enter it here.', 'opsgate' ) ) . '</p><div class="og-acts">'
			. ( 'copy' === $why ? self::code_link( 'og-btn og-main' ) . self::button( 'open-pair', __( 'Connect with Pairing Code', 'opsgate' ) ) : self::button( 'open-pair', __( 'Connect with Pairing Code', 'opsgate' ), true ) . self::code_link() ) . '</div></div>'
			. self::pairing() . self::foot();
	}

	/**
	 * The connection is valid, but OpsGate could not reach this site at its last connection check. OpsGate restores the
	 * connection itself when the site answers, so no new code is asked for.
	 *
	 * @param string $why https when this WordPress has no HTTPS address, address when OpsGate has just taken a new one, otherwise ''.
	 * @return string
	 */
	public static function unreachable( $why = '' ) {
		$text = array(
			'https'   => array( __( 'HTTPS needed', 'opsgate' ), __( 'OpsGate reads this site only over HTTPS.', 'opsgate' ), __( 'The connection is still valid, but OpsGate does not send its key to an unprotected address. Until then, scans cannot read this site from the inside.', 'opsgate' ), __( 'Set up HTTPS with your hosting provider, then change both addresses in Settings > General to https://. The address is now:', 'opsgate' ) ),
			'address' => array( __( 'New address received', 'opsgate' ), __( 'OpsGate is checking the new address.', 'opsgate' ), __( 'The connection is still valid and needs no new code. OpsGate checks the address within a few minutes and restores the connection when the site answers.', 'opsgate' ), __( 'OpsGate now reads this site at:', 'opsgate' ) ),
			''        => array( __( 'Site did not answer', 'opsgate' ), __( 'OpsGate could not reach this site.', 'opsgate' ), __( 'The connection is still valid and needs no new code. OpsGate keeps checking and restores it when the site answers. Until then, scans cannot read this site from the inside.', 'opsgate' ), __( 'If this continues, ask your hosting provider, or check your security plugin, whether requests from OpsGate to this address are blocked:', 'opsgate' ) ),
		)[ $why ];
		return self::head( 'address' === $why ? __( 'Checking', 'opsgate' ) : __( 'Not reachable', 'opsgate' ), 'warn' )
			. '<div class="og-sheet og-alone">' . self::chip( $text[0], 'warn' ) . '<h2>' . esc_html( $text[1] ) . '</h2><p>' . esc_html( $text[2] ) . '</p><p>'
			. esc_html( $text[3] ) . ' <code>' . esc_html( OpsGate_Client::endpoint() ) . '</code></p>'
			. '<div class="og-acts">' . self::button( 'state', __( 'Check again', 'opsgate' ), true ) . self::link( self::console( 'settings' ), __( 'Open OpsGate', 'opsgate' ) ) . '</div></div>' . self::sign_in_sheet() . self::foot();
	}

	/* ---------- connected ---------- */

	/**
	 * Connected site.
	 *
	 * @param array      $site Site as OpsGate holds it.
	 * @param array|null $run  Answer with the latest completed scan; null when it could not be read.
	 * @param string     $scan Scan started here: '', running, done, failed or late.
	 * @return string
	 */
	public static function connected( $site, $run, $scan ) {
		$note = '';
		if ( 'running' === $scan ) {
			$note = __( 'A scan is running. This page updates when it finishes.', 'opsgate' );
		} elseif ( 'failed' === $scan ) {
			/* translators: %s: date of the earlier scan. */
			$note = sprintf( __( 'The newest scan did not complete. The result below is from the earlier scan of %s. Run a new scan, or open OpsGate for the recorded reason.', 'opsgate' ), self::day( $run['latest']['job']['finished_at_utc'] ?? '' ) );
		} elseif ( 'late' === $scan ) {
			$note = __( 'The scan started here has not reported back. Open OpsGate to see its state.', 'opsgate' );
		}
		if ( 'failed' === $scan && empty( $run['latest']['artifacts'] ) ) {
			$note = __( 'The last scan did not complete and recorded no result. Run it again, or open OpsGate for the recorded reason.', 'opsgate' );
		}
		$note = '' === $note ? '' : '<p class="og-note' . ( 'running' === $scan ? ' og-live' : ' og-alert' ) . '">' . esc_html( $note ) . '</p>';

		$latest = is_array( $run ) && ! empty( $run['latest']['artifacts'] ) && is_array( $run['latest']['artifacts'] ) ? $run['latest']['artifacts'] : array();
		if ( null === $run || ! $latest ) {
			$none = null === $run
				? array( __( 'The latest results could not be read.', 'opsgate' ), __( 'The site is connected. OpsGate did not return its last scan this time.', 'opsgate' ), __( 'Try again', 'opsgate' ), 'state' )
				: array( __( 'This site has not been scanned yet.', 'opsgate' ), __( 'The first scan reads the installed software, known vulnerabilities, pending updates and the site’s public response. It changes nothing on the site.', 'opsgate' ), __( 'Run first scan', 'opsgate' ), 'scan' );
			return self::head( __( 'Connected', 'opsgate' ), 'ok' )
				. '<div class="og-sheet og-alone">' . $note . ( 'running' === $scan ? '<h2>' . esc_html__( 'The first scan is running.', 'opsgate' ) . '</h2><p>' . esc_html__( 'The result appears here when OpsGate has recorded it. You can leave this page.', 'opsgate' ) . '</p><div class="og-acts">' : '<h2>' . esc_html( $none[0] ) . '</h2><p>' . esc_html( $none[1] ) . '</p><div class="og-acts">' . self::button( $none[3], $none[2], true ) )
				. self::link( self::console( 'dashboard' ), __( 'Open OpsGate', 'opsgate' ) ) . '</div><p class="og-error" role="alert" hidden></p></div>' . self::sign_in_sheet() . self::foot();
		}
		return self::assessment( $run, $latest, $scan, $note );
	}

	/**
	 * Body of one recorded result.
	 *
	 * @param array  $all  Results of the scan.
	 * @param string $kind Which one.
	 * @return array
	 */
	private static function body( $all, $kind ) {
		return isset( $all[ $kind ]['body'] ) && is_array( $all[ $kind ]['body'] ) ? $all[ $kind ]['body'] : array();
	}

	/**
	 * The recorded assessment.
	 *
	 * @param array  $run    Answer of OpsGate.
	 * @param array  $latest Results of the scan.
	 * @param string $scan   Scan started here.
	 * @param string $note   Escaped HTML.
	 * @return string
	 */
	private static function assessment( $run, $latest, $scan, $note ) {
		$summary = self::body( $latest, 'score_summary' );
		$result  = self::body( $latest, 'vulnerability_posture' )['scan_result'] ?? array();
		$result  = is_array( $result ) ? $result : array();
		$done    = (string) ( $run['latest']['job']['finished_at_utc'] ?? $summary['computed_at_utc'] ?? '' );
		$time    = strtotime( $done );
		$days    = $time ? (int) floor( max( 0, time() - $time ) / DAY_IN_SECONDS ) : null;
		$stale   = null === $days || $days >= self::FRESH_DAYS;
		$other   = array_key_exists( 'latest_describes_site', $run ) && false === $run['latest_describes_site'];
		$score   = ! $other && isset( $summary['score'] ) && is_numeric( $summary['score'] ) ? (int) round( (float) $summary['score'] ) : null;
		$tone    = self::tone( $score, (string) ( $result['condition']['state'] ?? '' ), $stale || $other );

		$when = null === $days ? __( 'Scan time not recorded', 'opsgate' ) : sprintf(
			'failed' === $scan
				/* translators: 1: date and time, 2: age of the scan. */
				? __( 'Last completed scan: %1$s, %2$s', 'opsgate' )
				/* translators: 1: date and time, 2: age of the scan. */
				: __( 'Last scan: %1$s, %2$s', 'opsgate' ),
			self::moment( $done ),
			self::ago( max( 0, time() - $time ) )
		);

		if ( $other ) {
			return self::head( __( 'Connected', 'opsgate' ), 'ok', '<span>' . esc_html( $when ) . '</span>' ) . $note
				. '<div class="og-sheet og-alone">' . self::chip( __( 'Another website answered', 'opsgate' ), 'warn' ) . '<h2>' . esc_html__( 'The last scan did not read this site.', 'opsgate' ) . '</h2><p>'
				. esc_html__( 'The address led to another website, so its result is not shown here. Check where the domain points, then run a new scan.', 'opsgate' ) . '</p>'
				. self::scan_acts( $scan, true ) . '</div>' . self::sign_in_sheet() . self::foot();
		}
		$chip  = self::condition( $result, $score, $stale );
		$title = (string) ( $result['headline']['title'] ?? '' );
		$title = '' !== $title ? $title : __( 'Assessment recorded', 'opsgate' );
		$text  = (string) ( $result['headline']['detail'] ?? '' );
		if ( $stale ) {
			$note .= '<p class="og-note og-alert">' . esc_html__( 'This result is no longer recent. Run a new scan before you rely on it.', 'opsgate' ) . '</p>';
		}

		$html = self::head( __( 'Connected', 'opsgate' ), 'ok', '<span>' . esc_html( $when ) . '</span>' )
			. $note . '<div class="og-sheet og-hero og-t-' . esc_attr( $tone ) . '">' . self::dial( $score, $summary, $tone, $stale )
			. '<section class="og-verdict">' . self::chip( $chip, $tone ) . '<h2>' . esc_html( $title ) . '</h2>' . ( '' !== $text ? '<p>' . esc_html( $text ) . '</p>' : '' ) . self::areas( $summary )
			. self::scan_acts( $scan, $stale || 'failed' === $scan ) . '</section></div>'
			. '<div class="og-pair">' . self::reasons( $summary ) . self::software( $latest ) . '</div>';
		return $html . self::foot();
	}

	/**
	 * Actions of an assessment. When the page asks for a new scan, the new scan is the main action.
	 *
	 * @param string $scan  Scan started here.
	 * @param bool   $again Whether the result should be replaced.
	 * @return string
	 */
	private static function scan_acts( $scan, $again ) {
		$run    = 'running' === $scan ? '<span class="og-btn og-ghost og-off">' . esc_html__( 'Scan running', 'opsgate' ) . '</span>' : self::button( 'scan', __( 'Run new scan', 'opsgate' ), $again );
		$first  = $again && 'running' !== $scan;
		$review = self::link( self::console( 'scan' ), __( 'Review in OpsGate', 'opsgate' ), $first ? 'og-btn og-ghost' : 'og-btn og-main' );
		return '<div class="og-acts">' . ( $first ? $run . $review : $review . $run ) . '</div><p class="og-error" role="alert" hidden></p>';
	}

	/**
	 * Age of a scan.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function ago( $seconds ) {
		if ( $seconds < HOUR_IN_SECONDS ) {
			return __( 'less than an hour ago', 'opsgate' );
		}
		if ( $seconds < DAY_IN_SECONDS ) {
			$n = (int) floor( $seconds / HOUR_IN_SECONDS );
			/* translators: %s: number of hours. */
			return sprintf( _n( '%s hour ago', '%s hours ago', $n, 'opsgate' ), number_format_i18n( $n ) );
		}
		$n = (int) floor( $seconds / DAY_IN_SECONDS );
		/* translators: %s: number of days. */
		return sprintf( _n( '%s day ago', '%s days ago', $n, 'opsgate' ), number_format_i18n( $n ) );
	}

	/**
	 * Tone of the assessment: the band of the score that OpsGate returned, as in the console; a dated or
	 * unestablished result keeps its number and loses its colour.
	 *
	 * @param int|null $score Score.
	 * @param string   $state Condition.
	 * @param bool     $dull  Dated, or another website.
	 * @return string
	 */
	private static function tone( $score, $state, $dull ) {
		if ( $dull || null === $score || ! in_array( $state, array( 'attention_required', 'review_suggested', 'healthy', 'incomplete_assessment' ), true ) ) {
			return 'none';
		}
		if ( $score < 60 ) {
			return 'bad';
		}
		return $score >= 85 && 'healthy' === $state ? 'ok' : 'warn';
	}

	/**
	 * Condition in the words of the console: a good scan is not called a healthy site.
	 *
	 * @param array    $result Scan result.
	 * @param int|null $score  Score.
	 * @param bool     $stale  Dated.
	 * @return string
	 */
	private static function condition( $result, $score, $stale ) {
		if ( 'healthy' === ( $result['condition']['state'] ?? '' ) ) {
			return null !== $score && $score >= 85 && ! $stale ? __( 'Good scan score', 'opsgate' ) : __( 'No open issue recorded', 'opsgate' );
		}
		$label = (string) ( $result['condition']['label'] ?? '' );
		return '' !== $label ? $label : __( 'Condition not recorded', 'opsgate' );
	}

	/**
	 * Names of the measured areas, as in the console.
	 *
	 * @param string $key Area.
	 * @return string
	 */
	private static function area_name( $key ) {
		$names = array(
			'vulnerabilities' => __( 'Security', 'opsgate' ),
			'updates'         => __( 'Updates', 'opsgate' ),
			'ssl'             => __( 'SSL / TLS', 'opsgate' ),
			'reachability'    => __( 'Reachability', 'opsgate' ),
			'availability'    => __( 'Availability', 'opsgate' ),
			'performance'     => __( 'Performance', 'opsgate' ),
		);
		return $names[ $key ] ?? ucfirst( str_replace( '_', ' ', $key ) );
	}

	/**
	 * Areas with their recorded score and weight.
	 *
	 * @param array $summary Score as recorded.
	 * @return string
	 */
	private static function areas( $summary ) {
		$parts = isset( $summary['components'] ) && is_array( $summary['components'] ) ? $summary['components'] : array();
		$parts = array_filter(
			$parts,
			static function ( $part ) {
				return is_array( $part ) && isset( $part['score'], $part['weight'] ) && is_numeric( $part['score'] ) && is_numeric( $part['weight'] );
			}
		);
		uasort(
			$parts,
			static function ( $a, $b ) {
				return ( 100 - (float) $b['score'] ) * (float) $b['weight'] <=> ( 100 - (float) $a['score'] ) * (float) $a['weight'];
			}
		);
		$bars = '';
		$full = '';
		foreach ( $parts as $key => $part ) {
			$value  = (int) round( (float) $part['score'] );
			$weight = (int) round( 100 * (float) $part['weight'] );
			if ( $value >= 100 ) {
				$full .= '<li>' . esc_html( self::area_name( (string) $key ) ) . '</li>';
				continue;
			}
			$tone  = $value < 60 ? 'bad' : ( $value < 85 ? 'warn' : 'ok' );
			$bars .= '<div class="og-area og-' . $tone . '"><p><b>' . esc_html( self::area_name( (string) $key ) ) . '</b><span>' . esc_html(
				sprintf(
					/* translators: 1: score of the area, 2: weight in percent. */
					__( '%1$d out of 100, weight %2$d%%', 'opsgate' ),
					$value,
					$weight
				)
			) . '</span><strong>' . esc_html(
				sprintf(
					/* translators: %s: points of the score that this area loses. */
					__( '−%s pts', 'opsgate' ),
					number_format_i18n( ( 100 - (float) $part['score'] ) * (float) $part['weight'], 1 )
				)
			) . '</strong></p><i><u style="width:' . (int) $value . '%"></u></i></div>';
		}
		return ( '' !== $bars ? '<div class="og-areas">' . $bars . '</div>' : '' ) . ( '' !== $full ? '<div class="og-full"><span>' . esc_html__( 'Full points', 'opsgate' ) . '</span><ul>' . $full . '</ul></div>' : '' );
	}

	/**
	 * Reasons behind the score, in the order of their recorded effect.
	 *
	 * @param array $summary Score as recorded.
	 * @return array
	 */
	private static function lines( $summary ) {
		$lines = isset( $summary['explanation'] ) && is_array( $summary['explanation'] ) ? $summary['explanation'] : array();
		$lines = array_values(
			array_filter(
				$lines,
				static function ( $line ) {
					return is_array( $line ) && ! empty( $line['customer_summary'] ) && isset( $line['score_impact_points'] ) && is_numeric( $line['score_impact_points'] ) && $line['score_impact_points'] > 0;
				}
			)
		);
		usort(
			$lines,
			static function ( $a, $b ) {
				return (float) $b['score_impact_points'] <=> (float) $a['score_impact_points'];
			}
		);
		return $lines;
	}

	/**
	 * Colour of a reason: advisories by severity, updates in the data colour, as in the console.
	 *
	 * @param array $line Reason.
	 * @return string
	 */
	private static function line_tone( $line ) {
		if ( 'updates' === ( $line['component'] ?? '' ) ) {
			return 'data';
		}
		$map = array(
			'critical' => 'bad',
			'high'     => 'bad',
			'medium'   => 'warn',
			'warning'  => 'warn',
			'low'      => 'low',
		);
		return $map[ strtolower( (string) ( $line['severity'] ?? '' ) ) ] ?? 'low';
	}

	/**
	 * What lowers the score.
	 *
	 * @param array $summary Score as recorded.
	 * @return string
	 */
	private static function reasons( $summary ) {
		$lines = self::lines( $summary );
		if ( ! $lines ) {
			return '<section class="og-sheet og-why"><h3>' . esc_html__( 'What lowers the score', 'opsgate' ) . '</h3><p>' . esc_html__( 'The last scan recorded no reason that lowers the score.', 'opsgate' ) . '</p></section>';
		}
		$top  = (float) $lines[0]['score_impact_points'];
		$html = '';
		foreach ( $lines as $line ) {
			$points = (float) $line['score_impact_points'];
			$html  .= '<li class="og-l-' . self::line_tone( $line ) . '"><div><b>' . esc_html( (string) $line['customer_summary'] ) . '</b>' . ( empty( $line['next_step'] ) ? '' : '<span>' . esc_html( (string) $line['next_step'] ) . '</span>' ) . '</div><i aria-hidden="true"><u style="width:' . (int) round( 100 * $points / $top ) . '%"></u></i><strong>' . esc_html(
				sprintf(
					/* translators: %s: points of the score. */
					__( '%s pts', 'opsgate' ),
					number_format_i18n( $points, 1 )
				)
			) . '</strong></li>';
		}
		return '<section class="og-sheet og-why"><h3>' . esc_html__( 'What lowers the score', 'opsgate' ) . '</h3><p>' . esc_html__( 'Each reason and the points it costs, as OpsGate recorded them.', 'opsgate' ) . '</p><ol>' . $html . '</ol></section>';
	}

	/**
	 * What the scan read on this site.
	 *
	 * @param array $latest Results of the scan.
	 * @return string
	 */
	private static function software( $latest ) {
		$inv     = self::body( $latest, 'inventory_snapshot' );
		$updates = self::body( $latest, 'update_posture' );
		$rows    = array();
		if ( ! empty( $inv['wordpress']['core_version'] ) ) {
			$new    = ! empty( $updates['core']['update_available'] ) ? (string) ( $updates['core']['available_version'] ?? '' ) : '';
			/* translators: %s: version number. */
			$rows[] = array( 'WordPress', (string) $inv['wordpress']['core_version'], '' !== $new ? sprintf( __( '%s is available', 'opsgate' ), $new ) : '' );
		}
		if ( ! empty( $inv['runtime']['php_version'] ) ) {
			$rows[] = array( 'PHP', (string) $inv['runtime']['php_version'], '' );
		}
		foreach ( array(
			'plugins' => __( 'Plugins', 'opsgate' ),
			'themes'  => __( 'Themes', 'opsgate' ),
		) as $key => $name ) {
			if ( isset( $inv[ $key ]['count'] ) && is_numeric( $inv[ $key ]['count'] ) ) {
				$old    = (int) ( $updates[ $key ]['outdated_count'] ?? 0 );
				/* translators: %s: number of plugins or themes. */
				$rows[] = array( $name, number_format_i18n( (int) $inv[ $key ]['count'] ), $old ? sprintf( _n( '%s update pending', '%s updates pending', $old, 'opsgate' ), number_format_i18n( $old ) ) : '' );
			}
		}
		$html = '';
		foreach ( $rows as $row ) {
			$html .= '<div><dt>' . esc_html( $row[0] ) . '</dt><dd>' . esc_html( $row[1] ) . ( '' !== $row[2] ? '<span>' . esc_html( $row[2] ) . '</span>' : '' ) . '</dd></div>';
		}
		return '<section class="og-sheet og-soft"><h3>' . esc_html__( 'Read on this site', 'opsgate' ) . '</h3>' . ( '' !== $html ? '<dl>' . $html . '</dl>' : '<p>' . esc_html__( 'The last scan recorded no software list.', 'opsgate' ) . '</p>' )
			. '<p class="og-small">' . esc_html__( 'Reports, alerts, history and the evidence behind each finding are in OpsGate. You can end the connection there, in the site’s settings.', 'opsgate' ) . '</p>'
			. self::link( self::console( 'settings' ), __( 'Connection settings', 'opsgate' ), 'og-link' ) . self::sign_in() . '</section>';
	}

	/**
	 * The same choice under a screen that has no assessment to show.
	 *
	 * @return string
	 */
	private static function sign_in_sheet() {
		return '<div class="og-sheet og-soft og-alone og-only">' . self::sign_in() . '<p class="og-small">' . esc_html__( 'Used when someone opens this site from the OpsGate console.', 'opsgate' ) . '</p></div>';
	}

	/**
	 * Which administrator OpsGate signs in when "Open WordPress admin" is used there.
	 *
	 * @return string
	 */
	private static function sign_in() {
		$now    = OpsGate_REST::sign_in_user();
		$people = get_users(
			array(
				'capability' => 'manage_options',
				'number'     => 100,
				'orderby'    => 'login',
			)
		);
		$list   = '<option value="none"' . selected( null === $now, true, false ) . '>' . esc_html__( 'Nobody, turned off', 'opsgate' ) . '</option>';
		foreach ( $people as $person ) {
			if ( '' === OpsGate_REST::choice( $person->ID ) && ( ! $now || $now->ID !== $person->ID ) ) {
				continue;
			}
			$list .= '<option value="' . (int) $person->ID . '"' . selected( $now && $now->ID === $person->ID, true, false ) . '>' . esc_html( $person->user_login ) . '</option>';
		}
		return '<form class="og-signin" data-do="signin"><label for="og-user">' . esc_html__( '“Open WordPress admin” in OpsGate signs in as', 'opsgate' ) . '</label><div><select id="og-user" name="user">' . $list . '</select><button type="submit" class="og-btn og-ghost">' . esc_html__( 'Save', 'opsgate' ) . '</button><span role="status"></span></div><p class="og-error" role="alert" hidden></p></form>';
	}

	/* ---------- score dial, drawn as in the console ---------- */

	/**
	 * Point on the dial.
	 *
	 * @param float $r Radius.
	 * @param float $v Value from 0 to 100.
	 * @return string
	 */
	private static function pt( $r, $v ) {
		$a = deg2rad( 144 + $v / 100 * 252 );
		return number_format( 200 + $r * cos( $a ), 2, '.', '' ) . ' ' . number_format( 196 + $r * sin( $a ), 2, '.', '' );
	}

	/**
	 * Arc of the dial.
	 *
	 * @param float $r Radius.
	 * @param float $a From.
	 * @param float $b To.
	 * @return string
	 */
	private static function arc( $r, $a, $b ) {
		return 'M' . self::pt( $r, $a ) . 'A' . $r . ' ' . $r . ' 0 ' . ( ( $b - $a ) / 100 * 252 > 180 ? 1 : 0 ) . ' 1 ' . self::pt( $r, $b );
	}

	/**
	 * The dial. The needle stands at the score that OpsGate returned and the inner arcs are the recorded points of
	 * each reason, at the scale of the dial.
	 *
	 * @param int|null $score   Score.
	 * @param array    $summary Score as recorded.
	 * @param string   $tone    Tone of the assessment.
	 * @param bool     $stale   Dated.
	 * @return string
	 */
	private static function dial( $score, $summary, $tone, $stale ) {
		$band  = null === $score ? '' : ( $score < 60 ? 'bad' : ( $score < 85 ? 'warn' : 'ok' ) );
		$text  = array(
			'bad'  => __( 'Below 60', 'opsgate' ),
			'warn' => '60–84',
			'ok'   => '85–100',
		);
		$label = null === $score ? __( 'No score available', 'opsgate' ) : sprintf(
			/* translators: 1: score, 2: band of the score. */
			__( 'Score %1$d out of 100. Score band: %2$s.', 'opsgate' ),
			$score,
			$text[ $band ]
		);
		$svg = '<circle cx="200" cy="196" r="112" fill="url(#og-disc)" stroke="url(#og-rim)" stroke-width="1.5"/><circle class="og-inner" cx="200" cy="196" r="104"/>';
		foreach ( array( array( 0, 59.4, 'bad' ), array( 60.6, 84.4, 'warn' ), array( 85.6, 100, 'ok' ) ) as $part ) {
			$svg .= '<path class="og-band og-b-' . $part[2] . ( $part[2] === $band ? ' og-on' : '' ) . '" d="' . self::arc( 178, $part[0], $part[1] ) . '"/>';
		}
		foreach ( array( 0, 60, 85, 100 ) as $mark ) {
			$at   = explode( ' ', self::pt( 85 === $mark ? 199 : 193, $mark ) );
			$svg .= '<text x="' . $at[0] . '" y="' . ( (float) $at[1] + 4 ) . '">' . $mark . '</text>';
		}
		for ( $i = 0; $i <= 100; $i++ ) {
			$on   = null !== $score && $i <= $score;
			$svg .= '<path class="og-tick' . ( $on ? ' og-on' : '' ) . '"' . ( $on ? ' style="opacity:' . number_format( 0.42 + 0.58 * $i / max( 1, $score ), 2, '.', '' ) . '"' : '' ) . ' d="M' . self::pt( 0 === $i % 10 ? 146 : 150, $i ) . 'L' . self::pt( 168, $i ) . '"/>';
		}
		if ( null !== $score ) {
			$at = (float) $score;
			$arcs = self::lines( $summary );
			usort(
				$arcs,
				static function ( $a, $b ) {
					return ( 'updates' === ( $a['component'] ?? '' ) ) <=> ( 'updates' === ( $b['component'] ?? '' ) );
				}
			);
			foreach ( $arcs as $line ) {
				$to = min( 100, $at + (float) $line['score_impact_points'] );
				if ( $to - $at > 0.6 ) {
					$svg .= '<path class="og-loss og-l-' . self::line_tone( $line ) . '" d="' . self::arc( 131, $at + 0.25, $to - 0.25 ) . '"/>';
				}
				$at = $to;
			}
			$end  = explode( ' ', self::pt( 182, $score ) );
			$svg .= '<path class="og-needle" d="M' . self::pt( 118, $score ) . 'L' . self::pt( 182, $score ) . '"/><circle class="og-tip" cx="' . $end[0] . '" cy="' . $end[1] . '" r="4.5"/>'
				. '<text class="og-n" x="196" y="226">' . $score . '</text><text class="og-nl" x="200" y="252">' . esc_html__( 'Measured', 'opsgate' ) . '</text><text class="og-nb" x="200" y="272">' . esc_html( $stale ? __( 'Not recent', 'opsgate' ) : $text[ $band ] ) . '</text>';
		} else {
			$svg .= '<text class="og-nl" x="200" y="201">' . esc_html__( 'No score available', 'opsgate' ) . '</text>';
		}
		return '<div class="og-dial og-t-' . esc_attr( 'none' === $tone ? 'none' : $band ) . '"><svg viewBox="0 0 400 356" role="img" aria-label="' . esc_attr( $label ) . '"><defs><linearGradient id="og-disc" x1="0" y1="0" x2="0" y2="1"><stop class="og-s1"/><stop class="og-s2" offset="1"/></linearGradient><linearGradient id="og-rim" x1="0" y1="0" x2="0" y2="1"><stop class="og-s3"/><stop class="og-s4" offset="1"/></linearGradient></defs>' . $svg . '</svg></div>';
	}

	/**
	 * The same dial before a connection: unlit, without a number.
	 *
	 * @return string
	 */
	private static function unlit() {
		$svg = '<circle cx="200" cy="196" r="112" fill="url(#og-disc)" stroke="url(#og-rim)" stroke-width="1.5"/><circle class="og-inner" cx="200" cy="196" r="104"/>';
		foreach ( array( array( 0, 59.4, 'bad' ), array( 60.6, 84.4, 'warn' ), array( 85.6, 100, 'ok' ) ) as $part ) {
			$svg .= '<path class="og-band og-b-' . $part[2] . '" d="' . self::arc( 178, $part[0], $part[1] ) . '"/>';
		}
		for ( $i = 0; $i <= 100; $i += 2 ) {
			$svg .= '<path class="og-tick" d="M' . self::pt( 0 === $i % 10 ? 146 : 150, $i ) . 'L' . self::pt( 168, $i ) . '"/>';
		}
		return '<div class="og-dial og-unlit"><svg viewBox="0 0 400 330" aria-hidden="true"><defs><linearGradient id="og-disc" x1="0" y1="0" x2="0" y2="1"><stop class="og-s1"/><stop class="og-s2" offset="1"/></linearGradient><linearGradient id="og-rim" x1="0" y1="0" x2="0" y2="1"><stop class="og-s3"/><stop class="og-s4" offset="1"/></linearGradient></defs>' . $svg . '</svg><p>' . esc_html__( 'Score after connection', 'opsgate' ) . '</p></div>';
	}

	/* ---------- dates ---------- */

	/**
	 * Day of a recorded time.
	 *
	 * @param mixed $value Recorded time.
	 * @return string Empty when it is not a time.
	 */
	private static function day( $value ) {
		$time = is_string( $value ) && '' !== $value ? strtotime( $value ) : false;
		return $time ? gmdate( 'j M Y', $time ) : '';
	}

	/**
	 * Day and time, in UTC as in the console.
	 *
	 * @param mixed $value Recorded time.
	 * @return string Empty when it is not a time.
	 */
	private static function moment( $value ) {
		$time = is_string( $value ) && '' !== $value ? strtotime( $value ) : false;
		return $time ? gmdate( 'j M Y, H:i', $time ) . ' UTC' : '';
	}
}
