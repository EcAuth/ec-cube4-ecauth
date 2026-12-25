<?php

namespace Plugin\EcAuthLogin43\Controller\Front;

use Eccube\Controller\AbstractController;
use Eccube\Entity\Customer;
use Plugin\EcAuthLogin43\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin43\Service\DeviceName;
use Plugin\EcAuthLogin43\Service\PasskeyAuthService;
use Plugin\EcAuthLogin43\Service\WebAuthnResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

/**
 * 会員登録の完了画面でのパスキーの作成。
 *
 * ログインしていないので、対象の会員は、確認メールのリンクを開いたときに出した許可から
 * 決める。この許可でできるのはパスキーの作成だけで、ログインはさせない。
 */
class CustomerEntryPasskeyController extends AbstractController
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
     * @Route("/ecauth/customer/passkey/entry/options", name="ecauth_customer_passkey_entry_options", methods={"POST"})
     */
    public function options(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }
        $Customer = $this->customerPasskeyService->findGrantedCustomer($request->getSession());
        if (!$Customer instanceof Customer) {
            return $this->json(['error' => 'grant_expired'], 403);
        }

        $result = $this->customerPasskeyService->beginRegistration(
            $request->getSession(),
            $Customer,
            $this->passkeyAuthService->getRpId($request),
        );

        return $this->json($result['body'], $result['status']);
    }

    /**
     * @Route("/ecauth/customer/passkey/entry/verify", name="ecauth_customer_passkey_entry_verify", methods={"POST"})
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
        $Customer = $this->customerPasskeyService->findGrantedCustomer($request->getSession());
        if (!$Customer instanceof Customer) {
            return $this->json(['error' => 'grant_expired'], 403);
        }

        $result = $this->customerPasskeyService->verifyRegistration(
            $request->getSession(),
            $Customer,
            $response,
            DeviceName::fromUserAgent($request->headers->get('User-Agent')),
        );

        return $this->json($result['body'], $result['status']);
    }

    private function isAllowed(Request $request): bool
    {
        return $this->customerPasskeyService->isAvailable()
            && $this->isCsrfTokenValid('ecauth_customer_passkey', $request->headers->get('X-CSRF-TOKEN', ''));
    }
}
