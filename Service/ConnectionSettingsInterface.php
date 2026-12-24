<?php

namespace Plugin\EcAuthLogin43\Service;

/**
 * EcAuth への接続設定の読み取り。
 *
 * EC-CUBE のリポジトリに依存する実装を分け、API クライアントとトークン交換を
 * EC-CUBE 本体なしでユニットテストできるようにする。
 */
interface ConnectionSettingsInterface
{
    /**
     * 保存されている Base URL。許可リストの検証は使う側で行う。未設定なら空文字。
     */
    public function getBaseUrl(): string;

    /**
     * @param string $purpose ClientPurpose の定数
     */
    public function getClientId(string $purpose): string;

    /**
     * @param string $purpose ClientPurpose の定数
     */
    public function getClientSecret(string $purpose): string;
}
