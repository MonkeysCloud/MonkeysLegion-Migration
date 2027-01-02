<?php

declare(strict_types=1);

namespace MonkeysLegion\Migration\Tests\Unit\Schema;

use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Migration\Schema\SchemaBackup;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class SchemaBackupTest extends TestCase
{
    public function testSqliteBackupRestoresTheSchemaWithoutCopyingRows(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is not installed.');
        }

        $source = new PDO('sqlite::memory:');
        $source->exec(<<<'SQL'
            CREATE TABLE parents (id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE);
            CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents(id), label TEXT DEFAULT 'new');
            CREATE INDEX child_label ON children (label);
            CREATE VIEW child_names AS SELECT label FROM children;
            CREATE TRIGGER normalize_child AFTER INSERT ON children BEGIN UPDATE children SET label = upper(label) WHERE id = new.id; END;
            INSERT INTO parents VALUES (1, 'old-data');
            SQL);
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($source);
        $backup = new SchemaBackup($connection);
        $directory = sys_get_temp_dir() . '/ml-schema-' . bin2hex(random_bytes(8));

        try {
            $first = $backup->write($directory);
            $second = $backup->write($directory);
            self::assertNotSame($first, $second);
            $sql = file_get_contents($first);
            self::assertIsString($sql);

            $target = new PDO('sqlite::memory:');
            $target->exec('PRAGMA foreign_keys=ON');
            $target->exec($sql);
            $rows = $target->query('SELECT COUNT(*) FROM parents');
            self::assertInstanceOf(\PDOStatement::class, $rows);
            self::assertSame(0, $rows->fetchColumn());
            $target->exec("INSERT INTO parents VALUES (1, 'restored'); INSERT INTO children (parent_id) VALUES (1)");
            $view = $target->query('SELECT label FROM child_names');
            self::assertInstanceOf(\PDOStatement::class, $view);
            self::assertSame('NEW', $view->fetchColumn());
            $index = $target->query("SELECT name FROM sqlite_schema WHERE name = 'child_label'");
            self::assertInstanceOf(\PDOStatement::class, $index);
            self::assertSame('child_label', $index->fetchColumn());
            $this->expectException(PDOException::class);
            $target->exec('INSERT INTO children (parent_id) VALUES (999)');
        } finally {
            foreach (glob($directory . '/*.sql') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
