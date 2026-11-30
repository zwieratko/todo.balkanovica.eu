<?php

declare(strict_types=1);

namespace App;

final class Migrator
{
    private Db $db;
    private string $migrationsDir;
    private ?Logger $logger;

    public function __construct(Db $db, string $migrationsDir, ?Logger $logger = null)
    {
        $this->db = $db;
        $this->migrationsDir = rtrim($migrationsDir, '/');
        $this->logger = $logger;
    }

    public function ensureMigrationsTable(): void
    {
        $this->db->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version text PRIMARY KEY,
                applied_at timestamptz NOT NULL DEFAULT now()
            )'
        );
    }

    /**
     * @return list<string>
     */
    public function appliedVersions(): array
    {
        $this->ensureMigrationsTable();
        $stmt = $this->db->query('SELECT version FROM schema_migrations ORDER BY version ASC');
        /** @var list<string> $versions */
        $versions = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        return $versions;
    }

    /**
     * @return list<string>
     */
    public function availableMigrations(): array
    {
        if (!is_dir($this->migrationsDir)) {
            return [];
        }

        $entries = scandir($this->migrationsDir);
        if (!is_array($entries)) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if (preg_match('/^\d{3}_[a-zA-Z0-9_-]+\.sql$/', $entry) === 1) {
                $files[] = $entry;
            }
        }

        sort($files, SORT_STRING);
        return $files;
    }

    /**
     * Apply all pending migrations, each inside its own transaction.
     *
     * @return list<string> Names of newly applied migrations.
     */
    public function migrate(): array
    {
        $this->ensureMigrationsTable();

        $applied = array_flip($this->appliedVersions());
        $available = $this->availableMigrations();
        $newlyApplied = [];

        foreach ($available as $version) {
            if (isset($applied[$version])) {
                continue;
            }

            $filePath = $this->migrationsDir . '/' . $version;
            $sql = file_get_contents($filePath);
            if (!is_string($sql)) {
                throw new \RuntimeException(sprintf('Nepodarilo sa načítať migráciu: %s', $version));
            }

            $this->db->transaction(static function (Db $db) use ($sql, $version): void {
                $db->pdo()->exec($sql);
                $db->query(
                    'INSERT INTO schema_migrations (version) VALUES (:version)',
                    [':version' => $version]
                );
            });

            $this->logger?->info('Applied migration', ['version' => $version]);
            $newlyApplied[] = $version;
        }

        return $newlyApplied;
    }
}
