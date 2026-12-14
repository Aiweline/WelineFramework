<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Compiler;

use Weline\Framework\Database\Compiler\Dialect\MysqlDialect;
use Weline\Framework\Database\Connection\Api\Sql\QueryInterface;
use Weline\Framework\Database\Exception\DbException;

/**
 * MySQL 8.0+ SQL 编译器
 * @since 1.0.0 支持 MySQL 8.0+
 */
final class MysqlCompiler extends AbstractCompiler
{
    public function __construct(?MysqlDialect $dialect = null)
    {
        parent::__construct($dialect ?? new MysqlDialect());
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
        // PDO 原生预处理不支持多语句，逐行 INSERT 串接必报 1064（全新安装批量种子必踩）。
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
                if ($existUpdateSql === QueryInterface::EXIST_UPDATE_ALL_FIELDS) {
                    $parts = [];
                    foreach ($insertFields as $f) {
                        if (($insertUpdateWhereFields !== [] && in_array($f, $insertUpdateWhereFields, true)) ||
                            ($identityField && $f === $identityField)) {
                            continue;
                        }
                        $q = $this->dialect->quoteIdentifier($f);
                        $parts[] = "{$q}=VALUES({$q})";
                    }
                    if ($parts !== []) {
                        $existUpdateSql = 'ON DUPLICATE KEY UPDATE ' . implode(', ', $parts);
                    }
                }

                if ($existUpdateSql !== QueryInterface::EXIST_UPDATE_ALL_FIELDS && $existUpdateSql !== '') {
                    $sql .= ' ' . $existUpdateSql;
                }
            } elseif ($insertUpdateFields !== [] || $insertUpdateWhereFields !== []) {
                if ($insertUpdateFields !== []) {
                    $parts = [];
                    foreach ($insertUpdateFields as $f) {
                        $f = trim((string)$f);
                        if ($f !== '' && in_array($f, $insertFields, true)) {
                            $q = $this->dialect->quoteIdentifier($f);
                            $parts[] = "{$q}=VALUES({$q})";
                        }
                    }
                    if ($parts !== []) {
                        $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $parts);
                    }
                } else {
                    $parts = [];
                    foreach ($insertFields as $f) {
                        if ($insertUpdateWhereFields !== [] && in_array($f, $insertUpdateWhereFields, true)) {
                            continue;
                        }
                        if ($identityField && $f === $identityField) {
                            continue;
                        }
                        $q = $this->dialect->quoteIdentifier($f);
                        $parts[] = "{$q}=VALUES({$q})";
                    }
                    if ($parts !== []) {
                        $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $parts);
                    }
                }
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
                        $this->bindings[$thenKey] = $val === null ? null : (is_bool($val) ? ($val ? '1' : '0') : (string)$val);
                        $caseSql .= "WHEN {$whenKey} THEN {$thenKey} ";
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
