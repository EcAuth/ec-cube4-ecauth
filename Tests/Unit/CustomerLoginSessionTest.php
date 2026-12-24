<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\CustomerLoginSession;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class CustomerLoginSessionTest extends TestCase
{
    /**
     * @var Session
     */
    private $session;

    /**
     * @var CustomerLoginSession
     */
    private $login;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->login = new CustomerLoginSession();
    }

    public function testCeremonyIsTakenOnce(): void
    {
        $this->login->begin($this->session, 'sid', CustomerLoginSession::SCREEN_SHOPPING);

        self::assertSame(['session_id' => 'sid', 'screen' => 'shopping'], $this->login->takeCeremony($this->session));
        self::assertNull($this->login->takeCeremony($this->session));
    }

    public function testCallbackIsTakenOnceWithTheSameState(): void
    {
        $this->login->waitForCallback($this->session, 'state', 'verifier', CustomerLoginSession::SCREEN_MYPAGE);

        $expected = ['state' => 'state', 'code_verifier' => 'verifier', 'screen' => 'mypage'];
        self::assertSame($expected, $this->login->takeCallback($this->session, 'state'));
        self::assertNull($this->login->takeCallback($this->session, 'state'));
    }

    /**
     * 管理者のコールバックが先に届いても、会員のログインの途中経過は消さない。
     */
    public function testOtherStateIsIgnored(): void
    {
        $this->session->set('ecauth_state', 'admin-state');
        self::assertNull($this->login->takeCallback($this->session, 'admin-state'));

        $this->login->waitForCallback($this->session, 'state', 'verifier', CustomerLoginSession::SCREEN_MYPAGE);
        self::assertNull($this->login->takeCallback($this->session, 'admin-state'));
        self::assertNull($this->login->takeCallback($this->session, ''));
        self::assertNotNull($this->login->takeCallback($this->session, 'state'));
    }

    public function testUnknownScreenIsTreatedAsLoginScreen(): void
    {
        self::assertSame('shopping', CustomerLoginSession::normalizeScreen('shopping'));
        self::assertSame('mypage', CustomerLoginSession::normalizeScreen('https://evil.example.com/'));
        self::assertSame('mypage', CustomerLoginSession::normalizeScreen(null));
    }
}
