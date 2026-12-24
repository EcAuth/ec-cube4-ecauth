<?php

namespace Plugin\EcAuthLogin43\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

/**
 * パスキーで確かめた会員を、UserAuthenticatorInterface::authenticateUser() でログインさせるための部品。
 *
 * 検証はコールバックで済ませているので、ファイアウォールには登録しない。
 * InteractiveAuthenticatorInterface を実装するのは、本体の SecurityListener が
 * InteractiveLoginEvent でカートを統合しているため。
 */
class CustomerPasskeyAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    public function supports(Request $request): ?bool
    {
        return false;
    }

    public function authenticate(Request $request): Passport
    {
        throw new \LogicException('This authenticator is only used through UserAuthenticatorInterface::authenticateUser().');
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return null;
    }

    public function isInteractive(): bool
    {
        return true;
    }
}
