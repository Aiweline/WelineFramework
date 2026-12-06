<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Schema;

/**
 * 比较声明式 TableSchema 与库表实际 TableSchema，产出 SchemaDiffOp 列表。
 */
final class SchemaDiffEngine
{
    /**
     * @return list<SchemaDiffOp>
     */
    public function diff(
        TableSchema $declared,
        ?TableSchema $actual,
        ?string $databaseType = null,
        ?callable $indexPhysicalIdentity = null,
    ): array {
        $ops = [];
        $tableName = $declared->tableName;
        $modelClass = $declared->modelClass;
        IndexDefinitionContract::assertDeclaredNames($declared->indexes, $indexPhysicalIdentity);

        if ($actual === null) {
            $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_CREATE_TABLE, $tableName, $declared, $modelClass);
            return $ops;
        }

        $declaredCols = $this->columnsByKey($declared->columns);
        $actualCols = $this->columnsByKey($actual->columns);
        $sqliteCompositePrimaryKey = $databaseType === 'sqlite'
            && count(array_filter(
                $declared->columns,
                static fn(ColumnDefinition $column): bool => $column->primaryKey,
            )) > 1;

        $declaredPrimaryKeys = $this->primaryKeyColumns($declared->columns);
        $actualPrimaryKeys = $this->primaryKeyColumns($actual->columns);
        $primaryKeyPromotionNeeded = $declaredPrimaryKeys !== []
            && $declaredPrimaryKeys !== $actualPrimaryKeys;
        // Declared wider than physical: trust physical PK; never MODIFY COLUMN to add PRIMARY.
        $trustPhysicalPrimaryKey = false;
        if ($primaryKeyPromotionNeeded
            && $actualPrimaryKeys !== []
            && $this->isPrimaryKeyColumnSubset($actualPrimaryKeys, $declaredPrimaryKeys)
        ) {
            $trustPhysicalPrimaryKey = true;
            $primaryKeyPromotionNeeded = false;
        }
        $promoteReplaceUniqueNames = [];
        if ($primaryKeyPromotionNeeded && $actualPrimaryKeys === []) {
            // Exact UNIQUE match, or legacy UNIQUE whose columns are a subset of the
            // declared PK (e.g. MetaLocal 3-col UNIQUE → 5-col PRIMARY with scope/version).
            $promoteReplaceUniqueNames = $this->findPromotableUniqueIndexNames(
                $actual->indexes,
                $declaredPrimaryKeys,
            );
        }
        $promoteReplaceUniqueKeys = [];
        foreach ($promoteReplaceUniqueNames as $uniqueName) {
            $promoteReplaceUniqueKeys[strtolower($uniqueName)] = true;
        }
        $deferPrimaryKeyFlags = $primaryKeyPromotionNeeded || $trustPhysicalPrimaryKey;

