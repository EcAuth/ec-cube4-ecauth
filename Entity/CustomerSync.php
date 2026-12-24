<?php

namespace Plugin\EcAuthLogin43\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * EcAuth にまだ伝えていない、会員の退会・削除・メールアドレスの変更。送り終えたら行を消す。
 *
 * メールアドレスは持たず、送るときに会員から読む。
 *
 * @ORM\Table(name="plg_ecauth_login43_customer_sync")
 * @ORM\Entity
 */
class CustomerSync
{
    /**
     * @var int|null
     *
     * @ORM\Column(name="id", type="integer", options={"unsigned":true})
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="IDENTITY")
     */
    private $id;

    /**
     * @var string
     *
     * 変更があったときのお客様用 Client ID。設定を別の Client に変えた後に、
     * 前の Client の分を新しい Client に送らないために持つ。
     *
     * @ORM\Column(name="front_client_id", type="string", length=255)
     */
    private $front_client_id;

    /**
     * @var int
     *
     * 会員は削除されるので、外部キーにはしない。
     *
     * @ORM\Column(name="customer_id", type="integer", options={"unsigned":true})
     */
    private $customer_id;

    /**
     * @var string CustomerSyncPolicy::ACTION_*
     *
     * @ORM\Column(name="action", type="string", length=16)
     */
    private $action;

    /**
     * @var int
     *
     * @ORM\Column(name="attempts", type="integer", options={"unsigned":true,"default":0})
     */
    private $attempts = 0;

    /**
     * @var int 次に送ってよい時刻（UNIX 時間）
     *
     * @ORM\Column(name="next_attempt_at", type="bigint", options={"default":0})
     */
    private $next_attempt_at = 0;

    public function __construct(string $frontClientId, int $customerId, string $action)
    {
        $this->front_client_id = $frontClientId;
        $this->customer_id = $customerId;
        $this->action = $action;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
