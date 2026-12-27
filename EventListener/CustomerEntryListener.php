<?php

namespace Plugin\EcAuthLogin40\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\Customer;
use Eccube\Event\EccubeEvents;
use Eccube\Event\EventArgs;
use Eccube\Repository\BaseInfoRepository;
use Plugin\EcAuthLogin40\Form\Type\Front\PasskeySignupType;
use Plugin\EcAuthLogin40\Service\CustomerPasskeyService;
use Plugin\EcAuthLogin40\Service\UnusablePassword;
use Plugin\EcAuthLogin40\Service\VerifiedEmail;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

/**
 * パスキーだけの新規会員登録。
 *
 * 会員登録はパスワード以外そのまま本体に任せる。パスキーは、確認メールのリンクを開いて
 * 本会員になった後に作る。
 */
class CustomerEntryListener implements EventSubscriberInterface
{
    /**
     * @var CustomerPasskeyService
     */
    private $customerPasskeyService;

    /**
     * @var BaseInfoRepository
     */
    private $baseInfoRepository;

    /**
     * @var EccubeConfig
     */
    private $eccubeConfig;

    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    /**
     * @var CustomerChangeListener
     */
    private $customerChangeListener;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        CustomerPasskeyService $customerPasskeyService,
        BaseInfoRepository $baseInfoRepository,
        EccubeConfig $eccubeConfig,
        EntityManagerInterface $entityManager,
        CustomerChangeListener $customerChangeListener,
        LoggerInterface $logger
    ) {
        $this->customerPasskeyService = $customerPasskeyService;
        $this->baseInfoRepository = $baseInfoRepository;
        $this->eccubeConfig = $eccubeConfig;
        $this->entityManager = $entityManager;
        $this->customerChangeListener = $customerChangeListener;
        $this->logger = $logger;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            EccubeEvents::FRONT_ENTRY_INDEX_INITIALIZE => 'onEntryInitialize',
            EccubeEvents::FRONT_ENTRY_ACTIVATE_COMPLETE => 'onActivateComplete',
            EccubeEvents::ADMIN_CUSTOMER_EDIT_INDEX_COMPLETE => 'onAdminCustomerEdit',
        ];
    }

    /**
     * EntryType はマイページの会員情報の変更でも使われるので、フォームの型ではなく
     * 会員登録画面のイベントで項目を足す。
     *
     * 確認メールが無効の店舗では項目を足さない。項目の無いフォームに値を送ると本体が
     * エラーにするので、画面を通さない送信も受け付けない。
     */
    public function onEntryInitialize(EventArgs $event): void
    {
        if (!$this->customerPasskeyService->isAvailable() || !$this->baseInfoRepository->get()->isOptionCustomerActivate()) {
            return;
        }

        /** @var FormBuilderInterface $builder */
        $builder = $event->getArgument('builder');
        $builder->add(PasskeySignupType::NAME, PasskeySignupType::class);
        $builder->addEventListener(FormEvents::PRE_SUBMIT, [$this, 'fillPassword']);
    }

    /**
     * パスワードは送信のたびに作る。ブラウザから送られた値は使わない。
     */
    public function fillPassword(FormEvent $event): void
    {
        $data = $event->getData();
        if (!is_array($data) || !isset($data[PasskeySignupType::NAME])) {
            return;
        }
        $password = UnusablePassword::generate(
            (int) $this->eccubeConfig['eccube_password_min_len'],
            (int) $this->eccubeConfig['eccube_password_max_len'],
            // 4.0/4.1 の本体には無いが、店舗が足していれば従う
            $this->eccubeConfig->has('eccube_password_pattern') ? $this->eccubeConfig['eccube_password_pattern'] : null
        );
        if ($password === null) {
            $this->logger->error('Could not generate a password that satisfies eccube_password_pattern');
            unset($data[PasskeySignupType::NAME]);
        }
        $data['password'] = ['first' => $password, 'second' => $password];
        $event->setData($data);
    }

    /**
     * 確認メールのリンクを開いて本会員になったときだけ、メールアドレスを確認済みとする。
     *
     * このイベントは、確認メールが無効の店舗でも会員登録の送信（/entry）の中で発火する。
     * そのときはメールアドレスを確かめていないので、ルートで見分ける。
     */
    public function onActivateComplete(EventArgs $event): void
    {
        $request = $event->getRequest();
        $Customer = $event->getArgument('Customer');
        if ($request === null || $request->attributes->get('_route') !== 'entry_activate' || !$Customer instanceof Customer) {
            return;
        }
        // お客様用を設定していない間は、メールアドレスを変えても確認リンクが変わらない
        // （CustomerChangeListener）。どのアドレスで開いたか分からないので、確認済みにしない。
        if (!$this->customerPasskeyService->isAvailable()) {
            return;
        }

        $Customer->setEcauthVerifiedEmailHash(VerifiedEmail::hash((string) $Customer->getEmail()));
        $this->entityManager->flush();
        $this->customerPasskeyService->grantCreation($request->getSession(), $Customer);
    }

    /**
     * 確認リンクを無効にしたことを、変えた管理者に知らせる。本体は再送が要ることを案内しない。
     */
    public function onAdminCustomerEdit(EventArgs $event): void
    {
        $request = $event->getRequest();
        if ($request !== null && $this->customerChangeListener->hasRenewedActivationLink()) {
            $request->getSession()->getFlashBag()->add('eccube.admin.warning', 'ecauth_login40.admin.customer.activation_link_renewed');
        }
    }
}
