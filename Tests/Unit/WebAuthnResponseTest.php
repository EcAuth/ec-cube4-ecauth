<?php

namespace Plugin\EcAuthLogin40\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin40\Service\WebAuthnResponse;
use Symfony\Component\HttpFoundation\Request;

class WebAuthnResponseTest extends TestCase
{
    /**
     * @dataProvider bodyProvider
     */
    public function testEmptyExtensionResultsStayAnObject(string $body, ?string $expected): void
    {
        $response = WebAuthnResponse::fromRequest(new Request([], [], [], [], [], [], $body));

        self::assertSame($expected, $response === null ? null : json_encode($response));
    }

    /**
     * @return array<string, array<int, string|null>>
     */
    public function bodyProvider(): array
    {
        return [
            '空のオブジェクト' => ['{"response":{"id":"x","clientExtensionResults":{}}}', '{"id":"x","clientExtensionResults":{}}'],
            '値がある' => ['{"response":{"clientExtensionResults":{"credProps":{"rk":true}}}}', '{"clientExtensionResults":{"credProps":{"rk":true}}}'],
            '項目がない' => ['{"response":{"id":"x"}}', '{"id":"x"}'],
            'response がない' => ['{}', null],
            'JSON ではない' => ['x', null],
        ];
    }
}
