<?php

namespace Plugin\EcAuthLogin43\Service;

/**
 * パスワードを決めずに会員登録した人のための、誰も知らないパスワード。
 *
 * dtb_customer.password は必須なので、何かを入れる必要がある。店舗が決めた長さと文字の
 * 条件を満たすものを作り、画面やメールには出さない。
 */
class UnusablePassword
{
    private const CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    private const SYMBOLS = '!#$%&*+-.=?@_';
    private const LENGTH = 40;
    private const MAX_ATTEMPTS = 100;

    /**
     * @param string|null $pattern 店舗が決めた文字の条件（正規表現）
     *
     * @return string|null 条件を満たすものを作れなければ null
     */
    public static function generate(int $minLength, int $maxLength, ?string $pattern): ?string
    {
        $length = min(max(self::LENGTH, $minLength), $maxLength);
        // 記号を禁じる店舗と、必須にする店舗のどちらでも作れるようにする
        foreach ([self::CHARS, self::CHARS.self::SYMBOLS] as $chars) {
            for ($i = 0; $i < self::MAX_ATTEMPTS; ++$i) {
                $password = '';
                while (strlen($password) < $length) {
                    $password .= $chars[random_int(0, strlen($chars) - 1)];
                }
                if ($pattern === null || preg_match($pattern, $password) === 1) {
                    return $password;
                }
            }
        }

        return null;
    }
}
