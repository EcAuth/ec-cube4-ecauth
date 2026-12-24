<?php

namespace Plugin\EcAuthLogin43\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Customer;
use Psr\Log\LoggerInterface;

/**
 * 会員（dtb_customer）と EcAuth の subject の紐付けを扱う。
 */
class CustomerSubjectService
{
    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(EntityManagerInterface $entityManager, LoggerInterface $logger)
    {
        $this->entityManager = $entityManager;
        $this->logger = $logger;
    }

    /**
     * 全会員の紐付けを解除する。お客様用の Client を別のものに変えたときに使う。
     *
     * 会員は件数が多いので、管理者（PasskeyAuthService::clearAllEcauthSubjects）と違い
     * 一括 UPDATE で行う。会員情報そのものは変わらないので update_date は動かさない。
     * EC-CUBE 本体の TransactionListener がリクエスト全体を 1 トランザクションに包むため、
     * この後の設定の保存に失敗すれば一緒に取り消される。
     *
     * @return int 解除した件数
     */
    public function clearAll(): int
    {
        $count = (int) $this->entityManager->createQueryBuilder()
            ->update(Customer::class, 'c')
            ->set('c.ecauth_subject', 'NULL')
            ->where('c.ecauth_subject IS NOT NULL')
            ->getQuery()
            ->execute();

        $this->logger->info('Cleared customer ecauth_subject for front client switch', ['customer_count' => $count]);

        return $count;
    }
}
