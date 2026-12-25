<?php

namespace Plugin\EcAuthLogin43\Service;

/**
 * 会員が確認メールのリンクを開いて確かめたメールアドレスかどうかの判定。
 *
 * 確認済みとして EcAuth に送ると、同じメールアドレスの確認済みユーザーに統合される。
 * 他人のユーザーに統合されないよう、記録が無い会員やアドレスを変えた会員は未確認とする。
 */
class VerifiedEmail
{
    public static function hash(string $email): string
    {
        return hash('sha256', $email);
    }

    public static function matches(?string $verifiedHash, string $email): bool
    {
        return $verifiedHash !== null && $verifiedHash !== '' && hash_equals($verifiedHash, self::hash($email));
    }
}
