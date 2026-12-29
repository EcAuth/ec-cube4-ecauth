<?php

namespace Plugin\EcAuthLogin43\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Eccube\Entity\Customer;
use Eccube\Entity\Master\CustomerStatus;
use Eccube\Util\StringUtil;
use Plugin\EcAuthLogin43\Entity\Config;
use Plugin\EcAuthLogin43\Entity\CustomerSync;
use Plugin\EcAuthLogin43\Service\CustomerSyncPolicy;

/**
 * 会員の退会・削除・メールアドレスの変更を見つけて、EcAuth に送る予定として記録する。
 *
 * 画面のイベントではなく保存のときに見つけるので、マイページ・管理画面・他のプラグインの
 * どこから変えても漏れない。会員の変更と同じトランザクションに入るため、変更が取り消されれば
 * 記録も消える（管理画面の会員削除は、受注があって失敗したときも完了イベントが起きる）。
 */
class CustomerChangeListener
{
    /**
     * @var bool
     */
    private $recorded = false;

    /**
     * @var bool
     */
    private $activationLinkRenewed = false;

    public function onFlush(OnFlushEventArgs $args): void
    {
        // EC-CUBE 4.2.1 が使う Doctrine ORM 2.11 には getObjectManager() が無い。
        $entityManager = method_exists($args, 'getObjectManager') ? $args->getObjectManager() : $args->getEntityManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        $actions = [];
        $emailChanged = [];
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Customer) {
                $changes = $unitOfWork->getEntityChangeSet($entity);
                if (isset($changes['email'])) {
                    $emailChanged[] = $entity;
                }
                $action = $this->detectUpdate($entity, $changes);
                if ($action !== null) {
                    $actions[] = [$entity, $action];
                }
            }
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Customer) {
                $actions[] = [$entity, CustomerSyncPolicy::ACTION_DELETE];
            }
        }
        // お客様用を一度も設定していない店舗でも行う。変えずにおくと、後で設定したときに、変える前の
        // アドレスに届いたリンクで、変えた後のアドレスが確認済みになる。
        foreach ($emailChanged as $Customer) {
            $this->renewActivationLink($entityManager, $unitOfWork, $Customer);
        }
        if ($actions === []) {
            return;
        }

        $Config = $entityManager->find(Config::class, 1);
        // お客様用の設定を一時的に空にしている間の変更も記録し、同じ Client ID に戻したときに送る。
        // 一度も設定していない店舗では、どちらも空なので記録しない。
        $clientId = $Config ? (string) ($Config->getFrontClientId() ?: $Config->getFrontSubjectClientId()) : '';
        if ($clientId === '') {
            return;
        }
        foreach ($actions as [$Customer, $action]) {
            $this->record($entityManager, $unitOfWork, $clientId, $Customer, $action);
        }
    }

    /**
     * このリクエストで記録したものがあるか
     */
    public function hasRecorded(): bool
    {
        return $this->recorded;
    }

    /**
     * このリクエストで、仮会員の確認リンクを無効にしたか
     */
    public function hasRenewedActivationLink(): bool
    {
        return $this->activationLinkRenewed;
    }

    /**
     * 変える前のメールアドレスに届いた確認リンクを、使えなくする。
     *
     * リンクを開くと、その時点のメールアドレスを確認済みとする（CustomerEntryListener）。
     * リンクが古いままだと、変えた後のメールアドレスを、受け取っていない人が確認済みにできる。
     * 本会員の値は使われないが、後で仮会員に戻されることがあるので、状態によらず変える。
     */
    private function renewActivationLink(EntityManagerInterface $entityManager, UnitOfWork $unitOfWork, Customer $Customer): void
    {
        $Customer->setSecretKey(StringUtil::random(32));
        $unitOfWork->recomputeSingleEntityChangeSet($entityManager->getClassMetadata(Customer::class), $Customer);

        $Status = $Customer->getStatus();
        if ($Status !== null && (int) $Status->getId() === CustomerStatus::PROVISIONAL) {
            $this->activationLinkRenewed = true;
        }
    }

    /**
     * @param array<string, array{0: mixed, 1: mixed}> $changes
     */
    private function detectUpdate(Customer $Customer, array $changes): ?string
    {
        $Status = $Customer->getStatus();
        if ($Status !== null && (int) $Status->getId() === CustomerStatus::WITHDRAWING) {
            // 退会ではメールアドレスもダミーに変わる。退会だけを送る。
            return isset($changes['Status']) ? CustomerSyncPolicy::ACTION_DELETE : null;
        }

        // パスキーを使っていない会員のメールアドレスは EcAuth に送らない。
        return isset($changes['email']) && (string) $Customer->getEcauthSubject() !== ''
            ? CustomerSyncPolicy::ACTION_EMAIL
            : null;
    }

    private function record(
        EntityManagerInterface $entityManager,
        UnitOfWork $unitOfWork,
        string $clientId,
        Customer $Customer,
        string $action
    ): void {
        $CustomerSync = new CustomerSync($clientId, (int) $Customer->getId(), $action);
        $entityManager->persist($CustomerSync);
        $unitOfWork->computeChangeSet($entityManager->getClassMetadata(CustomerSync::class), $CustomerSync);
        $this->recorded = true;
    }
}
