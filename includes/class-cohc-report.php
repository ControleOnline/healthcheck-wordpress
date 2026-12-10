<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds the health report (contract 1.1 of controleonline/healthcheck-sdk, schema/health.schema.json).
 * Server metrics come from the COHC_Metrics snapshot (never collected per request). Never returns paths,
 * secrets or plugin/WordPress versions.
 */
final class COHC_Report
{
    public const CONTRACT = '1.1';

    /**
     * @param callable(): bool  $databaseCheck returns true when the WordPress database answers
     * @param string            $version       application version chosen by the site owner
     * @param COHC_Metrics|null $metrics       snapshot of the server metrics; null leaves them out
     *
     * @return array<string, mixed>
     */
    public static function build(callable $databaseCheck, string $version, ?COHC_Metrics $metrics = null): array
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
            'contract' => self::CONTRACT,
            'checks' => array(
                'database' => array('status' => $status, 'duration_ms' => $duration),
            ),
        );

        if (null !== $metrics) {
            try {
                $snapshot = $metrics->read();
            } catch (\Throwable $e) {
                $snapshot = array('collected_at' => null, 'collected_age_seconds' => null, 'metrics' => COHC_Metrics::emptyMetrics());
            }
            $report['collected_at'] = $snapshot['collected_at'];
            $report['collected_age_seconds'] = $snapshot['collected_age_seconds'];
            foreach ($snapshot['metrics'] as $block => $values) {
                $report[$block] = $values;
            }
        }

        return $report;
    }

    public static function httpStatus(array $report): int
    {
        return 'down' === $report['status'] ? 503 : 200;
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
