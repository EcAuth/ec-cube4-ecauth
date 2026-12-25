<?php

namespace Plugin\EcAuthLogin43\Controller\Front;

use Eccube\Controller\AbstractController;
use Plugin\EcAuthLogin43\Service\CustomerLoginSession;
use Plugin\EcAuthLogin43\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin43\Service\PasskeyAuthService;
use Plugin\EcAuthLogin43\Service\WebAuthnResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * 会員のパスキーログイン（ログイン前に呼ばれる）。
 */
class CustomerPasskeyLoginController extends AbstractController
{
    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var PasskeyAuthService
     */
    private $passkeyAuthService;

    public function __construct(
        CustomerPasskeyService $customerPasskeyService,
        PasskeyAuthService $passkeyAuthService
    ) {
        $this->customerPasskeyService = $customerPasskeyService;
        $this->passkeyAuthService = $passkeyAuthService;
    }

    /**
     * @Route("/ecauth/customer/passkey/login/options", name="ecauth_customer_passkey_login_options", methods={"POST"})
     */
    public function options(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }

        $result = $this->customerPasskeyService->beginLogin(
            $request->getSession(),
            $this->passkeyAuthService->getRpId($request),
            CustomerLoginSession::normalizeScreen($request->query->get('screen')),
        );

        return $this->json($result['body'], $result['status']);
    }

    /**
     * @Route("/ecauth/customer/passkey/login/verify", name="ecauth_customer_passkey_login_verify", methods={"POST"})
     */
    public function verify(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }
        $response = WebAuthnResponse::fromRequest($request);
        if ($response === null) {
            return $this->json(['error' => 'invalid_request'], 400);
        }

        $result = $this->customerPasskeyService->verifyLogin(
            $request->getSession(),
            $response,
            $this->generateUrl('ecauth_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
        );

        return $this->json($result['body'], $result['status']);
    }

    private function isAllowed(Request $request): bool
    {
        return $this->customerPasskeyService->isAvailable()
            && $this->isCsrfTokenValid('ecauth_customer_passkey', $request->headers->get('X-CSRF-TOKEN', ''));
    }
}
