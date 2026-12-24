<?php

namespace Plugin\EcAuthLogin43\Service;

/**
 * 設定画面で入力された Client ID が、欄の用途と接続先に合っているかを判定する。
 *
 * EC-CUBE / Symfony に依存しない純粋な判定のみを置く（TenantChangePolicy と同じ理由）。
 */
class FrontClientPolicy
{
    /** 管理者用と同じ接続先 */
    public const TENANT_MATCH = 'match';

    /** 管理者用とは別の接続先 */
    public const TENANT_MISMATCH = 'mismatch';

    /** EcAuth に存在しない Client ID */
    public const TENANT_NOT_FOUND = 'not_found';

    /** 確かめられなかった（URL を手動指定する開発環境や、通信の失敗） */
    public const TENANT_UNVERIFIED = 'unverified';

    /**
     * Client ID の形から用途を判定する。
     *
     * EcAuth は管理者用を `ec-{組織コード}-{32 桁の 16 進}`、お客様用を
     * `ec-{組織コード}-front-{32 桁の 16 進}` で採番する。組織コード自体が `-front` で
     * 終わるサイトの管理者用は後者と見分けが付かないので、組織コード（client-resolve の
     * tenant_name）が分かるときはそれを取り除いてから判定する。
     *
     * @return string|null ClientPurpose の定数。どちらの形でもなければ null（手動で作った Client）
     */
    public function detectPurpose(?string $clientId, ?string $tenantName = null): ?string
    {
        $clientId = trim((string) $clientId);
        $prefix = 'ec-'.$tenantName.'-';
        if ((string) $tenantName !== '' && strpos($clientId, $prefix) === 0) {
            $suffix = substr($clientId, strlen($prefix));
            if (preg_match('/\Afront-[0-9a-f]{32}\z/', $suffix)) {
                return ClientPurpose::FRONT;
            }
            if (preg_match('/\A[0-9a-f]{32}\z/', $suffix)) {
                return ClientPurpose::ADMIN;
            }
        }

        if (!preg_match('/\Aec-.+-[0-9a-f]{32}\z/', $clientId)) {
            return null;
        }

        return preg_match('/-front-[0-9a-f]{32}\z/', $clientId) ? ClientPurpose::FRONT : ClientPurpose::ADMIN;
    }

    /**
     * お客様用の Client が、管理者用と同じ接続先かを判定する。
     *
     * 保存する Base URL ではなく client-resolve の結果どうしを比べるのは、URL を手動指定
     * している環境では、保存する URL と解決結果が元々一致しないため。
     *
     * @param array{success: bool, status: int, base_url?: string} $adminResolved 管理者用の解決結果
     * @param array{success: bool, status: int, base_url?: string} $frontResolved お客様用の解決結果
     * @param string $baseUrl 保存する Base URL（正規化済み）
     */
    public function checkTenant(array $adminResolved, array $frontResolved, string $baseUrl): string
    {
        if ($frontResolved['success']) {
            $expected = $adminResolved['success'] ? ($adminResolved['base_url'] ?? '') : $baseUrl;

            return $this->sameUrl($expected, $frontResolved['base_url'] ?? '')
                ? self::TENANT_MATCH
                : self::TENANT_MISMATCH;
        }

        // 管理者用は見つかるのにお客様用だけ存在しない場合に限り、入力の誤りと断定できる。
        if ($adminResolved['success'] && $frontResolved['status'] === 404) {
            return self::TENANT_NOT_FOUND;
        }

        return self::TENANT_UNVERIFIED;
    }

    private function sameUrl(string $a, string $b): bool
    {
        return rtrim(strtolower(trim($a)), '/') === rtrim(strtolower(trim($b)), '/');
    }
}
