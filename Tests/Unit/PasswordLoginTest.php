<?php

namespace Plugin\EcAuthLogin40\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin40\Security\PasswordLogin;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * パスキーの作成を許可してよいログイン（パスワードを確かめたもの）だけを見分けることを固定する。
 */
class PasswordLoginTest extends TestCase
{
    public function testLoginFormIsVerified(): void
    {
        self::assertTrue(PasswordLogin::isVerified($this->token('customer'), 'POST', 'mypage_login'));
    }

    /**
     * 盗まれた自動ログインの Cookie だけでパスキーを足せると、Cookie が切れた後も使われ続ける。
     */
    public function testRememberMeIsNotVerified(): void
    {
        $token = new RememberMeToken($this->user(), 'customer', 'secret');

        self::assertFalse(PasswordLogin::isVerified($token, 'POST', 'mypage_login'));
        self::assertFalse(PasswordLogin::isVerified($token, 'GET', 'mypage'));
    }

    /**
     * パスキーでのログインと会員登録の直後の自動ログインも、フォームと同じ種類のトークンを使う。
     */
    public function testOtherRoutesAreNotVerified(): void
    {
        self::assertFalse(PasswordLogin::isVerified($this->token('customer'), 'GET', 'ecauth_callback'));
        self::assertFalse(PasswordLogin::isVerified($this->token('customer'), 'GET', 'entry_activate'));
        self::assertFalse(PasswordLogin::isVerified($this->token('customer'), 'GET', 'mypage_login'));
        self::assertFalse(PasswordLogin::isVerified($this->token('customer'), 'POST', null));
    }

    public function testAdminFirewallIsNotVerified(): void
    {
        self::assertFalse(PasswordLogin::isVerified($this->token('admin'), 'POST', 'mypage_login'));
    }

    private function token(string $firewall): UsernamePasswordToken
    {
        return new UsernamePasswordToken($this->user(), null, $firewall, ['ROLE_USER']);
    }

    private function user(): UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getRoles')->willReturn(['ROLE_USER']);

        return $user;
    }
}
