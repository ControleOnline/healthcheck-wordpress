<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('cohc_settings');
delete_option('cohc_token');
delete_option('cohc_registration');
wp_clear_scheduled_hook('cohc_register_retry');
wp_clear_scheduled_hook('cohc_register_daily');
wp_clear_scheduled_hook('cohc_collect_metrics');

$cohcUploads = wp_upload_dir(null, false);
$cohcDir = (is_array($cohcUploads) && !empty($cohcUploads['basedir']) ? $cohcUploads['basedir'] : WP_CONTENT_DIR . '/uploads') . '/controleonline-healthcheck';
foreach (is_dir($cohcDir) ? (scandir($cohcDir) ?: array()) : array() as $cohcFile) {
    if (is_file($cohcDir . '/' . $cohcFile)) {
        @unlink($cohcDir . '/' . $cohcFile);
    }
}
@rmdir($cohcDir);
