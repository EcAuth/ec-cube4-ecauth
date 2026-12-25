<?php

namespace Plugin\EcAuthLogin43\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Customer;
use Eccube\Entity\Master\CustomerStatus;
use Eccube\Repository\CustomerRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * 会員のパスキー（お客様用の Client）によるログイン・本人確認・登録・一覧・削除。
 *
 * HTTP の応答に使う結果は array{status: int, body: array} で返す。error の値は、EcAuth が
 * 返したものをそのまま渡す。auth-js を使う画面が unknown_credential を見分けて、端末に
 * 残ったパスキーを片付けるため。
 */
class CustomerPasskeyService
{
    private const REAUTH_KEY = 'ecauth_customer_reauth_ceremony';
    private const REGISTER_KEY = 'ecauth_customer_register_ceremony';

    /**
     * @var EcAuthApiClient
     */
    private $apiClient;

    /**
     * @var TokenExchangeService
     */
    private $tokenExchangeService;

    /**
     * @var PasskeyAuthService
     */
    private $passkeyAuthService;

    /**
     * @var ConnectionSettingsInterface
     */
    private $settings;

    /**
     * @var CustomerLoginSession
     */
    private $loginSession;

    /**
     * @var PasskeyCreationGrant
     */
    private $creationGrant;

    /**
     * @var CustomerRepository
     */
    private $customerRepository;

    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        EcAuthApiClient $apiClient,
        TokenExchangeService $tokenExchangeService,
        PasskeyAuthService $passkeyAuthService,
        ConnectionSettingsInterface $settings,
        CustomerLoginSession $loginSession,
        PasskeyCreationGrant $creationGrant,
        CustomerRepository $customerRepository,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger
    ) {
        $this->apiClient = $apiClient;
        $this->tokenExchangeService = $tokenExchangeService;
        $this->passkeyAuthService = $passkeyAuthService;
        $this->settings = $settings;
        $this->loginSession = $loginSession;
        $this->creationGrant = $creationGrant;
        $this->customerRepository = $customerRepository;
        $this->entityManager = $entityManager;
        $this->logger = $logger;
    }

    /**
     * お客様用の接続設定が済んでいるか。済むまでは店舗の画面に何も出さない。
     */
    public function isAvailable(): bool
    {
        return $this->settings->getBaseUrl() !== ''
            && $this->settings->getClientId(ClientPurpose::FRONT) !== ''
            && $this->settings->getClientSecret(ClientPurpose::FRONT) !== '';
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function beginLogin(SessionInterface $session, string $rpId, string $screen): array
    {
        $ceremony = $this->startCeremony($this->apiClient->customerAuthenticateOptions($rpId));
        if ($ceremony['session_id'] !== null) {
            $this->loginSession->begin($session, $ceremony['session_id'], $screen);
        }

        return $ceremony['result'];
    }

    /**
     * パスキーを検証し、コールバックの URL を返す。
     *
     * @param array<string, mixed> $response WebAuthn assertion response
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifyLogin(SessionInterface $session, array $response, string $redirectUri): array
    {
        $ceremony = $this->loginSession->takeCeremony($session);
        if ($ceremony === null) {
            return $this->error(400, 'session_expired');
        }

        $state = bin2hex(random_bytes(32));
        $codeVerifier = $this->passkeyAuthService->generateCodeVerifier();
        $result = $this->verifyAssertion($ceremony['session_id'], $response, $redirectUri, $state, $codeVerifier);
        if ($result['status'] !== 200) {
            return $this->failure($result);
        }
        $this->loginSession->waitForCallback($session, $state, $codeVerifier, $ceremony['screen']);

        return ['status' => 200, 'body' => ['redirect_url' => $result['data']['redirect_url']]];
    }

    /**
     * 認可コードを検証し、ログインさせる会員を返す。
     */
    public function resolveCustomer(string $code, string $redirectUri, string $codeVerifier): ?Customer
    {
        $tokens = $this->tokenExchangeService->exchange(ClientPurpose::FRONT, $code, $redirectUri, $codeVerifier);
        if ($tokens === null) {
            return null;
        }

        // 一意制約があるので 2 件以上は起こらない見込みだが、壊れたデータで他人の
        // セッションを張らないよう、1 件に決まらなければ拒否する。
        $Customers = $this->customerRepository->findBy(['ecauth_subject' => $tokens['sub']]);
        if (count($Customers) !== 1 || !$this->isRegular($Customers[0])) {
            $this->logger->warning('No active customer for ecauth_subject', ['customer_count' => count($Customers)]);

            return null;
        }

        return $Customers[0];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function beginReauthentication(SessionInterface $session, string $rpId): array
    {
        $ceremony = $this->startCeremony($this->apiClient->customerAuthenticateOptions($rpId));
        if ($ceremony['session_id'] !== null) {
            $session->set(self::REAUTH_KEY, $ceremony['session_id']);
        }

        return $ceremony['result'];
    }

    /**
     * 登録済みのパスキーで本人確認をする。ログイン中の会員のパスキーでなければ認めない。
     *
     * 認可コードはこの場でトークンに交換するので、ブラウザには渡さない。
     *
     * @param array<string, mixed> $response WebAuthn assertion response
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifyReauthentication(SessionInterface $session, Customer $Customer, array $response, string $redirectUri): array
    {
        $sessionId = $session->get(self::REAUTH_KEY);
        $session->remove(self::REAUTH_KEY);
        if (!is_string($sessionId)) {
            return $this->error(400, 'session_expired');
        }

        $state = bin2hex(random_bytes(32));
        $codeVerifier = $this->passkeyAuthService->generateCodeVerifier();
        $result = $this->verifyAssertion($sessionId, $response, $redirectUri, $state, $codeVerifier);
        if ($result['status'] !== 200) {
            return $this->failure($result);
        }

        parse_str((string) parse_url($result['data']['redirect_url'], PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;
        $tokens = is_string($code)
            ? $this->tokenExchangeService->exchange(ClientPurpose::FRONT, $code, $redirectUri, $codeVerifier)
            : null;
        $subject = (string) $Customer->getEcauthSubject();
        if ($tokens === null || $subject === '' || !hash_equals($subject, $tokens['sub'])) {
            $this->logger->warning('Customer passkey reauthentication rejected', ['customer_id' => $Customer->getId()]);

            return $this->error(403, 'reauthentication_failed');
        }

        $this->grantCreation($session, $Customer);

        return ['status' => 200, 'body' => ['success' => true]];
    }

    public function grantCreation(SessionInterface $session, Customer $Customer): void
    {
        $this->creationGrant->grant($session, (int) $Customer->getId());
    }

    /**
     * このセッションでパスキーを作ってよい会員。許可が無いか期限が切れていれば null
     *
     * 許可はログインしても残る。同じ端末で後からログインした別の会員に、前の会員の
     * パスキーを作らせない。
     *
     * @param UserInterface|null $User ログイン中の会員。ログインしていなければ null
     */
    public function findGrantedCustomer(SessionInterface $session, ?UserInterface $User): ?Customer
    {
        $customerId = $this->creationGrant->getCustomerId($session);
        if ($User instanceof Customer && $User->getId() !== $customerId) {
            return null;
        }
        $Customer = $customerId === null ? null : $this->customerRepository->find($customerId);

        return $Customer instanceof Customer && $this->isRegular($Customer) ? $Customer : null;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function beginRegistration(SessionInterface $session, Customer $Customer, string $rpId): array
    {
        if (!$this->creationGrant->isGranted($session, (int) $Customer->getId())) {
            return $this->error(403, 'reauthentication_required');
        }

        $email = (string) $Customer->getEmail();
        $result = $this->apiClient->customerRegisterOptions(
            $rpId,
            (string) $Customer->getId(),
            $email,
            VerifiedEmail::matches($Customer->getEcauthVerifiedEmailHash(), $email),
            trim($Customer->getName01().' '.$Customer->getName02()) ?: null,
        );

        // EcAuth は、登録に使う subject を user.id に入れて返す。別の会員が使っている subject に
        // 登録すると、そのパスキーでは別の会員としてログインしてしまうので、作る前に止める。
        $subject = $this->decodeUserId($result['data']['options']['user']['id'] ?? null);
        if ($result['status'] === 200 && ($subject === null || !$this->canLink($Customer, $subject))) {
            $this->logger->error('EcAuth resolved the customer to a subject linked to another customer', [
                'customer_id' => $Customer->getId(),
            ]);

            return $this->error(409, 'subject_in_use');
        }

        $ceremony = $this->startCeremony($result);
        if ($ceremony['session_id'] !== null) {
            $session->set(self::REGISTER_KEY, ['session_id' => $ceremony['session_id'], 'customer_id' => $Customer->getId()]);
        }

        return $ceremony['result'];
    }

    /**
     * @param array<string, mixed> $response WebAuthn attestation response
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifyRegistration(SessionInterface $session, Customer $Customer, array $response, string $deviceName): array
    {
        if (!$this->creationGrant->isGranted($session, (int) $Customer->getId())) {
            return $this->error(403, 'reauthentication_required');
        }
        $ceremony = $session->get(self::REGISTER_KEY);
        $session->remove(self::REGISTER_KEY);
        if (!is_array($ceremony) || $ceremony['customer_id'] !== $Customer->getId()) {
            return $this->error(400, 'session_expired');
        }

        $result = $this->apiClient->customerRegisterVerify($ceremony['session_id'], $response, $deviceName);
        if ($result['status'] !== 200) {
            return $this->failure($result);
        }
        $this->creationGrant->revoke($session);

        $subject = $result['data']['subject'] ?? null;
        $credentialId = $result['data']['credential_id'] ?? null;
        if (!is_string($subject) || $subject === '' || !$this->link($Customer, $subject)) {
            // 登録を始めた後に、別の会員が同じ subject に紐付いた。使えないパスキーを残さない。
            if (!is_string($credentialId) || !$this->deletePasskey($Customer, $credentialId)) {
                $this->logger->error('Could not delete a passkey that cannot be linked', ['customer_id' => $Customer->getId()]);
            }

            return $this->error(409, 'subject_in_use');
        }

        return ['status' => 200, 'body' => ['success' => true, 'credential_id' => $credentialId]];
    }

    /**
     * @return array<int, array<string, mixed>>|null 取得できなければ null
     */
    public function listPasskeys(Customer $Customer): ?array
    {
        $result = $this->apiClient->customerListPasskeys((string) $Customer->getId());
        if ($result['status'] !== 200) {
            return null;
        }

        // 登録の直後に保存できなかった場合や、お客様用 Client ID を元に戻した場合に、
        // 会員が登録し直さなくても使えるよう、EcAuth 側の紐付けに合わせる。
        $subject = $result['data']['subject'] ?? null;
        $passkeys = $result['data']['passkeys'] ?? [];
        if (is_string($subject) && $subject !== '' && $passkeys !== []) {
            $this->link($Customer, $subject);
        }

        return is_array($passkeys) ? $passkeys : [];
    }

    /**
     * 既に消えているものを消したときも成功とする。
     */
    public function deletePasskey(Customer $Customer, string $credentialId): bool
    {
        $result = $this->apiClient->customerDeletePasskey((string) $Customer->getId(), $credentialId);

        return in_array($result['status'], [200, 204, 404], true);
    }

    /**
     * EcAuth の subject を会員に保存する。
     *
     * @return bool 別の有効な会員が使っていて保存できなければ false
     */
    private function link(Customer $Customer, string $subject): bool
    {
        if ($Customer->getEcauthSubject() === $subject) {
            return true;
        }
        if (!$this->canLink($Customer, $subject)) {
            $this->logger->error('ecauth_subject is linked to another customer', ['customer_id' => $Customer->getId()]);

            return false;
        }

        // 退会して同じメールアドレスで登録し直すと、EcAuth では同じユーザーになる。
        // 一意制約に当たらないよう、退会した会員の側を先に外す。
        foreach ($this->findOthers($Customer, $subject) as $Withdrawn) {
            $Withdrawn->setEcauthSubject(null);
            $this->entityManager->flush();
        }
        $Customer->setEcauthSubject($subject);
        $this->entityManager->flush();
        $this->logger->info('Linked ecauth_subject to customer', ['customer_id' => $Customer->getId()]);

        return true;
    }

    private function canLink(Customer $Customer, string $subject): bool
    {
        foreach ($this->findOthers($Customer, $subject) as $Other) {
            if (!$this->hasStatus($Other, CustomerStatus::WITHDRAWING)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return Customer[] 同じ subject を持つ、別の会員
     */
    private function findOthers(Customer $Customer, string $subject): array
    {
        return array_filter(
            $this->customerRepository->findBy(['ecauth_subject' => $subject]),
            static function (Customer $Other) use ($Customer) {
                return $Other->getId() !== $Customer->getId();
            },
        );
    }

    private function isRegular(Customer $Customer): bool
    {
        return $this->hasStatus($Customer, CustomerStatus::REGULAR);
    }

    private function hasStatus(Customer $Customer, int $status): bool
    {
        return $Customer->getStatus() !== null && (int) $Customer->getStatus()->getId() === $status;
    }

    /**
     * @param mixed $userId options.user.id（subject を Base64URL にしたもの）
     */
    private function decodeUserId($userId): ?string
    {
        $subject = is_string($userId) ? base64_decode(strtr($userId, '-_', '+/'), true) : false;

        return $subject === false || $subject === '' ? null : $subject;
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array{status: int, data: array<string, mixed>} 200 なら data.redirect_url は必ず文字列
     */
    private function verifyAssertion(string $sessionId, array $response, string $redirectUri, string $state, string $codeVerifier): array
    {
        $result = $this->apiClient->customerAuthenticateVerify(
            $sessionId,
            $redirectUri,
            $state,
            $response,
            $this->passkeyAuthService->generateCodeChallenge($codeVerifier),
        );
        if ($result['status'] === 200 && !is_string($result['data']['redirect_url'] ?? null)) {
            return ['status' => 502, 'data' => []];
        }

        return $result;
    }

    /**
     * options の応答から session_id を取り出し、ブラウザには options だけを返す。
     *
     * @param array{status: int, data: array<string, mixed>} $result
     *
     * @return array{session_id: string|null, result: array{status: int, body: array<string, mixed>}}
     */
    private function startCeremony(array $result): array
    {
        if ($result['status'] !== 200) {
            return ['session_id' => null, 'result' => $this->failure($result)];
        }
        $sessionId = $result['data']['session_id'] ?? null;
        $options = $result['data']['options'] ?? null;
        if (!is_string($sessionId) || !is_array($options)) {
            return ['session_id' => null, 'result' => $this->error(502, 'server_error')];
        }

        return ['session_id' => $sessionId, 'result' => ['status' => 200, 'body' => $options]];
    }

    /**
     * @param array{status: int, data: array<string, mixed>} $result
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function failure(array $result): array
    {
        // 通信エラーでは、接続先を含む文が error に入る。決まった形の値だけをブラウザに返す。
        $error = $result['data']['error'] ?? null;

        return $this->error(
            $result['status'],
            is_string($error) && preg_match('/\A[a-z0-9_]{1,64}\z/', $error) ? $error : 'server_error',
        );
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function error(int $status, string $error): array
    {
        return ['status' => $status, 'body' => ['error' => $error]];
    }
}
