<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Security\PasswordLogin;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * パスワードを確かめたログインだけを、本人確認とみなす。
 *
 * ここが緩むと、remember-me の Cookie を持つだけの人が、会員にパスキーを足せる。
 */
class PasswordLoginTest extends TestCase
{
    public function testPasswordLoginIsVerified(): void
    {
        $credentials = new PasswordCredentials('password');
        $credentials->markResolved();

        self::assertTrue(PasswordLogin::isVerified($this->event(new Passport(new UserBadge('customer'), $credentials))));
    }

    public function testRememberMeLoginIsNotVerified(): void
    {
        // RememberMeAuthenticator が作る形
        self::assertFalse(PasswordLogin::isVerified($this->event(new SelfValidatingPassport(new UserBadge('customer')))));
        self::assertFalse(PasswordLogin::isVerified($this->event(
            new SelfValidatingPassport(new UserBadge('customer'), [new RememberMeBadge()]),
        )));
    }

    public function testUncheckedPasswordIsNotVerified(): void
    {
        self::assertFalse(PasswordLogin::isVerified($this->event(
            new Passport(new UserBadge('customer'), new PasswordCredentials('password')),
        )));
    }

    private function event(Passport $passport): LoginSuccessEvent
    {
        return new LoginSuccessEvent(
            $this->createMock(AuthenticatorInterface::class),
            $passport,
            $this->createMock(TokenInterface::class),
            new Request(),
            null,
            'customer',
        );
    }
}
