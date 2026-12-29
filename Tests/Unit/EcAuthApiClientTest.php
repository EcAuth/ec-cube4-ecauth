<?php

namespace Plugin\EcAuthLogin40\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin40\Service\BaseUrlValidator;
use Plugin\EcAuthLogin40\Service\ClientPurpose;
use Plugin\EcAuthLogin40\Service\EcAuthApiClient;
use Plugin\EcAuthLogin40\Tests\Unit\Support\FakeConnectionSettings;
use Plugin\EcAuthLogin40\Tests\Unit\Support\FakeHttpClient;
use Plugin\EcAuthLogin40\Tests\Unit\Support\TestPsr17Factory;
use Psr\Log\NullLogger;

/**
 * 管理者用とお客様用の Client を取り違えず、EcAuth の API が受け取る形で送ることを固定する。
 */
class EcAuthApiClientTest extends TestCase
{
    private const FRONT = ['client_id' => 'front-id'];
    private const FRONT_WITH_SECRET = ['client_id' => 'front-id', 'client_secret' => 'front-secret'];

    /**
     * @dataProvider customerApiProvider
     *
     * @param array<int, mixed> $arguments
     * @param array<string, mixed> $expectedBody
     */
    public function testCustomerApi(string $method, array $arguments, string $expectedPath, array $expectedBody): void
    {
        $http = new FakeHttpClient([['status' => 200, 'body' => '{"ok":true}']]);

        $result = $this->createClient($http)->{$method}(...$arguments);

        self::assertSame(['status' => 200, 'data' => ['ok' => true]], $result);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://shop.ec-auth.io'.$expectedPath, (string) $request->getUri());
        self::assertEquals($expectedBody, json_decode((string) $request->getBody(), true));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function customerApiProvider(): array
    {
        $response = ['id' => 'cred'];

        return [
            '登録オプション' => [
                'customerRegisterOptions', ['shop.example.com', '12', 'a@example.com', false, '山田'],
                '/v1/b2c/passkey/register/options',
                self::FRONT_WITH_SECRET + ['rp_id' => 'shop.example.com', 'customer_id' => '12', 'email' => 'a@example.com', 'email_verified' => false, 'display_name' => '山田'],
            ],
            '登録の完了' => [
                'customerRegisterVerify', ['sess', $response, 'iPhone'],
                '/v1/b2c/passkey/register/verify',
                self::FRONT_WITH_SECRET + ['session_id' => 'sess', 'response' => $response, 'device_name' => 'iPhone'],
            ],
            '認証オプション（secret は送らない）' => [
                'customerAuthenticateOptions', ['shop.example.com'],
                '/v1/b2c/passkey/authenticate/options',
                self::FRONT + ['rp_id' => 'shop.example.com'],
            ],
            '認証の検証（secret は送らない）' => [
                'customerAuthenticateVerify', ['sess', 'https://shop.example.com/cb', 'st', $response, 'chal'],
                '/v1/b2c/passkey/authenticate/verify',
                self::FRONT + ['session_id' => 'sess', 'redirect_uri' => 'https://shop.example.com/cb', 'state' => 'st', 'code_challenge' => 'chal', 'code_challenge_method' => 'S256', 'response' => $response],
            ],
            '一覧' => ['customerListPasskeys', ['12'], '/v1/b2c/passkey/list', self::FRONT_WITH_SECRET + ['customer_id' => '12']],
            '削除' => ['customerDeletePasskey', ['12', 'cred'], '/v1/b2c/passkey/delete', self::FRONT_WITH_SECRET + ['customer_id' => '12', 'credential_id' => 'cred']],
            'メールアドレスの変更' => ['customerChangeEmail', ['12', 'b@example.com'], '/v1/b2c/users/email', self::FRONT_WITH_SECRET + ['customer_id' => '12', 'email' => 'b@example.com']],
            '退会' => ['customerDelete', ['12'], '/v1/b2c/users/delete', self::FRONT_WITH_SECRET + ['customer_id' => '12']],
        ];
    }

    public function testCustomerApiIsNotCalledWithoutFrontClient(): void
    {
        $http = new FakeHttpClient([]);
        $settings = new FakeConnectionSettings();
        $settings->clientIds['front'] = '';

        $result = $this->createClient($http, $settings)->customerListPasskeys('12');

        self::assertSame(500, $result['status']);
        self::assertSame([], $http->requests);
    }

    public function testAdminApiKeepsUsingAdminClient(): void
    {
        $http = new FakeHttpClient([['status' => 200, 'body' => '{}']]);

        $this->createClient($http)->registerOptions('shop.example.com', 'sub', 'member:1');

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('admin-id', $body['client_id']);
        self::assertSame('admin-secret', $body['client_secret']);
    }

    /**
     * @dataProvider purposeProvider
     */
    public function testExchangeTokenUsesClientOfPurpose(string $purpose): void
    {
        $http = new FakeHttpClient([['status' => 200, 'body' => '{}']]);

        $this->createClient($http)->exchangeToken('code', 'https://shop.example.com/cb', 'verifier', $purpose);

        parse_str((string) $http->requests[0]->getBody(), $body);
        self::assertSame($purpose.'-id', $body['client_id']);
        self::assertSame($purpose.'-secret', $body['client_secret']);
        self::assertSame('verifier', $body['code_verifier']);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function purposeProvider(): array
    {
        return [[ClientPurpose::ADMIN], [ClientPurpose::FRONT]];
    }

    private function createClient(FakeHttpClient $http, ?FakeConnectionSettings $settings = null): EcAuthApiClient
    {
        $factory = new TestPsr17Factory();

        return new EcAuthApiClient(
            $settings ?? new FakeConnectionSettings(),
            $http,
            $factory,
            $factory,
            new BaseUrlValidator('.ec-auth.io'),
            new NullLogger()
        );
    }
}
