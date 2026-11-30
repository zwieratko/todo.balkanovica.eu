<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use PDOStatement;

final class Db
{
    private ?PDO $pdo = null;

    /** @var array<string, mixed> */
    private array $dbConfig;

    private string $context;
    private ?Logger $logger;

    /**
     * @param array<string, mixed> $dbConfig
     */
    public function __construct(array $dbConfig, string $context = 'web', ?Logger $logger = null)
    {
        $this->dbConfig = $dbConfig;
        $this->context = $context;
        $this->logger = $logger;
    }

    public static function fromConfig(Config $config, string $context = 'web', ?Logger $logger = null): self
    {
        return new self($config->db($context), $context, $logger);
    }

    public static function fromPdo(PDO $pdo, ?Logger $logger = null): self
    {
        $instance = new self([], 'custom', $logger);
        $instance->pdo = $pdo;
        return $instance;
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = self::buildDsn($this->dbConfig);
        $user = (string) ($this->dbConfig['user'] ?? '');
        $password = (string) ($this->dbConfig['password'] ?? '');

        try {
            $pdo = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET TIME ZONE 'UTC'");
            $this->pdo = $pdo;
            return $this->pdo;
        } catch (PDOException $e) {
            $this->logger?->error('Database connection failed', [
                'context' => $this->context,
                'sqlstate' => (string) $e->getCode(),
                'reason' => $e->getMessage(),
                'sslmode' => (string) ($this->dbConfig['sslmode'] ?? ''),
            ]);

            throw new DbConnectionException(
                'Nepodarilo sa pripojiť k databáze.',
                (int) $e->getCode(),
                $e
            );
        }
    }

    /**
     * @param array<string, mixed> $cfg
     */
    public static function buildDsn(array $cfg): string
    {
        $parts = [
            'host=' . (string) ($cfg['host'] ?? 'localhost'),
            'port=' . (string) ($cfg['port'] ?? 5432),
            'dbname=' . (string) ($cfg['dbname'] ?? ''),
        ];

        $sslmode = $cfg['sslmode'] ?? null;
        if (is_string($sslmode) && $sslmode !== '') {
            $parts[] = 'sslmode=' . $sslmode;
        }

        $sslrootcert = $cfg['sslrootcert'] ?? null;
        if (is_string($sslrootcert) && $sslrootcert !== '') {
            $parts[] = 'sslrootcert=' . $sslrootcert;
        }

        $timeout = $cfg['connect_timeout'] ?? 5;
        if (is_int($timeout) && $timeout > 0) {
            $parts[] = 'connect_timeout=' . $timeout;
        }

        return 'pgsql:' . implode(';', $parts);
    }

    /**
     * Execute a prepared statement with bound parameters.
     *
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }

        try {
            $result = $callback($this);
            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function ping(): bool
    {
        try {
            $stmt = $this->query('SELECT 1');
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable $e) {
            $this->logger?->error('Database healthcheck failed', [
                'context' => $this->context,
                'reason' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
