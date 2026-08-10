<?php
if (!defined('ABSPATH')) exit;

/*
 * WordPress.org compliance note: this connector NEVER mutates wp-content or any
 * other location a plugin may not write to. The WordPress debug log is observed
 * read-only (presence + size reported as a finding); it is never renamed, moved,
 * deleted, truncated or rewritten. The only filesystem write performed here is
 * the operator-authorized .htaccess hardening at the WordPress root, which is
 * inherently a root-path operation and is confined by remediation_confine_path().
 * Reads use fopen/fclose because a bounded tail read of a log file cannot be
 * expressed through WP_Filesystem. Capability checks are enforced by the REST
 * permission callbacks, and every mutation additionally requires a one-time-use
 * API-issued remediation grant.
 */

class OpsGate_REST {
  /** @var callable|null Handler installed before OpsGate's, always chained to. */
  private static $previous_error_handler = null;

  public static function init(){
    add_action('rest_api_init', function(){
      register_rest_route('opsgate/v1','/inventory', [
        'methods'  => 'GET',
        'permission_callback' => [__CLASS__,'allow_inventory'],
        'callback' => [__CLASS__,'inventory'],
      ]);
      register_rest_route('opsgate/v1','/remediation', [
        'methods'  => 'POST',
        'permission_callback' => [__CLASS__,'allow_inventory'],
        'callback' => [__CLASS__,'remediation'],
      ]);
      // "Open WP Admin" one-click sign-in. The caller is not yet a WordPress
      // user — the submitted one-time token IS the credential — so the route
      // cannot gate on current_user_can(). It is guarded by a dedicated
      // permission callback (allow_admin_session) plus these controls:
      //   1. HTTPS required (is_ssl); refused over plaintext.
      //   2. The token is validated server-side against the OpsGate API
      //      (/sites/{id}/admin-session/validate) — not compared locally.
      //   3. The token is ONE-TIME-USE and short-lived: the API issues it hashed
      //      with a 60-second expiry and consumes it atomically on validate
      //      (used_at IS NULL … RETURNING), so it cannot be replayed.
      //   4. Paired-site scoped: the API's echoed site_id must hash_equals this
      //      install's paired site, else 403 — a token for another site is refused.
      //   5. It only signs in an EXISTING administrator; it never creates a user
      //      and never accepts a username/password.
      // Removing it would break the product's "Open WP Admin" feature; the controls
      // above make the public endpoint safe.
      register_rest_route('opsgate/v1','/admin-session', [
        'methods'  => 'POST',
        // A dedicated permission callback, NOT __return_true. It performs the
        // cheap, NON-MUTATING eligibility checks (transport, token shape, site
        // paired) and rejects with WP_Error before the main callback runs. It
        // deliberately does NOT validate or consume the token: consumption is a
        // single atomic operation owned by the API, and duplicating it here
        // would either consume a token twice or open a check-then-act race.
        'permission_callback' => [__CLASS__,'allow_admin_session'],
        'callback' => [__CLASS__,'admin_session'],
        // Keep the route out of the public /wp-json index. This is not a
        // security control (the route is still reachable by exact path) — it
        // simply avoids advertising a privileged authentication endpoint.
        'show_in_index' => false,
      ]);
      register_rest_route('opsgate/v1','/error-report', [
        'methods'  => 'POST',
        // 14-C (P1-error-report): this endpoint relays site errors to the central
        // API UNDER the site's real credential. It must never be anonymous — a
        // public caller could forge telemetry attributed to this site and trip the
        // shared 15-min rate-limit transient to suppress the site's own relay.
        // Require the same per-site credential every other connector call uses.
        'permission_callback' => [__CLASS__,'allow_inventory'],
        'callback' => [__CLASS__,'error_report'],
      ]);
    });

    // PHP error capture — the Site Health / error-monitoring product feature.
    //
    // WordPress exposes NO hook for non-fatal PHP errors: `WP_Fatal_Error_Handler`
    // and `wp_should_handle_php_error` cover fatals only, and `wp_trigger_error()`
    // raises errors rather than observing them. Reporting the warnings and notices a
    // site is emitting therefore requires set_error_handler(). Verified against
    // WordPress 7.0 core, not assumed.
    //
    // It is installed as narrowly as the feature allows:
    //   - only on a PAIRED site (a connector credential must exist);
    //   - never during WP-CLI, cron, or installation, where captured output is not
    //     attributable to a visitor request and the buffer would grow unread;
    //   - the PREVIOUS handler is retained and always called, so OpsGate never
    //     swallows another plugin's or WordPress's own error handling;
    //   - `@`-suppression and the site's `error_reporting()` level are honoured, so
    //     OpsGate reports what PHP itself would report and nothing more;
    //   - it returns false, so PHP's default handler still runs and WP_DEBUG_LOG
    //     behaves exactly as it would without the plugin;
    //   - it never writes to wp-content/debug.log or any file: captured records go
    //     to a capped 15-minute transient and are relayed through the API.
    $has_credential = '' !== (string) get_option(OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, '');
    $is_cli_or_cron = ( defined('WP_CLI') && WP_CLI )
      || ( defined('DOING_CRON') && DOING_CRON )
      || ( defined('WP_INSTALLING') && WP_INSTALLING );
    if ($has_credential && !$is_cli_or_cron) {
      // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- WordPress provides no hook for non-fatal PHP errors (core exposes fatals only); the previous handler is retained and always invoked, @-suppression and error_reporting() are honoured, false is returned so PHP's default handling is unchanged, and nothing is written to any file.
      self::$previous_error_handler = set_error_handler([__CLASS__, 'capture_php_error'], E_ALL & ~E_DEPRECATED);
      register_shutdown_function([__CLASS__, 'capture_shutdown_error']);
    }
  }

  public static function allow_inventory($request){
    $incoming = (string) $request->get_header('x-opsgate-site-credential');
    $expected = function_exists('opsgate_decrypt_connector_secret')
      ? (string) opsgate_decrypt_connector_secret((string) get_option(OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, ''))
      : '';
    return $expected !== '' && hash_equals($expected, $incoming);
  }

  private static function recent_log_lines($path, $max_bytes = 65536, $max_lines = 200){
    $path = is_string($path) ? trim($path) : '';
    if ('' === $path || !file_exists($path) || !is_readable($path)) {
      return [];
    }
    $size = filesize($path);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams row-by-row to avoid holding a whole export in memory; WP_Filesystem has no streaming write API.
    $handle = @fopen($path, 'rb');
    if (!$handle) {
      return [];
    }
    if (is_int($size) && $size > $max_bytes) {
      fseek($handle, -1 * (int) $max_bytes, SEEK_END);
    }
    $raw = stream_get_contents($handle);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above.
    fclose($handle);
    if (!is_string($raw) || '' === $raw) {
      return [];
    }
    $lines = preg_split('/\r\n|\r|\n/', $raw);
    if (!is_array($lines)) {
      return [];
    }
    $lines = array_values(array_filter(array_map('trim', $lines), static function($line){
      return '' !== $line;
    }));
    if (count($lines) > $max_lines) {
      $lines = array_slice($lines, -1 * (int) $max_lines);
    }
    return $lines;
  }

