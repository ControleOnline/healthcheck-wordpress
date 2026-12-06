<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds the health report (contract v1 of controleonline/healthcheck-sdk, schema/health.schema.json).
 * Blocks that cannot be read are omitted. Never returns paths, secrets or plugin/WordPress versions.
 */
final class COHC_Report
{
    /**
     * @param callable(): bool $databaseCheck returns true when the WordPress database answers
     * @param string           $version       application version chosen by the site owner
     * @param string           $diskPath      used only to measure the disk, never returned
     *
     * @return array<string, mixed>
     */
    public static function build(callable $databaseCheck, string $version, string $diskPath): array
    {
        $start = microtime(true);
        try {
            $dbOk = (bool) $databaseCheck();
        } catch (\Throwable $e) {
            $dbOk = false;
        }
        $duration = (int) round((microtime(true) - $start) * 1000);
        $status = $dbOk ? 'ok' : 'down';

        $report = array(
            'status' => $status,
            'version' => '' !== $version ? substr($version, 0, 64) : 'unknown',
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'checks' => array(
                'database' => array('status' => $status, 'duration_ms' => $duration),
            ),
        );

        foreach (array('memory' => self::memory(), 'cpu' => self::cpu(), 'disk' => self::disk($diskPath)) as $block => $values) {
            if (array() !== $values) {
                $report[$block] = $values;
            }
        }

        return $report;
    }

    public static function httpStatus(array $report): int
    {
        return 'down' === $report['status'] ? 503 : 200;
    }

    /** @return array<string, int> */
    private static function memory(): array
    {
        $memory = array(
            'process_bytes' => memory_get_usage(true),
            'process_peak_bytes' => memory_get_peak_usage(true),
        );
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit > 0) {
            $memory['process_limit_bytes'] = $limit;
        }

        return $memory;
    }

    /** @return array<string, float> */
    private static function cpu(): array
    {
        if (!function_exists('sys_getloadavg')) {
            return array();
        }
        $load = @sys_getloadavg();
        if (!is_array($load) || 3 !== count($load)) {
            return array();
        }

        return array('load_1m' => round((float) $load[0], 2), 'load_5m' => round((float) $load[1], 2), 'load_15m' => round((float) $load[2], 2));
    }

    /** @return array<string, int|float> */
    private static function disk(string $path): array
    {
        if ('' === $path || !function_exists('disk_free_space') || !function_exists('disk_total_space')) {
            return array();
        }
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (!is_float($free) && !is_int($free) || !is_float($total) && !is_int($total) || $total <= 0) {
            return array();
        }

        return array(
            'free_bytes' => (int) $free,
            'total_bytes' => (int) $total,
            'used_percent' => round(100 * ($total - $free) / $total, 2),
        );
    }

    /** Converts php.ini sizes ("256M", "1G", "-1") to bytes; 0 when unlimited or unknown. */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ('' === $value || '-1' === $value || !preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m)) {
            return 0;
        }
        $n = (int) $m[1];
        switch (strtolower($m[2])) {
            case 'g':
                $n *= 1024;
                // no break
            case 'm':
                $n *= 1024;
                // no break
            case 'k':
                $n *= 1024;
        }

        return $n;
    }
}
