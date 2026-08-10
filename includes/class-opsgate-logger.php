<?php
if (!defined('ABSPATH')) exit;

class OpsGate_Logger {
  public static function init(){
    // reserved for future hooks
  }
  public static function log($msg){
    $upload = wp_upload_dir();
    $dir = trailingslashit($upload['basedir']).'opsgate';
    if (!file_exists($dir)) wp_mkdir_p($dir);
    $line = '['.gmdate('Y-m-d H:i:s').' UTC] '.$msg.PHP_EOL;
    // Local debug log in uploads/opsgate; direct write is intentional and low-volume.
    file_put_contents($dir.'/opsgate.log', $line, FILE_APPEND); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
  }
}
