<?php
if (!defined('ABSPATH')) exit;

/*
 * The two addresses OpsGate can call on this site: a read-only software and health report, and the one-time
 * administrator sign-in. This class never writes, renames or deletes a file. Reads use fopen/fclose because a bounded
 * read of the end of a log cannot be expressed through WP_Filesystem.
 */

class OpsGate_REST {
  public static function init(){
    add_action('rest_api_init', function(){
      register_rest_route('opsgate/v1','/inventory', [
        'methods'  => 'GET',
        'permission_callback' => [__CLASS__,'allow_inventory'],
        'callback' => [__CLASS__,'inventory'],
      ]);
      // One-time administrator sign-in from OpsGate. The caller is not signed in yet, so the submitted token is the
      // credential: OpsGate issues it for one site, for sixty seconds and for one use, and OpsGate alone decides
      // whether it is good. allow_admin_session() refuses unsuitable requests first and changes nothing.
      register_rest_route('opsgate/v1','/admin-session', [
        'methods'  => 'POST',
        'permission_callback' => [__CLASS__,'allow_admin_session'],
        'callback' => [__CLASS__,'admin_session'],
        'show_in_index' => false,
      ]);
    });
  }

  public static function allow_inventory($request){
    $incoming = (string) $request->get_header('x-opsgate-site-credential');
    $expected = OpsGate_Client::credential();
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
      fgets($handle); // The first line is cut.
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
    ];
  }

  /** Path without the server directories above WordPress, also where wp-content or uploads lie outside the WordPress folder. */
  private static function short_path($path){
    $path = wp_normalize_path((string) $path);
    $uploads = wp_upload_dir(null, false);
    foreach ([ABSPATH => '', WP_CONTENT_DIR => 'wp-content', (string) ($uploads['basedir'] ?? '') => 'uploads'] as $folder => $name) {
      $folder = untrailingslashit(wp_normalize_path((string) $folder));
      if ('' !== $folder && 0 === strpos($path . '/', $folder . '/')) {
        return ltrim($name . substr($path, strlen($folder)), '/');
      }
    }
    return basename($path);
  }

  /**
   * How many errors and warnings of each kind the recent end of the logs holds. The text of a log line never leaves this
   * site: it can contain anything, also personal data, and the assessment needs only the kind, the number and the file.
   */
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
        'source_file' => self::short_path($path),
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
            'latest_at_utc' => $observed_at ? gmdate('c', (int) $observed_at) : gmdate('c'),
            'source_file' => self::short_path($path),
          ];
        }
        $signals_map[$key]['event_count']++;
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
        'details' => ['path' => self::short_path($htaccess_path)],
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
        'details' => ['path' => self::short_path($htaccess_path)],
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
          'details' => ['path' => self::short_path($htaccess_path)],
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
          'details' => ['path' => self::short_path($htaccess_path)],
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
          'details' => ['path' => self::short_path($htaccess_path)],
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
          'details' => ['path' => self::short_path($uploads_dir)],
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
            'details' => ['path' => self::short_path($match_path)],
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
          'details' => ['path' => self::short_path($debug_log), 'size_bytes' => @filesize($debug_log)],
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
        'connector_installation_id' => OpsGate_Client::installation_id(),
        'connector_version' => OPSGATE_VERSION,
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

  /** The submitted token, as JSON or as a form field of the browser's request. */
  private static function submitted_token($request): string {
    $param = $request->get_param('token');
    return is_scalar($param) ? (string) $param : '';
  }

  /** Refuse before anything happens: no HTTPS, no plausible token, or no connection. Reads only. */
  public static function allow_admin_session($request){
    if (!is_ssl()) {
      return self::refuse($request, 'insecure_transport', 400, __('Sign-in from OpsGate needs a secure (HTTPS) connection to this site.', 'opsgate'));
    }
    if (strlen(self::submitted_token($request)) < 32) {
      return self::refuse($request, 'token_missing', 400, __('The sign-in request is incomplete. Return to OpsGate and try again.', 'opsgate'));
    }
    if (!OpsGate_Client::is_connected()) {
      return self::refuse($request, 'site_not_configured', 409, __('This site is not connected to OpsGate. Connect it first, then try again.', 'opsgate'));
    }
    return true;
  }

  /**
   * Administrator that "Open WordPress admin" in OpsGate signs in, or null when nobody is chosen.
   * A connection made by this version names the administrator who made it. An earlier connection names nobody: the only
   * administrator is used then, or the one who owns the site's administration address, and otherwise nobody. In a network
   * a session is valid on every site, so there somebody must have been chosen.
   */
  public static function sign_in_user(){
    $choice = (string) get_option(OpsGate_Client::SIGN_IN, '');
    if ('none' === $choice) {
      return null;
    }
    if ((int) $choice > 0) {
      $user = get_user_by('id', (int) $choice);
    } elseif (is_multisite()) {
      return null;
    } else {
      $admins = get_users(['role' => 'administrator', 'number' => 2]);
      $user = 1 === count($admins) ? $admins[0] : get_user_by('email', (string) get_option('admin_email'));
    }
    if (!($user instanceof WP_User) || !user_can($user, 'manage_options')) {
      return null;
    }
    if (is_multisite() && (!is_user_member_of_blog($user->ID) || (is_super_admin($user->ID) && $choice !== $user->ID . 'n'))) {
      // The administrator of one site in a network must not reach the whole network through OpsGate.
      return null;
    }
    return $user;
  }

  /**
   * How a choice of the current administrator is stored, or '' when they may not choose that person. Nobody can hand out more
   * than they have themselves: the chosen person holds no right that the chooser lacks. In a network that person can hold
   * more on another site, so only a network administrator chooses for others there; one who is chosen is stored with an 'n'.
   */
  public static function choice($user_id){
    $user = get_user_by('id', (int) $user_id);
    $me = wp_get_current_user();
    if (!$user || !user_can($user, 'manage_options') || (is_multisite() && !is_user_member_of_blog($user->ID))) {
      return '';
    }
    $network = is_multisite() && is_super_admin($user->ID);
    if (is_multisite()) {
      return $user->ID === $me->ID || is_super_admin($me->ID) ? $user->ID . ($network ? 'n' : '') : '';
    }
    if ($user->ID !== $me->ID) {
      foreach (array_keys(array_filter($user->allcaps)) as $right) {
        if (empty($me->allcaps[$right]) && !in_array($right, $user->roles, true)) {
          return '';
        }
      }
    }
    return (string) $user->ID;
  }

  public static function admin_session($request){
    // Who would be signed in is settled before the token is spent. The person must exist and be an administrator now;
    // this address never creates a user and never changes a role.
    $user = self::sign_in_user();
    if (!$user) {
      return self::refuse($request, 'no_admin_user', 409, __('No administrator is chosen for sign-in from OpsGate. Sign in to WordPress as usual, open OpsGate and choose one.', 'opsgate'));
    }

    $answer = OpsGate_Client::ask('POST', '/v1/sites/' . rawurlencode(OpsGate_Client::site_id()) . '/admin-session/validate', ['raw_token' => self::submitted_token($request)], true, 10);
    if (0 === $answer['status'] || $answer['status'] >= 500) {
      return self::refuse($request, 'api_unreachable', 502, __('OpsGate could not confirm the sign-in right now. Try again in a moment.', 'opsgate'));
    }
    if (200 !== $answer['status'] || empty($answer['data']['ok']) || empty($answer['data']['valid'])) {
      return self::refuse($request, 'token_rejected', 401, __('This sign-in has expired or was already used. Return to OpsGate and open WordPress admin again.', 'opsgate'));
    }
    // OpsGate repeats the site and the account the token was made for; both must be this site's own.
    if (!hash_equals(OpsGate_Client::site_id(), (string) ($answer['data']['site_id'] ?? ''))
        || !hash_equals(OpsGate_Client::account_id(), (string) ($answer['data']['account_id'] ?? ''))) {
      return self::refuse($request, 'site_mismatch', 403, __('This sign-in was made for another site. Return to OpsGate and try again.', 'opsgate'));
    }

    nocache_headers();
    wp_set_auth_cookie((int) $user->ID, false, true);
    wp_set_current_user((int) $user->ID);
    // The same event as an ordinary sign-in, so activity logs record it and sign-in protection can act on it.
    do_action('wp_login', $user->user_login, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.

    if ($request->get_param('navigate')) {
      wp_safe_redirect(admin_url('/'));
      exit;
    }
    return new WP_REST_Response(['ok' => true, 'redirect_url' => admin_url('/')], 200);
  }

  /** Say no: a readable page for a browser, a coded answer for a program. */
  private static function refuse($request, $code, $status, $text){
    if ($request->get_param('navigate')) {
      nocache_headers();
      wp_die(esc_html($text), esc_html__('Sign-in from OpsGate', 'opsgate'), ['response' => (int) $status, 'back_link' => false]);
    }
    return new WP_Error('opsgate_' . $code, $text, ['status' => (int) $status]);
  }
}