        foreach ($declared->columns as $col) {
            if (!isset($actualCols[$col->name])) {
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_ADD_COLUMN, $tableName, $col, $modelClass);
            } else {
                $existing = $actualCols[$col->name];
                if ($deferPrimaryKeyFlags
                    && $this->columnEqualsIgnoringPrimaryKey($col, $existing, $databaseType, $sqliteCompositePrimaryKey)
                ) {
                    // Primary-key flag drift is handled by KIND_PROMOTE_PRIMARY_KEY (or trusted physical).
                    continue;
                }
                if (!$this->columnEquals($col, $existing, $databaseType, $sqliteCompositePrimaryKey)
                    && !$this->skipTimestampCompatibleModify($col, $existing)) {
                    // Never push declared primaryKey=true onto MODIFY when physical PK is trusted
                    // or promotion is deferred — MySQL rejects "Multiple primary key defined".
                    $colForModify = $deferPrimaryKeyFlags
                        ? $this->columnWithPrimaryKeyFlag($col, $existing->primaryKey)
                        : $col;
                    $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_MODIFY_COLUMN, $tableName, $colForModify, $modelClass, $existing);
                }
            }
        }
        foreach ($actual->columns as $col) {
            if (!isset($declaredCols[$col->name])) {
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_DROP_COLUMN, $tableName, $col, $modelClass);
            }
        }

        $declaredIndexes = $this->indexesByKey($declared->indexes);
        $actualIndexes = $this->indexesByKey($actual->indexes);
        $indexReplaceNames = [];
        foreach ($declaredIndexes as $name => $declaredIndex) {
            if (!isset($actualIndexes[$name])
                || IndexDefinitionContract::equals($declaredIndex, $actualIndexes[$name], $databaseType)) {
                continue;
            }
            // 同名但定义漂移（含 PostgreSQL 遗留表达式/谓词唯一索引）：DROP 旧物理索引后 ADD 声明索引。
            $indexReplaceNames[$name] = true;
            $ops[] = new SchemaDiffOp(
                SchemaDiffOp::KIND_DROP_INDEX,
                $tableName,
                $actualIndexes[$name],
                $modelClass,
            );
            $ops[] = new SchemaDiffOp(
                SchemaDiffOp::KIND_ADD_INDEX,
                $tableName,
                $declaredIndex,
                $modelClass,
            );
        }
        // Index DDL is ordered after ADD_COLUMN by SchemaDiffExecutor.  A
        // column declared in this target schema is therefore available to an
        // index in the same migration batch even when it is absent from the
        // pre-migration physical snapshot.  Undeclared/misspelled columns stay
        // excluded because they are not present in this declared set.
        $declaredColNames = array_fill_keys(array_map(fn (ColumnDefinition $c) => $c->name, $declared->columns), true);
        $explicitUniqueColumns = IndexDefinitionContract::explicitSingleUniqueColumnMap($declared->indexes);
        $reservedImplicitIndexNames = IndexDefinitionContract::reservedIdentities(
            $indexPhysicalIdentity,
            $declared->indexes,
            $actual->indexes,
        );
        $implicitUniqueActualNames = [];
        foreach ($declared->columns as $col) {
            if (!$col->unique || $col->primaryKey || isset($explicitUniqueColumns[$col->name])) {
                continue;
            }
            $matched = false;
            foreach ($actual->indexes as $actualIndex) {
                if ($actualIndex->type !== 'UNIQUE' || $actualIndex->columns !== [$col->name]) {
                    continue;
                }
                $implicitUniqueActualNames[strtolower($actualIndex->name)] = true;
                $matched = true;
                break;
            }
            if (!$matched
                && $databaseType === 'sqlite'
                && isset($actualCols[$col->name])
                && $actualCols[$col->name]->unique
            ) {
                // SQLite constraint-owned UNIQUE indexes are anonymous and
                // cannot be dropped independently. Connector column metadata
                // exposes their exact single-column semantic ownership.
                $matched = true;
            }
            if (!$matched) {
                $implicitName = IndexDefinitionContract::resolveImplicitName(
                    $tableName,
                    $col->name,
                    $reservedImplicitIndexNames,
                    $indexPhysicalIdentity,
                );
                $reservedImplicitIndexNames[strtolower($implicitName)] = true;
                if ($indexPhysicalIdentity !== null) {
                    $reservedImplicitIndexNames[strtolower($indexPhysicalIdentity($implicitName))] = true;
                }
                $ops[] = new SchemaDiffOp(
                    SchemaDiffOp::KIND_ADD_INDEX,
                    $tableName,
                    new IndexDefinition(
                        name: $implicitName,
                        columns: [$col->name],
                        type: 'UNIQUE',
                        comment: $col->comment,
                    ),
                    $modelClass,
                );
            }
        }
        foreach ($declared->indexes as $idx) {
            $indexKey = strtolower($idx->name);
            if (isset($indexReplaceNames[$indexKey]) || isset($actualIndexes[$indexKey])) {
                continue;
            }
            // PRIMARY already enforces uniqueness; do not also ADD a UNIQUE on the same columns.
            if (strtoupper($idx->type) === 'UNIQUE'
                && $this->columnsEqualUnordered($idx->columns, $declaredPrimaryKeys)) {
                continue;
            }
            $allColsExist = true;
            foreach ($idx->columns as $col) {
                if (!isset($declaredColNames[$col])) {
                    $allColsExist = false;
                    break;
                }
            }
            if ($allColsExist) {
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_ADD_INDEX, $tableName, $idx, $modelClass);
            }
        }
        $matchedActualIndexNames = [];
        foreach ($actual->indexes as $idx) {
            $indexKey = strtolower($idx->name);
            if (isset($implicitUniqueActualNames[$indexKey]) || isset($indexReplaceNames[$indexKey])) {
                continue;
            }
            if (!isset($declaredIndexes[$indexKey])) {
                // Consumed by KIND_PROMOTE_PRIMARY_KEY (DROP UNIQUE + ADD PRIMARY).
                if (isset($promoteReplaceUniqueKeys[$indexKey])) {
                    continue;
                }
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_DROP_INDEX, $tableName, $idx, $modelClass);
                continue;
            }
            if ($databaseType === 'pgsql' && isset($matchedActualIndexNames[$indexKey])) {
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_DROP_INDEX, $tableName, $idx, $modelClass);
                continue;
            }
            $matchedActualIndexNames[$indexKey] = true;
        }

        $declaredFks = $this->fksByKey($declared->foreignKeys);
        $actualFks = $this->fksByKey($actual->foreignKeys);
        foreach ($actual->foreignKeys as $fk) {
            if (!isset($declaredFks[$fk->name])) {
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_DROP_FOREIGN_KEY, $tableName, $fk, $modelClass);
            }
        }
        foreach ($declared->foreignKeys as $fk) {
            if (!isset($actualFks[$fk->name])) {
                $ops[] = new SchemaDiffOp(SchemaDiffOp::KIND_ADD_FOREIGN_KEY, $tableName, $fk, $modelClass);
            }
        }

        $declaredComment = (string) $declared->comment;
        $actualComment = (string) $actual->comment;
        // SQLite does not persist table comments. Treating an empty physical
        // comment as drift makes every setup run emit the same no-op DDL and
        // prevents a target-code read-only validation from ever reaching zero.
        if ($databaseType !== 'sqlite' && $declaredComment !== $actualComment) {
            $ops[] = new SchemaDiffOp(
                SchemaDiffOp::KIND_MODIFY_TABLE_COMMENT,
                $tableName,
                $declaredComment,
                $modelClass,
                $actualComment
            );
        }

        if ($primaryKeyPromotionNeeded) {
            if ($actualPrimaryKeys !== []) {
                // Opposite drift (physical wider / disjoint) — refuse silent rewrite.
                // (Declared-wider subset already handled via $trustPhysicalPrimaryKey above.)
                throw new \RuntimeException(
                    'physical primary key differs from declared primary key; refuse silent rewrite'
                    . '; table=' . $tableName
                    . '; declared=' . implode(',', $declaredPrimaryKeys)
                    . '; physical=' . implode(',', $actualPrimaryKeys)
                );
            }
            foreach ($declaredPrimaryKeys as $pkCol) {
                if (!isset($actualCols[$pkCol]) && !isset($declaredCols[$pkCol])) {
                    throw new \RuntimeException(
                        'declared primary key column missing from schema; table=' . $tableName
                        . '; column=' . $pkCol
                    );
                }
            }
            $replaceUnique = $promoteReplaceUniqueNames;
            if ($replaceUnique === []) {
                $physicalUniques = [];
                foreach ($actual->indexes as $index) {
                    if (strtoupper($index->type) === 'UNIQUE') {
                        $physicalUniques[] = $index->name . '(' . implode(',', $index->columns) . ')';
                    }
                }
                if ($physicalUniques !== []) {
                    throw new \RuntimeException(
                        'declared primary key has no exact or subset UNIQUE match to promote'
                        . '; table=' . $tableName
                        . '; declared=' . implode(',', $declaredPrimaryKeys)
                        . '; unique_indexes=' . implode('|', $physicalUniques)
                    );
                }
            }
            $ops[] = new SchemaDiffOp(
                SchemaDiffOp::KIND_PROMOTE_PRIMARY_KEY,
                $tableName,
                new PrimaryKeyPromotionDefinition($declaredPrimaryKeys, $replaceUnique),
                $modelClass,
                $actualPrimaryKeys,
            );
        }

        return $ops;
    }

    /**
     * @param list<ColumnDefinition> $columns
     * @return list<string>
     */
    private function primaryKeyColumns(array $columns): array
    {
        $keys = [];
        foreach ($columns as $column) {
            if ($column->primaryKey) {
                $keys[] = $column->name;
            }
        }
        return $keys;
    }

    /**
     * True when every column in $subset appears in $superset (order-independent).
     *
     * @param list<string> $subset
     * @param list<string> $superset
     */
    private function isPrimaryKeyColumnSubset(array $subset, array $superset): bool
    {
        if ($subset === []) {
            return false;
        }
        $super = array_fill_keys($superset, true);
        foreach ($subset as $col) {
            if (!isset($super[$col])) {
                return false;
            }
        }

        return true;
    }

    private function columnWithPrimaryKeyFlag(ColumnDefinition $column, bool $primaryKey): ColumnDefinition
    {
        if ($column->primaryKey === $primaryKey) {
            return $column;
        }

        return new ColumnDefinition(
            name: $column->name,
            type: $column->type,
            length: $column->length,
            nullable: $column->nullable,
            primaryKey: $primaryKey,
            autoIncrement: $column->autoIncrement,
            default: $column->default,
            comment: $column->comment,
            unique: $column->unique,
        );
    }

    /**
     * @param list<IndexDefinition> $indexes
     * @param list<string> $columns
     * @return list<string>
     */
    /**
     * @param list<IndexDefinition> $indexes
     * @param list<string> $primaryKeyColumns
     * @return list<string>
     */
    private function findPromotableUniqueIndexNames(array $indexes, array $primaryKeyColumns): array
    {
        $exact = $this->findExactUniqueIndexNames($indexes, $primaryKeyColumns);
        if ($exact !== []) {
            return $exact;
        }
        return $this->findSubsetUniqueIndexNames($indexes, $primaryKeyColumns);
    }

    private function findExactUniqueIndexNames(array $indexes, array $columns): array
    {
        $wanted = array_values($columns);
        $names = [];
        foreach ($indexes as $index) {
            if (strtoupper($index->type) !== 'UNIQUE') {
                continue;
            }
            // Column set match (order-independent): PRIMARY KEY column order follows
            // schema_primary_keys; physical UNIQUE may list the same columns differently.
            if ($this->columnsEqualUnordered($index->columns, $wanted)) {
                $names[] = $index->name;
            }
        }
        return $names;
    }

    /**
     * Legacy UNIQUE whose columns are a proper subset of the declared PRIMARY KEY.
     * Uniqueness on the subset already implies uniqueness on the expanded key set,
     * so DROP subset UNIQUE + ADD PRIMARY KEY is safe without an intermediate UNIQUE.
     *
     * @param list<IndexDefinition> $indexes
     * @param list<string> $primaryKeyColumns
     * @return list<string>
     */
    private function findSubsetUniqueIndexNames(array $indexes, array $primaryKeyColumns): array
    {
        if ($primaryKeyColumns === []) {
            return [];
        }
        $pkSet = array_fill_keys($primaryKeyColumns, true);
        $names = [];
        foreach ($indexes as $index) {
            if (strtoupper($index->type) !== 'UNIQUE' || $index->columns === []) {
                continue;
            }
            if ($this->columnsEqualUnordered($index->columns, $primaryKeyColumns)) {
                continue;
            }
            foreach ($index->columns as $column) {
                if (!isset($pkSet[$column])) {
                    continue 2;
                }
            }
            $names[] = $index->name;
        }
        return $names;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function columnsEqualUnordered(array $a, array $b): bool
    {
        $left = array_values($a);
        $right = array_values($b);
        sort($left);
        sort($right);
        return $left === $right;
    }

    /**
     * @param list<IndexDefinition> $indexes
     * @param list<string> $columns
     */
    private function hasMatchingDeclaredUnique(array $indexes, array $columns): bool
    {
        return $this->findExactUniqueIndexNames($indexes, $columns) !== [];
    }

    private function columnEqualsIgnoringPrimaryKey(
        ColumnDefinition $a,
        ColumnDefinition $b,
        ?string $databaseType = null,
        bool $sqliteCompositePrimaryKey = false,
    ): bool {
        return $a->name === $b->name
            && $this->columnTypeCompatible($a, $b, $databaseType)
            && $this->normalizeLength($a->type, $a->length, $databaseType)
                === $this->normalizeLength($b->type, $b->length, $databaseType)
            && $a->nullable === $b->nullable
            && $this->columnAutoIncrementCompatible($a, $b, $databaseType, $sqliteCompositePrimaryKey)
            && $this->columnUniqueCompatible($a, $b)
            && $this->columnCommentCompatible($a, $b)
            && $this->columnDefaultCompatible($a, $b, $databaseType);
    }

    /** @return array<string, ColumnDefinition> */
    private function columnsByKey(array $columns): array
    {
        $out = [];
        foreach ($columns as $c) {
            $out[$c->name] = $c;
        }
        return $out;
    }

    /** @return array<string, IndexDefinition> */
    private function indexesByKey(array $indexes): array
    {
        $out = [];
        foreach ($indexes as $i) {
            $out[strtolower($i->name)] = $i;
        }
        return $out;
    }

    /** @return array<string, ForeignKeyDefinition> */
    private function fksByKey(array $fks): array
    {
        $out = [];
        foreach ($fks as $f) {
            $out[$f->name] = $f;
        }
        return $out;
    }

    private function columnEquals(
        ColumnDefinition $a,
        ColumnDefinition $b,
        ?string $databaseType = null,
        bool $sqliteCompositePrimaryKey = false,
    ): bool {
        return $a->name === $b->name
            && $this->columnTypeCompatible($a, $b, $databaseType)
            && $this->normalizeLength($a->type, $a->length, $databaseType)
                === $this->normalizeLength($b->type, $b->length, $databaseType)
            && $a->nullable === $b->nullable
            && $a->primaryKey === $b->primaryKey
            && $this->columnAutoIncrementCompatible($a, $b, $databaseType, $sqliteCompositePrimaryKey)
            && $this->columnUniqueCompatible($a, $b)
            && $this->columnCommentCompatible($a, $b)
            && $this->columnDefaultCompatible($a, $b, $databaseType);
    }

    private function columnTypeCompatible(
        ColumnDefinition $declared,
        ColumnDefinition $actual,
        ?string $databaseType,
    ): bool {
        $declaredType = $this->normalizeType($declared->type);
        $actualType = $this->normalizeType($actual->type);
        if (\in_array($databaseType, ['pgsql', 'postgres', 'postgresql'], true)) {
            $declaredType = $this->normalizePgsqlType($declaredType);
            $actualType = $this->normalizePgsqlType($actualType);
        }
        if ($declaredType === $actualType) {
            return true;
        }
        // MySQL TEXT/BLOB 家族容量递增；物理列不小于声明时 MODIFY 只会截断现存数据（Data too long）。
        // 注意：json 不进本数组——json 声明在 MariaDB 物理层可为 longtext（收缩方向），
        // 由下方 mysql/mariadb 专用分支做双向兼容，容量 rank 规则会误拒。
        foreach ([
            ['tinytext', 'text', 'mediumtext', 'longtext'],
            ['tinyblob', 'blob', 'mediumblob', 'longblob'],
        ] as $family) {
            $declaredRank = array_search($declaredType, $family, true);
            $actualRank = array_search($actualType, $family, true);
            if ($declaredRank !== false && $actualRank !== false) {
                return $actualRank >= $declaredRank;
            }
        }
        if (in_array($databaseType, ['mysql', 'mariadb'], true)
            && (($declaredType === 'json'
                    && in_array($actualType, ['longtext', 'mediumtext', 'text', 'tinytext'], true))
                || ($actualType === 'json'
                    && in_array($declaredType, ['longtext', 'mediumtext', 'text', 'tinytext'], true)))) {
            return true;
        }
        if (in_array($databaseType, ['mysql', 'mariadb'], true)
            && $this->isBooleanTinyintCompatible($declaredType, $declared, $actualType, $actual)) {
            return true;
        }
        if ($databaseType !== 'sqlite'
            || !$declared->primaryKey
            || !$declared->autoIncrement
            || !$actual->primaryKey
            || !$actual->autoIncrement) {
            return false;
        }

        // SQLite 的自增 rowid 别名只接受精确的 INTEGER PRIMARY KEY。
        // bigint/smallint 是声明侧语义，物理层必须收敛为 INTEGER。
        $integerFamily = ['int', 'bigint', 'smallint', 'tinyint', 'mediumint'];
        return in_array($declaredType, $integerFamily, true)
            && in_array($actualType, $integerFamily, true);
    }

    private function columnDefaultCompatible(
        ColumnDefinition $declared,
        ColumnDefinition $actual,
        ?string $databaseType,
    ): bool {
        if ($declared->autoIncrement && $actual->autoIncrement) {
            // PostgreSQL reports the backing sequence expression while the
            // declaration describes AUTO_INCREMENT semantically.
            return true;
        }

        $expected = (string)($declared->default ?? '');
        $observed = (string)($actual->default ?? '');
        if ($expected === $observed) {
            return true;
        }
        if ($this->isBooleanType($declared->type) && $this->isBooleanType($actual->type)) {
            return $this->booleanLiteral($expected) === $this->booleanLiteral($observed);
        }
        $isMysql = \in_array($databaseType, ['mysql', 'mariadb'], true);
        if ($isMysql) {
            $declaredTypeNormalized = $this->normalizeType($declared->type);
            $actualTypeNormalized = $this->normalizeType($actual->type);
            $defaultDroppedSide = static fn(string $type): bool => \preg_match(
                '/\b(text|blob|json|geometry|point|linestring|polygon)\b/',
                $type,
            ) === 1;
            // mysqlColumnDef() 对 text/blob/json/geometry 家族静默丢弃 DEFAULT
            // （MariaDB 侧同样不物化/以 NULL 字面量呈现），diff 不能把
            // 「声明有 default、实际没有」当成漂移，否则 modify_column 永不收敛。
            // 双向覆盖：声明→实际被丢弃（declared 有、actual NULL），
            // 与声明侧同型但另一侧类型是同族（json 声明落库为 longtext+CHECK）。
            if (($defaultDroppedSide($declaredTypeNormalized) || $defaultDroppedSide($actualTypeNormalized))
                && (
                    ($actual->default === null || strcasecmp((string)$actual->default, 'NULL') === 0)
                    || ($declared->default === null)
                )) {
                return true;
            }
        }
        if ($isMysql
            && $this->isTextBlobType($declared->type)
            && ((string)($declared->default ?? '') !== '')
            && ($actual->default === null || strcasecmp((string)$actual->default, 'NULL') === 0)) {
            return true;
        }
        if ($isMysql
            && (($declared->default === null && $this->decodeMysqlInformationSchemaDefault((string)($actual->default ?? '')) === '')
                || ($declared->default === '' && strcasecmp((string)($actual->default ?? ''), 'NULL') === 0))) {
            return true;
        }
        $isPgsql = \in_array($databaseType, ['pgsql', 'postgres', 'postgresql'], true);
        if (!$isPgsql && \in_array($databaseType, ['mysql', 'mariadb'], true)) {
            // MariaDB information_schema.COLUMN_DEFAULT stores SQL NULL as the
            // unquoted token NULL, and string defaults inside quotes.
            $observed = $this->decodeMysqlInformationSchemaDefault($observed);
            if ($expected === $observed) {
                return true;
            }
        }
        if ($isPgsql) {
            $observed = $this->unwrapPgsqlLiteralDefault($observed);
            if ($expected === $observed) {
                return true;
            }
        }
        if ($this->numericDefaultCompatible($declared, $actual, $expected, $observed)) {
            return true;
        }
        if (!$isPgsql) {
            return false;
        }

        // information_schema exposes PostgreSQL literal defaults with their
        // storage cast, for example ''::character varying. The cast is not a
        // semantic schema difference from the portable declaration.
        if (\preg_match(
            "/^'(.*)'::(?:character varying|text)$/Ds",
            $observed,
            $matches,
        ) === 1) {
            $observed = \str_replace("''", "'", $matches[1]);
        }
        return $expected === $observed;
    }


    private function isTextBlobType(string $type): bool
    {
        return in_array($this->normalizeType($type), [
            'text',
            'tinytext',
            'mediumtext',
            'longtext',
            'blob',
            'tinyblob',
            'mediumblob',
            'longblob',
        ], true);
    }

    private function isBooleanTinyintCompatible(
        string $declaredType,
        ColumnDefinition $declared,
        string $actualType,
        ColumnDefinition $actual,
    ): bool {
        $booleanSide = null;
        $tinyintSide = null;
        if ($declaredType === 'boolean' && $actualType === 'tinyint') {
            $booleanSide = $declared;
            $tinyintSide = $actual;
        } elseif ($declaredType === 'tinyint' && $actualType === 'boolean') {
            $booleanSide = $actual;
            $tinyintSide = $declared;
        }
        if ($booleanSide === null) {
            return false;
        }
        return (string)($tinyintSide->length ?? '') === '1';
    }

    private function isBooleanType(string $type): bool
    {
        return \in_array(\strtolower($type), ['bool', 'boolean'], true);
    }

    private function booleanLiteral(string $value): ?bool
    {
        $value = \strtolower(\trim($value));
        if ($value === '' || $value === 'null') {
            return null;
        }

        return match ($value) {
            '1', 'true', 't', 'yes' => true,
            '0', 'false', 'f', 'no' => false,
            default => null,
        };
    }

    private function decodeMysqlInformationSchemaDefault(string $observed): string
    {
        if (strcasecmp($observed, 'NULL') === 0) {
            return '';
        }
        if (preg_match("/^'(.*)'$/sD", $observed, $matches) === 1) {
            return str_replace("''", "'", $matches[1]);
        }
        return $observed;
    }

    private function unwrapPgsqlLiteralDefault(string $observed): string
    {
        if (preg_match(
            "/^'(.*)'::(?:character varying|character|bpchar|text|numeric|decimal|real|double precision|smallint|integer|bigint)$/Ds",
            $observed,
            $matches,
        ) === 1) {
            return str_replace("''", "'", $matches[1]);
        }
        if (preg_match(
            '/^\(?([+-]?\d+(?:\.\d+)?)\)?::(?:numeric|decimal|real|double precision|smallint|integer|bigint)$/D',
            $observed,
            $matches,
        ) === 1) {
            return $matches[1];
        }
        return $observed;
    }

    private function numericDefaultCompatible(
        ColumnDefinition $declared,
        ColumnDefinition $actual,
        string $expected,
        string $observed,
    ): bool {
        $numericTypes = [
            'tinyint',
            'smallint',
            'mediumint',
            'int',
            'bigint',
            'decimal',
            'numeric',
            'float',
            'double',
            'real',
        ];
        if (!in_array($this->normalizeType($declared->type), $numericTypes, true)
            || !in_array($this->normalizeType($actual->type), $numericTypes, true)) {
            return false;
        }

        $expected = $this->normalizeNumericLiteral($expected);
        $observed = $this->normalizeNumericLiteral($observed);
        return $expected !== null && $expected === $observed;
    }

    private function normalizeNumericLiteral(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/D', $value, $matches) !== 1) {
            return null;
        }

        $integer = ltrim($matches[2], '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = rtrim((string)($matches[3] ?? ''), '0');
        $normalized = $integer . ($fraction === '' ? '' : '.' . $fraction);
        if (($matches[1] ?? '') === '-' && $normalized !== '0') {
            $normalized = '-' . $normalized;
        }

        return $normalized;
    }

    /** timestamp/datetime/date 间变更易触发 PostgreSQL USING/UPDATE 转换错误，跳过兼容的 MODIFY */
    private function columnUniqueCompatible(ColumnDefinition $declared, ColumnDefinition $actual): bool
    {
        // Physical adapters expose uniqueness as an index/constraint and may
        // also mirror it onto the column. Index comparison below is the
        // authoritative source; comparing the mirrored flag here would create
        // a permanent MODIFY COLUMN loop for separately declared unique indexes.
        return true;
    }

    private function columnAutoIncrementCompatible(
        ColumnDefinition $declared,
        ColumnDefinition $actual,
        ?string $databaseType,
        bool $sqliteCompositePrimaryKey,
    ): bool {
        if ($databaseType === 'sqlite'
            && $sqliteCompositePrimaryKey
            && $declared->primaryKey
            && $declared->autoIncrement
            && !$actual->autoIncrement) {
            // SQLite only permits AUTOINCREMENT on one exact INTEGER PRIMARY
            // KEY column.  The CREATE adapter intentionally suppresses it for
            // a composite primary key while retaining the portable declaration.
            return true;
        }
        if ($databaseType === 'sqlite'
            && $declared->autoIncrement
            && !$declared->primaryKey
            && !$actual->autoIncrement) {
            // AUTOINCREMENT 在 SQLite 语法上只允许挂在单列 INTEGER PRIMARY KEY；
            // 非主键列的声明式 autoIncrement 物理上不可表达，按等价处理避免
            // 永久 modify_column 残余。
            return true;
        }
        return $declared->autoIncrement === $actual->autoIncrement;
    }

    private function columnCommentCompatible(ColumnDefinition $declared, ColumnDefinition $actual): bool
    {
        return $actual->comment === '' || (string) $declared->comment === (string) $actual->comment;
    }

    private function skipTimestampCompatibleModify(ColumnDefinition $declared, ColumnDefinition $actual): bool
    {
        $tsTypes = ['timestamp', 'datetime', 'timestamptz', 'date', 'timestamp with time zone', 'timestamp without time zone'];
        $declaredNorm = $this->normalizeType($declared->type);
        $actualType = strtolower($actual->type);
        if (!in_array($actualType, $tsTypes, true)) {
            return false;
        }
        return $declaredNorm === 'timestamp' || $declaredNorm === 'date';
    }

    private function normalizeType(string $type): string
    {
        $t = strtolower($type);
        $map = [
            'integer' => 'int',
            'int' => 'int',
            'bigint' => 'bigint',
            'smallint' => 'smallint',
            'tinyint' => 'tinyint',
            'mediumint' => 'mediumint',
            'datetime' => 'timestamp',
            'timestamptz' => 'timestamp',
            'date' => 'date',
            'timestamp with time zone' => 'timestamp',
            'timestamp without time zone' => 'timestamp',
        ];
        return $map[$t] ?? $t;
    }

    private function normalizePgsqlType(string $type): string
    {
        return match ($type) {
            'decimal', 'numeric' => 'numeric',
            'tinyint', 'smallint' => 'smallint',
            'mediumint', 'int', 'year' => 'int',
            'float', 'real' => 'real',
            'double', 'double precision' => 'double',
            'char', 'character' => 'char',
            'varchar', 'character varying' => 'varchar',
            'tinytext', 'mediumtext', 'longtext', 'text' => 'text',
            'tinyblob', 'mediumblob', 'longblob', 'blob', 'bytea' => 'bytea',
            'json', 'jsonb' => 'jsonb',
            'bool', 'boolean' => 'boolean',
            default => $type,
        };
    }

    private function normalizeLength(string $type, int|string|null $length, ?string $databaseType = null): string
    {
        $normalizedType = $this->normalizeType($type);
        if (\in_array($databaseType, ['pgsql', 'postgres', 'postgresql'], true)) {
            $normalizedType = $this->normalizePgsqlType($normalizedType);
            if (\in_array($normalizedType, [
                'int',
                'bigint',
                'smallint',
                'real',
                'double',
                'text',
                'bytea',
                'jsonb',
                'boolean',
                'timestamp',
                'date',
                'time',
            ], true)) {
                return '';
            }
        }
        if (in_array($normalizedType, [
            'int',
            'bigint',
            'smallint',
            'tinyint',
            'mediumint',
            'tinytext',
            'text',
            'mediumtext',
            'longtext',
            'tinyblob',
            'blob',
            'mediumblob',
            'longblob',
        ], true)) {
            return '';
        }
        $value = trim((string) ($length ?? ''));
        if (\in_array($normalizedType, ['decimal', 'numeric'], true)
            && preg_match('/^(\d+)(?:\s*,\s*(\d+))?$/D', $value, $matches) === 1) {
            return (int)$matches[1] . ',' . (int)($matches[2] ?? 0);
        }
        return $value === '0' ? '' : $value;
    }

}
