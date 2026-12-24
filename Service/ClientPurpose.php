<?php

namespace Plugin\EcAuthLogin43\Service;

/**
 * EcAuth の Client の用途。
 *
 * 管理者用とお客様用は別の Client なので、トークン交換と ID トークンの検証では
 * どちらの Client かを必ず揃える。
 */
final class ClientPurpose
{
    /** 管理画面のパスキー（B2B） */
    public const ADMIN = 'admin';

    /** 会員のパスキー（B2C） */
    public const FRONT = 'front';

    private function __construct()
    {
    }
}
