<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\PasskeySetupPrompt;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * パスワードでログインした直後に、パスキーの設定を勧めるかどうか。
 *
 * 勧めるときは、同時にパスキーを作る許可も出す。条件が広がると、勧めていない会員の
 * ログインにまで許可を出すことになるので、判定表をここで固定する。
 */
class PasskeySetupPromptTest extends TestCase
{
    /**
     * @dataProvider cases
     */
    public function testShouldPrompt(bool $expected, bool $passwordVerified, bool $available, bool $supported, bool $linked, bool $postponed): void
    {
        self::assertSame($expected, (new PasskeySetupPrompt())->shouldPrompt($passwordVerified, $available, $supported, $linked, $postponed));
    }

    /**
     * @return array<string, array{bool, bool, bool, bool, bool, bool}>
     */
    public static function cases(): array
    {
        return [
            'パスキーを持たない会員が、対応したブラウザでログインした' => [true, true, true, true, false, false],
            'remember-me の Cookie だけでログインした' => [false, false, true, true, false, false],
            'お客様用の接続設定が済んでいない' => [false, true, false, true, false, false],
            '対応していないブラウザ、購入手続きのログイン、パスキーでのログイン' => [false, true, true, false, false, false],
            'パスキーを作ったことがある' => [false, true, true, true, true, false],
            '「今はしない」を選んでから 30 日が過ぎていない' => [false, true, true, true, false, true],
        ];
    }

    public function testTargetIsUsedOnce(): void
    {
        $prompt = new PasskeySetupPrompt();
        $session = new Session(new MockArraySessionStorage());

        self::assertSame('/mypage/', $prompt->takeTarget($session, '/mypage/'), '覚えていなければ既定の画面');

        $prompt->rememberTarget($session, '/mypage/favorite');
        self::assertSame('/mypage/favorite', $prompt->takeTarget($session, '/mypage/'));
        self::assertSame('/mypage/', $prompt->takeTarget($session, '/mypage/'));
    }

    public function testLaterIsRememberedFor30Days(): void
    {
        self::assertSame(30 * 24 * 60 * 60, PasskeySetupPrompt::LATER_SECONDS);
    }
}
