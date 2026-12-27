<?php

namespace Plugin\EcAuthLogin43\Controller\Front;

use Eccube\Controller\AbstractController;
use Eccube\Entity\Customer;
use Plugin\EcAuthLogin43\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin43\Service\PasskeySetupPrompt;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * パスワードでログインした直後に出す、パスキーの設定の案内。
 *
 * 進める条件は Security/PasskeySetupPromptListener が決め、作成の許可もそこで出す。
 * パスキーの作成そのものは、マイページのパスキー管理と同じ API（CustomerPasskeyController）を使う。
 * /mypage/ の下に置くので、ログインしていないアクセスは本体の access_control が止める。
 */
class CustomerPasskeySetupController extends AbstractController
{
    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var PasskeySetupPrompt
     */
    private $prompt;

    /**
     * @var string
     */
    private $authJsVersion;

    public function __construct(
        CustomerPasskeyService $customerPasskeyService,
        PasskeySetupPrompt $prompt,
        string $ecauth_auth_js_version
    ) {
        $this->customerPasskeyService = $customerPasskeyService;
        $this->prompt = $prompt;
        $this->authJsVersion = $ecauth_auth_js_version;
    }

    /**
     * @Route("/mypage/ecauth/passkey/setup", name="ecauth_customer_passkey_setup", methods={"GET"})
     */
    public function index(Request $request): Response
    {
        // 作成の許可が無い（期限切れ、URL を直接開いた）ときは、案内を出さずに先へ進める
        $User = $this->getUser();
        if (
            !$this->customerPasskeyService->isAvailable()
            || !$User instanceof Customer
            || $this->customerPasskeyService->findGrantedCustomer($request->getSession(), $User) === null
        ) {
            return $this->leave($request);
        }

        return $this->render('EcAuthLogin43/Resource/template/front/mypage_passkey_setup.twig', [
            'ecauth_auth_js_version' => $this->authJsVersion,
        ]);
    }

    /**
     * 「今はしない」。30 日のあいだ、この端末では案内を出さない。
     *
     * @Route("/mypage/ecauth/passkey/setup/later", name="ecauth_customer_passkey_setup_later", methods={"POST"})
     */
    public function later(Request $request): Response
    {
        $this->isTokenValid();

        $response = $this->leave($request);
        $response->headers->setCookie(Cookie::create(
            PasskeySetupPrompt::LATER_COOKIE,
            '1',
            time() + PasskeySetupPrompt::LATER_SECONDS,
            $request->getBasePath().'/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));

        return $response;
    }

    /**
     * パスキーを作り終えた後の「続ける」
     *
     * @Route("/mypage/ecauth/passkey/setup/done", name="ecauth_customer_passkey_setup_done", methods={"GET"})
     */
    public function done(Request $request): Response
    {
        // 作成の成功は案内の画面で伝えた。マイページのパスキー画面を次に開いたときに、もう一度出さない
        $request->getSession()->getFlashBag()->get('ecauth_login43.front.success');

        return $this->leave($request);
    }

    /**
     * ログイン後に本来進むはずだった画面へ進める。
     */
    private function leave(Request $request): Response
    {
        return $this->redirect($this->prompt->takeTarget($request->getSession(), $this->generateUrl('mypage')));
    }
}