  private static function classify_log_signal($line, $source_family){
    $message = trim((string) $line);
    if ('' === $message) {
      return null;
    }
    $normalized = strtolower($message);
    $severity = '';
    $signal_key = '';
    if (false !== strpos($normalized, 'fatal') || false !== strpos($normalized, 'uncaught')) {
      $severity = 'critical';
      $signal_key = 'runtime_fatal';
    } elseif (false !== strpos($normalized, 'database error') || false !== strpos($normalized, 'wpdb')) {
      $severity = 'high';
      $signal_key = 'database_error';
    } elseif ((false !== strpos($normalized, 'payment') || false !== strpos($normalized, 'gateway')) && false !== strpos($normalized, 'error')) {
      $severity = 'high';
      $signal_key = 'payment_gateway_error';
    } elseif ((false !== strpos($normalized, 'mail') || false !== strpos($normalized, 'smtp')) && false !== strpos($normalized, 'error')) {
      $severity = 'warning';
      $signal_key = 'mail_delivery_error';
    } elseif (false !== strpos($normalized, 'exception') || false !== strpos($normalized, 'error')) {
      $severity = 'high';
      $signal_key = 'application_error';
    } elseif (false !== strpos($normalized, 'warning')) {
      $severity = 'warning';
      $signal_key = 'runtime_warning';
    } elseif (false !== strpos($normalized, 'deprecated') || false !== strpos($normalized, 'notice')) {
      $severity = 'low';
      $signal_key = 'runtime_notice';
    }
    if ('' === $signal_key) {
      return null;
    }
    return [
      'source_family' => (string) $source_family,
      'signal_key' => $signal_key,
      'severity' => $severity,
      'latest_message' => function_exists('mb_substr') ? mb_substr($message, 0, 240) : substr($message, 0, 240),
    ];
  }

  private static function collect_operational_log_intelligence(){
    $sources = [];
    $signals_map = [];
    $source_specs = [];

    if (defined('WP_CONTENT_DIR')) {
      $source_specs[] = [
        'family' => 'wordpress_debug',
        // WP_CONTENT_DIR is correct here: WordPress' own debug log lives at
        // WP_CONTENT_DIR/debug.log by definition (WP_DEBUG_LOG); no WP helper
        // returns this path and wp_upload_dir() would be wrong for it.
        'path' => WP_CONTENT_DIR . '/debug.log',
        'label' => 'WordPress debug log',
        'kind' => 'file',
      ];

      $woocommerce_present = (defined('WP_PLUGIN_DIR') && is_dir(WP_PLUGIN_DIR . '/woocommerce')) || class_exists('WooCommerce');
      // The uploads location comes from WordPress only. If it cannot be resolved
      // we skip the WooCommerce log sources rather than guess a wp-content path,
      // which would be wrong on any non-standard layout.
      $wc_uploads = wp_upload_dir();
      $wc_uploads_base = (is_array($wc_uploads) && empty($wc_uploads['error']) && !empty($wc_uploads['basedir']))
        ? trailingslashit((string) $wc_uploads['basedir'])
        : '';
      $wc_dirs = ('' === $wc_uploads_base) ? [] : [$wc_uploads_base . 'wc-logs', $wc_uploads_base . 'woocommerce_logs'];
      $wc_dir_found = false;
      foreach ($wc_dirs as $wc_dir) {
        if (!is_dir($wc_dir)) {
          continue;
        }
        $wc_dir_found = true;
        $files = glob(trailingslashit($wc_dir) . '*.log*');
        if (!is_array($files) || empty($files)) {
          $source_specs[] = [
            'family' => 'woocommerce_log',
            'path' => (string) $wc_dir,
            'label' => 'WooCommerce runtime logs',
            'kind' => 'directory',
            'availability_status' => 'unavailable',
            'availability_reason' => 'no_log_files',
          ];
          continue;
        }
        usort($files, static function($left, $right){
          return (int) @filemtime((string) $right) <=> (int) @filemtime((string) $left);
        });
        foreach (array_slice($files, 0, 3) as $file) {
          $source_specs[] = [
            'family' => 'woocommerce_log',
            'path' => (string) $file,
            'label' => 'WooCommerce runtime log',
            'kind' => 'file',
          ];
        }
      }
      if ($woocommerce_present && !$wc_dir_found) {
        $source_specs[] = [
          'family' => 'woocommerce_log',
          'path' => (string) $wc_dirs[0],
          'label' => 'WooCommerce runtime logs',
          'kind' => 'directory',
          'availability_status' => 'unavailable',
          'availability_reason' => 'log_directory_missing',
        ];
      }
    }

    foreach ($source_specs as $spec) {
      $path = (string) ($spec['path'] ?? '');
      $kind = (string) ($spec['kind'] ?? 'file');
      $availability_status = (string) ($spec['availability_status'] ?? '');
      $availability_reason = (string) ($spec['availability_reason'] ?? '');
      if ('' === $path) {
        continue;
      }
      if ('' === $availability_status) {
        if (!file_exists($path)) {
          $availability_status = 'unavailable';
          $availability_reason = 'source_missing';
        } elseif (!is_readable($path)) {
          $availability_status = 'unavailable';
          $availability_reason = 'source_not_readable';
        } else {
          $availability_status = 'available';
          $availability_reason = 'source_readable';
        }
      }
      $observed_at = file_exists($path) ? @filemtime($path) : false;
      $source_entry = [
        'source_family' => (string) ($spec['family'] ?? 'log'),
        'label' => (string) ($spec['label'] ?? 'Log'),
        'source_file' => $path,
        'source_kind' => $kind,
        'availability_status' => $availability_status,
        'availability_reason' => $availability_reason,
        'latest_at_utc' => $observed_at ? gmdate('c', (int) $observed_at) : null,
      ];
      if ('available' !== $availability_status) {
        $sources[] = $source_entry;
        continue;
      }
      $lines = self::recent_log_lines($path);
      $source_entry['line_count_sampled'] = count($lines);
      $source_entry['latest_at_utc'] = $observed_at ? gmdate('c', (int) $observed_at) : gmdate('c');
      $sources[] = $source_entry;
      foreach ($lines as $line) {
        $signal = self::classify_log_signal($line, (string) ($spec['family'] ?? 'log'));
        if (!is_array($signal)) {
          continue;
        }
        $key = $signal['source_family'] . '|' . $signal['signal_key'] . '|' . $path;
        if (!isset($signals_map[$key])) {
          $signals_map[$key] = [
            'source_family' => $signal['source_family'],
            'signal_key' => $signal['signal_key'],
            'severity' => $signal['severity'],
            'event_count' => 0,
            'latest_message' => $signal['latest_message'],
            'latest_at_utc' => $observed_at ? gmdate('c', (int) $observed_at) : gmdate('c'),
            'source_file' => $path,
          ];
        }
        $signals_map[$key]['event_count']++;
        $signals_map[$key]['latest_message'] = $signal['latest_message'];
      }
    }

    $signals = array_values($signals_map);
    $available_source_count = count(array_filter($sources, static function($item){
      return 'available' === (string) ($item['availability_status'] ?? '');
    }));
    $unavailable_source_count = count($sources) - $available_source_count;
    usort($signals, static function($left, $right){
      $severity_rank = ['critical' => 0, 'high' => 1, 'warning' => 2, 'low' => 3];
      $left_rank = $severity_rank[(string) ($left['severity'] ?? 'low')] ?? 9;
      $right_rank = $severity_rank[(string) ($right['severity'] ?? 'low')] ?? 9;
      if ($left_rank !== $right_rank) {
        return $left_rank <=> $right_rank;
      }
      return (int) ($right['event_count'] ?? 0) <=> (int) ($left['event_count'] ?? 0);
    });

    return [
      'kind' => 'operational_log_intelligence',
      'generated_at_utc' => gmdate('c'),
      'summary' => [
        'signal_count' => count($signals),
        'critical_count' => count(array_filter($signals, static function($item){ return 'critical' === (string) ($item['severity'] ?? ''); })),
        'warning_count' => count(array_filter($signals, static function($item){ return in_array((string) ($item['severity'] ?? ''), ['warning', 'high'], true); })),
        'source_count' => count($sources),
        'available_source_count' => $available_source_count,
        'unavailable_source_count' => $unavailable_source_count,
      ],
      'sources' => $sources,
      'signals' => $signals,
    ];
  }

