<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin settings. The registration token lives in its own option (not autoloaded) and is write-only:
 * the admin screen only says whether it is configured.
 */
final class COHC_Settings
{
    public const OPTION = 'cohc_settings';
    public const TOKEN_OPTION = 'cohc_token';
    public const MAX_MONITORS = 10;

    /** @return array{monitors: list<string>, client: string, name: string, environment: string, version: string} */
    public static function get(): array
    {
        $stored = get_option(self::OPTION, array());

        return array_merge(self::defaults(), is_array($stored) ? $stored : array());
    }

    public static function token(): string
    {
        return (string) get_option(self::TOKEN_OPTION, '');
    }

    public static function isConfigured(): bool
    {
        $s = self::get();

        return array() !== $s['monitors'] && '' !== $s['client'] && '' !== self::token();
    }

    /** @return array{monitors: list<string>, client: string, name: string, environment: string, version: string} */
    public static function defaults(): array
    {
        return array('monitors' => array(), 'client' => '', 'name' => '', 'environment' => 'production', 'version' => '');
    }

    /**
     * Settings API sanitize callback.
     *
     * @param mixed $input
     *
     * @return array{monitors: list<string>, client: string, name: string, environment: string, version: string}
     */
    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : array();
        $clean = self::defaults();

        $lines = preg_split('/[\r\n,]+/', (string) ($input['monitors'] ?? ''));
        foreach ($lines ?: array() as $line) {
            $url = self::monitorUrl($line);
            if (null !== $url && !in_array($url, $clean['monitors'], true)) {
                $clean['monitors'][] = $url;
            }
        }
        $clean['monitors'] = array_slice($clean['monitors'], 0, self::MAX_MONITORS);

        $client = strtolower(trim((string) ($input['client'] ?? '')));
        $clean['client'] = preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $client) ? $client : '';
        $clean['name'] = self::text($input['name'] ?? '', 120);
        $clean['environment'] = self::text($input['environment'] ?? '', 40) ?: 'production';
        $clean['version'] = self::text($input['version'] ?? '', 64);

        return $clean;
    }

    /** Sanitizes the token typed in the write-only field; an empty field keeps the current token. */
    public static function sanitizeToken($input): string
    {
        $token = trim((string) $input);
        if ('' === $token) {
            return self::token();
        }

        return preg_match('/^[\x21-\x7e]{16,256}$/', $token) ? $token : self::token();
    }

    public static function monitorUrl(string $value): ?string
    {
        $value = trim($value);
        if ('' === $value || false === filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = wp_parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', array('https', 'http'), true) || empty($parts['host']) || isset($parts['user']) || isset($parts['query'])) {
            return null;
        }

        return untrailingslashit($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? ''));
    }

    /** @param mixed $value */
    private static function text($value, int $max): string
    {
        $value = sanitize_text_field((string) $value);

        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
}
