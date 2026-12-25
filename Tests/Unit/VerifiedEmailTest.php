<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin43\Service\VerifiedEmail;

class VerifiedEmailTest extends TestCase
{
    public function testMatchesOnlyTheRecordedAddress(): void
    {
        $hash = VerifiedEmail::hash('a@example.com');

        self::assertSame(64, strlen($hash));
        self::assertTrue(VerifiedEmail::matches($hash, 'a@example.com'));
        self::assertFalse(VerifiedEmail::matches($hash, 'b@example.com'));
    }

    public function testCustomerWithoutRecordIsUnverified(): void
    {
        self::assertFalse(VerifiedEmail::matches(null, 'a@example.com'));
        self::assertFalse(VerifiedEmail::matches('', 'a@example.com'));
    }
}
