<?php

namespace Plugin\EcAuthLogin43\Controller;

use Eccube\Controller\AbstractController;
use Plugin\EcAuthLogin43\Security\CustomerPasskeyAuthenticator;
use Plugin\EcAuthLogin43\Service\CustomerLoginSession;
use Plugin\EcAuthLogin43\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin43\Service\PasskeyAuthService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authentication\UserAuthenticatorInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

class EcAuthCallbackController extends AbstractController
{
    use TargetPathTrait;

    /** 会員のファイアウォール名（本体の security.yaml） */
    private const CUSTOMER_FIREWALL = 'customer';

    /**
     * @var PasskeyAuthService
     */
    private $passkeyAuthService;

    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var CustomerLoginSession
     */
    private $customerLoginSession;

    /**
     * @var CustomerPasskeyAuthenticator
     */
    private $customerPasskeyAuthenticator;

    /**
     * @var UserAuthenticatorInterface
     */
    private $userAuthenticator;

    public function __construct(
        PasskeyAuthService $passkeyAuthService,
        CustomerPasskeyService $customerPasskeyService,
        CustomerLoginSession $customerLoginSession,
        CustomerPasskeyAuthenticator $customerPasskeyAuthenticator,
        UserAuthenticatorInterface $userAuthenticator
    ) {
        $this->passkeyAuthService = $passkeyAuthService;
        $this->customerPasskeyService = $customerPasskeyService;
        $this->customerLoginSession = $customerLoginSession;
        $this->customerPasskeyAuthenticator = $customerPasskeyAuthenticator;
        $this->userAuthenticator = $userAuthenticator;
    }

    /**
     * EcAuth 認証コールバック（認証不要）
     *
     * 管理者と会員で共通の URL。state が会員のログインで保存した値と一致すれば会員として、
     * 管理者のログインで保存した値と一致すれば管理者として扱う。
     *
     * @Route("/ecauth/callback", name="ecauth_callback", methods={"GET"})
     */
    public function callback(Request $request)
    {
        $session = $request->getSession();
        $customerLogin = $this->customerLoginSession->takeCallback($session, (string) $request->query->get('state'));
        if ($customerLogin !== null) {
            return $this->completeCustomerLogin($request, $customerLogin);
        }
        $adminState = (string) $session->get('ecauth_state');
        $isAdminCallback = $adminState !== '' && hash_equals($adminState, (string) $request->query->get('state'));
        if (!$isAdminCallback && $this->customerPasskeyService->isAvailable()) {
            // 会員が期限切れや再読み込みでここに来たときに、管理画面の URL へ案内しない。
            // 管理者の処理に渡すと state が消費され、同じブラウザで進行中の管理者のログインも失敗する。
            return $this->redirectToCustomerLogin($session, CustomerLoginSession::SCREEN_MYPAGE);
        }

        // エラーレスポンスの場合
        $error = $request->query->get('error');
        if ($error !== null) {
            $this->addError('ecauth_login43.admin.callback.error', 'admin');
            log_warning('EcAuth callback error', [
                'error' => $error,
                'error_description' => $request->query->get('error_description'),
            ]);

            return $this->redirectToRoute('admin_login');
        }

        $code = $request->query->get('code');
        $state = $request->query->get('state');

        if ($code === null || $state === null) {
            $this->addError('ecauth_login43.admin.callback.error', 'admin');

            return $this->redirectToRoute('admin_login');
        }

        $redirectUri = $this->generateUrl('ecauth_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $Member = $this->passkeyAuthService->handleCallback($code, $state, $session, $redirectUri);

        if ($Member === null) {
            $this->addError('ecauth_login43.admin.callback.user_not_found', 'admin');

            return $this->redirectToRoute('admin_login');
        }

        return $this->redirectToRoute('admin_homepage');
    }

    /**
     * @param array{state: string, code_verifier: string, screen: string} $login
     */
    private function completeCustomerLogin(Request $request, array $login): Response
    {
        $session = $request->getSession();
        $code = (string) $request->query->get('code');
        $Customer = $code === '' ? null : $this->customerPasskeyService->resolveCustomer(
            $code,
            $this->generateUrl('ecauth_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
            $login['code_verifier'],
        );
        if ($Customer === null) {
            return $this->redirectToCustomerLogin($session, $login['screen']);
        }

        // このリクエストは会員のファイアウォールで処理されているので、本体のログインと同じ
        // 処理（セッション ID の再発行、カートの統合など）がすべて動く。
        $response = $this->userAuthenticator->authenticateUser($Customer, $this->customerPasskeyAuthenticator, $request);

        return $response ?? $this->redirect($this->resolveCustomerTarget($session, $login['screen']));
    }

    /**
     * ログイン後の戻り先。本体のログインフォームと同じ順に決めるが、URL はブラウザから受け取らない。
     */
    private function resolveCustomerTarget(SessionInterface $session, string $screen): string
    {
        if ($screen === CustomerLoginSession::SCREEN_SHOPPING) {
            return $this->generateUrl('shopping');
        }

        // お気に入りの追加などで本体が保存した戻り先
        $flash = $session->getFlashBag()->get('eccube.login.target.path');
        // ログインが必要な画面を開いたときに Symfony が保存した戻り先
        $target = end($flash) ?: $this->getTargetPath($session, self::CUSTOMER_FIREWALL);
        $this->removeTargetPath($session, self::CUSTOMER_FIREWALL);

        return $target ?: $this->generateUrl('homepage');
    }

    private function redirectToCustomerLogin(SessionInterface $session, string $screen): Response
    {
        $session->getFlashBag()->set('ecauth_login43.front.error', 'ecauth_login43.front.login.error');

        return $this->redirectToRoute($screen === CustomerLoginSession::SCREEN_SHOPPING ? 'shopping_login' : 'mypage_login');
    }
}
