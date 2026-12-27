<?php

declare(strict_types=1);

namespace MonkeysLegion\Migration\Tests\Unit\Lint;

use MonkeysLegion\Migration\Dialect\PostgreSqlDialect;
use MonkeysLegion\Migration\Diff\ColumnChange;
use MonkeysLegion\Migration\Diff\DiffPlan;
use MonkeysLegion\Migration\Diff\SchemaDiffer;
use MonkeysLegion\Migration\Diff\TableDiff;
use MonkeysLegion\Migration\Lint\MigrationLinter;
use MonkeysLegion\Migration\Lint\MigrationWarning;
use MonkeysLegion\Migration\Renderer\SqlRenderer;
use MonkeysLegion\Migration\Schema\ColumnDefinition;
use MonkeysLegion\Migration\Schema\ForeignKeyDefinition;
use MonkeysLegion\Migration\Schema\IndexDefinition;
use MonkeysLegion\Migration\Schema\TableDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationLinterTest extends TestCase
{
    public function testLintIsAdvisoryOnAPlanFromTheDiffer(): void
    {
        $id = new ColumnDefinition('id', 'int', primaryKey: true);
        $current = [
            'posts' => new TableDefinition('posts', [
                'id' => $id,
                'old_title' => new ColumnDefinition('old_title', 'string'),
                'body' => new ColumnDefinition('body', 'string', length: 255, nullable: true),
            ]),
            'legacy' => new TableDefinition('legacy', ['id' => $id]),
        ];
        $desired = ['posts' => new TableDefinition('posts', [
            'id' => $id,
            'title' => new ColumnDefinition('newTitle', 'string', columnName: 'title'),
            'body' => new ColumnDefinition('body', 'string', length: 120, default: ''),
            'draft' => new ColumnDefinition('draft', 'bool', default: false),
            'published_at' => new ColumnDefinition('published_at', 'datetime', nullable: true),
        ])];
        $plan = (new SchemaDiffer())->diff($desired, $current, dropUnmanaged: true);
        $renderer = new SqlRenderer(new PostgreSqlDialect());
        $sql = $renderer->render($plan);
        $planBeforeLint = serialize($plan);
        $linter = new MigrationLinter();
        $warnings = $linter->lint($plan, $current);

        self::assertSame([
            ['potential_lock', 'posts', null],
            ['drop_column', 'posts', 'old_title'],
            ['add_required_column', 'posts', 'title'],
            ['set_not_null', 'posts', 'body'],
            ['narrow_column', 'posts', 'body'],
            ['drop_table', 'legacy', null],
        ], self::targets($warnings));
        foreach ($warnings as $warning) {
            self::assertNotSame('', $warning->message);
            self::assertNotSame('', $warning->recommendation);
        }
        self::assertSame($planBeforeLint, serialize($plan));
        self::assertSame($sql, $renderer->render($plan));
        self::assertEquals($warnings, $linter->lint($plan, $current));
    }

    public function testEmptyAndSafeCreatePlansHaveNoWarnings(): void
    {
        $linter = new MigrationLinter();
        self::assertSame([], $linter->lint(new DiffPlan(alterTables: [new TableDiff('users')])));
        self::assertSame([], $linter->lint(new DiffPlan(createTables: [new TableDefinition('users', [
            'id' => new ColumnDefinition('id', 'int', autoIncrement: true, primaryKey: true),
            'name' => new ColumnDefinition('name', 'string'),
        ])])));
    }

    #[DataProvider('columnChanges')]
    public function testColumnChangeWarnings(ColumnDefinition $from, ColumnDefinition $to, ?string $warning): void
    {
        $plan = new DiffPlan(alterTables: [new TableDiff('items', modifiedColumns: [
            new ColumnChange('value', $from, $to),
        ])]);
        $expected = [['potential_lock', 'items', null]];
        if ($warning !== null) {
            $expected[] = [$warning, 'items', 'value'];
        }

        self::assertSame($expected, self::targets((new MigrationLinter())->lint($plan)));
    }

    /** @return iterable<string, array{ColumnDefinition, ColumnDefinition, ?string}> */
    public static function columnChanges(): iterable
    {
        $string = new ColumnDefinition('value', 'string', length: '40');
        $decimal = new ColumnDefinition('value', 'decimal', length: '10, 2');
        $enum = new ColumnDefinition('value', 'enum', enumValues: ['small', 'large']);
        $int = new ColumnDefinition('value', 'INT');

        yield 'string shrink' => [$string, $string->with(['length' => 20]), 'narrow_column'];
        yield 'string widening' => [$string, $string->with(['length' => 80]), null];
        yield 'unknown old length' => [new ColumnDefinition('value', 'string'), $string, null];
        yield 'decimal integer capacity shrinks' => [$decimal, $decimal->with(['length' => '11,4']), 'narrow_column'];
        yield 'decimal fractional capacity shrinks' => [$decimal, $decimal->with(['length' => 10]), 'narrow_column'];
        yield 'decimal widens' => [$decimal, $decimal->with(['length' => '12,3']), null];
        yield 'enum removes value' => [$enum, $enum->with(['enumValues' => ['small']]), 'narrow_column'];
        yield 'enum adds value' => [$enum, $enum->with(['enumValues' => ['small', 'large', 'medium']]), null];
        yield 'type conversion' => [$string, $int, 'change_column_type'];
        yield 'type alias' => [$int, $int->with(['type' => 'integer']), null];
        yield 'default only' => [$int, $int->with(['default' => 42]), null];
        yield 'nullable relaxation' => [$int, $int->with(['nullable' => true]), null];
    }

    public function testNewTableForeignKeysNeedALeadingColumnIndex(): void
    {
        $table = new TableDefinition(
            name: 'memberships',
            columns: [
                'team_id' => new ColumnDefinition('team_id', 'int'),
                'user_id' => new ColumnDefinition('user_id', 'int'),
                'role_id' => new ColumnDefinition('role_id', 'int'),
                'region_id' => new ColumnDefinition('region_id', 'int'),
            ],
            primaryKey: ['team_id', 'user_id'],
            indexes: [
                new IndexDefinition('role_team', ['role_id', 'team_id'], type: 'btree'),
                new IndexDefinition('region_search', ['region_id'], type: 'GIN'),
            ],
            foreignKeys: [
                new ForeignKeyDefinition('fk_team', 'team_id', 'teams', 'id'),
                new ForeignKeyDefinition('fk_user', 'user_id', 'users', 'id'),
                new ForeignKeyDefinition('fk_role', 'role_id', 'roles', 'id'),
                new ForeignKeyDefinition('fk_region', 'region_id', 'regions', 'id'),
            ],
        );

        self::assertSame([
            ['missing_foreign_key_index', 'memberships', 'fk_user'],
            ['missing_foreign_key_index', 'memberships', 'fk_region'],
        ], self::targets((new MigrationLinter())->lint(new DiffPlan(createTables: [$table]))));
    }

    public function testAlterDistinguishesKnownMissingFromUnknownCoverage(): void
    {
        $key = new ForeignKeyDefinition('fk_posts_author', 'author_id', 'users', 'id');
        $diff = new TableDiff('posts', addedForeignKeys: [$key]);
        $plan = new DiffPlan(alterTables: [$diff]);
        $linter = new MigrationLinter();
        $columns = [
            'id' => new ColumnDefinition('id', 'int', primaryKey: true),
            'author_id' => new ColumnDefinition('author_id', 'int'),
        ];
        $index = new IndexDefinition('idx_author', ['author_id']);

        self::assertSame([
            ['potential_lock', 'posts', null],
            ['unknown_foreign_key_index', 'posts', 'fk_posts_author'],
        ], self::targets($linter->lint($plan)));
        self::assertSame([
            ['potential_lock', 'posts', null],
            ['missing_foreign_key_index', 'posts', 'fk_posts_author'],
        ], self::targets($linter->lint($plan, ['posts' => new TableDefinition('posts', $columns)])));

        $onlyLock = [['potential_lock', 'posts', null]];
        $snapshot = ['posts' => new TableDefinition('posts', $columns, indexes: [$index])];
        self::assertSame($onlyLock, self::targets($linter->lint($plan, $snapshot)));
        $diff->addedIndexes[] = $index;
        self::assertSame($onlyLock, self::targets($linter->lint($plan)));
        $diff->droppedIndexes[] = $index->name;
        self::assertSame($onlyLock, self::targets($linter->lint($plan, $snapshot)));
    }

    public function testRetainedForeignKeyLosingCoverageIsReportedButDroppedOrAlreadyUnindexedKeysAreNot(): void
    {
        $key = new ForeignKeyDefinition('fk_author', 'author_id', 'users', 'id');
        $other = new ForeignKeyDefinition('fk_editor', 'editor_id', 'users', 'id');
        $index = new IndexDefinition('idx_author_title', ['author_id', 'title']);
        $current = ['posts' => new TableDefinition(
            'posts',
            [
                'id' => new ColumnDefinition('id', 'int', primaryKey: true),
                'author_id' => new ColumnDefinition('author_id', 'int'),
                'editor_id' => new ColumnDefinition('editor_id', 'int'),
                'title' => new ColumnDefinition('title', 'string'),
            ],
            indexes: [$index],
            foreignKeys: [$key, $other],
        )];
        $diff = new TableDiff('posts', droppedIndexes: [$index->name]);
        $plan = new DiffPlan(alterTables: [$diff]);
        $linter = new MigrationLinter();

        self::assertSame([
            ['potential_lock', 'posts', null],
            ['missing_foreign_key_index', 'posts', 'fk_author'],
        ], self::targets($linter->lint($plan, $current)));

        $diff->droppedIndexes = [];
        $diff->droppedColumns = ['title'];
        self::assertSame([
            ['potential_lock', 'posts', null],
            ['drop_column', 'posts', 'title'],
            ['missing_foreign_key_index', 'posts', 'fk_author'],
        ], self::targets($linter->lint($plan, $current)));

        $diff->droppedForeignKeys = [$key->name];
        self::assertSame([
            ['potential_lock', 'posts', null],
            ['drop_column', 'posts', 'title'],
        ], self::targets($linter->lint($plan, $current)));
    }

    /**
     * @param list<MigrationWarning> $warnings
     * @return list<array{string, string, ?string}>
     */
    private static function targets(array $warnings): array
    {
        return array_map(
            static fn(MigrationWarning $warning): array => [$warning->code, $warning->table, $warning->subject],
            $warnings,
        );
    }
}
