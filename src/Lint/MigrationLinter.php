<?php

declare(strict_types=1);

namespace MonkeysLegion\Migration\Lint;

use MonkeysLegion\Migration\Diff\ColumnChange;
use MonkeysLegion\Migration\Diff\DiffPlan;
use MonkeysLegion\Migration\Diff\TableDiff;
use MonkeysLegion\Migration\Schema\ColumnDefinition;
use MonkeysLegion\Migration\Schema\ForeignKeyDefinition;
use MonkeysLegion\Migration\Schema\IndexDefinition;
use MonkeysLegion\Migration\Schema\TableDefinition;

/** Reviews a structured forward migration without rendering or executing SQL. */
final class MigrationLinter
{
    /**
     * Pass the same structured current schema used to compute the plan to let
     * the linter account for retained indexes, primary keys and foreign keys.
     *
     * @param array<string, TableDefinition> $currentSchema Table name => pre-migration definition.
     * @return list<MigrationWarning>
     */
    public function lint(DiffPlan $plan, array $currentSchema = []): array
    {
        $warnings = [];

        foreach ($plan->createTables as $table) {
            foreach ($table->foreignKeys as $key) {
                if (!$this->covers($key, (array) $table->primaryKey, $table->indexes)) {
                    $warnings[] = $this->missingIndex($table->name, $key);
                }
            }
        }

        foreach ($plan->alterTables as $diff) {
            if ($diff->isEmpty()) {
                continue;
            }

            $warnings[] = new MigrationWarning(
                'potential_lock',
                $diff->tableName,
                null,
                'DDL on an existing table may block reads or writes, scan rows, or rebuild the table.',
                'Review locking on the target engine and version; stage changes or use online DDL when supported.',
            );

            foreach ($diff->droppedColumns as $column) {
                $warnings[] = new MigrationWarning(
                    'drop_column',
                    $diff->tableName,
                    $column,
                    'Dropping this column can permanently discard its data, including in a drop/add used as a rename.',
                    'Verify consumers no longer read the column and take a restorable backup before dropping it.',
                );
            }

            foreach ($diff->addedColumns as $column) {
                if (!$column->nullable && $column->default === null && !$column->autoIncrement) {
                    $warnings[] = new MigrationWarning(
                        'add_required_column',
                        $diff->tableName,
                        $column->effectiveName,
                        'Adding a NOT NULL column without a default may fail on a populated table.',
                        'Add it as nullable, backfill existing rows, then enforce NOT NULL in a later migration.',
                    );
                }
            }

            foreach ($diff->modifiedColumns as $change) {
                $this->lintColumnChange($diff->tableName, $change, $warnings);
            }

            $this->lintAlteredForeignKeys($diff, $currentSchema[$diff->tableName] ?? null, $warnings);
        }

        foreach ($plan->dropTables as $table) {
            $warnings[] = new MigrationWarning(
                'drop_table',
                $table,
                null,
                'Dropping this table can permanently discard all of its rows.',
                'Verify consumers no longer use the table and take a restorable backup before dropping it.',
            );
        }

        return $warnings;
    }

    /** @param list<MigrationWarning> $warnings */
    private function lintColumnChange(string $table, ColumnChange $change, array &$warnings): void
    {
        $from = $change->from;
        $to = $change->to;

        if ($from->nullable && !$to->nullable) {
            $warnings[] = new MigrationWarning(
                'set_not_null',
                $table,
                $change->columnName,
                'Enforcing NOT NULL may fail if existing rows contain NULL, even if the column has a default.',
                'Backfill NULL values and prevent new ones before enforcing the constraint.',
            );
        }

        if ($this->narrows($from, $to)) {
            $warnings[] = new MigrationWarning(
                'narrow_column',
                $table,
                $change->columnName,
                'The new definition can reject, round or truncate values accepted by the old definition.',
                'Check existing values against the new bounds or allowed values and migrate incompatible rows first.',
            );
        } elseif ($this->type($from) !== $this->type($to)) {
            $warnings[] = new MigrationWarning(
                'change_column_type',
                $table,
                $change->columnName,
                'Changing the column type may require conversion of existing values.',
                'Verify the cast on representative data and consider backfilling a replacement column.',
            );
        }
    }

