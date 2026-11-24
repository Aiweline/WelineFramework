<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Query;

/**
 * 列表查询结果的默认容器。
 *
 * 设计目标（与 fetchArray() 的区别）：
 *   - 每行是**关联数组**，不再逐行 `ObjectManager::make()` 构造模型对象。
 *     实测 2085 行时旧 fetch() 需 65.32ms / +327.61MB，fetchArray() 仅 4.23ms / +1.35MB。
 *   - 仍保留 `getItems()`，使既有 `->fetch()->getItems()` 调用点（全仓 94 处）零改动可用。
 *     `getItems()` 返回的是**纯数组列表**；调用方若需要模型对象，用 `fetchModel()`。
 *
 * 为什么不是直接返回 array：
 *   全仓存在「`$x = ...->fetch(); if (is_array($x)) { ... }`」这类写法（实测 52 处）。
 *   若 `fetch()` 直接变纯数组，这些分支会静默翻转。
 *   RowCollection 不是数组（`is_array()` 仍为 false），因此**不改变这些分支的现行走向**；
 *   语义切换留给调用方显式迁移。
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
final class RowCollection implements \IteratorAggregate, \ArrayAccess, \Countable, \JsonSerializable
{
    /** @var array<int, array<string, mixed>> */
    private array $rows;

    private string $modelClass;

    /**
     * 分页状态来源模型：`$model->pagination()->select()->fetch()` 链路中，
     * pagination 元数据（page/pageSize/totalSize/lastPage）存在模型上而非本容器。
     * 保留引用使 `getPagination()/getPaginationData()/getPaginationState()`
     * 在容器上可用，兼容 fetch() 返回对象化之前的调用形态。
     */
    private ?\Weline\Framework\Database\AbstractModel $paginationSource = null;

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param class-string $modelClass 仅用于 `fetchModel()`/`firstModel()` 按需水合，不参与缓存
     */
    public function __construct(array $rows, string $modelClass = '', ?\Weline\Framework\Database\AbstractModel $paginationSource = null)
    {
        $this->rows = \array_values($rows);
        $this->modelClass = $modelClass;
        $this->paginationSource = $paginationSource;
    }

    /**
     * 兼容既有 `->fetch()->getItems()`：返回纯数组行列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function getItems(): array
    {
        return $this->rows;
    }

    /**
     * 兼容既有 `->fetch()->toArray()`。
     *
     * @return array<int, array<string, mixed>>
     */
    public function toArray(): array
    {
        return $this->rows;
    }

    /**
     * 兼容旧 fetch() 返回模型对象时的 `->getOriginData()` 调用：
     * 对象时代返回模型原始数据，对数组行时代返回行列表本身。
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOriginData(): array
    {
        return $this->rows;
    }

    /**
     * 分页 HTML（委托给产生本结果的模型；无分页来源时返回空串）。
     */
    public function getPagination(string $pagination_style = 'pagination-rounded', string $url_path = '', bool $use_backend_url = false): string
    {
        if ($this->paginationSource === null) {
            return '';
        }

        return $this->paginationSource->getPagination($pagination_style, $url_path, $use_backend_url);
    }

    /**
     * 分页数据（含 html/totalSize/lastPage 等），委托给来源模型。
     */
    public function getPaginationData(string $url_path = '', string $pagination_style = 'pagination-rounded', bool $use_backend_url = false): array
    {
        if ($this->paginationSource === null) {
            return ['page' => 1, 'pageSize' => 0, 'totalSize' => 0, 'lastPage' => 0, 'html' => ''];
        }

        return $this->paginationSource->getPaginationData($url_path, $pagination_style, $use_backend_url);
    }

    /**
     * 分页状态（page/pageSize/totalSize/lastPage），委托给来源模型。
     */
    public function getPaginationState(): array
    {
        if ($this->paginationSource === null) {
            return ['page' => 1, 'pageSize' => 0, 'totalSize' => 0, 'lastPage' => 0];
        }

        return $this->paginationSource->getPaginationState();
    }

    /**
     * 第一行（纯数组）；空集合返回空数组。
     *
     * @return array<string, mixed>
     */
    public function first(): array
    {
        return $this->rows[0] ?? [];
    }

    /**
     * 按需把某一行水合为模型对象，替代 `->fetch()` 的对象语义。
     */
    public function firstModel(): ?object
    {
        if ($this->rows === [] || $this->modelClass === '' || !\class_exists($this->modelClass)) {
            return null;
        }

        return $this->hydrateRow($this->rows[0]);
    }

    /**
     * 显式对象化：`$model->fetchModel()` 的容器侧等价写法。
     *
     * `fetch()` 自 2026-10-30 起对多行查询返回本容器（每行是关联数组），需要逐行
     * 模型对象（`instanceof Model`、调用模型方法、写回）的调用方必须显式改用它，
     * 而不是继续对 `getItems()` 做 `instanceof` 过滤——那种写法在数组行下会静默
     * 过滤掉全部结果（实测导致 Websites 站点匹配失败、全站 404）。
     *
     * @return array<int, object>
     */
    public function fetchModel(): array
    {
        return $this->toModels();
    }

    /**
     * 按需把所有行水合为模型对象列表；等价于显式 `fetchModel()` 的逐行版本。
     *
     * @return array<int, object>
     */
    public function toModels(): array
    {
        if ($this->modelClass === '' || !\class_exists($this->modelClass)) {
            return [];
        }
        $out = [];
        foreach ($this->rows as $row) {
            $out[] = $this->hydrateRow($row);
        }
        return $out;
    }

    /**
     * 单行水合。普通 Model 构造首参即 `array $data`，可直接 `new $class($row)`；
     * EavModel 等构造首参是 DI 对象（EavEntity/EavAttribute），`new $class($row)`
     * 会 TypeError（2026-10-31 数组优先重构回归，queue 消费 cron 全挂）。
     * 此类模型走 ObjectManager 依赖注入并把行数据注入 `data` 形参。
     */
    private function hydrateRow(array $row): object
    {
        $class = $this->modelClass;
        $ctor = (new \ReflectionClass($class))->getConstructor();
        $firstType = $ctor?->getParameters()[0]?->getType();
        if ($firstType instanceof \ReflectionNamedType && !$firstType->isBuiltin()) {
            return \Weline\Framework\Manager\ObjectManager::make($class, ['data' => $row]);
        }
        return new $class($row);
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    /** 取某列的唯一值列表，常用于 `SELECT code` 这类投影查询的结果消费。 */
    public function pluck(string $column): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if (\array_key_exists($column, $row)) {
                $out[] = $row[$column];
            }
        }
        return $out;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rows);
    }

    public function count(): int
    {
        return \count($this->rows);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->rows[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->rows[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->rows[] = $value;
            return;
        }
        $this->rows[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->rows[$offset]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function jsonSerialize(): array
    {
        return $this->rows;
    }
}
