<?php

declare(strict_types=1);

namespace MonkeysLegion\Migration\Tests\Unit\Runner;

use MonkeysLegion\Database\Config\DatabaseConfig;
use MonkeysLegion\Database\Connection\Connection;
use MonkeysLegion\Migration\Runner\BatchTracker;
use MonkeysLegion\Migration\Runner\MigrationRunner;
use MonkeysLegion\Migration\Runner\RunResult;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrationRunner::class)]
#[CoversClass(BatchTracker::class)]
#[UsesClass(RunResult::class)]
final class MigrationRunnerRollbackTest extends TestCase
{
    private string $directory;
    private Connection $db;
    private BatchTracker $tracker;
    private MigrationRunner $runner;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required.');
        }

        $this->directory = sys_get_temp_dir() . '/ml-runner-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->db = new Connection(DatabaseConfig::fromArray('test', ['driver' => 'sqlite', 'memory' => true]));
        $this->tracker = new BatchTracker($this->db);
        $this->runner = new MigrationRunner($this->db, $this->tracker);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*.php') as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
    }

    public function testRollsBackTheLatestBatchInReverseOrderAndCanRunItAgain(): void
    {
        $this->migration('001', 'CREATE TABLE base_table (id INTEGER)', 'DROP TABLE base_table');
        self::assertSame(['001.php'], $this->runner->run($this->directory)->executed);

        $this->migration('002', 'CREATE TABLE new_table (id INTEGER)', 'DROP TABLE new_table');
        $this->migration('003', 'ALTER TABLE new_table ADD COLUMN label TEXT', 'ALTER TABLE new_table DROP COLUMN label');
        self::assertSame(['002.php', '003.php'], $this->runner->run($this->directory)->executed);

        $result = $this->runner->rollback(migrationsDir: $this->directory);
        self::assertTrue($result->success, $result->error ?? '');
        self::assertSame(['003.php', '002.php'], $result->executed);
        self::assertSame(['001.php'], $this->tracker->getExecutedNames());
        self::assertSame(['base_table', 'ml_migrations'], $this->tables());
        self::assertSame(['002.php', '003.php'], $this->runner->run($this->directory)->executed);
    }

    public function testRollsBackAnExplicitBatchOrTheLatestStep(): void
    {
        $this->migration('001', 'CREATE TABLE first_table (id INTEGER)', 'DROP TABLE first_table');
        $this->runner->run($this->directory);
        $this->migration('002', 'CREATE TABLE second_table (id INTEGER)', 'DROP TABLE second_table');
        $this->migration('003', 'CREATE TABLE third_table (id INTEGER)', 'DROP TABLE third_table');
        $this->runner->run($this->directory);

        self::assertSame(['001.php'], $this->runner->rollback(batch: 1, migrationsDir: $this->directory)->executed);
        self::assertSame(['003.php'], $this->runner->rollback(steps: 1, migrationsDir: $this->directory)->executed);
        self::assertSame(['002.php'], $this->tracker->getExecutedNames());
        self::assertSame(['ml_migrations', 'second_table'], $this->tables());
    }

    public function testMissingMigrationStopsRollbackAndKeepsItsRecord(): void
    {
        $this->migration('001', 'CREATE TABLE first_table (id INTEGER)', 'DROP TABLE first_table');
        $this->migration('002', 'CREATE TABLE last_table (id INTEGER)', 'DROP TABLE last_table');
        $this->runner->run($this->directory);
        unlink($this->directory . '/002.php');

        $result = $this->runner->rollback(migrationsDir: $this->directory);
        self::assertFalse($result->success);
        self::assertSame([], $result->executed);
        self::assertSame(['002.php'], $result->failed);
        self::assertStringContainsString('Migration file not found: ' . $this->directory . '/002.php', $result->error ?? '');
        self::assertSame(['001.php', '002.php'], $this->tracker->getExecutedNames());
        self::assertSame(['first_table', 'last_table', 'ml_migrations'], $this->tables());
    }

    public function testFailedDownRollsBackItsSqlAndKeepsItsRecord(): void
    {
        $this->migration('001', 'CREATE TABLE test_table (id INTEGER)', 'DROP TABLE test_table; DROP TABLE missing');
        self::assertSame(['001.php'], $this->runner->run($this->directory)->executed);

        $result = $this->runner->rollback(migrationsDir: $this->directory);
        self::assertFalse($result->success);
        self::assertSame([], $result->executed);
        self::assertSame(['001.php'], $result->failed);
        self::assertStringContainsString('no such table: missing', $result->error ?? '');
        self::assertSame(['001.php'], $this->tracker->getExecutedNames());
        self::assertSame(['ml_migrations', 'test_table'], $this->tables());
    }

    public function testRefreshRollsBackFromTheSameDirectoryItRuns(): void
    {
        $this->migration('001', 'CREATE TABLE test_table (id INTEGER)', 'DROP TABLE test_table');
        $this->runner->run($this->directory);

        $result = $this->runner->refresh($this->directory);
        self::assertTrue($result->success, $result->error ?? '');
        self::assertSame(['001.php'], $result->executed);
        self::assertSame(['001.php'], $this->tracker->getExecutedNames());
        self::assertSame(['ml_migrations', 'test_table'], $this->tables());
    }

    private function migration(string $name, string $up, string $down): void
    {
        $up = var_export($up, true);
        $down = var_export($down, true);
        file_put_contents($this->directory . '/' . $name . '.php', <<<PHP
            <?php
            declare(strict_types=1);

            use MonkeysLegion\Database\Contracts\ConnectionInterface;

            return new class {
                public function up(ConnectionInterface \$db): void
                {
                    \$db->pdo()->exec($up);
                }

                public function down(ConnectionInterface \$db): void
                {
                    \$db->pdo()->exec($down);
                }
            };
            PHP);
    }

    /** @return list<string> */
    private function tables(): array
    {
        return $this->db->pdo()->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        )->fetchAll(PDO::FETCH_COLUMN);
    }
}
