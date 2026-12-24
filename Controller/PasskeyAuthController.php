<?php

namespace Plugin\EcAuthLogin43\Controller;

use Eccube\Controller\AbstractController;
use Plugin\EcAuthLogin43\Service\B2BExternalId;
use Plugin\EcAuthLogin43\Service\DeviceName;
use Plugin\EcAuthLogin43\Service\EcAuthApiClient;
use Plugin\EcAuthLogin43\Service\PasskeyAuthService;
use Plugin\EcAuthLogin43\Service\WebAuthnResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class PasskeyAuthController extends AbstractController
{
    /**
     * @var EcAuthApiClient
     */
    private $apiClient;

    /**
     * @var PasskeyAuthService
     */
    private $passkeyAuthService;

    public function __construct(
        EcAuthApiClient $apiClient,
        PasskeyAuthService $passkeyAuthService
    ) {
        $this->apiClient = $apiClient;
        $this->passkeyAuthService = $passkeyAuthService;
    }

    /**
     * パスキー認証オプション取得（認証不要）
     *
     * @Route("/ecauth/passkey/authenticate/options", name="ecauth_passkey_authenticate_options", methods={"POST"})
     */
    public function authenticateOptions(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ecauth_passkey', $request->headers->get('X-CSRF-TOKEN', ''))) {
            return $this->json(['error' => 'Invalid CSRF token'], 403);
        }

        $rpId = $this->passkeyAuthService->getRpId($request);
        $result = $this->apiClient->authenticateOptions($rpId);

        if ($result['status'] !== 200) {
            return $this->json(['error' => 'Failed to get authentication options'], $result['status']);
        }

        // session_id をサーバーサイドセッションに保存
        $data = $result['data'];
        $sessionId = $data['session_id'] ?? null;
        if ($sessionId === null) {
            return $this->json(['error' => 'Invalid API response: missing session_id'], 502);
        }
        $session = $request->getSession();
        $session->set('ecauth_passkey_session_id', $sessionId);

        // EcAuth API は { session_id, options: {...} } を返すので、options をフラット化して返す
        $options = $data['options'] ?? [];

        return $this->json($options);
    }

    /**
     * パスキー認証検証（認証不要）
     *
     * @Route("/ecauth/passkey/authenticate/verify", name="ecauth_passkey_authenticate_verify", methods={"POST"})
     */
    public function authenticateVerify(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ecauth_passkey', $request->headers->get('X-CSRF-TOKEN', ''))) {
            return $this->json(['error' => 'Invalid CSRF token'], 403);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['response']) || !is_array($data['response'])) {
            return $this->json(['error' => 'Invalid request body'], 400);
        }

        $data['response'] = WebAuthnResponse::restoreEmptyObjects($data['response']);

        $session = $request->getSession();
        $sessionId = $session->get('ecauth_passkey_session_id');
        $session->remove('ecauth_passkey_session_id');

        if ($sessionId === null) {
            return $this->json(['error' => 'Session expired'], 400);
        }

        // state 生成・セッション保存
        $state = bin2hex(random_bytes(32));
        $session->set('ecauth_state', $state);

        // PKCE (RFC 7636) の code_verifier を生成してセッションに保存し、
        // code_challenge のみを EcAuth に送る。verifier はブラウザを一度も経由せず、
        // コールバック時に PHP 側でトークン交換に使う。
        $codeVerifier = $this->passkeyAuthService->generateCodeVerifier();
        $session->set('ecauth_code_verifier', $codeVerifier);

        $redirectUri = $this->generateUrl('ecauth_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $result = $this->apiClient->authenticateVerify(
            $sessionId,
            $redirectUri,
            $state,
            $data['response'],
            $this->passkeyAuthService->generateCodeChallenge($codeVerifier),
        );

        if ($result['status'] !== 200) {
            // 失敗した verifier を残すと、次回認証時に新しい challenge と食い違って
            // トークン交換が invalid_grant になる。state と揃えて必ず破棄する。
            $session->remove('ecauth_state');
            $session->remove('ecauth_code_verifier');

            return $this->json(['error' => 'Authentication failed'], $result['status']);
        }

        // パスキー一覧画面で「使用中」強調表示するため、認証に使用した
        // credential_id (WebAuthn assertion の id は Base64Url 文字列で、
        // EcAuth の list API が返す credential_id と同一形式) をセッションに
        // 保存する。コールバック後も PasskeyAuthService::handleCallback の
        // session->migrate(true) でデータは引き継がれる。
        $credentialId = $data['response']['id'] ?? null;
        if (is_string($credentialId) && $credentialId !== '') {
            $session->set('ecauth_current_credential_id', $credentialId);
        }

        return $this->json($result['data']);
    }

    /**
     * パスキー登録オプション取得（管理者ログイン必須）
     *
     * @Route("/%eccube_admin_route%/ecauth/passkey/register/options", name="ecauth_passkey_register_options", methods={"POST"})
     */
    public function registerOptions(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ecauth_passkey', $request->headers->get('X-CSRF-TOKEN', ''))) {
            return $this->json(['error' => 'Invalid CSRF token'], 403);
        }

        $data = json_decode($request->getContent(), true);
        $b2bSubject = $data['b2b_subject'] ?? null;
        if ($b2bSubject === null) {
            return $this->json(['error' => 'b2b_subject is required'], 400);
        }

        $rpId = $this->passkeyAuthService->getRpId($request);
        $displayName = $data['display_name'] ?? null;
        $deviceName = $data['device_name'] ?? null;

        /** @var \Eccube\Entity\Member $Member */
        $Member = $this->getUser();
        // EcAuthDocs#110: external_id は発行元における不変キー（member_id 由来）。管理画面から
        // 変更できる login_id は使わない。人が読むアカウント名（認証器に表示される）は
        // user_name として別に渡す。形式の根拠は B2BExternalId を参照。
        $externalId = B2BExternalId::forMember((int) $Member->getId());
        $userName = $Member->getLoginId();

        $result = $this->apiClient->registerOptions($rpId, $b2bSubject, $externalId, $displayName, $deviceName, $userName);

        if ($result['status'] !== 200) {
            return $this->json(['error' => 'Failed to get registration options'], $result['status']);
        }

        // session_id をサーバーサイドセッションに保存
        $data = $result['data'];
        $sessionId = $data['session_id'] ?? null;
        if ($sessionId === null) {
            return $this->json(['error' => 'Invalid API response: missing session_id'], 502);
        }
        $session = $request->getSession();
        $session->set('ecauth_register_session_id', $sessionId);

        // EcAuth API は { session_id, options: {...} } を返すので、options をフラット化して返す
        $options = $data['options'] ?? [];

        // EcAuth が external_id で既存ユーザーに解決した場合は options.user.id に
        // その subject が入る。送信した b2b_subject と異なる場合は Member に反映する
        // (そうしないと ID Token の sub と dtb_member.ecauth_subject がずれて
        // パスキーログイン後のコールバックで Member not found になる)。
        if (is_array($options)) {
            $this->passkeyAuthService->reconcileEcauthSubjectFromOptions($Member, $options);
        }

        return $this->json($options);
    }

    /**
     * パスキー登録検証（管理者ログイン必須）
     *
     * @Route("/%eccube_admin_route%/ecauth/passkey/register/verify", name="ecauth_passkey_register_verify", methods={"POST"})
     */
    public function registerVerify(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ecauth_passkey', $request->headers->get('X-CSRF-TOKEN', ''))) {
            return $this->json(['error' => 'Invalid CSRF token'], 403);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['response']) || !is_array($data['response'])) {
            return $this->json(['error' => 'Invalid request body'], 400);
        }

        $data['response'] = WebAuthnResponse::restoreEmptyObjects($data['response']);

        $session = $request->getSession();
        $sessionId = $session->get('ecauth_register_session_id');
        $session->remove('ecauth_register_session_id');

        if ($sessionId === null) {
            return $this->json(['error' => 'Session expired'], 400);
        }

        $deviceName = $data['device_name'] ?? null;
        if ($deviceName === null || $deviceName === '') {
            $deviceName = DeviceName::fromUserAgent($request->headers->get('User-Agent'));
        }

        $result = $this->apiClient->registerVerify($sessionId, $data['response'], $deviceName);

        if ($result['status'] !== 200) {
            return $this->json(['error' => 'Registration failed'], $result['status']);
        }

        return $this->json($result['data']);
    }
}
