<?php

namespace Plugin\EcAuthLogin43\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Customer;
use Eccube\Entity\Master\CustomerStatus;
use Plugin\EcAuthLogin43\Entity\CustomerSync;
use Psr\Log\LoggerInterface;

/**
 * 記録しておいた会員の変更を EcAuth に送る。
 *
 * EcAuth の API は何度呼んでも結果が同じなので、送った後に行を消せなくても、送り直せば済む。
 * 応答を返した後の、エンティティの状態が分からない場面で動くので、ORM を通さずに読み書きする。
 */
class CustomerSyncSender
{
    /**
     * @var EcAuthApiClient 待ち時間を短くしたもの（services.yaml）
     */
    private $apiClient;

    /**
     * @var ConnectionSettingsInterface
     */
    private $settings;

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
        ConnectionSettingsInterface $settings,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger
    ) {
        $this->apiClient = $apiClient;
        $this->settings = $settings;
        $this->entityManager = $entityManager;
        $this->logger = $logger;
    }

    /**
     * 時刻の来たものを古い順に送る。1 件でも失敗したら、残りは次の機会に回す。
     *
     * @param bool $ignoreSchedule 送り直しの時刻を待たずに送る
     *
     * @return bool 失敗が無ければ true
     */
    public function send(int $limit, bool $ignoreSchedule = false): bool
    {
        $clientId = $this->settings->getClientId(ClientPurpose::FRONT);
        if ($clientId === '') {
            return true;
        }

        $connection = $this->entityManager->getConnection();
        $query = $connection->createQueryBuilder()
            ->select('id', 'customer_id', 'action', 'attempts')
            ->from($this->table(CustomerSync::class))
            ->where('front_client_id = :client_id')
            ->setParameter('client_id', $clientId)
            ->orderBy('id')
            ->setMaxResults($limit);
        if (!$ignoreSchedule) {
            $query->andWhere('next_attempt_at <= :now')->setParameter('now', time());
        }

        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            if (!$this->claim($connection, $row)) {
                continue;
            }
            if (!$this->sendOne($connection, $row)) {
                return false;
            }
            $connection->delete($this->table(CustomerSync::class), ['id' => $row['id']]);
            $this->commit($connection);
        }

        return true;
    }

    public function countPending(): int
    {
        return (int) $this->entityManager->getConnection()->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($this->table(CustomerSync::class))
            ->where('front_client_id = :client_id')
            ->setParameter('client_id', $this->settings->getClientId(ClientPurpose::FRONT))
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * 送る前に次の時刻を書いておく。同時に動いた他の処理と二重に送らず、途中で止まっても送り直せる。
     *
     * @param array<string, mixed> $row
     */
    private function claim(Connection $connection, array $row): bool
    {
        $attempts = (int) $row['attempts'];
        $claimed = $connection->update(
            $this->table(CustomerSync::class),
            ['attempts' => $attempts + 1, 'next_attempt_at' => time() + CustomerSyncPolicy::retryDelay($attempts + 1)],
            ['id' => $row['id'], 'attempts' => $attempts],
        );
        $this->commit($connection);

        return $claimed === 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function sendOne(Connection $connection, array $row): bool
    {
        $customer = $connection->createQueryBuilder()
            ->select('email', 'customer_status_id', 'ecauth_subject')
            ->from($this->table(Customer::class))
            ->where('id = :id')
            ->setParameter('id', $row['customer_id'])
            ->executeQuery()
            ->fetchAssociative();
        // 読み取りで始まったトランザクションを、通信の間ずっと開いたままにしない
        $this->commit($connection);

        $active = $customer !== false && (int) $customer['customer_status_id'] !== CustomerStatus::WITHDRAWING;
        $linked = $customer !== false && (string) $customer['ecauth_subject'] !== '';
        if (!CustomerSyncPolicy::shouldSend($row['action'], $active, $linked)) {
            return true;
        }

        $customerId = (string) $row['customer_id'];
        $result = $row['action'] === CustomerSyncPolicy::ACTION_DELETE
            ? $this->apiClient->customerDelete($customerId)
            : $this->apiClient->customerChangeEmail($customerId, (string) $customer['email']);
        if ($result['status'] === 200) {
            return true;
        }
        $this->logger->warning('Failed to send customer change to EcAuth. Will retry.', [
            'customer_id' => $customerId,
            'action' => $row['action'],
            'status' => $result['status'],
            'attempts' => (int) $row['attempts'] + 1,
        ]);

        return false;
    }

    /**
     * 本体の TransactionListener が自動コミットを切っているので、リクエストの中では自分で確定する。
     * コマンドから動かしたときは自動で確定している。
     */
    private function commit(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            $connection->commit();
        }
    }

    private function table(string $class): string
    {
        return $this->entityManager->getClassMetadata($class)->getTableName();
    }
}