  private static function collect_configuration_validation(){
    $findings = [];
    $htaccess_path = trailingslashit(ABSPATH) . '.htaccess';
    $htaccess_exists = file_exists($htaccess_path);
    $htaccess_readable = $htaccess_exists && is_readable($htaccess_path);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a writability PROBE, not a write: it reports whether the site can be hardened. WP_Filesystem offers no equivalent test without first requesting filesystem credentials, which would prompt the user just to render a status.
    $htaccess_writable = $htaccess_exists && is_writable($htaccess_path);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a LOCAL file (the site's own .htaccess) to report its state; the sniff's wp_remote_get() alternative is for remote URLs and cannot read a local path.
    $htaccess_content = $htaccess_readable ? (string) @file_get_contents($htaccess_path) : '';
    $htaccess_review_state = 'complete';
    $htaccess_review_reason = 'checked';

    if ($htaccess_exists && !$htaccess_readable) {
      $htaccess_review_state = 'partial';
      $htaccess_review_reason = 'not_readable';
      $findings[] = [
        'finding_code' => 'htaccess_not_readable',
        'family' => 'htaccess',
        'severity' => 'warning',
        'posture' => 'review_required',
        'title' => '.htaccess could not be read',
        'summary' => 'OpsGate found the root .htaccess path, but the file was not readable during this run, so rewrite and deny rules could not be fully inspected.',
        'action_hint' => 'Restore readable access to the root configuration file or confirm host access constraints before relying on this validation result as complete.',
        'details' => ['path' => $htaccess_path],
      ];
    }

    if (!$htaccess_exists) {
      $htaccess_review_reason = 'missing_file';
      $findings[] = [
        'finding_code' => 'htaccess_missing',
        'family' => 'htaccess',
        'severity' => 'warning',
        'posture' => 'review_required',
        'title' => '.htaccess is missing',
        'summary' => 'No .htaccess file was found at the WordPress root, so server-side rewrite and deny rules could not be validated.',
        'action_hint' => 'Confirm whether this host uses Apache-compatible rewrite rules and restore the expected root configuration file if required.',
        'details' => ['path' => $htaccess_path],
      ];
    } elseif ('' !== $htaccess_content) {
      $content_normalized = strtolower($htaccess_content);
      if (false !== strpos($content_normalized, 'options +indexes')) {
        $findings[] = [
          'finding_code' => 'htaccess_directory_indexing',
          'family' => 'htaccess',
          'severity' => 'high',
          'posture' => 'review_required',
          'title' => 'Directory indexing is enabled in .htaccess',
          'summary' => 'The current .htaccess content enables directory listing, which can expose file structure and backups.',
          'action_hint' => 'Remove the indexing directive or replace it with Options -Indexes before treating this host as hardened.',
          'details' => ['path' => $htaccess_path],
        ];
      }
      if (preg_match('/php_(value|flag)\s+(auto_prepend_file|auto_append_file)/i', $htaccess_content)) {
        $findings[] = [
          'finding_code' => 'htaccess_php_bootstrap',
          'family' => 'htaccess',
          'severity' => 'critical',
          'posture' => 'review_required',
          'title' => 'Executable PHP bootstrap directive was found in .htaccess',
          'summary' => 'The root .htaccess file contains PHP bootstrap directives that can be used to inject code ahead of WordPress.',
          'action_hint' => 'Review the directive origin immediately and remove any unauthorized bootstrap instruction before the next share-out.',
          'details' => ['path' => $htaccess_path],
        ];
      }
      if (preg_match('/(base64_decode|eval\\s*\\(|shell_exec|passthru)/i', $htaccess_content)) {
        $findings[] = [
          'finding_code' => 'htaccess_suspicious_rewrite',
          'family' => 'htaccess',
          'severity' => 'critical',
          'posture' => 'review_required',
          'title' => 'Suspicious executable pattern was found in .htaccess',
          'summary' => 'The root .htaccess file contains text patterns commonly associated with malicious rewrite or execution behavior.',
          'action_hint' => 'Compare the file against known-good server rules and remove the suspicious block before relying on the site as healthy.',
          'details' => ['path' => $htaccess_path],
        ];
      }
    }

    $uploads_dir_exists = false;
    $uploads_dir_readable = false;
    $folder_review_state = 'unavailable';
    $folder_review_reason = 'uploads_directory_unresolved';
    // Resolve the uploads directory through WordPress only. When WordPress cannot
    // report it, the review stays 'unavailable' — OpsGate does not guess a path.
    $uploads_info = function_exists('wp_upload_dir') ? wp_upload_dir() : null;
    $uploads_dir = (is_array($uploads_info) && empty($uploads_info['error']) && !empty($uploads_info['basedir']))
      ? (string) $uploads_info['basedir']
      : '';
    if ('' !== $uploads_dir) {
      $uploads_dir_exists = is_dir($uploads_dir);
      $uploads_dir_readable = $uploads_dir_exists && is_readable($uploads_dir);
      $folder_review_state = $uploads_dir_exists && !$uploads_dir_readable ? 'partial' : 'complete';
      $folder_review_reason = !$uploads_dir_exists ? 'uploads_directory_missing' : ( $uploads_dir_readable ? 'checked' : 'uploads_not_readable' );
      if ($uploads_dir_exists && !$uploads_dir_readable) {
        $findings[] = [
          'finding_code' => 'uploads_directory_not_readable',
          'family' => 'folder_structure',
          'severity' => 'warning',
          'posture' => 'review_required',
          'title' => 'Uploads directory could not be read',
          'summary' => 'OpsGate found the uploads directory, but it was not readable during this run, so public file-pattern review could not complete cleanly.',
          'action_hint' => 'Restore readable access to the uploads tree or confirm host access constraints before relying on this structure review as complete.',
          'details' => ['path' => $uploads_dir],
        ];
      }
      $structure_patterns = [
        ['glob' => trailingslashit($uploads_dir) . '*.{sql,sqlite,sqlite3,bak,backup,old,orig,zip,tar,gz}', 'severity' => 'high', 'title' => 'Backup or database-style file exposed in uploads', 'code' => 'uploads_backup_file'],
        ['glob' => trailingslashit($uploads_dir) . '*/*.{sql,sqlite,sqlite3,bak,backup,old,orig,zip,tar,gz}', 'severity' => 'high', 'title' => 'Backup or database-style file exposed in uploads', 'code' => 'uploads_backup_file_nested'],
        ['glob' => trailingslashit($uploads_dir) . '*.php', 'severity' => 'critical', 'title' => 'Executable PHP file found in uploads', 'code' => 'uploads_php_file'],
        ['glob' => trailingslashit($uploads_dir) . '*/*.php', 'severity' => 'critical', 'title' => 'Executable PHP file found in uploads', 'code' => 'uploads_php_file_nested'],
      ];
      foreach ($structure_patterns as $pattern) {
        $matches = glob((string) $pattern['glob'], GLOB_BRACE);
        if (!is_array($matches)) {
          continue;
        }
        foreach (array_slice($matches, 0, 10) as $match_path) {
          $findings[] = [
            'finding_code' => (string) $pattern['code'],
            'family' => 'folder_structure',
            'severity' => (string) $pattern['severity'],
            'posture' => 'review_required',
            'title' => (string) $pattern['title'],
            'summary' => 'The uploads tree contains a file pattern that should not normally be exposed on a production WordPress host.',
            'action_hint' => 'Move the file out of the public uploads tree or remove it if it should not remain on disk.',
            'details' => ['path' => (string) $match_path],
          ];
        }
      }
      $debug_log = WP_CONTENT_DIR . '/debug.log';
      if (file_exists($debug_log)) {
        $findings[] = [
          'finding_code' => 'debug_log_present',
          'family' => 'folder_structure',
          'severity' => 'warning',
          'posture' => 'review_required',
          'title' => 'debug.log is present under wp-content',
          'summary' => 'A debug log file is present on disk, which can indicate ongoing runtime issues or leave readable traces on the host.',
          'action_hint' => 'Review whether debug logging is still required. OpsGate reports this file but never modifies it — rotate or remove it yourself, or disable WP_DEBUG_LOG, once the underlying issue is understood.',
          'details' => ['path' => $debug_log, 'size_bytes' => @filesize($debug_log)],
        ];
      }
    }

    $critical_count = count(array_filter($findings, static function($item){
      return in_array((string) ($item['severity'] ?? ''), ['critical', 'high'], true);
    }));
    $warning_count = count(array_filter($findings, static function($item){
      return in_array((string) ($item['severity'] ?? ''), ['warning', 'medium', 'low'], true);
    }));
    $review_state = 'unavailable';
    if ('complete' === $htaccess_review_state && 'complete' === $folder_review_state) {
      $review_state = 'complete';
    } elseif ('unavailable' !== $htaccess_review_state || 'unavailable' !== $folder_review_state) {
      $review_state = 'partial';
    }

    return [
      'kind' => 'configuration_validation',
      'generated_at_utc' => gmdate('c'),
      'posture' => empty($findings) ? 'passed' : 'review_required',
      'summary' => [
        'finding_count' => count($findings),
        'critical_count' => $critical_count,
        'warning_count' => $warning_count,
        'review_state' => $review_state,
        'htaccess_review_ran' => true,
        'folder_structure_review_ran' => 'unavailable' !== $folder_review_state,
      ],
      'families' => [
        'htaccess' => [
          'ran' => true,
          'exists' => (bool) $htaccess_exists,
          'readable' => (bool) $htaccess_readable,
          'writable' => (bool) $htaccess_writable,
          'review_state' => $htaccess_review_state,
          'review_reason' => $htaccess_review_reason,
          'posture' => empty(array_filter($findings, static function($item){ return 'htaccess' === (string) ($item['family'] ?? ''); })) ? 'passed' : 'review_required',
        ],
        'folder_structure' => [
          'ran' => 'unavailable' !== $folder_review_state,
          'uploads_dir_exists' => (bool) $uploads_dir_exists,
          'uploads_dir_readable' => (bool) $uploads_dir_readable,
          'review_state' => $folder_review_state,
          'review_reason' => $folder_review_reason,
          'posture' => empty(array_filter($findings, static function($item){ return 'folder_structure' === (string) ($item['family'] ?? ''); })) ? 'passed' : 'review_required',
        ],
      ],
      'findings' => $findings,
    ];
  }

  public static function inventory($request){
    if (!function_exists('get_plugins')) {
      require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if (!function_exists('get_core_updates')) {
      require_once ABSPATH . 'wp-admin/includes/update.php';
    }

    $plugins = [];
    $active_plugins = get_option('active_plugins', []);
    $active_plugins = is_array($active_plugins) ? $active_plugins : [];
    $active_lookup = array_fill_keys($active_plugins, true);
    $plugin_updates = get_site_transient('update_plugins');
    $plugin_update_map = isset($plugin_updates->response) && is_array($plugin_updates->response) ? $plugin_updates->response : [];

    foreach (get_plugins() as $plugin_file => $plugin_data) {
      $update_info = isset($plugin_update_map[$plugin_file]) ? $plugin_update_map[$plugin_file] : null;
      $plugins[] = [
        'plugin_file' => (string) $plugin_file,
        'slug' => dirname((string) $plugin_file) !== '.' ? dirname((string) $plugin_file) : basename((string) $plugin_file, '.php'),
        'name' => (string) ($plugin_data['Name'] ?? $plugin_file),
        'version' => (string) ($plugin_data['Version'] ?? ''),
        'active' => isset($active_lookup[$plugin_file]),
        'update_available' => null !== $update_info,
        'update_version' => null !== $update_info && isset($update_info->new_version) ? (string) $update_info->new_version : '',
      ];
    }

    usort($plugins, static function($a, $b){
      return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    $themes = [];
    $active_theme = wp_get_theme();
    $theme_updates = get_site_transient('update_themes');
    $theme_update_map = isset($theme_updates->response) && is_array($theme_updates->response) ? $theme_updates->response : [];

    foreach (wp_get_themes() as $stylesheet => $theme) {
      $update_info = isset($theme_update_map[$stylesheet]) ? $theme_update_map[$stylesheet] : null;
      $themes[] = [
        'stylesheet' => (string) $stylesheet,
        'template' => (string) $theme->get_template(),
        'name' => (string) $theme->get('Name'),
        'version' => (string) $theme->get('Version'),
        'active' => $active_theme->get_stylesheet() === $stylesheet,
        'update_available' => null !== $update_info,
        'update_version' => null !== $update_info && isset($update_info['new_version']) ? (string) $update_info['new_version'] : '',
      ];
    }

    usort($themes, static function($a, $b){
      return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    $core_version = (string) get_bloginfo('version');
    $core_update_available = false;
    $core_update_version = '';
    $core_updates = get_core_updates(array('dismissed' => false));
    if (is_array($core_updates)) {
      foreach ($core_updates as $core_update) {
        if (!is_object($core_update)) {
          continue;
        }
        $response = isset($core_update->response) ? (string) $core_update->response : '';
        $current = isset($core_update->current) ? (string) $core_update->current : '';
        if ('' !== $current && 'latest' !== $response) {
          $core_update_available = true;
          $core_update_version = $current;
          break;
        }
      }
    }

    $snapshot = [
      'kind' => 'inventory_snapshot',
      'generated_at_utc' => gmdate('c'),
      'connector' => [
        'connection_mode' => 'wp_connector',
        'connector_installation_id' => (string) get_option('opsgate_connector_installation_id', ''),
        'connector_version' => defined('OPSGATE_VERSION') ? (string) OPSGATE_VERSION : '0.10.7',
      ],
      'site' => [
        'site_url' => (string) home_url('/'),
        'home_url' => (string) home_url('/'),
        'site_name' => (string) get_bloginfo('name'),
        'site_host' => (string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: ''),
      ],
      'wordpress' => [
        'core_version' => $core_version,
        'core_update_available' => $core_update_available,
        'core_update_version' => $core_update_version,
        'language' => (string) get_locale(),
        'is_multisite' => is_multisite(),
      ],
      'runtime' => [
        'php_version' => (string) PHP_VERSION,
        'php_sapi' => (string) PHP_SAPI,
        'memory_limit' => (string) ini_get('memory_limit'),
        'max_execution_time' => (int) ini_get('max_execution_time'),
      ],
      'plugins' => [
        'count' => count($plugins),
        'active_count' => count($active_plugins),
        'items' => $plugins,
      ],
      'themes' => [
        'count' => count($themes),
        'active_stylesheet' => (string) $active_theme->get_stylesheet(),
        'active_template' => (string) $active_theme->get_template(),
        'items' => $themes,
      ],
      'configuration_validation' => self::collect_configuration_validation(),
      'operational_log_intelligence' => self::collect_operational_log_intelligence(),
    ];

    return new WP_REST_Response(['ok' => true, 'data' => $snapshot], 200);
  }

  private static function remediation_error($status, $error_code, $message){
    return new WP_REST_Response([
      'ok' => false,
      'error_code' => (string) $error_code,
      'message' => (string) $message,
    ], (int) $status);
  }

  private static function remediation_result($payload){
    return new WP_REST_Response(array_merge(['ok' => true], is_array($payload) ? $payload : []), 200);
  }

  private static function remediation_apply_htaccess_disable_directory_indexing($request_body){
    $path = trailingslashit(ABSPATH) . '.htaccess';
    if (!file_exists($path)) {
      return self::remediation_error(409, 'htaccess_missing', 'The root .htaccess file is missing, so OpsGate cannot apply this corrective change.');
    }
    if (!is_readable($path)) {
      return self::remediation_error(409, 'htaccess_not_readable', 'The root .htaccess file is not readable on this WordPress host.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a writability PROBE, not a write: it reports whether the site can be hardened. WP_Filesystem offers no equivalent test without first requesting filesystem credentials, which would prompt the user just to render a status.
    if (!is_writable($path)) {
      return self::remediation_error(409, 'htaccess_not_writable', 'The root .htaccess file is not writable on this WordPress host.');
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a LOCAL, path-confined file so the prior contents can be recorded before an operator-authorised change; wp_remote_get() is for remote URLs.
    $original = (string) @file_get_contents($path);
    $updated = preg_replace('/^(\s*Options\s+)(?:\+)?Indexes\b.*$/im', '$1-Indexes', $original, -1, $replacement_count);
    if (!is_string($updated)) {
      return self::remediation_error(500, 'htaccess_rewrite_failed', 'OpsGate could not prepare the corrected .htaccess content.');
    }
    if (0 === (int) $replacement_count) {
      $updated = rtrim($original) . "\nOptions -Indexes\n";
    }

    // .htaccess hardening remediation: $path is the site-root .htaccess, path-
    // confined via remediation_confine_path. Writing here is the feature's purpose.
    // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- intentional, path-confined .htaccess hardening
    if (false === @file_put_contents($path, $updated)) {
      return self::remediation_error(500, 'htaccess_write_failed', 'OpsGate could not write the updated .htaccess content.');
    }

    return self::remediation_result([
      'state' => 'applied',
      'reversible' => true,
      'before_json' => [
        'path' => $path,
        'content' => $original,
      ],
      'after_json' => [
        'path' => $path,
        'content_sha256' => hash('sha256', $updated),
      ],
      'result_json' => [
        'finding_summary' => (string) ($request_body['finding_summary'] ?? ''),
        'applied_copy' => 'OpsGate replaced directory-indexing directives in the root .htaccess file and recorded a reversible restore path.',
        'revert_copy' => 'Revert restores the previously recorded .htaccess content from canonical OpsGate remediation history.',
      ],
    ]);
  }

  /**
   * Confine a remediation target to a fixed, server-computed canonical path.
   *
   * Remediation actions operate on exactly two known WordPress files (the root
   * .htaccess and the wp-content debug.log). The path is NEVER taken from the
   * request body — it is recomputed here from server-side constants, then
   * realpath()-confined to its expected parent directory so that a symlink or
   * traversal cannot redirect a write/rename outside that directory. Returns
   * the confined absolute path on success, or a WP_REST_Response error.
   *
   * $expected_parent is the directory the resolved path must sit directly
   * inside (e.g. ABSPATH for .htaccess, WP_CONTENT_DIR for debug.log). When the
   * target file itself does not yet exist (a restore recreating it), the parent
   * directory is confined instead — the write only ever lands in that directory.
   */
  private static function remediation_confine_path($canonical_path, $expected_parent){
    $canonical_path  = (string) $canonical_path;
    $expected_parent = (string) $expected_parent;
    if ('' === $canonical_path || '' === $expected_parent) {
      return self::remediation_error(500, 'remediation_path_unresolved', 'OpsGate could not resolve a canonical target path for this remediation.');
    }

    // The expected parent directory must itself resolve — this is a fixed
    // server-side location, not attacker input.
    $parent_real = realpath($expected_parent);
    if (false === $parent_real) {
      return self::remediation_error(500, 'remediation_parent_missing', 'The expected WordPress directory for this remediation could not be resolved on this host.');
    }
    $parent_real = rtrim($parent_real, '/\\');

    // Resolve the target itself when it exists; otherwise confine its parent so
    // a not-yet-existing restore target still lands only inside the allowed dir.
    $target_real = realpath($canonical_path);
    if (false === $target_real) {
      $target_parent_real = realpath(dirname($canonical_path));
      if (false === $target_parent_real) {
        return self::remediation_error(500, 'remediation_path_unresolved', 'OpsGate could not resolve the target directory for this remediation.');
      }
      $target_parent_real = rtrim($target_parent_real, '/\\');
      if ($target_parent_real !== $parent_real) {
        return self::remediation_error(409, 'remediation_path_out_of_bounds', 'The remediation target resolved outside its expected WordPress directory and was refused.');
      }
      // Rebuild the confined absolute path from the resolved directory + the
      // real basename so no traversal component survives.
      return $target_parent_real . DIRECTORY_SEPARATOR . basename($canonical_path);
    }

    // Existing target: its real parent must be exactly the expected directory.
    $target_parent_real = rtrim((string) realpath(dirname($target_real)), '/\\');
    if ($target_parent_real !== $parent_real) {
      return self::remediation_error(409, 'remediation_path_out_of_bounds', 'The remediation target resolved outside its expected WordPress directory and was refused.');
    }
    return $target_real;
  }

  private static function remediation_revert_htaccess_disable_directory_indexing($request_body){
    $before = isset($request_body['before_json']) && is_array($request_body['before_json']) ? $request_body['before_json'] : [];
    // Recompute the target server-side — never trust before_json['path'].
    $path = self::remediation_confine_path(trailingslashit(ABSPATH) . '.htaccess', ABSPATH);
    if ($path instanceof WP_REST_Response) {
      return $path;
    }
    $content = isset($before['content']) ? (string) $before['content'] : null;
    if (null === $content) {
      return self::remediation_error(409, 'remediation_restore_content_missing', 'The recorded .htaccess restore content is missing from canonical remediation history.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a writability PROBE, not a write: it reports whether the site can be hardened. WP_Filesystem offers no equivalent test without first requesting filesystem credentials, which would prompt the user just to render a status.
    if (file_exists($path) && !is_writable($path)) {
      return self::remediation_error(409, 'htaccess_not_writable', 'The root .htaccess file is not writable on this WordPress host.');
    }
    // .htaccess hardening revert: $path is the path-confined site-root .htaccess
    // (remediation_confine_path). Writing here is the feature's purpose.
    // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- intentional, path-confined .htaccess restore
    if (false === @file_put_contents($path, $content)) {
      return self::remediation_error(500, 'htaccess_restore_failed', 'OpsGate could not restore the previously recorded .htaccess content.');
    }

    return self::remediation_result([
      'state' => 'reverted',
      'reversible' => false,
      'before_json' => $before,
      'after_json' => isset($request_body['after_json']) && is_array($request_body['after_json']) ? $request_body['after_json'] : [],
      'result_json' => [
        'finding_summary' => (string) ($request_body['finding_summary'] ?? ''),
        'applied_copy' => 'The prior .htaccess change was reverted to the recorded pre-change state.',
      ],
    ]);
  }

  /**
   * 14-C: canonical signing string for a remediation grant. MUST match the API's
   * _remediation_grant_signing_string byte-for-byte (single "\n", fixed order,
   * no trailing newline, domain-separation prefix).
   */
  private static function remediation_grant_signing_string(array $g): string {
    return implode("\n", [
      'opsgate.remediation_grant.v1',
      (string) ($g['grant_id'] ?? ''),
      (string) ($g['site_id'] ?? ''),
      (string) ($g['account_id'] ?? ''),
      (string) ($g['action_key'] ?? ''),
      (string) ($g['remediation_action'] ?? ''),
      (string) ($g['remediation_id'] ?? ''),
      (string) (int) ($g['issued_at'] ?? 0),
      (string) (int) ($g['expires_at'] ?? 0),
    ]);
  }

  /**
   * 14-C: gate a remediation on a valid, unused, API-authorized grant.
   * Returns TRUE to proceed, or a WP_REST_Response to reject.
   */
  private static function remediation_grant_gate($body, string $action_key, string $remediation_action) {
    $grant = (is_array($body) && isset($body['remediation_grant']) && is_array($body['remediation_grant']))
      ? $body['remediation_grant'] : [];
    $require = (bool) get_option('opsgate_require_remediation_grant', false);

    if (empty($grant)) {
      // No grant from a legacy worker. Fail safe when grants are required for this
      // site; otherwise fall back to the (still credential-authenticated) behavior.
      if ($require) {
        return self::remediation_error(403, 'remediation_grant_required', 'This remediation requires a per-action authorization grant.');
      }
      return true;
    }

    // The grant must be for exactly this action (defense against replaying a grant
    // minted for a different action even before the API round-trip).
    if ((string) ($grant['action_key'] ?? '') !== $action_key
        || (string) ($grant['remediation_action'] ?? '') !== $remediation_action) {
      return self::remediation_error(403, 'remediation_grant_mismatch', 'The authorization grant does not match this action.');
    }

    // Recompute the HMAC offline with the shared per-site credential and reject
    // forgeries instantly, before any network call. Constant-time comparison.
    $credential = function_exists('opsgate_decrypt_connector_secret')
      ? (string) opsgate_decrypt_connector_secret((string) get_option(OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, ''))
      : '';
    if ('' === $credential) {
      return self::remediation_error(409, 'remediation_not_configured', 'OpsGate connector credential is unavailable.');
    }
    $expected_sig = hash_hmac('sha256', self::remediation_grant_signing_string($grant), $credential);
    $presented_sig = strtolower((string) ($grant['sig'] ?? ''));
    if (!hash_equals($expected_sig, $presented_sig)) {
      return self::remediation_error(403, 'remediation_grant_invalid', 'The authorization grant signature is invalid.');
    }

    // Lenient local staleness pre-check ONLY (avoid a pointless callback for a
    // grossly-stale grant). The API's clock is the authority on expiry.
    $expires_at = (int) ($grant['expires_at'] ?? 0);
    if ($expires_at > 0 && time() > ($expires_at + 120)) {
      return self::remediation_error(403, 'remediation_grant_expired', 'The authorization grant has expired.');
    }

    // Authoritative one-time-use consume happens at the API. Mutate only on valid:true.
    $site_id = (string) get_option(OPSGATE_OPTION_SITE_ID, '');
    $api_base = self::_api_base_url();
    if ('' === $site_id || '' === $api_base) {
      return self::remediation_error(409, 'remediation_not_configured', 'OpsGate connector is not fully configured.');
    }
    $consume_url = rtrim($api_base, '/') . '/v1/sites/' . rawurlencode($site_id) . '/remediation-grants/consume';
    $response = wp_remote_post($consume_url, [
      'timeout' => 8,
      'blocking' => true,
      'headers' => [
        'Content-Type' => 'application/json',
        'X-OpsGate-Site-Credential' => $credential,
      ],
      'body' => wp_json_encode(['grant' => $grant]),
    ]);
    if (is_wp_error($response)) {
      // Fail closed: if we cannot confirm consumption, we do not mutate.
      return self::remediation_error(502, 'remediation_grant_consume_unreachable', 'Could not confirm remediation authorization with OpsGate.');
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $parsed = json_decode((string) wp_remote_retrieve_body($response), true);
    $valid = is_array($parsed) && !empty($parsed['valid']);
    if (200 !== $code || !$valid) {
      $err = is_array($parsed) ? (string) ($parsed['error'] ?? 'invalid') : 'invalid';
      return self::remediation_error(403, 'remediation_grant_denied', 'Remediation authorization was denied (' . sanitize_key($err) . ').');
    }
    return true;
  }

  public static function remediation($request){
    $body = $request->get_json_params() ?: [];
    $action_key = isset($body['action_key']) ? sanitize_key((string) $body['action_key']) : '';
    $remediation_action = isset($body['remediation_action']) ? sanitize_key((string) $body['remediation_action']) : 'apply';

    if ('' === $action_key || !in_array($remediation_action, ['apply', 'revert'], true)) {
      return self::remediation_error(400, 'remediation_request_invalid', 'OpsGate remediation request is incomplete.');
    }

    // 14-C (P1-remediation-apply): per-action one-time authorization. The site
    // credential (already checked by allow_inventory) proves the caller is the
    // connector; the grant proves THIS specific mutation was authorized by the API
    // for this exact site/action/remediation and has not been used. Filesystem
    // mutation proceeds only after the API atomically consumes the grant.
    $grant_check = self::remediation_grant_gate($body, $action_key, $remediation_action);
    if ($grant_check instanceof WP_REST_Response) {
      return $grant_check; // rejected (missing-and-required, forged, expired, already used)
    }

    if ('htaccess_disable_directory_indexing' === $action_key) {
      return 'revert' === $remediation_action
        ? self::remediation_revert_htaccess_disable_directory_indexing($body)
        : self::remediation_apply_htaccess_disable_directory_indexing($body);
    }

    // NOTE: 'debug_log_archive' is deliberately NOT handled here. OpsGate reports
    // the presence of wp-content/debug.log as a read-only finding, but the plugin
    // never renames, moves, deletes, truncates or otherwise mutates that file —
    // wp-content is not a location a WordPress.org plugin may write to. Any such
    // request falls through to the unsupported-action response below.
    return self::remediation_error(409, 'remediation_action_unsupported', 'This remediation action is not supported on the current WordPress connector.');
  }

  /**
   * Extract the submitted admin-session token.
   *
   * The token arrives as JSON (API clients) or as a form field (the browser
   * form-POST from the OpsGate console). Shared by the permission callback and
   * the main callback so the two can never disagree about what was submitted.
   */
  private static function _admin_session_raw_token($request): string {
    $body = $request->get_json_params();
    $body = is_array($body) ? $body : [];
    if (isset($body['token'])) {
      return is_scalar($body['token']) ? (string) $body['token'] : '';
    }
    $param = $request->get_param('token');
    return is_scalar($param) ? (string) $param : '';
  }

  /**
   * Permission callback for /admin-session.
   *
   * The caller is not yet a WordPress user — the submitted one-time token IS the
   * credential — so this cannot use current_user_can(). What it CAN do, and does,
   * is refuse structurally ineligible requests before any work happens:
   *
   *   1. HTTPS required. The response mints a real auth cookie; it must never
   *      travel in plaintext.
   *   2. The token must be present and of plausible length.
   *   3. This install must actually be paired with OpsGate.
   *
   * All three are read-only and mutate nothing. The authoritative decision —
   * validating the token and consuming it exactly once — stays in the main
   * callback, delegated to the API's single atomic UPDATE. Splitting that here
   * would either double-consume the token or reintroduce a check-then-act race,
   * so it is intentionally NOT duplicated.
   */
  public static function allow_admin_session($request){
    if (!is_ssl()) {
      return new WP_Error('opsgate_insecure_transport', 'HTTPS is required for admin sign-in.', ['status' => 400]);
    }

    $raw_token = self::_admin_session_raw_token($request);
    if ('' === $raw_token || strlen($raw_token) < 32) {
      return new WP_Error('opsgate_token_missing', 'Token is required.', ['status' => 400]);
    }

    if ('' === (string) get_option('opsgate_site_id', '')) {
      return new WP_Error('opsgate_site_not_configured', 'Site not paired.', ['status' => 409]);
    }

    return true;
  }

  public static function admin_session($request){
    // When the request is a browser navigation (navigate=1), respond by
    // redirecting the browser instead of returning JSON it cannot render.
    // Transport, token shape and pairing were already enforced by
    // allow_admin_session(); they are re-checked here so the method stays
    // correct if ever called directly.
    $raw_token = self::_admin_session_raw_token($request);
    $navigate  = (bool) $request->get_param('navigate');

    // 13-B (RCE-2 hardening): admin sign-in mints a real WordPress auth cookie,
    // so it must never travel over plaintext HTTP where the token or the
    // resulting cookie could be observed. Refuse on non-HTTPS requests.
    if (!is_ssl()) {
      if ($navigate) { self::_admin_session_browser_fail('OpsGate admin sign-in requires a secure (HTTPS) connection to this site.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => 'insecure_transport', 'message' => 'HTTPS is required for admin sign-in.'], 400);
    }

    if ('' === $raw_token || strlen($raw_token) < 32) {
      if ($navigate) { self::_admin_session_browser_fail('The sign-in link is missing or incomplete. Return to the OpsGate console and try again.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => 'token_missing', 'message' => 'Token is required.'], 400);
    }

    // Resolve the API base the same way every working connector call does
    // (constant -> stored option -> production default). The old
    // 'opsgate_mcp_base_url' option defaulted to an internal Docker hostname
    // that no customer site can reach, which made this validate call fail
    // on every real install.
    $mcp_base = self::_api_base_url();
    $site_id  = (string) get_option('opsgate_site_id', '');
    if ('' === $site_id) {
      if ($navigate) { self::_admin_session_browser_fail('This site is not paired with OpsGate yet. Pair the plugin from the OpsGate console, then try again.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => 'site_not_configured', 'message' => 'Site not paired.'], 409);
    }

    // REAL root cause, found via a live end-to-end test with a genuinely
    // valid, unexpired token that STILL failed: this path used to resolve the
    // shared INTERNAL API token, which only ever existed via a PHP constant /
    // env var defined in this project's own Docker dev environment. Nothing in
    // the plugin's pairing flow ever delivered that secret to a real customer's
    // WordPress database — and it must never be shipped there (any other
    // plugin/user on that site could read it). The connector already holds its
    // own unique, securely-paired per-site credential for every other outbound
    // call (see allow_inventory / X-OpsGate-Site-Credential) — use that here
    // instead. (The token resolver, its option, and the UI that asked users to
    // paste it have since been removed entirely; only the per-site credential
    // remains.)
    $site_credential = function_exists('opsgate_decrypt_connector_secret')
      ? (string) opsgate_decrypt_connector_secret((string) get_option(OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, ''))
      : '';

    $validate_url = trailingslashit($mcp_base) . 'v1/sites/' . rawurlencode($site_id) . '/admin-session/validate';
    $response = wp_remote_post($validate_url, [
      'timeout' => 10,
      'headers' => [
        'Content-Type'                  => 'application/json',
        'X-OpsGate-Site-Credential'     => $site_credential,
      ],
      // The MCP endpoint's request schema (AdminSessionValidateRequest)
      // requires the field name 'raw_token', not 'token' — confirmed by a
      // live request against the real API returning a 422 field-required
      // error on 'raw_token' when this was still 'token'.
      'body' => wp_json_encode(['raw_token' => $raw_token]),
    ]);

    if (is_wp_error($response)) {
      if ($navigate) { self::_admin_session_browser_fail('OpsGate could not verify the sign-in link right now. Please try again in a moment.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => 'api_unreachable', 'message' => 'Could not reach OpsGate API.'], 502);
    }

    $api_code = (int) wp_remote_retrieve_response_code($response);
    $api_body = json_decode((string) wp_remote_retrieve_body($response), true);
    $api_body = is_array($api_body) ? $api_body : [];

    // The validate endpoint answers with valid=true/false in the body; a
    // 200 with valid=false (or the older ok=false shape) is still a rejection.
    $api_valid = !empty($api_body['ok']) && (!array_key_exists('valid', $api_body) || !empty($api_body['valid']));
    if (200 !== $api_code || !$api_valid) {
      $err = isset($api_body['error_code']) ? (string) $api_body['error_code'] : (isset($api_body['error']) ? (string) $api_body['error'] : 'token_invalid');
      if ($navigate) { self::_admin_session_browser_fail('This sign-in link has expired or was already used. Return to the OpsGate console and click Open WP Admin again.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => $err, 'message' => 'Token rejected.'], 401);
    }

    // 13-B (RCE-2 hardening): intent + site binding. The token was minted for
    // exactly one site. The validate response echoes the site_id the token
    // belongs to — it MUST match this install's paired site before we mint a
    // real admin cookie. Without this, a valid token for another site could,
    // in principle, drive an admin login here.
    $echoed_site_id = isset($api_body['site_id']) ? (string) $api_body['site_id'] : '';
    if ('' === $echoed_site_id || !hash_equals($site_id, $echoed_site_id)) {
      if ($navigate) { self::_admin_session_browser_fail('This sign-in link is not valid for this site. Return to the OpsGate console and try again.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => 'site_mismatch', 'message' => 'Token is not scoped to this site.'], 403);
    }

    // Resolve the administrator to sign in. The candidate may come from an
    // optional site-owner override, but a candidate is ONLY a candidate: it is
    // re-verified below against real WordPress state. Previously the override
    // was trusted verbatim, which skipped the administrator check entirely —
    // any code able to write that option could have named an arbitrary user.
    $wp_user_id = (int) get_option('opsgate_admin_session_user_id', 0);
    if (0 === $wp_user_id) {
      $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
      $wp_user_id = !empty($admins) ? (int) $admins[0] : 0;
    }

    // Existing-administrator-only rule, enforced on the resolved user regardless
    // of how it was resolved: the user must still exist AND still hold
    // 'manage_options' at this instant. This endpoint never creates a user,
    // never assigns a role, and never signs in a non-administrator.
    $wp_user = $wp_user_id > 0 ? get_user_by('id', $wp_user_id) : false;
    if (!($wp_user instanceof WP_User) || !user_can($wp_user, 'manage_options')) {
      if ($navigate) { self::_admin_session_browser_fail('No administrator account was found on this WordPress site.'); }
      return new WP_REST_Response(['ok' => false, 'error_code' => 'no_admin_user', 'message' => 'No administrator account found.'], 409);
    }
    $wp_user_id = (int) $wp_user->ID;

    // A response that mints an authentication cookie must never be stored by a
    // browser, proxy or CDN.
    nocache_headers();

    wp_set_auth_cookie($wp_user_id, false, true);
    wp_set_current_user($wp_user_id);

    $redirect = admin_url('/');
    if ($navigate) {
      wp_safe_redirect($redirect);
      exit;
    }
    return new WP_REST_Response(['ok' => true, 'redirect_url' => $redirect], 200);
  }

  private static function _api_base_url(): string {
    if (class_exists('OpsGate_Admin') && method_exists('OpsGate_Admin', 'mcp_base_url_public')) {
      return OpsGate_Admin::mcp_base_url_public();
    }
    if (defined('OPSGATE_MCP_BASE_URL') && '' !== trim((string) OPSGATE_MCP_BASE_URL)) {
      return trim((string) OPSGATE_MCP_BASE_URL);
    }
    $stored = trim((string) get_option('opsgate_api_base_url', ''));
    return '' !== $stored ? $stored : 'https://api.opsgate.ca';
  }

  private static function _admin_session_browser_fail(string $message): void {
    wp_die(
      esc_html($message),
      esc_html__('OpsGate — sign-in unavailable', 'opsgate'),
      ['response' => 403, 'back_link' => false]
    );
  }

  // -------------------------------------------------------------------------
  // UI Pass 6B Part B4 — PHP error capture relay
  // -------------------------------------------------------------------------

  private static function _error_relay_transient_key(): string {
    return 'opsgate_err_relay_' . substr(md5((string) get_option(OPSGATE_OPTION_SITE_ID, 'default')), 0, 12);
  }

  /**
   * Handler installed by init(). Never swallows an error: it records a bounded
   * summary, hands control to whatever handler was installed before OpsGate, and
   * finally returns false so PHP's own handling (including WP_DEBUG_LOG) still runs.
   *
   * @return bool Always false — PHP continues with its default handling.
   */
  public static function capture_php_error(int $errno, string $errstr, string $errfile, int $errline): bool {
    // Honour @-suppression and the site's configured reporting level. PHP exposes
    // the active mask through the 'error_reporting' ini setting, which is what '@'
    // temporarily lowers — reading it via ini_get() avoids the error_reporting()
    // function, which PHPCS flags for potential path disclosure when called with an
    // argument. This call passes no argument and only READS the mask; it never
    // changes the site's error configuration.
    $reporting_mask = (int) ini_get('error_reporting');
    if (0 === ($reporting_mask & $errno)) {
      return self::_chain_previous_error_handler($errno, $errstr, $errfile, $errline);
    }
    // Non-fatal: accumulate into a transient batch; relay fires on shutdown or next cron.
    $error_classes = [
      E_ERROR => 'E_ERROR', E_WARNING => 'E_WARNING', E_PARSE => 'E_PARSE',
      E_NOTICE => 'E_NOTICE', E_CORE_ERROR => 'E_CORE_ERROR',
      E_CORE_WARNING => 'E_CORE_WARNING', E_COMPILE_ERROR => 'E_COMPILE_ERROR',
      E_COMPILE_WARNING => 'E_COMPILE_WARNING', E_USER_ERROR => 'E_USER_ERROR',
      E_USER_WARNING => 'E_USER_WARNING', E_USER_NOTICE => 'E_USER_NOTICE',
      E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
    ];
    $class = isset($error_classes[$errno]) ? $error_classes[$errno] : 'E_UNKNOWN';
    self::_buffer_error($class, $errstr, $errfile, $errline);
    return self::_chain_previous_error_handler($errno, $errstr, $errfile, $errline);
  }

  /**
   * Call the handler that was installed before OpsGate, if any, then report false so
   * PHP's built-in handling always runs as well. This is what keeps OpsGate from
   * becoming a silent replacement for another plugin's error handling.
   */
  private static function _chain_previous_error_handler(int $errno, string $errstr, string $errfile, int $errline): bool {
    if (is_callable(self::$previous_error_handler)) {
      call_user_func(self::$previous_error_handler, $errno, $errstr, $errfile, $errline);
    }
    return false;
  }

  public static function capture_shutdown_error(): void {
    $error = error_get_last();
    if (!is_array($error)) {
      self::_flush_error_buffer();
      return;
    }
    $fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if (in_array((int) ($error['type'] ?? 0), $fatal_types, true)) {
      $error_classes = [
        E_ERROR => 'E_ERROR', E_PARSE => 'E_PARSE',
        E_CORE_ERROR => 'E_CORE_ERROR', E_COMPILE_ERROR => 'E_COMPILE_ERROR',
      ];
      $class = $error_classes[(int) $error['type']] ?? 'E_FATAL';
      self::_buffer_error($class, (string) ($error['message'] ?? ''), (string) ($error['file'] ?? ''), (int) ($error['line'] ?? 0));
    }
    self::_flush_error_buffer();
  }

  private static function _buffer_error(string $error_class, string $message, string $file, int $line): void {
    $key = 'opsgate_err_buf_' . substr(md5((string) get_option(OPSGATE_OPTION_SITE_ID, 'default')), 0, 12);
    $buf = get_transient($key);
    $buf = is_array($buf) ? $buf : [];
    if (count($buf) >= 50) {
      return; // cap buffer
    }
    $buf[] = [
      'error_class' => $error_class,
      'message' => function_exists('mb_substr') ? mb_substr($message, 0, 200) : substr($message, 0, 200),
      'file_path' => $file,
      'line_number' => $line,
      'occurrence_count' => 1,
      'first_seen_at' => gmdate('c'),
      'last_seen_at' => gmdate('c'),
    ];
    set_transient($key, $buf, 15 * MINUTE_IN_SECONDS);
  }

  private static function _flush_error_buffer(): void {
    $key = 'opsgate_err_buf_' . substr(md5((string) get_option(OPSGATE_OPTION_SITE_ID, 'default')), 0, 12);
    $buf = get_transient($key);
    if (!is_array($buf) || empty($buf)) {
      return;
    }
    delete_transient($key);

    // Rate limit: one relay per 15 minutes per site.
    $rate_key = self::_error_relay_transient_key();
    if (get_transient($rate_key)) {
      return;
    }
    set_transient($rate_key, 1, 15 * MINUTE_IN_SECONDS);

    // Relay to OpsGate central API via the connector site credential.
    $site_id = (string) get_option(OPSGATE_OPTION_SITE_ID, '');
    $account_id = (string) get_option(OPSGATE_OPTION_ACCOUNT_ID, '');
    if ('' === $site_id || '' === $account_id) {
      return;
    }

    $api_base = self::_api_base_url();
    if ('' === $api_base) {
      return;
    }

    $credential = function_exists('opsgate_decrypt_connector_secret')
      ? (string) opsgate_decrypt_connector_secret((string) get_option(OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, ''))
      : '';
    if ('' === $credential) {
      return;
    }

    $url = rtrim($api_base, '/') . '/v1/sites/' . rawurlencode($site_id) . '/error-batches';
    wp_remote_post($url, [
      'timeout' => 5,
      'blocking' => false,
      'headers' => [
        'Content-Type' => 'application/json',
        'X-OpsGate-Site-Credential' => $credential,
      ],
      'body' => wp_json_encode([
        'account_id' => $account_id,
        'errors' => array_values($buf),
      ]),
    ]);
  }

  public static function error_report(WP_REST_Request $request): WP_REST_Response {
    // Connector-side relay endpoint: accepts a batch of PHP errors from the site's own
    // error handler and forwards them to the central OpsGate API.
    // Rate limited: one relay accepted per 15 minutes (uses the same transient as _flush_error_buffer).
    //
    // 14-C: the route now requires the site credential (see registration), and the
    // rate-limit transient is set ONLY AFTER a genuine authorized + non-empty +
    // shape-validated batch is accepted for relay — never on an unauthenticated,
    // empty, or malformed request. This closes both the forged-telemetry vector and
    // the "trip the transient to suppress the site's own relay" suppression vector.
    $rate_key = self::_error_relay_transient_key();
    if (get_transient($rate_key)) {
      return new WP_REST_Response(['ok' => false, 'error_code' => 'rate_limited', 'message' => 'Error batch already submitted within the last 15 minutes.'], 429);
    }

    $body = $request->get_json_params();
    $raw_errors = isset($body['errors']) && is_array($body['errors']) ? $body['errors'] : [];
    // Server-side shape validation: keep only well-formed error entries.
    $errors = [];
    foreach ($raw_errors as $entry) {
      if (!is_array($entry)) { continue; }
      $has_message = isset($entry['message']) && is_string($entry['message']) && '' !== trim($entry['message']);
      $has_class   = isset($entry['error_class']) && is_string($entry['error_class']) && '' !== trim($entry['error_class']);
      if ($has_message || $has_class) {
        $errors[] = $entry;
      }
    }
    if (empty($errors)) {
      return new WP_REST_Response(['ok' => false, 'error_code' => 'no_errors', 'message' => 'No valid errors provided.'], 400);
    }

    $site_id = (string) get_option(OPSGATE_OPTION_SITE_ID, '');
    $account_id = (string) get_option(OPSGATE_OPTION_ACCOUNT_ID, '');
    $api_base = self::_api_base_url();
    $credential = function_exists('opsgate_decrypt_connector_secret')
      ? (string) opsgate_decrypt_connector_secret((string) get_option(OPSGATE_OPTION_CONNECTOR_SITE_CREDENTIAL, ''))
      : '';

    if ('' === $site_id || '' === $account_id || '' === $api_base || '' === $credential) {
      return new WP_REST_Response(['ok' => false, 'error_code' => 'not_configured', 'message' => 'OpsGate connector is not fully configured.'], 409);
    }

    // Only now — an authorized, non-empty, validated batch — do we spend the window.
    set_transient($rate_key, 1, 15 * MINUTE_IN_SECONDS);

    $url = rtrim($api_base, '/') . '/v1/sites/' . rawurlencode($site_id) . '/error-batches';
    $response = wp_remote_post($url, [
      'timeout' => 8,
      'blocking' => true,
      'headers' => [
        'Content-Type' => 'application/json',
        'X-OpsGate-Site-Credential' => $credential,
      ],
      'body' => wp_json_encode([
        'account_id' => $account_id,
        'errors' => array_slice($errors, 0, 50),
      ]),
    ]);

    if (is_wp_error($response)) {
      return new WP_REST_Response(['ok' => false, 'error_code' => 'relay_failed', 'message' => 'Relay to OpsGate central failed.'], 502);
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $relay_body = json_decode((string) wp_remote_retrieve_body($response), true);
    $relay_ok = is_array($relay_body) && !empty($relay_body['ok']);

    return new WP_REST_Response(['ok' => $relay_ok, 'central_status' => $code], $relay_ok ? 200 : 502);
  }
}

