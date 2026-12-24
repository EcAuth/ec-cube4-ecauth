<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\ClientPurpose;
use Plugin\EcAuthLogin43\Service\FrontClientPolicy;

class FrontClientPolicyTest extends TestCase
{
    private const HEX = '0123456789abcdef0123456789abcdef';
    private const URL = 'https://shop.ec-auth.io';

    /**
     * @dataProvider purposeProvider
     */
    public function testDetectPurpose(?string $expected, ?string $clientId, ?string $tenantName = null): void
    {
        self::assertSame($expected, (new FrontClientPolicy())->detectPurpose($clientId, $tenantName));
    }

    /**
     * @return array<string, array<int, string|null>>
     */
    public function purposeProvider(): array
    {
        return [
            '管理者用' => [ClientPurpose::ADMIN, 'ec-shop-example-com-'.self::HEX],
            'お客様用' => [ClientPurpose::FRONT, 'ec-shop-example-com-front-'.self::HEX],
            '前後の空白は無視する' => [ClientPurpose::FRONT, ' ec-shop-front-'.self::HEX.' '],
            '組織コードの途中の -front- は用途ではない' => [ClientPurpose::ADMIN, 'ec-my-front-shop-'.self::HEX],
            '組織コードが -front で終わる管理者用（組織コードが分かる）' => [ClientPurpose::ADMIN, 'ec-my-front-'.self::HEX, 'my-front'],
            '組織コードが -front で終わるお客様用' => [ClientPurpose::FRONT, 'ec-my-front-front-'.self::HEX, 'my-front'],
            '組織コードが分かるお客様用' => [ClientPurpose::FRONT, 'ec-my-front-'.self::HEX, 'my'],
            '組織コードと合わなければ形で判定する' => [ClientPurpose::FRONT, 'ec-my-front-'.self::HEX, 'other'],
            '手動で作った Client は判定しない' => [null, 'test-client-id'],
            '桁が足りなければ判定しない' => [null, 'ec-shop-front-0123'],
            '空' => [null, ''],
            'null' => [null, null],
        ];
    }

    /**
     * @dataProvider tenantProvider
     *
     * @param array{success: bool, status: int, base_url?: string} $admin
     * @param array{success: bool, status: int, base_url?: string} $front
     */
    public function testCheckTenant(string $expected, array $admin, array $front, string $baseUrl = self::URL): void
    {
        self::assertSame($expected, (new FrontClientPolicy())->checkTenant($admin, $front, $baseUrl));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function tenantProvider(): array
    {
        $ok = ['success' => true, 'status' => 200, 'base_url' => self::URL];
        $other = ['success' => true, 'status' => 200, 'base_url' => 'https://other.ec-auth.io'];
        $missing = ['success' => false, 'status' => 404];
        $down = ['success' => false, 'status' => 0];

        return [
            '同じ接続先' => [FrontClientPolicy::TENANT_MATCH, $ok, $ok],
            '末尾のスラッシュは無視する' => [FrontClientPolicy::TENANT_MATCH, $ok, ['base_url' => self::URL.'/'] + $ok],
            '別の接続先' => [FrontClientPolicy::TENANT_MISMATCH, $ok, $other],
            'URL を手動指定していても解決結果どうしを比べる' => [FrontClientPolicy::TENANT_MATCH, $ok, $ok, 'https://manual.example.com'],
            '管理者用が解決できなければ保存する URL と比べる' => [FrontClientPolicy::TENANT_MISMATCH, $missing, $other],
            '管理者用だけ見つかる' => [FrontClientPolicy::TENANT_NOT_FOUND, $ok, $missing],
            'どちらも見つからない（開発環境）' => [FrontClientPolicy::TENANT_UNVERIFIED, $missing, $missing],
            'お客様用の確認で通信に失敗' => [FrontClientPolicy::TENANT_UNVERIFIED, $ok, $down],
        ];
    }
}
