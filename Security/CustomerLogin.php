<?php

namespace Plugin\EcAuthLogin40\Security;

use Eccube\Entity\Customer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Event\InteractiveLoginEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * パスキーで確かめた会員をログインさせる。
 *
 * 4.2/4.3 版が使う UserAuthenticatorInterface は Symfony 5.1 からなので、本体のログインフォームと
 * 同じこと（セッション ID の再発行、トークンの保存、InteractiveLoginEvent）を自分で行う。
 *
 * 会員のファイアウォールで処理されるリクエストからだけ呼ぶこと。トークンは、そのリクエストを
 * 処理しているファイアウォールのセッションに保存される。管理者のログインには使えない（#45）。
 */
class CustomerLogin
{
    /** 会員のファイアウォール名（本体の security.yaml） */
    public const FIREWALL = 'customer';

    /**
     * @var TokenStorageInterface
     */
    private $tokenStorage;

    /**
     * @var EventDispatcherInterface
     */
    private $eventDispatcher;

    public function __construct(TokenStorageInterface $tokenStorage, EventDispatcherInterface $eventDispatcher)
    {
        $this->tokenStorage = $tokenStorage;
        $this->eventDispatcher = $eventDispatcher;
    }

    public function login(Request $request, Customer $Customer): void
    {
        // セッション固定化攻撃の対策
        $request->getSession()->migrate(true);

        $token = new UsernamePasswordToken($Customer, null, self::FIREWALL, $Customer->getRoles());
        $this->tokenStorage->setToken($token);

        // 本体の SecurityListener が、このイベントでカートを統合する。引数の順は Symfony 4.3 で
        // 変わったが、4.4 も本体と同じ古い順を受け付ける。
        $this->eventDispatcher->dispatch(SecurityEvents::INTERACTIVE_LOGIN, new InteractiveLoginEvent($request, $token));
    }
}
