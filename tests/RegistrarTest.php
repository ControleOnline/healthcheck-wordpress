<?php

namespace COHC\Tests;

use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class RegistrarTest extends TestCase
{
    private const C3PO = 'https://c3po.example.test';
    private const R2D2 = 'https://r2d2.example.test';
    private const TOKEN = 'registration-token-0123456789abcdef';

    protected function setUp(): void
    {
        wp_test_reset();
        update_option(\COHC_Settings::OPTION, \COHC_Settings::sanitize(array(
            'monitors' => self::C3PO . "/\n" . self::R2D2 . "\nftp://bad\nhttps://user:pw@x.test\n" . self::C3PO,
            'client' => 'Acme',
            'version' => '3.1.0',
        )));
        update_option(\COHC_Settings::TOKEN_OPTION, \COHC_Settings::sanitizeToken(self::TOKEN));
    }

    public function testSettingsAreSanitized(): void
    {
        $s = \COHC_Settings::get();
        self::assertSame(array(self::C3PO, self::R2D2), $s['monitors']);
        self::assertSame('acme', $s['client']);
        self::assertSame('production', $s['environment']);

        // Empty token field keeps the current token; garbage is ignored.
        self::assertSame(self::TOKEN, \COHC_Settings::sanitizeToken(''));
        self::assertSame(self::TOKEN, \COHC_Settings::sanitizeToken("short"));
    }

    public function testRegistersInEveryMonitorWithTheContractPayload(): void
    {
        $this->respond(self::C3PO, 201, '{"status":"registered","id":"sdk-0123456789ab"}');
        $this->respond(self::R2D2, 200, '{"status":"registered","id":"sdk-0123456789ab"}');

        $state = \COHC_Registrar::run(true, 1000);

        self::assertSame('registered', $state[self::C3PO]['status']);
        self::assertSame('registered', $state[self::R2D2]['status']);
        self::assertSame(1000 + \COHC_Registrar::RENEW_SECONDS, $state[self::C3PO]['next_at']);
        self::assertSame(array(), $GLOBALS['wp_test']['events'], 'no retry needed');

        $request = $GLOBALS['wp_test']['requests'][0];
        self::assertSame(self::C3PO . '/monitor/register', $request['url']);
        self::assertSame('Bearer ' . self::TOKEN, $request['args']['headers']['Authorization']);
        self::assertSame(\COHC_Registrar::TIMEOUT, $request['args']['timeout']);

        $payload = json_decode($request['args']['body']);
        $validator = new Validator();
        $validator->validate($payload, (object) array('$ref' => 'file://' . str_replace('\\', '/', realpath(__DIR__ . '/fixtures/registration.schema.json'))));
        self::assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        self::assertSame('https://site.example.test/wp-json/controleonline/v1/health', $payload->url);
        self::assertSame('Site Exemplo', $payload->name);
        self::assertStringNotContainsString(self::TOKEN, $request['args']['body']);
        self::assertStringNotContainsString(self::TOKEN, json_encode(get_option(\COHC_Registrar::STATE_OPTION)));
    }

    public function testFailureIsRetriedByWpCronWithBackoff(): void
    {
        $this->respond(self::C3PO, 201, '{"id":"sdk-0123456789ab"}');
        // r2d2 has no response configured: connection error.

        $state = \COHC_Registrar::run(true, 1000);
        self::assertSame('error', $state[self::R2D2]['status']);
        self::assertSame('connection failed', $state[self::R2D2]['error']);
        self::assertSame(array(array('hook' => \COHC_Registrar::RETRY_HOOK, 'at' => 1300)), $GLOBALS['wp_test']['events']);

        // Retry event: only the failed monitor is called, backoff grows.
        $GLOBALS['wp_test']['requests'] = array();
        $state = \COHC_Registrar::run(false, 1300);
        self::assertCount(1, $GLOBALS['wp_test']['requests']);
        self::assertSame(2, $state[self::R2D2]['attempts']);
        self::assertSame(1300 + 900, $state[self::R2D2]['next_at']);

        // Monitor back: registered, retry event cleared.
        $this->respond(self::R2D2, 201, '{"id":"sdk-0123456789ab"}');
        $state = \COHC_Registrar::run(false, 2200);
        self::assertSame('registered', $state[self::R2D2]['status']);
        self::assertSame(array(), $GLOBALS['wp_test']['events']);
    }

    public function testRejectedTokenIsNotRetriedInALoop(): void
    {
        $this->respond(self::C3PO, 401, '{"error":"unauthorized"}');
        $this->respond(self::R2D2, 429, '');

        $state = \COHC_Registrar::run(true, 1000);
        self::assertSame(array('rejected', 'HTTP 401'), array($state[self::C3PO]['status'], $state[self::C3PO]['error']));
        self::assertSame('error', $state[self::R2D2]['status'], '429 is retried');
        self::assertSame(1300, $GLOBALS['wp_test']['events'][0]['at']);
    }

    public function testNothingIsSentWithoutCompleteSettings(): void
    {
        update_option(\COHC_Settings::TOKEN_OPTION, '');

        self::assertSame(array(), \COHC_Registrar::run(true, 1000));
        self::assertSame(array(), $GLOBALS['wp_test']['requests']);
    }

    private function respond(string $monitor, int $code, string $body): void
    {
        $GLOBALS['wp_test']['responses'][$monitor . '/monitor/register'] = array('response' => array('code' => $code), 'body' => $body);
    }
}
