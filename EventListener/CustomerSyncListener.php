<?php

namespace Plugin\EcAuthLogin40\EventListener;

use Plugin\EcAuthLogin40\Service\CustomerSyncSender;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\PostResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * 会員の変更を、応答を返した後に EcAuth へ送る。
 */
class CustomerSyncListener implements EventSubscriberInterface
{
    /** 1 回のリクエストで送る件数。残りは次のアクセスで送る */
    private const LIMIT = 5;

    private const CHECK_INTERVAL_SECONDS = 60;
    private const CACHE_KEY = 'ecauth_login40.customer_sync_checked';

    /**
     * @var CustomerChangeListener
     */
    private $customerChangeListener;

    /**
     * @var CustomerSyncSender
     */
    private $sender;

    /**
     * @var CacheItemPoolInterface
     */
    private $cache;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        CustomerChangeListener $customerChangeListener,
        CustomerSyncSender $sender,
        CacheItemPoolInterface $cache,
        LoggerInterface $logger
    ) {
        $this->customerChangeListener = $customerChangeListener;
        $this->sender = $sender;
        $this->cache = $cache;
        $this->logger = $logger;
    }

    public static function getSubscribedEvents(): array
    {
        // 本体の TransactionListener（優先度 0）が確定した後に動かす。確定の前に送ると、
        // 変更が取り消されたときに、有効な会員のパスキーを消してしまう。
        return [KernelEvents::TERMINATE => ['onKernelTerminate', -100]];
    }

    public function onKernelTerminate(PostResponseEvent $event): void
    {
        // 応答は返し終えているので、ここでの失敗を外に出さない。記録は残っていて、次の機会に送る。
        try {
            if ($this->customerChangeListener->hasRecorded() || $this->isTimeToCheck()) {
                $this->sender->send(self::LIMIT);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to process customer changes for EcAuth', ['exception' => $e]);
        }
    }

    /**
     * 送り直すものがあるかは、1 分に 1 回だけ調べる。
     */
    private function isTimeToCheck(): bool
    {
        $item = $this->cache->getItem(self::CACHE_KEY);
        if ($item->isHit()) {
            return false;
        }
        $this->cache->save($item->set(true)->expiresAfter(self::CHECK_INTERVAL_SECONDS));

        return true;
    }
}
