<?php

namespace Plugin\EcAuthLogin43\Service;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * 会員のパスキーログインの途中経過。
 *
 * コールバックの URL は管理者用と共通なので、state がここに保存した値と一致するかで
 * 会員のログインかどうかを見分ける。管理者用（ecauth_state）とはキーを分ける。
 */
class CustomerLoginSession
{
    /** ログイン画面 */
    public const SCREEN_MYPAGE = 'mypage';
    /** 購入手続き中のログイン画面 */
    public const SCREEN_SHOPPING = 'shopping';

    private const CEREMONY_KEY = 'ecauth_customer_login_ceremony';
    private const CALLBACK_KEY = 'ecauth_customer_login_callback';

    /**
     * ブラウザから受け取るのは画面の名前だけ。知らない値はログイン画面として扱う。
     */
    public static function normalizeScreen(?string $screen): string
    {
        return $screen === self::SCREEN_SHOPPING ? self::SCREEN_SHOPPING : self::SCREEN_MYPAGE;
    }

    public function begin(SessionInterface $session, string $sessionId, string $screen): void
    {
        $session->set(self::CEREMONY_KEY, ['session_id' => $sessionId, 'screen' => $screen]);
    }

    /**
     * @return array{session_id: string, screen: string}|null 1 回だけ取り出せる
     */
    public function takeCeremony(SessionInterface $session): ?array
    {
        $ceremony = $session->get(self::CEREMONY_KEY);
        $session->remove(self::CEREMONY_KEY);

        return is_array($ceremony) ? $ceremony : null;
    }

    public function waitForCallback(SessionInterface $session, string $state, string $codeVerifier, string $screen): void
    {
        $session->set(self::CALLBACK_KEY, ['state' => $state, 'code_verifier' => $codeVerifier, 'screen' => $screen]);
    }

    /**
     * @return array{state: string, code_verifier: string, screen: string}|null
     *                                                                          state が一致したときだけ返す。一致したものは 1 回だけ取り出せる
     */
    public function takeCallback(SessionInterface $session, string $state): ?array
    {
        $callback = $session->get(self::CALLBACK_KEY);
        if ($state === '' || !is_array($callback) || !hash_equals($callback['state'], $state)) {
            return null;
        }
        $session->remove(self::CALLBACK_KEY);

        return $callback;
    }
}
