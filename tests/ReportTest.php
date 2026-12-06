<?php

namespace COHC\Tests;

use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    public function testHealthyReportFollowsTheSdkContract(): void
    {
        $report = \COHC_Report::build(static function () {
            return true;
        }, '2.3.1', __DIR__);

        self::assertSame('ok', $report['status']);
        self::assertSame(200, \COHC_Report::httpStatus($report));
        self::assertSame('ok', $report['checks']['database']['status']);
        self::assertArrayHasKey('memory', $report);
        self::assertValid($report);
    }

    public function testDatabaseDownIs503AndStillValid(): void
    {
        $report = \COHC_Report::build(static function () {
            throw new \RuntimeException('Access denied for user wp@localhost (password: YES)');
        }, '', __DIR__);

        self::assertSame('down', $report['status']);
        self::assertSame(503, \COHC_Report::httpStatus($report));
        self::assertSame('unknown', $report['version']);
        self::assertValid($report);
    }

    public function testNothingSensitiveIsExposed(): void
    {
        $json = json_encode(\COHC_Report::build(static function () {
            throw new \RuntimeException('Access denied for user wp@localhost');
        }, '1.0', __DIR__));

        self::assertStringNotContainsString('Access denied', $json);
        self::assertStringNotContainsString(addslashes(__DIR__), $json);
        self::assertStringNotContainsString(str_replace('\\', '\\\\', ABSPATH), $json);
        self::assertStringNotContainsString(PHP_VERSION, $json);
        self::assertStringNotContainsString('wp-content', $json);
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
