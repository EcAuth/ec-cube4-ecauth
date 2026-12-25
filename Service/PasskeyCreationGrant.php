<?php

namespace Plugin\EcAuthLogin43\Service;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * 会員のパスキーを 1 つ作ってよい、という許可。セッションに持たせる。
 *
 * ログイン中のセッションだけでパスキーを作れると、離席中の端末を触られただけで
 * 恒久的なログイン手段を足されてしまう。本人確認をした直後にだけ許可を出し、
 * 会員を固定したうえで、10 分で失効、1 つ作ったら終わりにする。
 */
class PasskeyCreationGrant
{
    public const LIFETIME_SECONDS = 600;

    private const SESSION_KEY = 'ecauth_customer_passkey_grant';

    public function grant(SessionInterface $session, int $customerId, ?int $now = null): void
    {
        $session->set(self::SESSION_KEY, [
            'customer_id' => $customerId,
            'expires_at' => ($now ?? time()) + self::LIFETIME_SECONDS,
        ]);
    }

    public function isGranted(SessionInterface $session, int $customerId, ?int $now = null): bool
    {
        $grant = $session->get(self::SESSION_KEY);

        return is_array($grant)
            && ($grant['customer_id'] ?? null) === $customerId
            && ($grant['expires_at'] ?? 0) > ($now ?? time());
    }

    /**
     * 許可した会員の ID。ログインしていない、会員登録の完了画面で使う。
     */
    public function getCustomerId(SessionInterface $session, ?int $now = null): ?int
    {
        $grant = $session->get(self::SESSION_KEY);
        $customerId = is_array($grant) ? ($grant['customer_id'] ?? null) : null;

        return is_int($customerId) && $this->isGranted($session, $customerId, $now) ? $customerId : null;
    }

    /**
     * パスキーを作り終えたら呼ぶ。ダイアログのキャンセルや登録の失敗では呼ばず、
     * 期限内なら本人確認をやり直さずに再試行できるようにする。
     */
    public function revoke(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }
}
