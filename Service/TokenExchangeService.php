<?php

namespace Plugin\EcAuthLogin43\Service;

use Psr\Log\LoggerInterface;

/**
 * 認可コードをトークンに交換し、検証済みの sub を取り出す。
 *
 * 管理者用とお客様用で使う Client が違うだけなので、トークン交換と ID トークンの検証
 * （aud の照合）を同じ用途で行うことをここで保証する。
 */
class TokenExchangeService
{
    /**
     * @var EcAuthApiClient
     */
    private $apiClient;

    /**
     * @var IdTokenVerifier
     */
    private $idTokenVerifier;

    /**
     * @var BaseUrlValidator
     */
    private $baseUrlValidator;

    /**
     * @var ConnectionSettingsInterface
     */
    private $settings;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        EcAuthApiClient $apiClient,
        IdTokenVerifier $idTokenVerifier,
        BaseUrlValidator $baseUrlValidator,
        ConnectionSettingsInterface $settings,
        LoggerInterface $logger
    ) {
        $this->apiClient = $apiClient;
        $this->idTokenVerifier = $idTokenVerifier;
        $this->baseUrlValidator = $baseUrlValidator;
        $this->settings = $settings;
        $this->logger = $logger;
    }

    /**
     * @param string $purpose ClientPurpose の定数
     *
     * @return array{sub: string, access_token: string|null}|null 失敗時は null
     */
    public function exchange(string $purpose, string $code, string $redirectUri, ?string $codeVerifier): ?array
    {
        // レスポンス本文には access_token / id_token / refresh_token 等が含まれ得る。
        // 失敗時でも provider 実装によっては部分的な値が混入する可能性があるため、
        // ここでは body 全体ではなく OAuth 標準のエラーフィールド + キー一覧のみ出す。
        // 完全な redact 済みレスポンスは EcAuthApiClient::sendAndDecode 側で別途記録される。
        $result = $this->apiClient->exchangeToken($code, $redirectUri, $codeVerifier, $purpose);
        $data = $result['data'];
        if ($result['status'] !== 200) {
            $this->logger->error('EcAuth token exchange failed', [
                'status' => $result['status'],
                'client_purpose' => $purpose,
                'redirect_uri' => $redirectUri,
                'response_error' => isset($data['error']) && is_scalar($data['error']) ? (string) $data['error'] : null,
                'response_error_description' => isset($data['error_description']) && is_scalar($data['error_description'])
                    ? (string) $data['error_description']
                    : null,
                'response_keys' => array_keys($data),
            ]);

            return null;
        }

        $idToken = $data['id_token'] ?? null;
        if (!is_string($idToken) || $idToken === '') {
            $this->logger->error('EcAuth token response missing id_token', [
                'response_keys' => array_keys($data),
            ]);

            return null;
        }

        $sub = $this->verifyIdTokenAndExtractSub($idToken, $purpose);
        if ($sub === null) {
            $this->logger->error('ID token verification failed', ['client_purpose' => $purpose]);

            return null;
        }

        $accessToken = $data['access_token'] ?? null;

        return ['sub' => $sub, 'access_token' => is_string($accessToken) ? $accessToken : null];
    }

    /**
     * ID Token (JWT) を検証し、sub クレームを取得する。
     *
     * sub はこの後ユーザーの引き当てとセッション確立に直結するため、
     * 署名・iss・aud・exp をすべて検証してからでなければ採用してはいけない
     * （EcAuthDocs #101）。Base URL は JWKS の取得先と iss の期待値の両方に
     * なるので、許可リストを通ったものだけを信頼の起点にする。
     */
    private function verifyIdTokenAndExtractSub(string $idToken, string $purpose): ?string
    {
        $configured = $this->settings->getBaseUrl();
        if ($configured === '') {
            $this->logger->error('EcAuth Base URL is not configured; refusing to verify ID token');

            return null;
        }

        $baseUrl = $this->baseUrlValidator->normalize($configured);
        if ($baseUrl === null) {
            $this->logger->error('EcAuth Base URL is not allowed; refusing to verify ID token');

            return null;
        }

        $payload = $this->idTokenVerifier->verify($idToken, $baseUrl, $this->settings->getClientId($purpose));

        return $payload === null ? null : (string) $payload['sub'];
    }
}
