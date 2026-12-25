<?php

namespace Plugin\EcAuthLogin43\Tests\Unit\Support;

use Plugin\EcAuthLogin43\Service\ConnectionSettingsInterface;

class FakeConnectionSettings implements ConnectionSettingsInterface
{
    /**
     * @var string
     */
    public $baseUrl = 'https://shop.ec-auth.io';

    /**
     * @var array<string, string>
     */
    public $clientIds = ['admin' => 'admin-id', 'front' => 'front-id'];

    /**
     * @var array<string, string>
     */
    public $clientSecrets = ['admin' => 'admin-secret', 'front' => 'front-secret'];

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getClientId(string $purpose): string
    {
        return $this->clientIds[$purpose];
    }

    public function getClientSecret(string $purpose): string
    {
        return $this->clientSecrets[$purpose];
    }

    public function reload(): void
    {
    }
}
