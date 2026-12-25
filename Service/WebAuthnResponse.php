<?php

namespace Plugin\EcAuthLogin43\Service;

use Symfony\Component\HttpFoundation\Request;

/**
 * ブラウザから届いた WebAuthn の応答を、EcAuth に渡せる形にする。
 */
class WebAuthnResponse
{
    /**
     * @return array<string, mixed>|null 本文が不正なら null
     */
    public static function fromRequest(Request $request): ?array
    {
        $data = json_decode((string) $request->getContent(), true);
        if (!is_array($data) || !isset($data['response']) || !is_array($data['response'])) {
            return null;
        }

        return self::restoreEmptyObjects($data['response']);
    }

    /**
     * json_decode($str, true) は JSON の空オブジェクト {} を PHP の空配列 [] に変換する。
     * そのまま json_encode すると [] (JSON 配列) になり、Fido2.NetLib のデシリアライズが
     * 失敗する。clientExtensionResults は常にオブジェクトなので、stdClass に戻す。
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    public static function restoreEmptyObjects(array $response): array
    {
        if (($response['clientExtensionResults'] ?? null) === []) {
            $response['clientExtensionResults'] = new \stdClass();
        }

        return $response;
    }
}
