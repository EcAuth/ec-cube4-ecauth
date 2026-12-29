<?php

namespace Plugin\EcAuthLogin40\EventListener;

use Eccube\Entity\Customer;
use Plugin\EcAuthLogin40\Service\PasskeyRateLimiter;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * 会員のパスキーの操作の回数を制限する。上限は services.yaml の ecauth_login40.rate_limit.*。
 *
 * EcAuth からは全員が店舗のサーバーの IP に見えるので、お客様の IP ごとの制限はここで行う。
 */
class PasskeyRateLimitListener implements EventSubscriberInterface
{
    /**
     * @var PasskeyRateLimiter
     */
    private $limiter;

    /**
     * @var TokenStorageInterface
     */
    private $tokenStorage;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var array<string, array{limit: int, interval: int}> ルート名 => 上限と秒数
     */
    private $limits;

    /**
     * @param array<string, array{limit: int, interval: int}> $limits
     */
    public function __construct(
        PasskeyRateLimiter $limiter,
        TokenStorageInterface $tokenStorage,
        LoggerInterface $logger,
        array $limits
    ) {
        $this->limiter = $limiter;
        $this->tokenStorage = $tokenStorage;
        $this->logger = $logger;
        $this->limits = $limits;
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // ファイアウォール（優先度 8）の後。ログイン中の会員が決まってから数える。
        return [KernelEvents::REQUEST => ['onKernelRequest', 4]];
    }

    public function onKernelRequest(GetResponseEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMasterRequest() || !is_string($route) || !isset($this->limits[$route])) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        $User = $token === null ? null : $token->getUser();
        $who = $User instanceof Customer ? 'customer:'.$User->getId() : 'ip:'.$request->getClientIp();
        $limit = $this->limits[$route];
        $wait = $this->limiter->consume($route.'|'.$who, (int) $limit['limit'], (int) $limit['interval'], time());
        if ($wait > 0) {
            $this->logger->warning('Too many passkey requests', ['route' => $route]);
            $event->setResponse(new JsonResponse(['error' => 'too_many_requests'], 429, ['Retry-After' => $wait]));
        }
    }
}
