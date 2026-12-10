<?php
/**
 * Plugin Name: Healthcheck Controle Online
 * Plugin URI: https://github.com/ControleOnline/healthcheck-wordpress
 * Description: Healthcheck no contrato do healthcheck-sdk da Controle Online (/wp-json/controleonline/v1/health) e auto-registro nos monitores.
 * Version: 1.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Controle Online
 * Author URI: https://controleonline.com
 * License: MIT
 * Text Domain: healthcheck-controleonline
 */

if (!defined('ABSPATH')) {
    exit;
}

define('COHC_VERSION', '1.1.0');
define('COHC_FILE', __FILE__);

require_once __DIR__ . '/includes/class-cohc-report.php';
require_once __DIR__ . '/includes/class-cohc-metrics.php';
require_once __DIR__ . '/includes/class-cohc-settings.php';
require_once __DIR__ . '/includes/class-cohc-registrar.php';
require_once __DIR__ . '/includes/class-cohc-plugin.php';

COHC_Plugin::boot();
