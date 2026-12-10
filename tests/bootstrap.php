<?php

/*
 * Minimal WordPress stand-ins: just enough of the WP API used by the plugin classes, recording calls in
 * $GLOBALS['wp_test'] so the tests can assert on options, HTTP requests and cron events.
 */

require __DIR__ . '/../vendor/autoload.php';

define('ABSPATH', sys_get_temp_dir() . '/');
define('COHC_VERSION', '1.1.0');
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/wp-content');
define('COHC_FILE', dirname(__DIR__) . '/healthcheck-controleonline.php');

function wp_test_reset(): void
{
    $GLOBALS['wp_test'] = array('options' => array(), 'requests' => array(), 'responses' => array(), 'events' => array(), 'actions' => array());
}
wp_test_reset();

class WP_Error
{
    public $message;

    public function __construct($code = '', $message = '')
    {
        $this->message = $message;
    }
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['wp_test']['options']) ? $GLOBALS['wp_test']['options'][$name] : $default;
}

function update_option($name, $value, $autoload = null)
{
    $GLOBALS['wp_test']['options'][$name] = $value;

    return true;
}

function add_action($hook, $callback, $priority = 10, $args = 1)
{
    $GLOBALS['wp_test']['actions'][$hook][] = $callback;
}

function rest_url($path = '')
{
    return 'https://site.example.test/wp-json/' . ltrim($path, '/');
}

function home_url($path = '')
{
    return 'https://site.example.test/' . ltrim($path, '/');
}

function get_bloginfo($show = '')
{
    return 'name' === $show ? 'Site <b>Exemplo</b>' : '';
}

function wp_strip_all_tags($text)
{
    return trim(strip_tags($text));
}

function wp_parse_url($url, $component = -1)
{
    return parse_url($url, $component);
}

function untrailingslashit($value)
{
    return rtrim($value, '/\\');
}

function sanitize_text_field($value)
{
    return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $value)));
}

function wp_json_encode($data)
{
    return json_encode($data);
}

function wp_remote_post($url, $args = array())
{
    $GLOBALS['wp_test']['requests'][] = array('url' => $url, 'args' => $args);
    $response = $GLOBALS['wp_test']['responses'][$url] ?? new WP_Error('http_request_failed', 'cURL error 7: could not connect to ' . $url);

    return $response instanceof Closure ? $response($url, $args) : $response;
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function wp_remote_retrieve_response_code($response)
{
    return $response['response']['code'] ?? '';
}

function wp_remote_retrieve_body($response)
{
    return $response['body'] ?? '';
}

function wp_clear_scheduled_hook($hook)
{
    $GLOBALS['wp_test']['events'] = array_values(array_filter($GLOBALS['wp_test']['events'], static function ($e) use ($hook) {
        return $e['hook'] !== $hook;
    }));
}

function wp_schedule_single_event($timestamp, $hook)
{
    $GLOBALS['wp_test']['events'][] = array('hook' => $hook, 'at' => $timestamp);

    return true;
}

require dirname(__DIR__) . '/includes/class-cohc-report.php';
require dirname(__DIR__) . '/includes/class-cohc-metrics.php';
require dirname(__DIR__) . '/includes/class-cohc-settings.php';
require dirname(__DIR__) . '/includes/class-cohc-registrar.php';
