<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\CustomerSyncPolicy;

class CustomerSyncPolicyTest extends TestCase
{
    /**
     * @dataProvider sendProvider
     */
    public function testShouldSend(bool $expected, string $action, bool $active, bool $linked): void
    {
        self::assertSame($expected, CustomerSyncPolicy::shouldSend($action, $active, $linked));
    }

    /**
     * @return array<string, array{bool, string, bool, bool}>
     */
    public function sendProvider(): array
    {
        return [
            '退会した会員' => [true, 'delete', false, true],
            '削除した会員（行が無い）' => [true, 'delete', false, false],
            '退会を取り消した会員は消さない' => [false, 'delete', true, true],
            'メールアドレスの変更' => [true, 'email', true, true],
            '変更の後に退会した' => [false, 'email', false, true],
            '紐付けが解除された' => [false, 'email', true, false],
            '知らない種類' => [false, 'unknown', true, true],
        ];
    }

    public function testRetryDelayGrowsUpToOneDay(): void
    {
        self::assertSame(60, CustomerSyncPolicy::retryDelay(1));
        self::assertSame(240, CustomerSyncPolicy::retryDelay(2));
        self::assertSame(86400, CustomerSyncPolicy::retryDelay(7));
        self::assertSame(86400, CustomerSyncPolicy::retryDelay(1000));
    }
}
