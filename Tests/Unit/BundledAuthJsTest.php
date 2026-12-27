<?php

namespace Plugin\EcAuthLogin43\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 同梱した auth-js、その出どころの記録、読み込む URL に付ける値が揃っていることを固定する。
 */
class BundledAuthJsTest extends TestCase
{
    private const ROOT = __DIR__.'/../../';

    public function testBundledFilesMatchManifest(): void
    {
        $files = $this->manifest()['files'];

        self::assertSame(
            ['ecauth-auth.umd.js', 'ecauth-auth.css'],
            array_column($files, 'dist'),
        );
        foreach ($files as $file) {
            self::assertSame($file['sha256'], hash_file('sha256', self::ROOT.$file['file']), $file['file']);
        }
    }

    public function testCacheBusterMatchesManifest(): void
    {
        $manifest = $this->manifest();
        $services = (string) file_get_contents(self::ROOT.'Resource/config/services.yaml');
        $hash = hash('sha256', implode('', array_column($manifest['files'], 'sha256')));

        self::assertStringContainsString(
            sprintf("ecauth_auth_js_version: '%s-%s'", $manifest['version'], substr($hash, 0, 12)),
            $services,
        );
        // 値を書くのは parameters の 1 か所だけにする。2 か所にあると、片方の直し忘れに気付けない
        self::assertSame(1, substr_count($services, $manifest['version'].'-'));
        self::assertStringContainsString("\$ecauth_auth_js_version: '%ecauth_auth_js_version%'", $services);
    }

    /**
     * 店舗の画面は、同梱したスタイルシートの部品だけで組む。色や寸法をテンプレートに直接書くと、
     * 店舗のデザインに合わせて上書きできない。
     */
    public function testFrontTemplatesDoNotStyleInline(): void
    {
        foreach ((array) glob(self::ROOT.'Resource/template/front/*.twig') as $template) {
            $source = (string) file_get_contents((string) $template);
            self::assertDoesNotMatchRegularExpression('/\sstyle="/', $source, (string) $template);
            self::assertStringNotContainsString('<style', $source, (string) $template);
        }
    }

    public function testTemplatesDoNotLoadFromCdn(): void
    {
        foreach ((array) glob(self::ROOT.'Resource/template/*/*.twig') as $template) {
            self::assertStringNotContainsString('cdn.ec-auth.io', (string) file_get_contents((string) $template));
        }
    }

    /**
     * @return array{package: string, version: string, commit: string, files: array<int, array{file: string, dist: string, sha256: string}>}
     */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(self::ROOT.'Resource/auth-js.json'), true);
    }
}
