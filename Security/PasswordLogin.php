<?php

namespace Plugin\EcAuthLogin43\Security;

use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * ログインの成功が、パスワードを確かめたものかどうか。
 *
 * LoginSuccessEvent は、remember-me の Cookie だけでのログインでも発火する。パスワードの
 * 入力を本人確認とみなす処理は、必ずこれで確かめる。remember-me を除くのではなく、
 * パスワードを確かめたものだけを通す。認証の方法が増えたときに、黙って通さないため。
 */
class PasswordLogin
{
    public static function isVerified(LoginSuccessEvent $event): bool
    {
        $credentials = $event->getPassport()->getBadge(PasswordCredentials::class);

        return $credentials instanceof PasswordCredentials && $credentials->isResolved();
    }
}
