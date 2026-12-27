<?php

namespace Plugin\EcAuthLogin40\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin40\Service\BaseUrlValidator;
use Plugin\EcAuthLogin40\Service\ClientPurpose;
use Plugin\EcAuthLogin40\Service\EcAuthApiClient;
use Plugin\EcAuthLogin40\Service\IdTokenVerifier;
use Plugin\EcAuthLogin40\Service\TokenExchangeService;
use Plugin\EcAuthLogin40\Tests\Unit\Support\FakeConnectionSettings;
use Plugin\EcAuthLogin40\Tests\Unit\Support\FakeHttpClient;
use Plugin\EcAuthLogin40\Tests\Unit\Support\FakeJwksProvider;
use Plugin\EcAuthLogin40\Tests\Unit\Support\RsaKeyFixture;
use Plugin\EcAuthLogin40\Tests\Unit\Support\TestPsr17Factory;
use Psr\Log\NullLogger;

/**
 * 別の用途の Client に発行された ID トークンでは、ログインできないことを固定する。
 */
class TokenExchangeServiceTest extends TestCase
{
    /**
     * @var RsaKeyFixture
     */
    private static $key;

    public static function setUpBeforeClass(): void
    {
        self::$key = new RsaKeyFixture();
    }

    /**
     * @dataProvider audienceProvider
     */
    public function testAudienceMustMatchPurpose(string $purpose, string $audience, bool $accepted): void
    {
        $tokens = $this->exchange($purpose, 200, [
            'id_token' => $this->idToken($audience),
            'access_token' => 'at',
        ]);

        self::assertSame($accepted ? ['sub' => 'subject', 'access_token' => 'at'] : null, $tokens);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function audienceProvider(): array
    {
        return [
            '管理者用のトークンを管理者用として' => [ClientPurpose::ADMIN, 'admin-id', true],
            'お客様用のトークンをお客様用として' => [ClientPurpose::FRONT, 'front-id', true],
            'お客様用のトークンを管理者用として' => [ClientPurpose::ADMIN, 'front-id', false],
            '管理者用のトークンをお客様用として' => [ClientPurpose::FRONT, 'admin-id', false],
        ];
    }

    public function testAccessTokenIsOptional(): void
    {
        self::assertSame(
            ['sub' => 'subject', 'access_token' => null],
            $this->exchange(ClientPurpose::ADMIN, 200, ['id_token' => $this->idToken('admin-id')])
        );
    }

    public function testFailedResponsesAreRejected(): void
    {
        self::assertNull($this->exchange(ClientPurpose::ADMIN, 400, ['id_token' => $this->idToken('admin-id')]));
        self::assertNull($this->exchange(ClientPurpose::ADMIN, 200, ['access_token' => 'at']));
        self::assertNull($this->exchange(ClientPurpose::ADMIN, 200, ['id_token' => ['x']]));
    }

    public function testBaseUrlOutsideAllowListIsRejected(): void
    {
        $settings = new FakeConnectionSettings();
        $settings->baseUrl = 'https://evil.example.com';

        self::assertNull($this->exchange(ClientPurpose::ADMIN, 200, ['id_token' => $this->idToken('admin-id')], $settings));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{sub: string, access_token: string|null}|null
     */
    private function exchange(string $purpose, int $status, array $body, ?FakeConnectionSettings $settings = null): ?array
    {
        $settings = $settings ?? new FakeConnectionSettings();
        $factory = new TestPsr17Factory();
        $validator = new BaseUrlValidator('.ec-auth.io');
        $logger = new NullLogger();
        $http = new FakeHttpClient([['status' => $status, 'body' => (string) json_encode($body)]]);

        $service = new TokenExchangeService(
            new EcAuthApiClient($settings, $http, $factory, $factory, $validator, $logger),
            new IdTokenVerifier(new FakeJwksProvider([self::$key->jwk()]), $logger),
            $validator,
            $settings,
            $logger
        );

        return $service->exchange($purpose, 'code', 'https://shop.example.com/cb', 'verifier');
    }

    private function idToken(string $audience): string
    {
        return self::$key->sign([
            'iss' => 'https://shop.ec-auth.io',
            'aud' => $audience,
            'sub' => 'subject',
            'iat' => time(),
            'exp' => time() + 300,
        ]);
    }
}
