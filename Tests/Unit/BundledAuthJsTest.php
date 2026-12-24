<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 同梱した auth-js、その出どころの記録、読み込む URL に付ける値が揃っていることを固定する。
 */
class BundledAuthJsTest extends TestCase
{
    private const ROOT = __DIR__.'/../../';

    public function testBundledFileMatchesManifest(): void
    {
        $manifest = $this->manifest();

        self::assertSame($manifest['sha256'], hash_file('sha256', self::ROOT.$manifest['file']));
    }

    public function testCacheBusterMatchesManifest(): void
    {
        $manifest = $this->manifest();
        $services = (string) file_get_contents(self::ROOT.'Resource/config/services.yaml');

        self::assertStringContainsString(
            sprintf("ecauth_auth_js_version: '%s-%s'", $manifest['version'], substr($manifest['sha256'], 0, 12)),
            $services,
        );
    }

    public function testTemplatesDoNotLoadFromCdn(): void
    {
        foreach ((array) glob(self::ROOT.'Resource/template/*/*.twig') as $template) {
            self::assertStringNotContainsString('cdn.ec-auth.io', (string) file_get_contents((string) $template));
        }
    }

    /**
     * @return array<string, string>
     */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(self::ROOT.'Resource/auth-js.json'), true);
    }
}