    private function narrows(ColumnDefinition $from, ColumnDefinition $to): bool
    {
        $fromType = $this->type($from);
        $toType = $this->type($to);

        if ($fromType === $toType && in_array($toType, ['enum', 'set'], true)) {
            return $from->enumValues !== null && $to->enumValues !== null
                && array_diff($from->enumValues, $to->enumValues) !== [];
        }

        if (in_array($fromType, ['string', 'char'], true) && in_array($toType, ['string', 'char'], true)) {
            $oldLength = $this->integerLength($from->length);
            $newLength = $this->integerLength($to->length);
            return $oldLength !== null && $newLength !== null && $newLength < $oldLength;
        }

        if ($fromType === 'decimal' && $toType === 'decimal') {
            $old = $this->decimalBounds($from->length);
            $new = $this->decimalBounds($to->length);
            return $old !== null && $new !== null && ($new[0] < $old[0] || $new[1] < $old[1]);
        }

        return false;
    }

    private function type(ColumnDefinition $column): string
    {
        $type = strtolower($column->type);
        return match ($type) {
            'integer' => 'int',
            'bool' => 'boolean',
            default => $type,
        };
    }

    private function integerLength(int|string|null $length): ?int
    {
        $length = (string) $length;
        return ctype_digit($length) ? (int) $length : null;
    }

    /** @return array{int, int}|null Integer and fractional digit capacity. */
    private function decimalBounds(int|string|null $length): ?array
    {
        if (preg_match('/^([0-9]+)(?:\s*,\s*([0-9]+))?$/D', (string) $length, $parts) !== 1) {
            return null;
        }

        $precision = (int) $parts[1];
        $scale = (int) ($parts[2] ?? '0');
        return $precision > 0 && $scale <= $precision ? [$precision - $scale, $scale] : null;
    }

    /** @param list<MigrationWarning> $warnings */
    private function lintAlteredForeignKeys(TableDiff $diff, ?TableDefinition $current, array &$warnings): void
    {
        $originalPrimaryKey = (array) ($current->primaryKey ?? []);
        $primaryKey = array_intersect($originalPrimaryKey, $diff->droppedColumns) === [] ? $originalPrimaryKey : [];
        $indexes = $diff->addedIndexes;

        foreach ($current->indexes ?? [] as $index) {
            if (
                !in_array($index->name, $diff->droppedIndexes, true)
                && array_intersect($index->columns, $diff->droppedColumns) === []
            ) {
                $indexes[] = $index;
            }
        }

        foreach ($diff->addedForeignKeys as $key) {
            if ($this->covers($key, $primaryKey, $indexes)) {
                continue;
            }

            if ($current !== null) {
                $warnings[] = $this->missingIndex($diff->tableName, $key);
            } else {
                $warnings[] = new MigrationWarning(
                    'unknown_foreign_key_index',
                    $diff->tableName,
                    $key->name,
                    "No planned index starts with {$key->column}; existing index coverage is unknown.",
                    'Supply the pre-migration table metadata or verify the child-side index manually.',
                );
            }
        }

        if ($current === null) {
            return;
        }

        // Only report regressions for retained keys, not unrelated pre-existing missing indexes.
        foreach ($current->foreignKeys as $key) {
            if (
                !in_array($key->name, $diff->droppedForeignKeys, true)
                && !in_array($key->column, $diff->droppedColumns, true)
                && $this->covers($key, $originalPrimaryKey, $current->indexes)
                && !$this->covers($key, $primaryKey, $indexes)
            ) {
                $warnings[] = $this->missingIndex($diff->tableName, $key);
            }
        }
    }

    /**
     * @param list<string> $primaryKey
     * @param list<IndexDefinition> $indexes
     */
    private function covers(ForeignKeyDefinition $key, array $primaryKey, array $indexes): bool
    {
        if (($primaryKey[0] ?? null) === $key->column) {
            return true;
        }

        foreach ($indexes as $index) {
            if (($index->columns[0] ?? null) === $key->column && strcasecmp($index->type ?? 'BTREE', 'BTREE') === 0) {
                return true;
            }
        }

        return false;
    }

    private function missingIndex(string $table, ForeignKeyDefinition $key): MigrationWarning
    {
        return new MigrationWarning(
            'missing_foreign_key_index',
            $table,
            $key->name,
            "No supporting child-side index starts with {$key->column} in the planned schema.",
            'Keep or add an index leading with the foreign-key column, or verify that your engine supplies one.',
        );
    }
}
