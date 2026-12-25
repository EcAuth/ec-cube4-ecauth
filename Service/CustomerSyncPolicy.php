<?php

namespace Plugin\EcAuthLogin43\Service;

/**
 * 会員の変更を EcAuth に送るかどうかと、送り直す間隔の決まり。
 */
class CustomerSyncPolicy
{
    /** 退会・削除 */
    public const ACTION_DELETE = 'delete';
    /** メールアドレスの変更 */
    public const ACTION_EMAIL = 'email';

    private const FIRST_RETRY_SECONDS = 60;
    private const MAX_RETRY_SECONDS = 86400;

    /**
     * 記録してから送るまでに会員の状態が変わることがあるので、送る直前に確かめる。
     *
     * 会員に ecauth_subject があるかは見ない。お客様用の Client を別のものに変えて戻すと、
     * EcAuth には残っていても、会員がマイページを開くまで空になっているため。EcAuth は、
     * 知らない会員の変更には何もしない。
     *
     * @param bool $active 会員が残っていて、退会していない
     */
    public static function shouldSend(string $action, bool $active): bool
    {
        if ($action === self::ACTION_DELETE) {
            // 退会を取り消された会員のパスキーを消さない
            return !$active;
        }

        return $action === self::ACTION_EMAIL && $active;
    }

    /**
     * @param int $attempts これまでに送った回数（今回を含む）
     */
    public static function retryDelay(int $attempts): int
    {
        // 1 分、4 分、16 分、約 1 時間、約 4 時間、約 17 時間、以降は 1 日
        return (int) min(self::FIRST_RETRY_SECONDS * 4 ** min(max($attempts, 1) - 1, 10), self::MAX_RETRY_SECONDS);
    }
}
