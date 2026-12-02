<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Config;
use App\Response;
use App\ServiceWorkerController;
use Tests\TestCase;

final class PwaTest extends TestCase
{
    public function testManifestAndAllDeclaredIconsExist(): void
    {
        $publicDir = Config::appRoot() . '/public';
        $manifestPath = $publicDir . '/manifest.json';
        $this->assertTrue(is_file($manifestPath), 'manifest.json musí existovať.');

        $manifest = json_decode((string) file_get_contents($manifestPath), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame('TODO', $manifest['name']);
        $this->assertSame('TODO', $manifest['short_name']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('#3fb1d1', $manifest['theme_color']);
        $this->assertTrue(is_array($manifest['icons']) && count($manifest['icons']) >= 3);

        $hasMaskable = false;
        foreach ($manifest['icons'] as $icon) {
            $filePath = $publicDir . $icon['src'];
            $this->assertTrue(is_file($filePath) && filesize($filePath) > 0, 'Chýba ikona: ' . $icon['src']);
            if (($icon['purpose'] ?? '') === 'maskable') {
                $hasMaskable = true;
            }
        }
        $this->assertTrue($hasMaskable, 'Manifest musí obsahovať maskable ikonu.');
        $this->assertTrue(is_file($publicDir . '/assets/icons/apple-touch-icon.png'));
        $this->assertTrue(is_file($publicDir . '/assets/icons/icon.svg'));
    }

    public function testServiceWorkerReadsCacheVersionAndNeverCachesApi(): void
    {
        $tmpFile = sys_get_temp_dir() . '/todo-cache-version-' . bin2hex(random_bytes(4));
        try {
            file_put_contents($tmpFile, "abc1234-20261201120000\n");
            $sw = new ServiceWorkerController($tmpFile);
            $res = $sw->script();

            $this->assertSame(200, $res->status());
            $this->assertSame('application/javascript; charset=utf-8', $res->header('Content-Type'));
            $this->assertContains('no-cache', (string) $res->header('Cache-Control'));
            $this->assertSame('/', $res->header('Service-Worker-Allowed'));
            $this->assertContains('todo-static-abc1234-20261201120000', $res->body());
            $this->assertContains("cache: 'reload'", $res->body());
            $this->assertContains("url.pathname.startsWith('/assets/')", $res->body());
            $this->assertNotContains('/api/', $res->body());

            // Fallback when file contains invalid characters
            file_put_contents($tmpFile, "bad;injection()\n");
            $fallbackRes = $sw->script();
            $this->assertContains('todo-static-dev-v1', $fallbackRes->body());
            $this->assertNotContains('injection', $fallbackRes->body());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testCspAllowsSelfWorkerAndManifest(): void
    {
        $res = Response::html('<p>ok</p>')->withSecurityHeaders(false);
        $csp = (string) $res->header('Content-Security-Policy');
        $this->assertContains("worker-src 'self'", $csp);
        $this->assertContains("manifest-src 'self'", $csp);
    }
}
