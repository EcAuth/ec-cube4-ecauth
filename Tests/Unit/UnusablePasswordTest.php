<?php

namespace Plugin\EcAuthLogin40\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin40\Service\UnusablePassword;

class UnusablePasswordTest extends TestCase
{
    /**
     * @dataProvider provideRules
     */
    public function testSatisfiesTheRulesOfTheShop(int $min, int $max, ?string $pattern, int $expectedLength): void
    {
        $password = UnusablePassword::generate($min, $max, $pattern);

        self::assertNotNull($password);
        self::assertSame($expectedLength, strlen($password));
        if ($pattern !== null) {
            self::assertMatchesRegularExpression($pattern, $password);
        }
    }

    /**
     * @return array<string, array{int, int, string|null, int}>
     */
    public static function provideRules(): array
    {
        return [
            '文字の条件を足した店舗' => [12, 50, '/\A(?=.*?[a-z])(?=.*?\d)[!-~]+\z/i', 40],
            '4.0 / 4.1 の既定' => [8, 32, null, 32],
            '記号を禁じる' => [8, 20, '/\A[a-z0-9]+\z/i', 20],
            '記号を必須にする' => [8, 50, '/\A(?=.*[A-Z])(?=.*[a-z])(?=.*\d)(?=.*[!-\/:-@\[-`{-~]).+\z/', 40],
            '正規表現でも長さを絞る（短い）' => [12, 50, '/\A[a-z0-9]{12,20}\z/i', 20],
            '正規表現でも長さを絞る（長い）' => [12, 80, '/\A[a-z0-9]{60,80}\z/i', 60],
            '長いものだけ' => [60, 100, null, 60],
        ];
    }

    public function testDifferentEveryTime(): void
    {
        self::assertNotSame(UnusablePassword::generate(12, 50, null), UnusablePassword::generate(12, 50, null));
    }

    public function testReturnsNullWhenTheRuleCannotBeSatisfied(): void
    {
        self::assertNull(UnusablePassword::generate(12, 50, '/\Aあ+\z/u'));
    }
}
