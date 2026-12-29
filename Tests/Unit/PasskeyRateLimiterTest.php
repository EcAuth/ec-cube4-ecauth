<?php

namespace Plugin\EcAuthLogin40\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugin\EcAuthLogin40\Service\PasskeyRateLimiter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class PasskeyRateLimiterTest extends TestCase
{
    public function testRejectsAfterLimitUntilIntervalPasses(): void
    {
        $limiter = new PasskeyRateLimiter(new ArrayAdapter());
        $now = time();

        self::assertSame(0, $limiter->consume('login|ip:::1', 2, 60, $now));
        self::assertSame(0, $limiter->consume('login|ip:::1', 2, 60, $now + 10));
        self::assertSame(40, $limiter->consume('login|ip:::1', 2, 60, $now + 20));
        // 拒否した操作は数えないので、待てば必ず使える
        self::assertSame(1, $limiter->consume('login|ip:::1', 2, 60, $now + 59));
        self::assertSame(0, $limiter->consume('login|ip:::1', 2, 60, $now + 60));
    }

    public function testCountsSeparatelyForEachKey(): void
    {
        $limiter = new PasskeyRateLimiter(new ArrayAdapter());
        $now = time();

        self::assertSame(0, $limiter->consume('verify|customer:1', 1, 60, $now));
        self::assertGreaterThan(0, $limiter->consume('verify|customer:1', 1, 60, $now));
        self::assertSame(0, $limiter->consume('verify|customer:2', 1, 60, $now));
        self::assertSame(0, $limiter->consume('login|customer:1', 1, 60, $now));
    }
}
