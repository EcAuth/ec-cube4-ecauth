<?php

namespace Plugin\EcAuthLogin40\Service;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * パスワードでログインした直後に、パスキーの設定を勧めるかどうか。
 *
 * 勧めるのは、マイページのログイン画面からパスワードでログインし、まだパスキーを
 * 持たず、ブラウザがパスキーに対応していて、「今はしない」を選んでいない会員だけ。
 * 購入手続きの途中のログインでは勧めない（買い物を止めない）。
 */
class PasskeySetupPrompt
{
    /**
     * ログイン画面のスクリプトが、パスキーに対応したブラウザでだけフォームに足す項目。
     * マイページのログイン画面でだけ足すので、購入手続きのログインと、パスキーでのログイン
     * （フォームを送らない）には付かない。
     */
    public const SUPPORT_FIELD = 'ecauth_passkey_supported';

    /** 「今はしない」を覚えておく Cookie。端末ごとに覚えれば足りるので、DB には持たない */
    public const LATER_COOKIE = 'ecauth_passkey_setup_later';

    public const LATER_SECONDS = 2592000;

    private const SESSION_KEY = 'ecauth_customer_passkey_setup_target';

    /**
     * @param bool $passwordVerified このログインで、パスワードを確かめた
     * @param bool $available お客様用の接続設定が済んでいる
     * @param bool $supported ログイン画面のスクリプトが、対応しているブラウザだと知らせてきた
     * @param bool $linked 会員が EcAuth に紐付いている（パスキーを作ったことがある）
     * @param bool $postponed 「今はしない」を選んでから 30 日が過ぎていない
     */
    public function shouldPrompt(bool $passwordVerified, bool $available, bool $supported, bool $linked, bool $postponed): bool
    {
        return $passwordVerified && $available && $supported && !$linked && !$postponed;
    }

    /**
     * 案内の後に進む、ログイン後に本来進むはずだった画面を覚える。
     */
    public function rememberTarget(SessionInterface $session, string $url): void
    {
        $session->set(self::SESSION_KEY, $url);
    }

    /**
     * 覚えた画面を取り出して忘れる。覚えていなければ $default
     */
    public function takeTarget(SessionInterface $session, string $default): string
    {
        $url = $session->remove(self::SESSION_KEY);

        return is_string($url) && $url !== '' ? $url : $default;
    }
}
