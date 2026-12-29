<?php

namespace Plugin\EcAuthLogin40\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * 会員がパスワードを入力してログインしたかの判定。
 */
class PasswordLogin
{
    /** 本体のログインフォームの送信先（security.yaml の form_login.check_path） */
    private const LOGIN_ROUTE = 'mypage_login';

    /**
     * 「次回から自動的にログインする」（RememberMeToken）、パスキーでのログイン（コールバックの URL）、
     * 会員登録の直後の自動ログインでは、パスワードを確かめていないので false を返す。
     */
    public static function isVerified(TokenInterface $token, string $method, ?string $route): bool
    {
        return $token instanceof UsernamePasswordToken
            && $token->getProviderKey() === CustomerLogin::FIREWALL
            && $method === 'POST'
            && $route === self::LOGIN_ROUTE;
    }
}
