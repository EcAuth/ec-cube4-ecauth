<?php

namespace Plugin\EcAuthLogin40\Service;

use Psr\Cache\CacheItemPoolInterface;

/**
 * 操作の回数の制限。
 *
 * 4.2/4.3 版が使う本体のレート制限（eccube.rate_limiter）が 4.0/4.1 には無いので、
 * cache.app に回数を数える。最初の操作から決まった時間が過ぎると数え直す。
 *
 * 読んでから書くまでの間はロックしないので、同時に送られた分だけ上限を少し超えることがある。
 * 会員ごとの制限は、PHP の標準のセッションが同じ会員のリクエストを 1 件ずつにするので超えない。
 */
class PasskeyRateLimiter
{
    /**
     * @var CacheItemPoolInterface
     */
    private $cache;

    public function __construct(CacheItemPoolInterface $cache)
    {
        $this->cache = $cache;
    }

    /**
     * 1 回分を数える。
     *
     * @param string $key 操作と、IP アドレスか会員の組み合わせ
     * @param int $interval 数え直すまでの秒数
     *
     * @return int 上限の中なら 0、超えたら次に操作できるまでの秒数
     */
    public function consume(string $key, int $limit, int $interval, int $now): int
    {
        // IP アドレスの「:」は、キャッシュのキーに使えない
        $item = $this->cache->getItem('ecauth_login40.rate_limit.'.hash('sha256', $key));
        $window = $item->isHit() ? $item->get() : null;
        if (!is_array($window) || $now >= $window['until']) {
            $window = ['count' => 0, 'until' => $now + $interval];
        }
        if ($window['count'] >= $limit) {
            return $window['until'] - $now;
        }

        ++$window['count'];
        $this->cache->save($item->set($window)->expiresAfter($window['until'] - $now));

        return 0;
    }
}
