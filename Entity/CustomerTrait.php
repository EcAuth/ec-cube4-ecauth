<?php

namespace Plugin\EcAuthLogin43\Entity;

use Doctrine\ORM\Mapping as ORM;
use Eccube\Annotation\EntityExtension;

/**
 * @EntityExtension("Eccube\Entity\Customer")
 */
trait CustomerTrait
{
    /**
     * @var string|null
     *
     * EcAuth が発行した会員の subject。id_token の sub で会員を引くため、
     * MemberTrait と同じ理由で UNIQUE にする（null は複数許容）。
     *
     * @ORM\Column(name="ecauth_subject", type="string", length=255, nullable=true, unique=true)
     */
    private $ecauth_subject;

    /**
     * @var string|null
     *
     * 会員が確認メールのリンクを開いて確認したメールアドレスの SHA-256。
     * 現在のメールアドレスのハッシュと一致するときだけ確認済みとみなすので、
     * メールアドレスを変えれば自動的に未確認へ戻る。
     *
     * @ORM\Column(name="ecauth_verified_email_hash", type="string", length=64, nullable=true)
     */
    private $ecauth_verified_email_hash;

    /**
     * @return string|null
     */
    public function getEcauthSubject()
    {
        return $this->ecauth_subject;
    }

    /**
     * @param string|null $ecauth_subject
     *
     * @return $this
     */
    public function setEcauthSubject($ecauth_subject)
    {
        $this->ecauth_subject = $ecauth_subject;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getEcauthVerifiedEmailHash()
    {
        return $this->ecauth_verified_email_hash;
    }

    /**
     * @param string|null $ecauth_verified_email_hash
     *
     * @return $this
     */
    public function setEcauthVerifiedEmailHash($ecauth_verified_email_hash)
    {
        $this->ecauth_verified_email_hash = $ecauth_verified_email_hash;

        return $this;
    }
}
