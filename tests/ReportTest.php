<?php

namespace COHC\Tests;

use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cohc-' . uniqid();
        mkdir($this->dir . '/proc', 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function metrics(array $logs = array(), bool $refreshOnRequest = true): \COHC_Metrics
    {
        return new \COHC_Metrics($this->dir, $logs, 2000, $this->dir . '/uploads/controleonline-healthcheck/metrics.json', $this->dir . '/proc', 60, $refreshOnRequest);
    }

    public function testHealthyReportFollowsTheSdkContract(): void
    {
        $report = \COHC_Report::build(static function () {
            return true;
        }, '2.3.1', $this->metrics());

        self::assertSame('ok', $report['status']);
        self::assertSame('1.1', $report['contract']);
        self::assertSame(200, \COHC_Report::httpStatus($report));
        self::assertSame('ok', $report['checks']['database']['status']);
        self::assertNotNull($report['memory']['process_bytes']);
        self::assertNull($report['memory']['system_total_bytes']); // no /proc fixture
        self::assertMatchesRegularExpression('/\+00:00$/', $report['collected_at']);
        self::assertSame(0, $report['collected_age_seconds']);
        self::assertValid($report);
    }

    public function testDatabaseDownIs503AndStillValid(): void
    {
        $report = \COHC_Report::build(static function () {
            throw new \RuntimeException('Access denied for user wp@localhost (password: YES)');
        }, '', $this->metrics());

        self::assertSame('down', $report['status']);
        self::assertSame(503, \COHC_Report::httpStatus($report));
        self::assertSame('unknown', $report['version']);
        self::assertValid($report);
    }

    public function testWithoutMetricsOnlyTheChecks(): void
    {
        $report = \COHC_Report::build(static function () {
            return true;
        }, '1', null);

        self::assertSame(array('status', 'version', 'timestamp', 'contract', 'checks'), array_keys($report));
        self::assertValid($report);
    }

    public function testNothingSensitiveIsExposed(): void
    {
        mkdir($this->dir . '/secret-logs');
        file_put_contents($this->dir . '/secret-logs/debug.log', 'x');
        $json = json_encode(\COHC_Report::build(static function () {
            throw new \RuntimeException('Access denied for user wp@localhost');
        }, '1.0', $this->metrics(array('debug' => $this->dir . '/secret-logs'))));

        self::assertStringNotContainsString('Access denied', $json);
        self::assertStringNotContainsString('secret-logs', $json);
        self::assertStringNotContainsString('debug.log', $json);
        self::assertStringNotContainsString('cohc-', $json);
        self::assertStringNotContainsString(PHP_VERSION, $json);
        self::assertStringNotContainsString('wp-content', $json);
        self::assertStringNotContainsString('"raw"', $json);
    }

    public function testManyRequestsCollectOnceAndSnapshotIsAtomicAndProtected(): void
    {
        file_put_contents($this->dir . '/proc/meminfo', "MemTotal:        2048 kB\nMemAvailable:    1024 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n");
        $metrics = $this->metrics();
        for ($i = 0; $i < 200; ++$i) {
            $report = \COHC_Report::build(static function () {
                return true;
            }, '1', $metrics);
        }
        $file = $this->dir . '/uploads/controleonline-healthcheck/metrics.json';
        $first = json_decode((string) file_get_contents($file), true)['time'];

        self::assertSame(50.0, $report['memory']['system_used_percent']);
        self::assertSame(array(), glob(dirname($file) . '/*.tmp'));
        self::assertFileExists(dirname($file) . '/.htaccess');
        self::assertFileExists(dirname($file) . '/index.php');

        // Stale data and a recent attempt: no new collection, the age is reported.
        $data = json_decode((string) file_get_contents($file), true);
        $data['time'] -= 300;
        file_put_contents($file, json_encode($data));
        $old = \COHC_Report::build(static function () {
            return true;
        }, '1', $metrics);
        self::assertGreaterThanOrEqual(300, $old['collected_age_seconds']);
        self::assertSame($first - 300, json_decode((string) file_get_contents($file), true)['time']);

        // Cron collection (forced) refreshes it.
        self::assertTrue($metrics->refresh(true));
        self::assertValid(\COHC_Report::build(static function () {
            return true;
        }, '1', $metrics));
    }

    public function testRatesAndLogs(): void
    {
        file_put_contents($this->dir . '/proc/stat', "cpu  100 0 0 800 100 0 0 0\n");
        file_put_contents($this->dir . '/proc/cpuinfo', "processor\t: 0\nprocessor\t: 1\n");
        file_put_contents($this->dir . '/proc/diskstats', " 250       0 sda 10 0 1000 5 20 0 2000 9 0 1000 0\n");
        file_put_contents($this->dir . '/one.log', str_repeat('a', 30));
        $metrics = $this->metrics(array('one' => $this->dir . '/one.log', 'gone' => $this->dir . '/nope'));
        $metrics->collect();
        $raw = $metrics->raw();
        $raw['time'] -= 10;
        file_put_contents($this->dir . '/proc/stat', "cpu  150 0 0 830 120 0 0 0\n");
        file_put_contents($this->dir . '/proc/diskstats', " 250       0 sda 10 0 3000 5 20 0 2000 9 0 6000 0\n");
        $second = $metrics->collect($raw);

        self::assertSame(2, $second['cpu']['cores']);
        self::assertSame(50.0, $second['cpu']['usage_percent']);
        self::assertSame(20.0, $second['cpu']['iowait_percent']);
        self::assertEqualsWithDelta(102400, $second['disk']['read_bytes_per_second'], 200);
        self::assertSame(30, $second['logs']['items']['one']['bytes']);
        self::assertNull($second['logs']['items']['gone']['bytes']);
        self::assertSame(30, $second['logs']['total_bytes']);
    }

    public function testConfigFile(): void
    {
        file_put_contents($this->dir . '/healthcheck.json', '{"disk": ".", "logs": {"php": "logs/php.log", "Bad!": "x"}, "logs_max_files": 10}');
        $config = \COHC_Metrics::config($this->dir . '/healthcheck.json', '/default', array('debug' => '/d'));

        self::assertSame($this->dir . '/', $config['disk']);
        self::assertSame(array('php' => $this->dir . '/logs/php.log'), $config['logs']);
        self::assertSame(10, $config['logs_max_files']);
        self::assertSame(array('debug' => '/d'), \COHC_Metrics::config($this->dir . '/none.json', '/default', array('debug' => '/d'))['logs']);
    }

    public function testMemoryLimitParsing(): void
    {
        self::assertSame(268435456, \COHC_Report::bytes('256M'));
        self::assertSame(1073741824, \COHC_Report::bytes('1G'));
        self::assertSame(0, \COHC_Report::bytes('-1'));
        self::assertSame(0, \COHC_Report::bytes('abc'));
    }

    private static function assertValid(array $report): void
    {
        $data = json_decode(json_encode($report));
        $validator = new Validator();
        $validator->validate($data, (object) array('$ref' => 'file://' . str_replace('\\', '/', realpath(__DIR__ . '/fixtures/health.schema.json'))));
        self::assertTrue($validator->isValid(), json_encode($validator->getErrors()));
    }
}
