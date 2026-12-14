<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Compiler;

use Weline\Framework\Database\Compiler\Dialect\PgsqlDialect;
use Weline\Framework\Database\Connection\Api\Sql\QueryInterface;
use Weline\Framework\Database\Exception\DbException;

/**
 * PostgreSQL 16+ SQL 编译器
 * @since 1.0.0 支持 PostgreSQL 16+
 */
final class PgsqlCompiler extends AbstractCompiler
{
    public function __construct(?PgsqlDialect $dialect = null)
    {
        parent::__construct($dialect ?? new PgsqlDialect());
    }

    /**
     * PDO treats boolean values passed through execute(array $params) as an
     * empty string for false. PostgreSQL then rejects that value for boolean
     * columns, so normalize booleans before they reach the driver.
     */
    protected function valueToBinding(mixed $v): string|float|int|bool|null
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }

        return parent::valueToBinding($v);
    }

    protected function buildInsert(array $ast, string $table, array $options): string
    {
        $insert = $ast['insert'] ?? [];
        $insertItems = $insert['insert'] ?? [];
        $insertOrUpdateItems = $insert['i_o_u'] ?? [];
        $identityField = $options['identity_field'] ?? 'id';
        $existUpdateSql = $options['exist_update_sql'] ?? '';
        $insertUpdateFields = $options['insert_update_fields'] ?? [];
        $insertUpdateWhereFields = $options['insert_update_where_fields'] ?? [];

        $allItems = array_merge($insertItems, $insertOrUpdateItems);
        if (empty($allItems)) {
            return '';
        }

        // 与 SqliteCompiler 对齐：一律编译为单条多行 INSERT。
        // PDO 预处理不支持多语句，逐行 INSERT 串接在服务端 prepare 必报语法错误。
        $valueRows = [];
        $insertFields = [];
        $hasGeneratedIdentity = false;
        $hasExplicitIdentity = false;

        foreach ($allItems as $insertKey => $row) {
            $insertKey += 1;
            $rowHasExplicitIdentity = $identityField !== '' && !$this->isAbsentIdentityValue($row, $identityField);
            if ($identityField !== '' && !$rowHasExplicitIdentity) {
                unset($row[$identityField]);
                $hasGeneratedIdentity = true;
            } elseif ($identityField !== '') {
                $hasExplicitIdentity = true;
            }
            if ($hasGeneratedIdentity && $hasExplicitIdentity) {
                throw new \Exception(__('插入的数据记录中不允许同时存在有主键和无主键的情况！'));
            }

            $rowFields = array_keys($row);
            if ($insertFields === []) {
                $insertFields = $rowFields;
            } elseif ($rowFields !== $insertFields) {
                throw new DbException(__('批量插入的数据字段必须保持一致。'));
            }

            $rowPlaceholders = [];
            foreach ($insertFields as $field) {
                $pk = ':' . md5("insert_{$field}_field_{$insertKey}");
                $this->bindings[$pk] = $this->valueToBinding($row[$field]);
                $rowPlaceholders[] = $pk;
            }
            $valueRows[] = '(' . implode(', ', $rowPlaceholders) . ')';
        }

        $values = implode(',', $valueRows);
        $sql = '';

        if ($values !== '') {
            $insertFieldsQuoted = array_map(fn(string $f): string => $this->dialect->quoteIdentifier($f), $insertFields);
            $sql .= 'INSERT INTO ' . $table . ' (' . implode(',', $insertFieldsQuoted) . ') VALUES ' . $values;

            if ($existUpdateSql !== '') {
                $conflictFields = [];
                foreach ($insertUpdateWhereFields as $f) {
                    $f = trim((string)$f);
                    if ($f !== '' && in_array($f, $insertFields, true)) {
                        $conflictFields[] = $this->dialect->quoteIdentifier($f);
                    }
                }
                if ($conflictFields !== []) {
                    if ($existUpdateSql === QueryInterface::EXIST_UPDATE_ALL_FIELDS) {
                        $parts = [];
                        foreach ($insertFields as $f) {
                            if (in_array($f, $insertUpdateWhereFields, true) || ($identityField && $f === $identityField)) {
                                continue;
                            }
                            $q = $this->dialect->quoteIdentifier($f);
                            $parts[] = "{$q}=EXCLUDED.{$q}";
                        }
                        $existUpdateSql = empty($parts) ? 'DO NOTHING' : 'DO UPDATE SET ' . implode(', ', $parts);
                    }
                    $sql .= ' ON CONFLICT (' . implode(', ', $conflictFields) . ') ' . $existUpdateSql;
                }
            }

            if ($identityField) {
                $sql .= ' RETURNING ' . $this->dialect->quoteIdentifier($identityField);
            }
        }

        return $sql;
    }

    protected function buildUpdate(array $ast, string $table, string $wheres, array $options): string
    {
        $identityField = $options['identity_field'] ?? 'id';
        $decIncUpdates = $ast['dec_inc_updates'] ?? [];
        $update = $ast['update'] ?? ['single' => [], 'batch' => []];
        $single = $update['single'] ?? [];
        $batch = $update['batch'] ?? [];
        $extra = $ast['extra'] ?? '';

        $updateExpressions = [];

        foreach ($decIncUpdates as $field => $expr) {
            $q = $this->dialect->quoteIdentifier($field);
            $updateExpressions[$field] = "{$q} = {$q} {$expr}";
        }

        if ($batch !== []) {
            $ids = array_column($batch, $identityField);
            if ($ids !== []) {
                $placeholders = [];
                foreach ($ids as $k => $id) {
                    $pk = ':up_id_' . $k;
                    $this->bindings[$pk] = (string)$id;
                    $placeholders[] = $pk;
                }
                $idQ = $this->dialect->quoteIdentifier($identityField);
                $wheres .= (trim($wheres) !== '' ? ' AND ' : ' WHERE ') . "{$idQ} IN (" . implode(',', $placeholders) . ')';

                $keys = array_keys(current($batch));
                foreach ($keys as $col) {
                    if ($col === $identityField) {
                        continue;
                    }
                    $colQ = $this->dialect->quoteIdentifier($col);
                    $caseSql = "{$colQ} = CASE {$idQ} ";
                    foreach ($batch as $uk => $line) {
                        $uk += 1;
                        $whenKey = ':up_when_' . $identityField . '_' . $col . '_' . $uk;
                        $this->bindings[$whenKey] = (string)($line[$identityField] ?? '');
                        $thenKey = ':up_then_' . $col . '_' . $uk;
                        $val = $line[$col] ?? null;
                        // PostgreSQL PDO 绑定参数默认为 text 类型，需对整数/布尔/浮点值添加 CAST
                        if ($val === null) {
                            $this->bindings[$thenKey] = null;
                            $caseSql .= "WHEN {$whenKey} THEN {$thenKey} ";
                        } elseif (is_bool($val)) {
                            $this->bindings[$thenKey] = $val ? '1' : '0';
                            $caseSql .= "WHEN {$whenKey} THEN CAST({$thenKey} AS INTEGER) ";
                        } elseif (is_int($val) || (is_string($val) && is_numeric($val) && !str_contains($val, '.'))) {
                            $this->bindings[$thenKey] = (string)$val;
                            $caseSql .= "WHEN {$whenKey} THEN CAST({$thenKey} AS INTEGER) ";
                        } elseif (is_float($val) || (is_string($val) && is_numeric($val) && str_contains($val, '.'))) {
                            $this->bindings[$thenKey] = (string)$val;
                            $caseSql .= "WHEN {$whenKey} THEN CAST({$thenKey} AS NUMERIC) ";
                        } else {
                            $this->bindings[$thenKey] = (string)$val;
                            $caseSql .= "WHEN {$whenKey} THEN {$thenKey} ";
                        }
                    }
                    $caseSql .= 'END';
                    $updateExpressions[$col] = $caseSql;
                }
            } else {
                if (count($batch) > 1) {
                    throw new \Exception(__('更新条数大于一条时请使用示例更新'));
                }
                foreach ($batch[0] ?? [] as $f => $v) {
                    $pk = ':up_' . md5($f);
                    $this->bindings[$pk] = $this->valueToBinding($v);
                    $updateExpressions[$f] = $this->dialect->quoteIdentifier($f) . ' = ' . $pk;
                }
            }
        }

        foreach ($single as $f => $v) {
            $pk = ':up_' . md5($f);
            $this->bindings[$pk] = $this->valueToBinding($v);
            $updateExpressions[$f] = $this->dialect->quoteIdentifier($f) . ' = ' . $pk;
        }

        if ($updateExpressions === []) {
            throw new DbException(__('没有要更新的字段'));
        }

        // Batch updates carry their own identity IN(...) predicate. Only a
        // truly unbounded UPDATE (no where and no batch keys) is rejected.
        if (trim($wheres) === '') {
            throw new DbException(__('请设置更新条件'));
        }

        $setClause = implode(',', $updateExpressions);
        return trim("UPDATE {$table} SET {$setClause} {$wheres} {$extra}");
    }
}
