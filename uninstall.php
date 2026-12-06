<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('cohc_settings');
delete_option('cohc_token');
delete_option('cohc_registration');
wp_clear_scheduled_hook('cohc_register_retry');
wp_clear_scheduled_hook('cohc_register_daily');
