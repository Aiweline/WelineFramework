<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Database\Connection\Adapter\Mysql\Table;

use Weline\Framework\App\Exception;
use Weline\Framework\Database\Api\Db\Ddl\TableInterface;
use Weline\Framework\Database\Connection\Api\Sql\AbstractTable;
use Weline\Framework\Database\Connection\Api\Sql\Table\CreateInterface;
class Create extends AbstractTable implements CreateInterface
{
    public array $index_outs = [];
    public const init_vars = [
        self::table_TABLE => '',
        self::table_COMMENT => '',
        self::table_FIELDS => [],
        self::table_ALERT_FIELDS => [],
        self::table_DELETE_FIELDS => [],
        self::table_INDEXS => [],
        self::table_FOREIGN_KEYS => [],
        self::table_CONSTRAINTS => '',
        self::table_ADDITIONAL => ';',
    ];

    public function reset(): void
    {
        $this->fields = [];
        $this->indexes = [];
        $this->foreign_keys = [];
        $this->constraints = '';
        $this->additional = ';';
        $this->primary_key = '';
        $this->comment = '';
        $this->new_table_name = '';
        $this->index_outs = [];
        foreach (self::init_vars as $key => $init_var) {
            $this->$key = $init_var;
        }
    }

    public function createTable(string $table, string $comment = ''): CreateInterface
    {
        # 开始表操作
        $this->reset();
        $this->startTable($table, $comment);
        return $this;
    }

    public function addColumn(string $field_name, string $type, int|string|null $length, string $options, string $comment): CreateInterface
    {
        # 数字字段
        if ($type === TableInterface::column_type_TINYINT) {
            // TINYINT 类型直接使用，通常用于布尔值或小范围整数
            if (!$length) {
                $length = 1;
            }
            $type = 'tinyint';
        } elseif ($type === TableInterface::column_type_SMALLINT) {
            $type = 'smallint';
        } elseif ($type === TableInterface::column_type_INTEGER) {
            if (!$length) {
                $length = 11;
            }
            if (is_int($length)) {
                if ($length <= 2) {
                    $type = 'smallint';
                } elseif ($length <= 11) {
                    $type = 'int';
                } else {
                    $type = 'bigint';
                }
            } else {
                $type = 'int';
            }
        }
        $type_length = $length ? "{$type}({$length})" : $type;
        $this->fields[$field_name] = "`{$field_name}` {$type_length} {$options} COMMENT '{$comment}'";

        return $this;
    }


    public function addIndex(string $type, string $name, array|string $column, string $comment = '', string $index_method = ''): CreateInterface
    {
        $comment = $comment ? "COMMENT '{$comment}'" : '';
        $index_method = $index_method ? "USING {$index_method}" : '';
        $type = strtoupper($type);
        if (is_string($column)) {
            $column = explode(',', $column);
        }
        $quotedParts = [];
        foreach ($column as $item) {
            $clean = trim(str_replace('`', '', (string)$item));
            if ($clean === '') {
                continue;
            }
            $prefix = '';
            if (preg_match('/^(.+)\((\d+)\)\s*$/', $clean, $m)) {
                $clean = $m[1];
                $prefix = '(' . $m[2] . ')';
            } else {
                $prefixLen = $this->mysqlTextIndexPrefixLength($clean);
                if ($prefixLen > 0) {
                    $prefix = '(' . $prefixLen . ')';
                }
            }
            $quotedParts[] = '`' . $clean . '`' . $prefix;
        }
        $columnSql = implode(',', $quotedParts);
        switch ($type) {
            case self::index_type_DEFAULT:
            case 'INDEX': // 兼容旧的调用方式
                $this->indexes[] = "INDEX `{$name}`({$columnSql}) {$index_method} {$comment}";

                break;
            case self::index_type_FULLTEXT:
                $this->indexes[] = "FULLTEXT INDEX `{$name}`({$columnSql}) {$index_method} {$comment}";

                break;
            case self::index_type_UNIQUE:
                $this->indexes[] = "UNIQUE INDEX `{$name}`({$columnSql}) {$index_method} {$comment}";

                break;
            case self::index_type_SPATIAL:
                $this->indexes[] = "SPATIAL INDEX `{$name}`({$columnSql}) {$index_method} {$comment}";

                break;
            case self::index_type_KEY:
                $this->indexes[] = "KEY `{$name}`({$columnSql}) {$index_method} {$comment}";

                break;
            case self::index_type_MULTI:
                $type_of_column = getType($column);
                if (!is_array($column)) {
                    new Exception(self::index_type_MULTI . __('：此索引的column需要array类型,当前类型') . "{$type_of_column}" . ' 例如：[ID,NAME(19),AGE]');
                }
                $column = implode(',', $column);
                $this->indexes[] = "INDEX `{$name}`(`$column`) {$index_method} {$comment},";

                break;
            default:
                new Exception(__('未知的索引类型：') . $type);
        }

        return $this;
    }


    public function addAdditional(string $additional_sql = 'ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4;'): CreateInterface
    {
        $this->additional = $additional_sql;

        return $this;
    }

    public function addConstraints(string $constraints = ''): CreateInterface
    {
        $this->constraints = $constraints;

        return $this;
    }


