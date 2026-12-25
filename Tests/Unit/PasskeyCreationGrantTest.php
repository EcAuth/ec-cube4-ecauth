<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\PasskeyCreationGrant;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class PasskeyCreationGrantTest extends TestCase
{
    private const NOW = 1000000;

    /**
     * @var Session
     */
    private $session;

    /**
     * @var PasskeyCreationGrant
     */
    private $grant;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->grant = new PasskeyCreationGrant();
    }

    public function testNotGrantedByDefault(): void
    {
        self::assertFalse($this->grant->isGranted($this->session, 1, self::NOW));
    }

    public function testGrantedOnlyToTheSameCustomer(): void
    {
        $this->grant->grant($this->session, 1, self::NOW);

        self::assertTrue($this->grant->isGranted($this->session, 1, self::NOW));
        self::assertFalse($this->grant->isGranted($this->session, 2, self::NOW));
    }

    public function testExpires(): void
    {
        $this->grant->grant($this->session, 1, self::NOW);
        $lifetime = PasskeyCreationGrant::LIFETIME_SECONDS;

        self::assertTrue($this->grant->isGranted($this->session, 1, self::NOW + $lifetime - 1));
        self::assertFalse($this->grant->isGranted($this->session, 1, self::NOW + $lifetime));
    }

    public function testCustomerIdIsAvailableOnlyWhileGranted(): void
    {
        self::assertNull($this->grant->getCustomerId($this->session, self::NOW));

        $this->grant->grant($this->session, 7, self::NOW);
        self::assertSame(7, $this->grant->getCustomerId($this->session, self::NOW));
        self::assertNull($this->grant->getCustomerId($this->session, self::NOW + PasskeyCreationGrant::LIFETIME_SECONDS));

        $this->grant->revoke($this->session);
        self::assertNull($this->grant->getCustomerId($this->session, self::NOW));
    }

    public function testRevokedAfterUse(): void
    {
        $this->grant->grant($this->session, 1, self::NOW);
        $this->grant->revoke($this->session);

        self::assertFalse($this->grant->isGranted($this->session, 1, self::NOW));
    }
}
