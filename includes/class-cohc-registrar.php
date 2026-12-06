<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Self-registration in the monitors (POST {monitor}/monitor/register, contract registration.schema.json of
 * controleonline/healthcheck-sdk). No long process: failures are retried by WP-Cron single events with backoff,
 * and a daily event renews the registration. The token is only sent in the Authorization header.
 */
final class COHC_Registrar
{
    public const STATE_OPTION = 'cohc_registration';
    public const RETRY_HOOK = 'cohc_register_retry';
    public const DAILY_HOOK = 'cohc_register_daily';
    public const RENEW_SECONDS = 86400;
    public const TIMEOUT = 10;
    /** Backoff by attempt: 5 min, 15 min, 1 h, then every 6 h. */
    public const BACKOFF = array(300, 900, 3600, 21600);

    /**
     * Registers in every configured monitor that is due (or in all of them when $force).
     *
     * @return array<string, array<string, mixed>> state by monitor URL
     */
    public static function run(bool $force = false, ?int $now = null): array
    {
        $now = $now ?? time();
        $settings = COHC_Settings::get();
        $previous = get_option(self::STATE_OPTION, array());
        $previous = is_array($previous) ? $previous : array();
        $state = array();

        if (!COHC_Settings::isConfigured()) {
            update_option(self::STATE_OPTION, array(), false);
            self::schedule(array());

            return array();
        }

        foreach ($settings['monitors'] as $monitor) {
            $current = $previous[$monitor] ?? array('attempts' => 0, 'next_at' => 0);
            $due = $force || ($current['next_at'] ?? 0) <= $now;
            $state[$monitor] = $due ? self::register($monitor, $settings, $current, $now) : $current;
        }

        update_option(self::STATE_OPTION, $state, false);
        self::schedule($state);

        return $state;
    }

    /** @return array<string, mixed> */
    public static function payload(array $settings): array
    {
        $payload = array(
            'url' => rest_url('controleonline/v1/health'),
            'name' => '' !== $settings['name'] ? $settings['name'] : wp_strip_all_tags((string) get_bloginfo('name')),
            'client' => $settings['client'],
            'environment' => $settings['environment'],
            'sdk' => array('name' => 'controleonline/healthcheck-wordpress', 'version' => COHC_VERSION),
        );
        if ('' === $payload['name']) {
            $payload['name'] = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        }
        if ('' !== $settings['version']) {
            $payload['version'] = $settings['version'];
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $current previous state of this monitor
     *
     * @return array<string, mixed>
     */
    private static function register(string $monitor, array $settings, array $current, int $now): array
    {
        $response = wp_remote_post($monitor . '/monitor/register', array(
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Bearer ' . COHC_Settings::token(),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ),
            'body' => wp_json_encode(self::payload($settings)),
            'data_format' => 'body',
        ));

        $state = array('at' => $now, 'attempts' => (int) ($current['attempts'] ?? 0) + 1);
        if (is_wp_error($response)) {
            return $state + array('status' => 'error', 'error' => 'connection failed', 'next_at' => $now + self::backoff($state['attempts']));
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if (200 === $code || 201 === $code) {
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $id = is_array($body) && isset($body['id']) && is_string($body['id']) ? substr($body['id'], 0, 64) : null;

            return array('at' => $now, 'attempts' => 0, 'status' => 'registered', 'id' => $id, 'http' => $code, 'next_at' => $now + self::RENEW_SECONDS);
        }
        if ($code >= 400 && $code < 500 && 429 !== $code) {
            // Wrong token or payload: retrying will not help until the settings change (saving forces a new attempt).
            return $state + array('status' => 'rejected', 'http' => $code, 'error' => 'HTTP ' . $code, 'next_at' => $now + self::RENEW_SECONDS);
        }

        return $state + array('status' => 'error', 'http' => $code, 'error' => 'HTTP ' . $code, 'next_at' => $now + self::backoff($state['attempts']));
    }

    public static function backoff(int $attempts): int
    {
        return self::BACKOFF[min(max($attempts, 1), count(self::BACKOFF)) - 1];
    }

    /** One retry event at the earliest pending retry; registered monitors are renewed by the daily event. */
    private static function schedule(array $state): void
    {
        wp_clear_scheduled_hook(self::RETRY_HOOK);
        $next = null;
        foreach ($state as $s) {
            if ('error' === ($s['status'] ?? null)) {
                $next = null === $next ? (int) $s['next_at'] : min($next, (int) $s['next_at']);
            }
        }
        if (null !== $next) {
            wp_schedule_single_event($next, self::RETRY_HOOK);
        }
    }
}
