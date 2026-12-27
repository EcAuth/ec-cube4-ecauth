<?php

namespace Plugin\EcAuthLogin43\Security;

use Eccube\Entity\Customer;
use Plugin\EcAuthLogin43\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin43\Service\PasskeySetupPrompt;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * 会員がパスワードでログインした直後に、パスキーの設定を勧める画面へ進める。
 *
 * パスワードを入れた直後なので、そのログインを本人確認として、パスキーを 1 つ作る許可を
 * 出す（PasskeyCreationGrant。会員を固定、10 分、1 回限り）。許可は案内を出すときにだけ
 * 出す。ログインのたびに出すと、ログイン中の端末を触られただけでパスキーを足される時間が
 * 毎回できてしまう。
 *
 * このイベントは remember-me の Cookie だけでのログインでも発火するので、パスワードを
 * 確かめたログインに絞る（PasswordLogin）。
 *
 * グローバルに登録したリスナーは全ファイアウォールで呼ばれるので、customer で絞る
 * （AdminPasswordLoginListener の docblock を参照）。
 */
class PasskeySetupPromptListener implements EventSubscriberInterface
{
    /** 本体の security.yaml が定義する、店舗の会員向けファイアウォールの名前 */
    public const CUSTOMER_FIREWALL = 'customer';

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

    public function __construct(
        PasskeySetupPrompt $prompt,
        CustomerPasskeyService $customerPasskeyService,
        UrlGeneratorInterface $urlGenerator
    ) {
        $this->prompt = $prompt;
        $this->customerPasskeyService = $customerPasskeyService;
        $this->urlGenerator = $urlGenerator;
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLoginSuccess'];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        $Customer = $event->getUser();
        if ($event->getFirewallName() !== self::CUSTOMER_FIREWALL || !$Customer instanceof Customer || !$request->hasSession()) {
            return;
        }
        $supported = ($request->request->all()[PasskeySetupPrompt::SUPPORT_FIELD] ?? null) === '1';
        if (!$this->prompt->shouldPrompt(
            PasswordLogin::isVerified($event),
            $supported && $this->customerPasskeyService->isAvailable(),
            $supported,
            (string) $Customer->getEcauthSubject() !== '',
            $request->cookies->has(PasskeySetupPrompt::LATER_COOKIE),
        )) {
            return;
        }

        // ログイン後に本来進むはずだった画面は、本体が決めたものをそのまま使う
        $response = $event->getResponse();
        $session = $request->getSession();
        $this->prompt->rememberTarget(
            $session,
            $response instanceof RedirectResponse ? $response->getTargetUrl() : $this->urlGenerator->generate('mypage'),
        );
        $this->customerPasskeyService->grantCreation($session, $Customer);
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('ecauth_customer_passkey_setup')));
    }
}
