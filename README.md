# MonkeysLegion Migration

The migration package compares entity metadata to database schema, renders dialect-specific DDL, and runs migrations. It supports PHP 8.4+.

## Review a plan before deploying

`MigrationLinter` reviews a forward `DiffPlan`. The linter is opt-in: it does not connect to a database, load migration files, execute SQL, modify the plan, or change runner behavior. For example, with an existing `MigrationGenerator` and list of entity classes:

```php
use MonkeysLegion\Migration\Lint\MigrationLinter;

$current = $generator->getIntrospector()->introspect();
$plan = $generator->computeDiff($entities, $current);

foreach ((new MigrationLinter())->lint($plan, $current) as $warning) {
    $target = $warning->subject === null ? $warning->table : "{$warning->table}.{$warning->subject}";
    printf("[%s] %s: %s %s\n", $warning->code, $target, $warning->message, $warning->recommendation);
}
```

For offline review, pass a plan produced by `SchemaDiffer` or built from the package's value objects; no `MigrationGenerator` is required. Supply the same `array<string, TableDefinition>` pre-migration snapshot used to build the plan for the best foreign-key coverage. Do not supply desired tables or legacy raw column arrays as the snapshot.

| Warning code | What to review |
| --- | --- |
| `potential_lock` | Any planned change on an existing table, including index/constraint DDL. Check the rendered SQL and the target engine/version for locks, scans and rebuilds. |
| `drop_table`, `drop_column` | Possible permanent data loss. A rename represented as drop/add is still destructive. |
| `add_required_column`, `set_not_null` | Existing rows may violate the new constraint. Backfill before enforcing it. |
| `narrow_column`, `change_column_type` | Review explicit character length or decimal bounds reductions, removed enum/set values, and logical type conversions. |
| `missing_foreign_key_index` | A new foreign key, or a retained key losing existing coverage, has no modeled child-side index beginning with its column. A leading primary-key column or plain index counts; a trailing column does not. |
| `unknown_foreign_key_index` | An added key has no planned covering index and the existing table snapshot was not supplied. Check coverage manually or provide the snapshot. |

### Limits

- Warnings are review prompts, not a safety guarantee or a deployment gate. The linter does not infer data contents, lock duration, table size, engine-specific online DDL or whether an operation will actually run. For example, the SQLite renderer emits comments for some unsupported ALTERs; the linter still reviews the intended change. MySQL/InnoDB can supply an FK index automatically; check the target engine before adding a redundant index.
- FK coverage is for the package's single-column `ForeignKeyDefinition`. The linter treats indexes with no declared type as plain indexes and counts declared B-tree indexes. It cannot verify partial, expression, prefix-length, or included-column indexes from this model. Without the current table definition it cannot check regressions for retained FKs. It is not a general audit for existing missing indexes.
- The checker sees only metadata present in the plan and snapshot. For example, the current introspector does not preserve all column lengths/precision or full primary-key/index details. Explicit bounds checks need both old and new bounds; a missing bound is not assumed to be a default. Review rendered SQL, dependency constraints, application compatibility and rollback separately.
- Raw SQL, hand-written PHP migrations (including generated files after editing), and rollback SQL are not lint inputs. Review the structured plan before generating a migration and review any later edits separately. This API does not register a CLI command.

## Schema backup and restore

`MigrationGenerator::backup()` writes a uniquely named SQL file in `var/backups/` and returns its path. Restore it into an **empty** database of the same engine. The file does not contain application rows; take a database-native full backup before destructive migrations.

- SQLite: creating a backup requires SQLite 3.37 or newer. Run `sqlite3 restored.sqlite < path/to/backup.sql` to restore. The backup covers the main database's tables, indexes, views and triggers. Virtual tables require the same modules on the restore target, which recreate their own shadow tables.
- MySQL: run `mysql restored_database < path/to/backup.sql` with your usual connection options. The backup covers base tables and their constraints and indexes, not views, routines, events or triggers. Quiesce concurrent schema changes before taking a backup.
- PostgreSQL: install a compatible `pg_dump` on the host running the command. Run `psql -X -v ON_ERROR_STOP=1 -d restored_database -f path/to/backup.sql` with your usual connection options. The dump covers database schema but does not restore owners or grants. Framework connections with custom DSN options require a separately managed native backup.

## Tests

```sh
composer install
composer test
```
