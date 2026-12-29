<?php

namespace Plugin\EcAuthLogin40\Security;

use Eccube\Entity\Customer;
use Plugin\EcAuthLogin40\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin40\Service\PasskeySetupPrompt;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\FilterResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\InteractiveLoginEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * パスワードでログインした会員を、パスキーの設定の案内へ進める。
 *
 * パスワードを入れた直後なので、そのログインを本人確認として、パスキーを 1 つ作る許可を
 * 出す（PasskeyCreationGrant。会員を固定、10 分、1 回限り）。許可は案内を出すときにだけ
 * 出す。ログインのたびに出すと、ログイン中の端末を触られただけでパスキーを足される時間が
 * 毎回できてしまう。
 *
 * このイベントは remember-me の Cookie だけでのログインでも発火するので、パスワードを
 * 確かめたログインに絞る（PasswordLogin）。
 *
 * 4.2/4.3 版が使う LoginSuccessEvent は Symfony 5.1 からで、InteractiveLoginEvent からは応答を
 * 変えられない。ログインの成功を覚えておき、本体が作ったリダイレクトの行き先を応答の段階で変える。
 */
class PasskeySetupPromptListener implements EventSubscriberInterface
{
    /**
     * @var PasskeySetupPrompt
     */
    private $prompt;

    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var UrlGeneratorInterface
     */
    private $urlGenerator;

    /**
     * @var Customer|null このリクエストで案内を出す会員
     */
    private $Customer;

    public function __construct(
        PasskeySetupPrompt $prompt,
        CustomerPasskeyService $customerPasskeyService,
        UrlGeneratorInterface $urlGenerator
    ) {
        $this->prompt = $prompt;
        $this->customerPasskeyService = $customerPasskeyService;
        $this->urlGenerator = $urlGenerator;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            SecurityEvents::INTERACTIVE_LOGIN => 'onInteractiveLogin',
            KernelEvents::RESPONSE => 'onKernelResponse',
        ];
    }

    public function onInteractiveLogin(InteractiveLoginEvent $event): void
    {
        $request = $event->getRequest();
        $token = $event->getAuthenticationToken();
        $Customer = $token->getUser();
        if (!$Customer instanceof Customer) {
            return;
        }

        $supported = $request->request->get(PasskeySetupPrompt::SUPPORT_FIELD) === '1';
        if ($this->prompt->shouldPrompt(
            PasswordLogin::isVerified($token, $request->getMethod(), $request->attributes->get('_route')),
            // 使えない環境では、設定の読み取りもしない
            $supported && $this->customerPasskeyService->isAvailable(),
            $supported,
            (string) $Customer->getEcauthSubject() !== '',
            $request->cookies->has(PasskeySetupPrompt::LATER_COOKIE)
        )) {
            $this->Customer = $Customer;
        }
    }

    public function onKernelResponse(FilterResponseEvent $event): void
    {
        $response = $event->getResponse();
        if ($this->Customer === null || !$event->isMasterRequest() || !$response instanceof RedirectResponse) {
            return;
        }

        // 応答を作り直さずに行き先だけを変え、本体が付けた Cookie などを残す
        $session = $event->getRequest()->getSession();
        $this->prompt->rememberTarget($session, $response->getTargetUrl());
        $this->customerPasskeyService->grantCreation($session, $this->Customer);
        $response->setTargetUrl($this->urlGenerator->generate('ecauth_customer_passkey_setup'));
        $this->Customer = null;
    }
}
