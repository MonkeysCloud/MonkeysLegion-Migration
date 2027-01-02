<?php

declare(strict_types=1);

namespace MonkeysLegion\Migration\Schema;

use MonkeysLegion\Database\Connection\Connection;
use MonkeysLegion\Database\Connection\LazyConnection;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use PDO;
use RuntimeException;

/** Writes schema-only SQL; use a database-native full backup to preserve rows. */
final readonly class SchemaBackup
{
    public function __construct(private ConnectionInterface $connection) {}

    public function write(string $directory): string
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create schema backup directory: {$directory}");
        }

        $file = $directory . '/schema_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.sql';
        $temporary = tempnam($directory, '.schema-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create temporary schema backup file.');
        }

        try {
            $pdo = $this->connection->pdo();
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'pgsql') {
                $this->dumpPostgres($pdo, $temporary);
            } else {
                $sql = match ($driver) {
                    'sqlite' => $this->sqliteSql($pdo),
                    'mysql' => $this->mysqlSql($pdo),
                    default => throw new RuntimeException('Unsupported schema backup driver.'),
                };
                if (file_put_contents($temporary, $sql) !== strlen($sql)) {
                    throw new RuntimeException('Could not write the complete schema backup.');
                }
            }

            if (!rename($temporary, $file)) {
                throw new RuntimeException('Could not publish the schema backup file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $file;
    }

    private function sqliteSql(PDO $pdo): string
    {
        // The table-list pragma is the authoritative source for module-owned shadow tables.
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!is_string($version) || version_compare($version, '3.37.0', '<')) {
            throw new RuntimeException('SQLite schema backups require SQLite 3.37 or newer.');
        }

        $objects = $pdo->query(<<<'SQL'
            SELECT object.sql FROM main.sqlite_schema AS object
            WHERE object.sql IS NOT NULL AND substr(object.name, 1, 7) <> 'sqlite_'
              AND NOT EXISTS (
                  SELECT 1 FROM pragma_table_list AS tables
                  WHERE tables.schema = 'main' AND tables.type = 'shadow' AND tables.name = object.tbl_name
              )
            ORDER BY CASE object.type WHEN 'table' THEN 0 WHEN 'index' THEN 1 WHEN 'view' THEN 2 ELSE 3 END, object.rowid
            SQL);
        if ($objects === false) {
            throw new RuntimeException('Could not read the SQLite schema.');
        }

        $sql = "-- SQLite schema only\nBEGIN;\n";
        foreach ($objects->fetchAll(PDO::FETCH_COLUMN) as $definition) {
            $sql .= rtrim((string) $definition, "; \r\n\t") . ";\n";
        }

        return $sql . "COMMIT;\n";
    }

    private function mysqlSql(PDO $pdo): string
    {
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        if ($tables === false) {
            throw new RuntimeException('Could not list MySQL tables.');
        }

        $sql = "-- MySQL base table schema only\nSET @ml_previous_fk_checks = @@FOREIGN_KEY_CHECKS;\nSET FOREIGN_KEY_CHECKS = 0;\n";
        foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $identifier = '`' . str_replace('`', '``', (string) $table) . '`';
            $statement = $pdo->query('SHOW CREATE TABLE ' . $identifier);
            $definition = $statement === false ? false : $statement->fetchColumn(1);
            if (!is_string($definition) || $definition === '') {
                throw new RuntimeException('Could not read a MySQL table definition.');
            }
            $sql .= $definition . ";\n";
        }

        return $sql . "SET FOREIGN_KEY_CHECKS = @ml_previous_fk_checks;\n";
    }

    private function dumpPostgres(PDO $pdo, string $file): void
    {
        $connection = $this->connection;
        if ($connection instanceof LazyConnection) {
            $connection = $connection->innerConnection();
        }
        if (!$connection instanceof Connection || !function_exists('proc_open')) {
            throw new RuntimeException('PostgreSQL schema backup requires a framework connection and pg_dump.');
        }

        $config = $connection->connectionConfig;
        $target = $pdo->query('SELECT current_database(), session_user');
        $identity = $target === false ? false : $target->fetch(PDO::FETCH_NUM);
        if (!is_array($identity) || !is_string($identity[0] ?? null) || !is_string($identity[1] ?? null)) {
            throw new RuntimeException('Could not identify the PostgreSQL backup target.');
        }

        // Use libpq environment variables rather than putting credentials in arguments.
        $environment = array_filter(getenv(), static fn (string $key): bool => !str_starts_with($key, 'PG'), ARRAY_FILTER_USE_KEY);
        $environment['PGDATABASE'] = $identity[0];
        $environment['PGUSER'] = $identity[1];
        $environment['PGPASSWORD'] = $config->password ?? '';
        $environment['PGHOST'] = $config->dsn->host ?? '';
        $environment['PGPORT'] = (string) ($config->dsn->port ?? 5432);
        if ($config->dsn->sslMode !== null) {
            $environment['PGSSLMODE'] = $config->dsn->sslMode;
        }
        if ($config->dsn->extra !== []) {
            throw new RuntimeException('PostgreSQL backups with custom DSN options require a manually configured pg_dump.');
        }

        $errors = tmpfile();
        if ($errors === false) {
            throw new RuntimeException('Could not open a diagnostic stream for pg_dump.');
        }
        try {
            $process = @proc_open(['pg_dump', '--schema-only', '--no-owner', '--no-privileges', '--no-password'], [
                0 => ['pipe', 'r'],
                1 => ['file', $file, 'w'],
                2 => $errors,
            ], $pipes, null, $environment);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start pg_dump.');
            }
            fclose($pipes[0]);
            if (proc_close($process) !== 0 || filesize($file) === 0) {
                throw new RuntimeException('pg_dump failed. Check the client version and database access.');
            }
        } finally {
            fclose($errors);
        }
    }
}
