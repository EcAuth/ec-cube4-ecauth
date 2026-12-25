<?php

namespace Plugin\EcAuthLogin43\Service;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\EcAuthLogin43\Repository\ConfigRepository;

/**
 * プラグイン設定（plg_ecauth_login43_config）から接続設定を読む。
 */
class ConfigConnectionSettings implements ConnectionSettingsInterface
{
    /**
     * @var ConfigRepository
     */
    private $configRepository;

    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    public function __construct(ConfigRepository $configRepository, EntityManagerInterface $entityManager)
    {
        $this->configRepository = $configRepository;
        $this->entityManager = $entityManager;
    }

    public function getBaseUrl(): string
    {
        $Config = $this->configRepository->get();

        return $Config ? trim((string) $Config->getEcauthBaseUrl()) : '';
    }

    public function getClientId(string $purpose): string
    {
        $Config = $this->configRepository->get();
        if (!$Config) {
            return '';
        }

        return (string) ($this->isFront($purpose) ? $Config->getFrontClientId() : $Config->getClientId());
    }

    public function getClientSecret(string $purpose): string
    {
        $Config = $this->configRepository->get();
        if (!$Config) {
            return '';
        }

        return (string) ($this->isFront($purpose) ? $Config->getFrontClientSecret() : $Config->getClientSecret());
    }

    public function reload(): void
    {
        $Config = $this->configRepository->get();
        if ($Config) {
            $this->entityManager->refresh($Config);
        }
    }

    private function isFront(string $purpose): bool
    {
        if ($purpose !== ClientPurpose::ADMIN && $purpose !== ClientPurpose::FRONT) {
            throw new \InvalidArgumentException('Unknown client purpose');
        }

        return $purpose === ClientPurpose::FRONT;
    }
}
