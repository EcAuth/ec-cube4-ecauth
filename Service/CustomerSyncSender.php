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
    /** 応答の後に送るときの、全体の時間の目安。超えたら残りは次の機会に回す */
    private const TIME_BUDGET_SECONDS = 5;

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
     * 時刻の来たものから順に送る。1 件でも失敗したら、残りは次の機会に回す。
     *
     * 失敗したものは次の時刻が後ろにずれるので、送れないものが 1 件あっても、次の機会には
     * 残りが先に送られる。
     *
     * @param bool $ignoreSchedule 送り直しの時刻を待たず、時間も限らずに送る（コマンド用）
     *
     * @return array{processed: int, failed: bool} 送り終えた件数（送る必要が無くなったものを含む）と、失敗の有無
     */
    public function send(int $limit, bool $ignoreSchedule = false): array
    {
        $clientId = $this->settings->getClientId(ClientPurpose::FRONT);
        if ($clientId === '') {
            return ['processed' => 0, 'failed' => false];
        }

        $connection = $this->entityManager->getConnection();
        $query = $connection->createQueryBuilder()
            ->select('id', 'customer_id', 'action', 'attempts')
            ->from($this->table(CustomerSync::class))
            ->where('front_client_id = :client_id')
            ->setParameter('client_id', $clientId)
            ->orderBy('next_attempt_at')
            ->addOrderBy('id')
            ->setMaxResults($limit);
        if (!$ignoreSchedule) {
            $query->andWhere('next_attempt_at <= :now')->setParameter('now', time());
        }

        $processed = 0;
        $startedAt = microtime(true);
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            if (!$ignoreSchedule && microtime(true) - $startedAt >= self::TIME_BUDGET_SECONDS) {
                break;
            }
            if (!$this->claim($connection, $row)) {
                continue;
            }
            // コマンドから動かしたときは自動コミットなので、行ロックのために始める。
            if (!$connection->isTransactionActive()) {
                $connection->beginTransaction();
            }
            $succeeded = $this->sendOne($connection, $row);
            if ($succeeded) {
                $connection->delete($this->table(CustomerSync::class), ['id' => $row['id']]);
            }
            $this->commit($connection);
            if (!$succeeded) {
                return ['processed' => $processed, 'failed' => true];
            }
            ++$processed;
        }

        return ['processed' => $processed, 'failed' => false];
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
     * 会員の行をロックしたまま送る。呼び出し側が確定するまで、この会員の変更は待たされる。
     *
     * ロックしないと、状態を読んでから送り終えるまでの間に退会が取り消されて有効な会員の
     * パスキーを消したり、続けて変えたメールアドレスが古いほうで上書きされたりする。
     * 待たせる時間は、通信の打ち切り（services.yaml）までに収まる。
     *
     * @param array<string, mixed> $row
     */
    private function sendOne(Connection $connection, array $row): bool
    {
        $sql = $connection->createQueryBuilder()
            ->select('email', 'customer_status_id', 'ecauth_subject')
            ->from($this->table(Customer::class))
            ->where('id = :id')
            ->getSQL();
        $customer = $connection->fetchAssociative(
            $sql.' '.$connection->getDatabasePlatform()->getForUpdateSQL(),
            ['id' => $row['customer_id']],
        );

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
     * コマンドから動かしたときは、自分で始めたものだけを確定する。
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
