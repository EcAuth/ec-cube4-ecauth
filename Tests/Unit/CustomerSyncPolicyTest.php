<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\CustomerSyncPolicy;

class CustomerSyncPolicyTest extends TestCase
{
    /**
     * @dataProvider sendProvider
     */
    public function testShouldSend(bool $expected, string $action, bool $active): void
    {
        self::assertSame($expected, CustomerSyncPolicy::shouldSend($action, $active));
    }

    /**
     * @return array<string, array{bool, string, bool}>
     */
    public function sendProvider(): array
    {
        return [
            '退会・削除した会員' => [true, 'delete', false],
            '退会を取り消した会員は消さない' => [false, 'delete', true],
            'メールアドレスの変更' => [true, 'email', true],
            '変更の後に退会した' => [false, 'email', false],
            '知らない種類' => [false, 'unknown', true],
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
