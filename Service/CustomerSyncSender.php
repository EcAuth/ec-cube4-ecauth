<?php

namespace Plugin\EcAuthLogin40\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Customer;
use Eccube\Entity\Master\CustomerStatus;
use Plugin\EcAuthLogin40\Entity\CustomerSync;
use Psr\Log\LoggerInterface;

/**
 * 記録しておいた会員の変更を EcAuth に送る。
 *
 * EcAuth の API は何度呼んでも結果が同じなので、送った後に行を消せなくても、送り直せば済む。
 * 応答を返した後の、エンティティの状態が分からない場面で動くので、ORM を通さずに読み書きする。
 * メソッドは、4.0 の DBAL 2.9 と 4.1 の 2.13 の両方にあるものを使う（fetchAllAssociative などは 2.11 から）。
 */
class CustomerSyncSender
{
    /**
     * 応答の後に送るとき、次の 1 件を始めてよい時間。始めた 1 件は途中で止めないので、全体では
     * これにロック待ちと通信の打ち切り（services.yaml）を足した時間が上限になる。
     */
    private const TIME_BUDGET_SECONDS = 5;

    /** 応答の後に送るときの、会員の行のロックを待つ時間 */
    private const LOCK_WAIT_SECONDS = 2;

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
        $this->settings->reload();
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
        foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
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
            try {
                if (!$ignoreSchedule) {
                    $this->limitLockWait($connection);
                }
                $customer = $this->lockCustomer($connection, $row['customer_id']);
                // お客様用の Client を変えると会員の紐付けが変わる。ロックを待つ間に変わっていたら、
                // 前の Client に新しい情報を送らない。行は、元の Client に戻したときのために残す。
                $this->settings->reload();
                if ($this->settings->getClientId(ClientPurpose::FRONT) !== $clientId) {
                    $connection->rollBack();
                    break;
                }
                $succeeded = $this->sendOne($row, $customer);
                if ($succeeded) {
                    $connection->delete($this->table(CustomerSync::class), ['id' => $row['id']]);
                }
                $this->commit($connection);
            } catch (\Throwable $e) {
                // claim() が確定した後に始めたトランザクションなので、他の変更は巻き込まない。
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                throw $e;
            }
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
            ->execute()
            ->fetchColumn();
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
            ['id' => $row['id'], 'attempts' => $attempts]
        );
        $this->commit($connection);

        return $claimed === 1;
    }

    /**
     * 応答の後に送るときは、管理画面などが会員の行を長くロックしていても、待ち続けない。
     * 超えると例外になり、次の機会に送り直す。
     */
    private function limitLockWait(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof PostgreSqlPlatform) {
            $connection->executeUpdate(sprintf("SET LOCAL lock_timeout = '%ds'", self::LOCK_WAIT_SECONDS));
        } elseif ($platform instanceof MySqlPlatform) {
            $connection->executeUpdate(sprintf('SET SESSION innodb_lock_wait_timeout = %d', self::LOCK_WAIT_SECONDS));
        }
    }

    /**
     * 会員の行をロックして読む。呼び出し側が確定するまで、この会員の変更は待たされる。
     *
     * ロックしないと、状態を読んでから送り終えるまでの間に退会が取り消されて有効な会員の
     * パスキーを消したり、続けて変えたメールアドレスが古いほうで上書きされたりする。
     * 待たせる時間は、通信の打ち切り（services.yaml）までに収まる。
     *
     * @param mixed $customerId
     *
     * @return array<string, mixed>|null 削除されていれば null
     */
    private function lockCustomer(Connection $connection, $customerId): ?array
    {
        $sql = $connection->createQueryBuilder()
            ->select('email', 'customer_status_id')
            ->from($this->table(Customer::class))
            ->where('id = :id')
            ->getSQL();

        return $connection->fetchAssoc(
            $sql.' '.$connection->getDatabasePlatform()->getForUpdateSQL(),
            ['id' => $customerId]
        ) ?: null;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $customer
     */
    private function sendOne(array $row, ?array $customer): bool
    {
        $active = $customer !== null && (int) $customer['customer_status_id'] !== CustomerStatus::WITHDRAWING;
        if (!CustomerSyncPolicy::shouldSend($row['action'], $active)) {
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
