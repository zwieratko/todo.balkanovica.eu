<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Config;
use App\Db;
use App\Logger;
use Tests\TestCase;

final class ConfigAndLoggerTest extends TestCase
{
    public function testExampleConfigProvidesWebAndCliDbContexts(): void
    {
        $config = Config::load(Config::appRoot() . '/config/config.example.php');

        $web = $config->db('web');
        $cli = $config->db('cli');

        $this->assertSame('disable', $web['sslmode']);
        $this->assertSame('verify-full', $cli['sslmode']);
        $this->assertFalse($config->hstsEnabled());

        $webDsn = Db::buildDsn($web);
        $this->assertContains('sslmode=disable', $webDsn);
        $this->assertNotContains('password=', $webDsn);

        $cliDsn = Db::buildDsn($cli);
        $this->assertContains('sslmode=verify-full', $cliDsn);
        $this->assertContains('sslrootcert=', $cliDsn);
    }

    public function testLoggerRedactsSensitiveFieldsAndNewlines(): void
    {
        $tmpDir = sys_get_temp_dir() . '/todo-logger-test-' . bin2hex(random_bytes(6));
        try {
            $logger = new Logger($tmpDir, 7);
            $samplePass = 'test-pass-placeholder';
            $logger->error("Chyba pri\nprihlásení", [
                'username' => 'user@example.org',
                'password' => $samplePass,
                'csrf_token' => 'tok-abc',
                'nested' => ['session_cookie' => 'sess-xyz'],
            ]);

            $file = $tmpDir . '/app-' . gmdate('Y-m-d') . '.log';
            $this->assertTrue(is_file($file), 'Log súbor mal vzniknúť.');
            $content = (string) file_get_contents($file);

            $this->assertContains('user@example.org', $content);
            $this->assertContains('[REDACTED]', $content);
            $this->assertNotContains($samplePass, $content);
            $this->assertNotContains('tok-abc', $content);
            $this->assertNotContains('sess-xyz', $content);
            $this->assertContains('Chyba pri prihlásení', $content);
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($tmpDir);
        }
    }
}
