<?php

namespace Plugin\EcAuthLogin43\Controller\Admin;

use Doctrine\DBAL\LockMode;
use Eccube\Controller\AbstractController;
use Eccube\Repository\BaseInfoRepository;
use Plugin\EcAuthLogin43\Entity\Config;
use Plugin\EcAuthLogin43\Form\Type\Admin\ConfigType;
use Plugin\EcAuthLogin43\Repository\ConfigRepository;
use Plugin\EcAuthLogin43\Service\AdminPasswordLoginPolicy;
use Plugin\EcAuthLogin43\Service\BaseUrlValidator;
use Plugin\EcAuthLogin43\Service\ClientPurpose;
use Plugin\EcAuthLogin43\Service\ClientResolveService;
use Plugin\EcAuthLogin43\Service\CustomerSubjectService;
use Plugin\EcAuthLogin43\Service\FrontClientPolicy;
use Plugin\EcAuthLogin43\Service\PasskeyAuthService;
use Plugin\EcAuthLogin43\Service\TenantChangePolicy;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\Template;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class ConfigController extends AbstractController
{
    /**
     * @var ConfigRepository
     */
    protected $configRepository;

    /**
     * @var ClientResolveService
     */
    protected $clientResolveService;

    /**
     * @var BaseUrlValidator
     */
    protected $baseUrlValidator;

    /**
     * @var TenantChangePolicy
     */
    protected $tenantChangePolicy;

    /**
     * @var FrontClientPolicy
     */
    protected $frontClientPolicy;

    /**
     * @var PasskeyAuthService
     */
    protected $passkeyAuthService;

    /**
     * @var CustomerSubjectService
     */
    protected $customerSubjectService;

    /**
     * @var BaseInfoRepository
     */
    protected $baseInfoRepository;

    /**
     * @var AdminPasswordLoginPolicy
     */
    protected $adminPasswordLoginPolicy;

    /**
     * @var TranslatorInterface
     */
    protected $translator;

    /**
     * 申込フォーム (ec-auth.io) の URL。services.yaml の
     * ecauth_default_signup_url / 環境変数 ECAUTH_SIGNUP_URL で決まる。
     *
     * @var string
     */
    protected $signupUrl;

    /**
     * マイページ (ec-auth.io) の URL。services.yaml の
     * ecauth_default_mypage_url / 環境変数 ECAUTH_MYPAGE_URL で決まる。
     *
     * @var string
     */
    protected $mypageUrl;

    /**
     * 導入ガイド (ec-auth.io) の URL。services.yaml の
     * ecauth_default_guide_url / 環境変数 ECAUTH_GUIDE_URL で決まる。
     *
     * @var string
     */
    protected $guideUrl;

    /**
     * client-resolve の結果。1 回の保存で同じ Client ID を何度も問い合わせないために持つ。
     *
     * @var array<string, array<string, mixed>>
     */
    private $resolvedClients = [];

    public function __construct(
        ConfigRepository $configRepository,
        ClientResolveService $clientResolveService,
        BaseUrlValidator $baseUrlValidator,
        TenantChangePolicy $tenantChangePolicy,
        FrontClientPolicy $frontClientPolicy,
        PasskeyAuthService $passkeyAuthService,
        CustomerSubjectService $customerSubjectService,
        BaseInfoRepository $baseInfoRepository,
        AdminPasswordLoginPolicy $adminPasswordLoginPolicy,
        TranslatorInterface $translator,
        string $signupUrl,
        string $mypageUrl,
        string $guideUrl
    ) {
        $this->configRepository = $configRepository;
        $this->clientResolveService = $clientResolveService;
        $this->baseUrlValidator = $baseUrlValidator;
        $this->tenantChangePolicy = $tenantChangePolicy;
        $this->frontClientPolicy = $frontClientPolicy;
        $this->passkeyAuthService = $passkeyAuthService;
        $this->customerSubjectService = $customerSubjectService;
        $this->baseInfoRepository = $baseInfoRepository;
        $this->adminPasswordLoginPolicy = $adminPasswordLoginPolicy;
        $this->translator = $translator;
        $this->signupUrl = $signupUrl;
        $this->mypageUrl = $mypageUrl;
        $this->guideUrl = $guideUrl;
    }

    /**
     * EC-CUBE 管理画面のプラグイン一覧 (/admin/store/plugin) で歯車アイコンを
     * 表示させるため、Container::underscore(Plugin.code) + '_admin_config' という
     * ルート名規約 (ec_auth_login43_admin_config) でも引けるよう別名を追加する。
     * 既存箇所は ecauth_login43_admin_config を使い続けるため両方残す。
     *
     * @Route("/%eccube_admin_route%/ecauth_login43/config", name="ecauth_login43_admin_config")
     * @Route("/%eccube_admin_route%/ecauth_login43/config", name="ec_auth_login43_admin_config")
     * @Template("@EcAuthLogin43/admin/config.twig")
     */
    public function index(Request $request)
    {
        $Config = $this->configRepository->get();
        if ($Config !== null && $request->isMethod('POST') && $this->entityManager->getConnection()->isTransactionActive()) {
            // 同時に保存されると、それぞれは検証を通っても、管理者用とお客様用が別のショップの
            // 組み合わせで残り得る。行をロックして最新の値を読み直し、保存を 1 件ずつにする。
            // ロックは本体の TransactionListener がリクエストの終わりに確定するまで続く。
            $this->entityManager->lock($Config, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($Config);
        }
        // フォームは configRepository が返した「管理対象エンティティ」に直接バインドされる。
        // handleRequest() を通した時点で $Config の値は入力値で上書きされてしまうため、
        // 新旧比較に使う値はここで退避しておく必要がある（#52）。
        $saved = $Config !== null ? clone $Config : new Config();
        $previousClientId = (string) $saved->getClientId();
        $savedBaseUrl = (string) $saved->getEcauthBaseUrl();

        $form = $this->createForm(ConfigType::class, $Config);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $Config = $form->getData();

            // 接続先テナントの差し替えかどうか。判定はサーバー側のこの比較が行う。
            // 設定画面の confirm() は UI 上の保険にすぎず、JS を経由しない送信でも整合する。
            $clientIdChanged = $this->tenantChangePolicy->hasClientIdChanged(
                $previousClientId,
                $Config->getClientId(),
            );

            $purposeUnverified = false;
            if (!$this->validateClientPurposes($form, $Config, $saved, $purposeUnverified)) {
                return $this->createViewParameters($form, $saved);
            }

            $clientSecret = $form->get('client_secret')->getData();

            // 接続先が変わるのに Client Secret が空だと、前のテナントの secret が
            // 残ったまま新しい client_id と組み合わさる。トークン交換もパスキー登録も
            // 通らない設定が「保存成功」として残り、原因が分かりにくいので保存前に弾く。
            if ($clientIdChanged && ($clientSecret === null || $clientSecret === '')) {
                $form->get('client_secret')->addError(
                    new FormError($this->translator->trans('ecauth_login43.admin.config.tenant_changed.secret_required')),
                );

                return $this->createViewParameters($form, $saved);
            }

            $inputUrl = trim((string) $Config->getEcauthBaseUrl());
            $discardedBaseUrl = '';
            if ($this->tenantChangePolicy->shouldDiscardBaseUrlInput($clientIdChanged, $inputUrl, $savedBaseUrl)) {
                // 事前入力のまま＝前の接続先の URL。捨てて新しい client_id から解決し直す。
                // ただし解決に失敗したときのために、捨てた値は候補として持っておく。
                $discardedBaseUrl = $inputUrl;
                $inputUrl = '';
            }

            $reusedBaseUrl = null;
            if ($inputUrl === '') {
                $resolved = $this->resolveClient((string) $Config->getClientId());
                if ($resolved['success']) {
                    $candidateUrl = $resolved['base_url'];
                    // client-resolve 応答も無条件には信頼しない。応答が汚染されると
                    // トークン交換先ごと攻撃者のホストに向く（EcAuthDocs #101）。
                    $errorField = 'client_id';
                } elseif ($discardedBaseUrl !== '') {
                    // 解決できないなら、採れる候補は捨てた入力しか無い。ここで弾くと
                    // 「同じ EcAuth を複数テナントで共有し、URL を手動指定している」
                    // staging / 開発環境で接続先を切り替えられなくなる。しかも
                    // client_resolve.failed は「高度な設定で URL を直接指定してください」と
                    // 案内するのに、その値を捨てた結果のエラーなので、指示どおり同じ値を
                    // 入れ直しても同じところに戻ってきてしまう（#59 レビュー指摘）。
                    // 黙って引き継ぐのではなく、下の警告で管理者に確認を促す。
                    $candidateUrl = $discardedBaseUrl;
                    $errorField = 'ecauth_base_url';
                    $reusedBaseUrl = $discardedBaseUrl;
                } else {
                    $form->get('client_id')->addError(
                        new FormError($this->translator->trans('ecauth_login43.admin.config.client_resolve.failed')),
                    );

                    return $this->createViewParameters($form, $saved);
                }
            } else {
                $candidateUrl = $inputUrl;
                $errorField = 'ecauth_base_url';
            }

            $normalizedUrl = $this->baseUrlValidator->normalize($candidateUrl);
            if ($normalizedUrl === null) {
                $form->get($errorField)->addError(
                    new FormError($this->translator->trans('ecauth_login43.admin.config.base_url.not_allowed')),
                );

                return $this->createViewParameters($form, $saved);
            }

            $frontTenant = $this->validateFrontClient($form, $Config, $saved, $normalizedUrl);
            if ($frontTenant === null) {
                return $this->createViewParameters($form, $saved);
            }

            $Config->setEcauthBaseUrl($normalizedUrl);

            if ($clientSecret !== null && $clientSecret !== '') {
                $Config->setClientSecret($clientSecret);
            }

            // 旧テナントで発番した subject のクリアは、設定の保存と同じ flush に載せる。
            // 「subject だけ消えて client_id は元のまま」のような中途半端な状態を
            // 作らないため（EC-CUBE 本体の TransactionListener がリクエスト全体を
            // 1 トランザクションに包むので、commit も一括で行われる）。
            $cleared = $clientIdChanged ? $this->passkeyAuthService->clearAllEcauthSubjects() : 0;
            $customerCleared = $this->applyFrontClient($form, $Config, $saved);

            $this->entityManager->persist($Config);
            $this->entityManager->flush();

            $this->addSuccess('ecauth_login43.admin.config.save.success', 'admin');

            if ($clientIdChanged) {
                // 引き継いだ URL は保存されたもの（正規化後）を出す。入力の表記ゆれを
                // そのまま見せると、実際に保存された値と食い違って確認の役に立たない。
                $this->onTenantChanged(
                    $request->getSession(),
                    $cleared,
                    $reusedBaseUrl === null ? null : $normalizedUrl,
                );
            }

            if ($customerCleared > 0) {
                $this->addWarning(
                    $this->translator->trans(
                        'ecauth_login43.admin.config.front.client_changed.cleared',
                        ['%count%' => $customerCleared],
                    ),
                    'admin',
                );
            }
            if ($purposeUnverified) {
                $this->addWarning('ecauth_login43.admin.config.purpose.unverified', 'admin');
            }
            if ($frontTenant === FrontClientPolicy::TENANT_UNVERIFIED) {
                $this->addWarning('ecauth_login43.admin.config.front.tenant_unverified', 'admin');
            }

            return $this->redirectToRoute('ecauth_login43_admin_config');
        }

        return $this->createViewParameters($form, $saved);
    }

    /**
     * 管理者用とお客様用の Client ID が、逆の欄に入っていないかを確かめる。
     *
     * 管理者用を変えて保存すると全管理者のパスキーの紐付けを消すので、保存後の警告では
     * 間に合わない。ここでエラーにして保存を止める。保存済みの値のままなら確かめない。
     *
     * @param bool $unverified 管理者用の欄の値を、用途を確かめられないまま通したら true になる
     */
    private function validateClientPurposes(FormInterface $form, Config $Config, Config $saved, bool &$unverified): bool
    {
        $clientId = trim((string) $Config->getClientId());
        $frontClientId = trim((string) $Config->getFrontClientId());
        $valid = true;

        if ($clientId !== trim((string) $saved->getClientId())
            && $this->detectPurpose($clientId) === ClientPurpose::FRONT) {
            // 組織コードが -front で終わるサイトの管理者用は、解決できない環境では見分けられない。
            // URL を自分で指定した場合だけ通す。事前入力のままの URL を許すと、通信に失敗した
            // ときに逆の Client ID がそのまま保存され、管理者の紐付けが消える。
            if (!$this->resolveClient($clientId)['success'] && $this->isBaseUrlSpecified($Config, $saved)) {
                $unverified = true;
            } else {
                $this->addFormError($form, 'client_id', 'ecauth_login43.admin.config.purpose.front_in_admin');
                $valid = false;
            }
        }

        if ($frontClientId !== ''
            && ($frontClientId === $clientId
                || ($frontClientId !== trim((string) $saved->getFrontClientId())
                    && $this->detectPurpose($frontClientId) === ClientPurpose::ADMIN))) {
            $this->addFormError($form, 'front_client_id', 'ecauth_login43.admin.config.purpose.admin_in_front');
            $valid = false;
        }

        return $valid;
    }

    /**
     * 管理者が EcAuth URL を自分で指定したか（空でも、事前入力のままでもないか）。
     */
    private function isBaseUrlSpecified(Config $Config, Config $saved): bool
    {
        $input = trim((string) $Config->getEcauthBaseUrl());

        return $input !== '' && !$this->tenantChangePolicy->shouldDiscardBaseUrlInput(
            $this->tenantChangePolicy->hasClientIdChanged($saved->getClientId(), $Config->getClientId()),
            $input,
            $saved->getEcauthBaseUrl(),
        );
    }

    private function detectPurpose(string $clientId): ?string
    {
        $purpose = $this->frontClientPolicy->detectPurpose($clientId);
        if ($purpose !== ClientPurpose::FRONT) {
            return $purpose;
        }

        // 組織コードが -front で終わるサイトの管理者用かもしれないので、組織コードで確かめる。
        $resolved = $this->resolveClient($clientId);

        return $this->frontClientPolicy->detectPurpose($clientId, $resolved['tenant_name'] ?? null);
    }

    /**
     * お客様用の接続設定を検証する。
     *
     * @return string|null 接続先の確認結果（FrontClientPolicy の定数）。エラーがあれば null
     */
    private function validateFrontClient(FormInterface $form, Config $Config, Config $saved, string $baseUrl): ?string
    {
        $frontClientId = trim((string) $Config->getFrontClientId());
        $frontSecret = (string) $form->get('front_client_secret')->getData();

        if ($frontClientId === '') {
            if ($frontSecret === '') {
                return FrontClientPolicy::TENANT_MATCH;
            }
            $this->addFormError($form, 'front_client_id', 'ecauth_login43.admin.config.front.client_id_required');

            return null;
        }

        $changed = $frontClientId !== trim((string) $saved->getFrontClientId());
        if ($frontSecret === '' && ($changed || (string) $saved->getFrontClientSecret() === '')) {
            $this->addFormError($form, 'front_client_secret', 'ecauth_login43.admin.config.front.secret_required');

            return null;
        }

        $clientId = trim((string) $Config->getClientId());
        if (!$changed
            && $clientId === trim((string) $saved->getClientId())
            && $baseUrl === (string) $saved->getEcauthBaseUrl()) {
            return FrontClientPolicy::TENANT_MATCH;
        }

        $tenant = $this->frontClientPolicy->checkTenant(
            $this->resolveClient($clientId),
            $this->resolveClient($frontClientId),
            $baseUrl,
        );
        if ($tenant === FrontClientPolicy::TENANT_MISMATCH) {
            $this->addFormError($form, 'front_client_id', 'ecauth_login43.admin.config.front.tenant_mismatch');

            return null;
        }
        if ($tenant === FrontClientPolicy::TENANT_NOT_FOUND) {
            $this->addFormError($form, 'front_client_id', 'ecauth_login43.admin.config.front.not_found');

            return null;
        }

        return $tenant;
    }

    /**
     * 検証済みのお客様用の接続設定を反映する。flush は呼び出し側で行う。
     *
     * Client ID を空にしたときは会員の紐付けを残す。一時的に止めて同じ Client ID で
     * 戻したときに、会員のパスキーがそのまま使えるようにするため。
     *
     * @return int 紐付けを解除した会員の数
     */
    private function applyFrontClient(FormInterface $form, Config $Config, Config $saved): int
    {
        $frontClientId = trim((string) $Config->getFrontClientId());
        if ($frontClientId === '') {
            $Config->setFrontClientId(null);
            $Config->setFrontClientSecret(null);

            return 0;
        }

        $frontSecret = (string) $form->get('front_client_secret')->getData();
        if ($frontSecret !== '') {
            $Config->setFrontClientSecret($frontSecret);
        }
        $Config->setFrontSubjectClientId($frontClientId);

        return $this->tenantChangePolicy->hasClientIdChanged($saved->getFrontSubjectClientId(), $frontClientId)
            ? $this->customerSubjectService->clearAll()
            : 0;
    }

    /**
     * @return array<string, mixed> ClientResolveService::resolve() の戻り値
     */
    private function resolveClient(string $clientId): array
    {
        if (!isset($this->resolvedClients[$clientId])) {
            $this->resolvedClients[$clientId] = $this->clientResolveService->resolve($clientId);
        }

        return $this->resolvedClients[$clientId];
    }

    private function addFormError(FormInterface $form, string $field, string $messageId): void
    {
        $form->get($field)->addError(new FormError($this->translator->trans($messageId)));
    }

    /**
     * 接続先テナント（client_id）を差し替えた後の後始末。
     *
     * ecauth_subject のクリアは flush 済みの前提でここに来る。
     *
     * @param int $cleared クリアした ecauth_subject の件数
     * @param string|null $reusedBaseUrl client_id から解決できず、前の接続先の URL を
     *                                   そのまま引き継いだ場合はその URL。通常は null
     */
    protected function onTenantChanged(SessionInterface $session, int $cleared, ?string $reusedBaseUrl = null): void
    {
        // 旧テナントで取得した access_token / credential_id / 進行中の session_id は
        // もう通用しない。残すとパスキー管理画面が不可解なエラーで一覧取得に失敗する。
        // _security_admin は触らない（管理者を保存操作の途中でログアウトさせないため）。
        $session->remove('ecauth_access_token');
        $session->remove('ecauth_current_credential_id');
        $session->remove('ecauth_register_session_id');
        $session->remove('ecauth_passkey_session_id');
        $session->remove('ecauth_state');
        $session->remove('ecauth_code_verifier');

        // 管理画面のフラッシュは alert.twig が {{ message|trans }} で描画するだけで
        // パラメータを渡せないため、件数の差し込みはここで済ませてから渡す。
        $message = $cleared === 0
            ? $this->translator->trans('ecauth_login43.admin.config.tenant_changed.no_target')
            : $this->translator->trans('ecauth_login43.admin.config.tenant_changed.cleared', ['%count%' => $cleared]);

        $this->addWarning($message, 'admin');

        if ($reusedBaseUrl !== null) {
            $this->addWarning(
                $this->translator->trans(
                    'ecauth_login43.admin.config.tenant_changed.base_url_reused',
                    ['%url%' => $reusedBaseUrl],
                ),
                'admin',
            );
        }
    }

    /**
     * @param Config $saved 保存済みの設定（テンプレートの確認ダイアログ判定に使う）
     *
     * @return array<string, mixed>
     */
    protected function createViewParameters(FormInterface $form, Config $saved): array
    {
        return [
            'form' => $form->createView(),
            'has_client_secret' => (string) $saved->getClientSecret() !== '',
            'has_front_client_secret' => (string) $saved->getFrontClientSecret() !== '',
            'signup_url' => $this->signupUrl,
            'mypage_url' => $this->mypageUrl,
            'guide_url' => $this->guideUrl,
            'saved_client_id' => (string) $saved->getClientId(),
            'saved_front_subject_client_id' => (string) $saved->getFrontSubjectClientId(),
            // 確認メールが無効だと、会員のメールアドレスが本人のものか分からず、
            // パスキーだけの新規会員登録を使えない。設定は変えず、案内だけを出す。
            'customer_activate_enabled' => $this->baseInfoRepository->get()->isOptionCustomerActivate(),
            // パスワード認証の無効化は環境変数でしか切り替えられない（管理画面から
            // 変えられると乗っ取り後に戻されてしまうため）。設定画面では現在の状態と
            // 切り替え方だけを表示する。
            'password_login_disabled' => $this->adminPasswordLoginPolicy->isDisabled(),
            'password_login_env_name' => AdminPasswordLoginPolicy::ENV_NAME,
        ];
    }
}
