<?php

namespace Plugin\EcAuthLogin40\Controller\Front;

use Eccube\Controller\AbstractController;
use Eccube\Entity\Customer;
use Plugin\EcAuthLogin40\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin40\Service\DeviceName;
use Plugin\EcAuthLogin40\Service\PasskeyAuthService;
use Plugin\EcAuthLogin40\Service\WebAuthnResponse;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\Template;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Encoder\UserPasswordEncoderInterface;

/**
 * マイページのパスキー管理。
 *
 * /mypage/ の下に置くので、ログインしていないアクセスは本体の access_control が止める。
 */
class CustomerPasskeyController extends AbstractController
{
    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var PasskeyAuthService
     */
    private $passkeyAuthService;

    /**
     * @var UserPasswordEncoderInterface
     */
    private $passwordEncoder;

    /**
     * @var string
     */
    private $authJsVersion;

    /**
     * @var string
     */
    private $eccubeTimezone;

    public function __construct(
        CustomerPasskeyService $customerPasskeyService,
        PasskeyAuthService $passkeyAuthService,
        UserPasswordEncoderInterface $passwordEncoder,
        string $ecauth_auth_js_version,
        string $eccubeTimezone
    ) {
        $this->customerPasskeyService = $customerPasskeyService;
        $this->passkeyAuthService = $passkeyAuthService;
        $this->passwordEncoder = $passwordEncoder;
        $this->authJsVersion = $ecauth_auth_js_version;
        $this->eccubeTimezone = $eccubeTimezone;
    }

    /**
     * @Route("/mypage/ecauth/passkey", name="ecauth_customer_passkey", methods={"GET"})
     * @Template("EcAuthLogin40/Resource/template/front/mypage_passkey.twig")
     *
     * @return array<string, mixed>
     */
    public function index(): array
    {
        $this->denyUnlessAvailable();

        return [
            'passkeys' => $this->customerPasskeyService->listPasskeys($this->getCustomer()),
            'ecauth_auth_js_version' => $this->authJsVersion,
            'eccube_timezone' => $this->eccubeTimezone,
        ];
    }

    /**
     * @Route("/mypage/ecauth/passkey/{credentialId}/delete", name="ecauth_customer_passkey_delete", methods={"POST"})
     */
    public function delete(string $credentialId): Response
    {
        $this->denyUnlessAvailable();
        $this->isTokenValid();

        $deleted = $this->customerPasskeyService->deletePasskey($this->getCustomer(), $credentialId);
        $this->addFlash(
            $deleted ? 'ecauth_login40.front.success' : 'ecauth_login40.front.error',
            $deleted ? 'ecauth_login40.front.mypage.delete.success' : 'ecauth_login40.front.mypage.delete.error'
        );

        return $this->redirectToRoute('ecauth_customer_passkey');
    }

    /**
     * パスワードの再入力による本人確認
     *
     * @Route("/mypage/ecauth/passkey/verify-password", name="ecauth_customer_passkey_verify_password", methods={"POST"})
     */
    public function verifyPassword(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }
        $data = json_decode((string) $request->getContent(), true);
        $password = is_array($data) ? ($data['password'] ?? null) : null;
        $Customer = $this->getCustomer();
        if (!is_string($password) || $password === '' || !$this->passwordEncoder->isPasswordValid($Customer, $password)) {
            return $this->json(['error' => 'invalid_password'], 403);
        }
        $this->customerPasskeyService->grantCreation($request->getSession(), $Customer);

        return $this->json(['success' => true]);
    }

    /**
     * 登録済みのパスキーによる本人確認
     *
     * @Route("/mypage/ecauth/passkey/reauth/options", name="ecauth_customer_passkey_reauth_options", methods={"POST"})
     */
    public function reauthOptions(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }

        return $this->respond($this->customerPasskeyService->beginReauthentication(
            $request->getSession(),
            $this->passkeyAuthService->getRpId($request)
        ));
    }

    /**
     * @Route("/mypage/ecauth/passkey/reauth/verify", name="ecauth_customer_passkey_reauth_verify", methods={"POST"})
     */
    public function reauthVerify(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }
        $response = WebAuthnResponse::fromRequest($request);
        if ($response === null) {
            return $this->json(['error' => 'invalid_request'], 400);
        }

        return $this->respond($this->customerPasskeyService->verifyReauthentication(
            $request->getSession(),
            $this->getCustomer(),
            $response,
            $this->generateUrl('ecauth_callback', [], UrlGeneratorInterface::ABSOLUTE_URL)
        ));
    }

    /**
     * @Route("/mypage/ecauth/passkey/register/options", name="ecauth_customer_passkey_register_options", methods={"POST"})
     */
    public function registerOptions(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }

        return $this->respond($this->customerPasskeyService->beginRegistration(
            $request->getSession(),
            $this->getCustomer(),
            $this->passkeyAuthService->getRpId($request)
        ));
    }

    /**
     * @Route("/mypage/ecauth/passkey/register/verify", name="ecauth_customer_passkey_register_verify", methods={"POST"})
     */
    public function registerVerify(Request $request): JsonResponse
    {
        if (!$this->isAllowed($request)) {
            return $this->json(['error' => 'forbidden'], 403);
        }
        $response = WebAuthnResponse::fromRequest($request);
        if ($response === null) {
            return $this->json(['error' => 'invalid_request'], 400);
        }

        $result = $this->customerPasskeyService->verifyRegistration(
            $request->getSession(),
            $this->getCustomer(),
            $response,
            DeviceName::fromUserAgent($request->headers->get('User-Agent'))
        );
        if ($result['status'] === 200) {
            $this->addFlash('ecauth_login40.front.success', 'ecauth_login40.front.mypage.add.success');
        }

        return $this->respond($result);
    }

    /**
     * @param array{status: int, body: array<string, mixed>} $result
     */
    private function respond(array $result): JsonResponse
    {
        return $this->json($result['body'], $result['status']);
    }

    private function denyUnlessAvailable(): void
    {
        if (!$this->customerPasskeyService->isAvailable()) {
            throw $this->createNotFoundException();
        }
    }

    private function isAllowed(Request $request): bool
    {
        return $this->customerPasskeyService->isAvailable()
            && $this->isCsrfTokenValid('ecauth_customer_passkey', $request->headers->get('X-CSRF-TOKEN', ''));
    }

    private function getCustomer(): Customer
    {
        $Customer = $this->getUser();
        if (!$Customer instanceof Customer) {
            throw $this->createAccessDeniedException();
        }

        return $Customer;
    }
}
