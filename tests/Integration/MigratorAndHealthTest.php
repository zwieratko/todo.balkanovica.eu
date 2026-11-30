<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\HealthController;
use App\Migrator;
use Tests\TestCase;

final class MigratorAndHealthTest extends TestCase
{
    private function createTestDb(): Db
    {
        $host = getenv('TODO_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            $this->skip('TODO_TEST_DB_HOST nie je nastavené.');
        }

        return new Db([
            'host' => $host,
            'port' => (int) (getenv('TODO_TEST_DB_PORT') ?: 5432),
            'dbname' => (string) (getenv('TODO_TEST_DB_NAME') ?: 'todo_dev'),
            'user' => (string) (getenv('TODO_TEST_DB_USER') ?: 'todo_dev'),
            'password' => (string) (getenv('TODO_TEST_DB_PASSWORD') ?: ''),
            'sslmode' => 'disable',
            'connect_timeout' => 3,
        ], 'test');
    }

    public function testMigrationsAreIdempotentAndCreateExpectedSchema(): void
    {
        $db = $this->createTestDb();
        $pdo = $db->pdo();
        $schema = 'test_mig_' . bin2hex(random_bytes(4));

        $pdo->exec('CREATE SCHEMA ' . $schema);
        try {
            $pdo->exec('SET search_path TO ' . $schema);

            $migrator = new Migrator($db, Config::appRoot() . '/migrations');
            $first = $migrator->migrate();
            $this->assertSame(['001_init.sql'], $first);

            // Second run must be a no-op
            $second = $migrator->migrate();
            $this->assertSame([], $second);

            // Verify all core tables exist in the isolated schema
            $stmt = $db->query(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = :schema ORDER BY table_name',
                [':schema' => $schema]
            );
            $tables = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertSame(
                ['lists', 'login_attempts', 'schema_migrations', 'sessions', 'tasks', 'users'],
                $tables
            );

            // Verify cascade delete (users -> lists -> tasks)
            $userId = (int) $db->query(
                'INSERT INTO users (username, password_hash) VALUES (:u, :p) RETURNING id',
                [':u' => 'user@example.org', ':p' => 'test-hash-placeholder']
            )->fetchColumn();

            $listId = (int) $db->query(
                'INSERT INTO lists (user_id, name, position) VALUES (:uid, :name, :pos) RETURNING id',
                [':uid' => $userId, ':name' => 'Nákup', ':pos' => 1.0]
            )->fetchColumn();

            $db->query(
                'INSERT INTO tasks (list_id, title, position) VALUES (:lid, :title, :pos)',
                [':lid' => $listId, ':title' => 'Chlieb', ':pos' => 1.0]
            );

            $db->query('DELETE FROM users WHERE id = :id', [':id' => $userId]);
            $remainingTasks = (int) $db->query('SELECT count(*) FROM tasks')->fetchColumn();
            $this->assertSame(0, $remainingTasks);
        } finally {
            $pdo->exec('SET search_path TO public');
            $pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
        }
    }

    public function testHealthzReturnsOkWithoutVersionDetailsAnd503OnFailure(): void
    {
        $db = $this->createTestDb();
        $okResponse = (new HealthController($db))->check();

        $this->assertSame(200, $okResponse->status());
        $this->assertSame('{"status":"ok"}', $okResponse->body());
        $this->assertSame('no-store', $okResponse->header('Cache-Control'));

        // Unreachable DB should return 503 with generic error and no environment leaks
        $brokenDb = new Db([
            'host' => '127.0.0.1',
            'port' => 1,
            'dbname' => 'nonexistent',
            'user' => 'nobody',
            'password' => 'unused',
            'sslmode' => 'disable',
            'connect_timeout' => 1,
        ], 'test');

        $failResponse = (new HealthController($brokenDb))->check();
        $this->assertSame(503, $failResponse->status());
        $this->assertContains('"service_unavailable"', $failResponse->body());
        $this->assertNotContains('127.0.0.1', $failResponse->body());
        $this->assertNotContains('PostgreSQL', $failResponse->body());
    }
}