    public function addForeignKey(string $FK_Name, string $FK_Field, string $references_table, string $references_field, bool $on_delete = false, bool $on_update = false): CreateInterface
    {
        $on_delete_str = $on_delete ? 'on delete cascade' : '';
        $on_update_str = $on_update ? 'on update cascade' : '';
        $this->foreign_keys[] = "constraint {$FK_Name} foreign key ({$FK_Field}) references {$references_table}({$references_field}) {$on_delete_str} {$on_update_str}";
        return $this;
    }

    public function create(bool $withImplicitTimestampColumns = true): mixed
    {
        // 字段
        if ($withImplicitTimestampColumns
            && !array_key_exists('`create_time`', $this->fields)
            && !array_key_exists('create_time', $this->fields)) {
            $create_time_comment_words = __('创建时间');
            $this->fields['`create_time`'] = "`create_time` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '{$create_time_comment_words}'";
        }
        if ($withImplicitTimestampColumns
            && !array_key_exists('`update_time`', $this->fields)
            && !array_key_exists('update_time', $this->fields)) {
            $update_time_comment_words = __('更新时间');
            $this->fields['`update_time`'] = "`update_time` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '{$update_time_comment_words}'";
        }
        $fields_str = implode(',' . PHP_EOL, $this->fields);
        $fields_str = rtrim($fields_str, PHP_EOL);
        // 索引
        $indexes_str = implode(',' . PHP_EOL, $this->indexes);
        $indexes_str = rtrim($indexes_str, PHP_EOL);
        // 外键
        $foreign_key_str = implode(',' . PHP_EOL, $this->foreign_keys);
        $foreign_key_str = rtrim($foreign_key_str, PHP_EOL);
        // 组装结尾逗号
        if ($this->indexes) {
            $fields_str .= ',';
        }
        if ($this->foreign_keys) {
            $indexes_str .= ',';
        }
        if ($this->constraints) {
            $foreign_key_str .= ',';
        }
        $comment = $this->comment ? "COMMENT '{$this->comment}'" : '';
        if (trim($this->additional) === '' || $this->additional === ';') {
            $this->additional = $this->getConnector()->getDefaultTableAdditional();
        }
        if (!empty($this->additional)) {
            $this->additional = str_replace(';', '', $this->additional);
            if (!str_contains($this->additional, strtolower('default')) and !str_contains($this->additional, strtoupper('default'))) {
                $this->additional .= ' default ';
            }
            if (!str_contains($this->additional, strtolower('charset')) and !str_contains($this->additional, strtoupper('charset'))) {
                $this->additional .= 'charset ' . $this->getConnection()->getConfigProvider()->getCharset() . ' ';
            }
            if (!str_contains($this->additional, strtolower('collate')) and !str_contains($this->additional, strtoupper('collate'))) {
                $this->additional .= ' collate ' . $this->getConnection()->getConfigProvider()->getCollate() . ' ';
            }
            $this->additional .= ';';
        } else {
            $this->additional = "default charset {$this->getConnection()->getConfigProvider()->getCharset()} collate {$this->getConnection()->getConfigProvider()->getCollate()};";
        }

        // SchemaDiff 已建表时，Legacy Install::createTable 再跑会撞「already exists」。
        // 与 Sqlite/Pgsql Create 对齐：已存在则幂等跳过（不改结构；结构演进走 SchemaDiff）。
        if ($this->getConnector()->tableExist($this->table)) {
            return true;
        }

        $sql = <<<createSQL
CREATE TABLE IF NOT EXISTS {$this->table}(
 {$fields_str}
 {$indexes_str}
 {$foreign_key_str}
 {$this->constraints}                 
) {$comment} {$this->additional}
createSQL;
        try {
            $result = $this->query($sql)->fetch();
        } catch (\Exception $exception) {
            throw new Exception(__('创建表失败，' . PHP_EOL . PHP_EOL . 'SQL：%{1} ' . PHP_EOL . PHP_EOL . 'ERROR：%{2}', [$sql, $exception->getMessage()]));
        }
        return $result;
    }

    /**
     * MySQL requires a prefix length for TEXT/BLOB/JSON indexes.
     * Returns 0 when no prefix is needed. Never exceeds the declared VARCHAR length
     * (prefix longer than the key part yields "Incorrect prefix key").
     *
     * COMMENT text must be ignored: e.g. varchar COMMENT 'Shared blob key' must not
     * match the blob type token.
     */
    private function mysqlTextIndexPrefixLength(string $column): int
    {
        $fieldSql = (string)($this->fields[$column] ?? $this->fields['`' . $column . '`'] ?? '');
        if ($fieldSql === '') {
            return 0;
        }
        // Drop COMMENT … so comment words cannot false-match type tokens.
        $typeSql = (string)preg_replace("/\\s+COMMENT\\s+'.*$/is", '', $fieldSql);
        $needsPrefix = preg_match('/\b(tiny|medium|long)?(text|blob)\b/i', $typeSql) === 1
            || preg_match('/\bjson\b/i', $typeSql) === 1;
        if (!$needsPrefix) {
            return 0;
        }
        if (preg_match('/\bvarchar\s*\(\s*(\d+)\s*\)/i', $typeSql, $m) === 1) {
            $declared = (int)$m[1];
            if ($declared > 0) {
                return max(1, min(191, $declared));
            }
        }

        return 191;
    }
}
