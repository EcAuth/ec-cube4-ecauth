<?php

namespace Plugin\EcAuthLogin43;

use Eccube\Event\TemplateEvent;
use Plugin\EcAuthLogin43\Controller\Front\CustomerEntryPasskeyController;
use Plugin\EcAuthLogin43\Service\AdminPasswordLoginPolicy;
use Plugin\EcAuthLogin43\Service\CustomerLoginSession;
use Plugin\EcAuthLogin43\Service\CustomerPasskeyService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class EcAuthLoginEvent implements EventSubscriberInterface
{
    /**
     * @var string
     */
    private $authJsVersion;

    /**
     * @var AdminPasswordLoginPolicy
     */
    private $adminPasswordLoginPolicy;

    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var RequestStack
     */
    private $requestStack;

    /**
     * @var TokenStorageInterface
     */
    private $tokenStorage;

    public function __construct(
        string $ecauth_auth_js_version,
        AdminPasswordLoginPolicy $adminPasswordLoginPolicy,
        CustomerPasskeyService $customerPasskeyService,
        RequestStack $requestStack,
        TokenStorageInterface $tokenStorage
    ) {
        $this->authJsVersion = $ecauth_auth_js_version;
        $this->adminPasswordLoginPolicy = $adminPasswordLoginPolicy;
        $this->customerPasskeyService = $customerPasskeyService;
        $this->requestStack = $requestStack;
        $this->tokenStorage = $tokenStorage;
    }

    /**
     * @return array
     */
    public static function getSubscribedEvents()
    {
        return [
            '@admin/login.twig' => 'onAdminLoginTwig',
            'Mypage/login.twig' => 'onMypageLoginTwig',
            'Shopping/login.twig' => 'onShoppingLoginTwig',
            'Mypage/navi.twig' => 'onMypageNaviTwig',
            'Entry/activate.twig' => 'onEntryActivateTwig',
        ];
    }

    public function onAdminLoginTwig(TemplateEvent $event)
    {
        $event->setParameter('ecauth_auth_js_version', $this->authJsVersion);
        // パスワード認証を無効化しているときは、ログインフォームの入力欄を隠して
        // パスキーへ誘導する。あくまで案内であって、実際に認証を拒否するのは
        // Security/AdminPasswordLoginListener（フォームを経由しない POST も塞ぐ）。
        $event->setParameter('ecauth_password_login_disabled', $this->adminPasswordLoginPolicy->isDisabled());
        // login_frame.twig は plugin_snippets を描画しないため、
        // addSnippet() ではなく setSource() でテンプレートソースに直接変更する。
        // login.twig は {% block javascript %} を定義していないので、追加する。
        $source = $event->getSource();
        $source .= '{% block javascript %}{% include "@EcAuthLogin43/admin/login_passkey.twig" %}{% endblock %}';
        $event->setSource($source);
    }

    public function onMypageLoginTwig(TemplateEvent $event)
    {
        $this->addCustomerLoginSnippet($event, CustomerLoginSession::SCREEN_MYPAGE);
    }

    public function onShoppingLoginTwig(TemplateEvent $event)
    {
        $this->addCustomerLoginSnippet($event, CustomerLoginSession::SCREEN_SHOPPING);
    }

    /**
     * マイページのナビに「パスキー」を足す。店舗がテンプレートを変えていても動くよう、
     * 退会の項目が見つからなければ一覧の最後に置く。
     */
    public function onMypageNaviTwig(TemplateEvent $event)
    {
        if (!$this->customerPasskeyService->isAvailable()) {
            return;
        }
        $source = $event->getSource();
        $item = '{% include "@EcAuthLogin43/front/mypage_navi_item.twig" %}';
        $withdraw = strpos($source, "url('mypage_withdraw')");
        $position = $withdraw === false ? false : strrpos(substr($source, 0, $withdraw), '<li');
        if ($position === false) {
            $position = strrpos($source, '</ul>');
        }
        if ($position !== false) {
            $event->setSource(substr($source, 0, $position).$item.substr($source, $position));
        }
    }

    /**
     * 会員登録の完了画面に「パスキーを作成」を足す。確認メールのリンクを開いて本会員に
     * なったときだけ、作成の許可がある（EventListener/CustomerEntryListener）。
     */
    public function onEntryActivateTwig(TemplateEvent $event)
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || !$this->customerPasskeyService->isAvailable()) {
            return;
        }
        $token = $this->tokenStorage->getToken();
        $User = $token === null ? null : $token->getUser();
        $Customer = $this->customerPasskeyService->findGrantedCustomer($request->getSession(), $User instanceof UserInterface ? $User : null);
        if ($Customer === null) {
            return;
        }
        $event->setParameter('ecauth_entry_csrf_token_id', CustomerEntryPasskeyController::csrfTokenId($Customer));
        $event->setParameter('ecauth_auth_js_version', $this->authJsVersion);
        $event->addSnippet('@EcAuthLogin43/front/entry_activate_passkey.twig');
    }

    /**
     * ボタンはページの末尾に置き、JavaScript でログインフォームの中へ移す。
     * 店舗が変えたログイン画面のテンプレートを書き換えずに済ませるため。
     */
    private function addCustomerLoginSnippet(TemplateEvent $event, string $screen): void
    {
        if (!$this->customerPasskeyService->isAvailable()) {
            return;
        }
        $event->setParameter('ecauth_auth_js_version', $this->authJsVersion);
        $event->setParameter('ecauth_login_screen', $screen);
        $event->addSnippet('@EcAuthLogin43/front/login_passkey.twig');
    }
}
