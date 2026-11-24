<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Query;

use Weline\Framework\Database\AbstractModel;
use Weline\Framework\Database\Connection\Api\Sql\QueryInterface;
use Weline\Framework\Database\Util\SelectFieldListSplitter;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Exception\Core;

/**
 * 将 Model 的查询相关 __call 委托给 QueryInterface，精简 AbstractModel 职责
 * @since 1.0.0
 */
final class QueryDelegator
{
    /**
     * 执行对 QueryInterface 方法的委托（仅当 method 属于 QueryInterface 时调用）
     */
    public function delegate(AbstractModel $model, string $method, array $args): mixed
    {
        $query = $method === 'clearQuery' ? $model->getQuery(false) : $model->getQuery();

        if ($method === 'insert') {
            $model->setInsertFlag(true);
        }
        if ($method === 'find') {
            $model->setFindFieldsValue(implode(',', $args));
        }
        if ($method === 'delete') {
            $model->setDeleteFlag(true);
            $unitPrimaryKeys = $model->getUnitPrimaryKeys();
            $hasCompositeIdentity = count($unitPrimaryKeys) > 1;
            if ($hasCompositeIdentity) {
                foreach ($unitPrimaryKeys as $unitPrimaryKey) {
                    $value = $model->getData($unitPrimaryKey);
                    if ($value === null || $value === '') {
                        $hasCompositeIdentity = false;
                        break;
                    }
                }
            }
            if ($hasCompositeIdentity) {
                foreach ($unitPrimaryKeys as $unitPrimaryKey) {
                    $query->where($unitPrimaryKey, $model->getData($unitPrimaryKey));
                }
                $query->delete();
            } elseif ($model->getId()) {
                $model->getQuery()->where($model->getPrimaryKey(), $model->getId())->delete();
            } elseif ($model->getQuery()->wheres) {
                $model->getQuery()->delete();
            } elseif ($unitPrimaryKeys !== []) {
                foreach ($unitPrimaryKeys as $unit_primary_key) {
                    if (empty($model->getData($unit_primary_key))) {
                        throw new Core(__('删除条件不能为空：确保模型存在要删除的指定主键值，或者存在查询条件!'));
                    }
                    $query->where($unit_primary_key, $model->getData($unit_primary_key));
                }
                $query->delete();
            } else {
                throw new Core(__('删除条件不能为空：确保模型存在要删除的指定主键值，或者存在查询条件!'));
            }
        }
        if ($method === 'total') {
            return $query->$method(...$args);
        }
        if ($method === 'fields') {
            if (!empty($args) && is_array($args[0])) {
                $fieldsArray = $args[0];
                $fieldsStringParts = [];
                foreach ($fieldsArray as $alias => $expression) {
                    if (is_string($alias) && is_string($expression)) {
                        $fieldsStringParts[] = $expression . ' AS ' . $alias;
                    } else {
                        $fieldsStringParts[] = $expression;
                    }
                }
                $query->fields(implode(',', $fieldsStringParts));
                $model->bindModelFields(array_keys($fieldsArray));
            } else {
                $fieldsString = is_array($args[0] ?? '') ? '' : ($args[0] ?? '');
                $fields = !empty($fieldsString) ? SelectFieldListSplitter::split($fieldsString) : [];
                foreach ($fields as &$field) {
                    if (is_string($field) && str_contains($field, '.')) {
                        $parts = explode('.', $field);
                        $field = trim((string)array_pop($parts));
                    }
                    if (is_string($field) && str_contains($field, 'as')) {
                        $parts = explode('as', $field);
                        $field = trim((string)array_pop($parts), ' ');
                    }
                }
                $model->bindModelFields($fields);
            }
        }

        $is_fetch = false;
        $as_model = false;
        if ($method === 'fetch' || $method === 'fetchModel') {
            if ($model->getIsDelete()) {
                $model->delete_before();
                $eventData = new DataObject(['model' => $model]);
                $model->getEventManager()->dispatch($model->getProcessTableName() . '_model_delete_before', $eventData);
            }
            if (!trim($model->getQuery()->getPrepareSql(false))) {
                return $model;
            }
            // fetchModel() 始终对象化（等价于旧的 fetch() 语义）。
            // fetch() 仅在单行 find() 时对象化——find 的语义是「取一条实体」，全仓 416 处依赖；
            // 多行 select()/pagination() 走数组形态，避免逐行 ObjectManager::make()。
            $as_model = ($method === 'fetchModel') || $this->isSingleRowFetch($model);
            if ($as_model) {
                $args[] = $model::class;
            }
            $is_fetch = true;
            $method = 'fetch';
        }

        $query_data = $query->$method(...$args);
        if ($query_data instanceof QueryInterface) {
            $model->setQuery($query_data);
        }
        $model->setQueryData($query_data);

        if (in_array($method, ['fetchArray', 'fetchIterator', 'fetchSmart'], true)) {
            return $query_data;
        }
        if ($is_fetch) {
            if ($model->getIsDelete()) {
                $model->clearData();
                $eventData = new DataObject(['model' => $model]);
                $model->getEventManager()->dispatch($model->getProcessTableName() . '_model_delete_after', $eventData);
                $model->delete_after();
            }
            $hydrated = $this->hydrateFetchResultInternal($model, $query_data, $as_model);
            if ($as_model) {
                return $hydrated;
            }
            // 多行查询：返回数组形态容器，不再逐行构造模型对象。
            // 每行是关联数组；getItems() 保持可用，故既有 ->fetch()->getItems() 调用点零改动。
            $rows = \is_array($query_data) ? $query_data : $model->getFetchData();
            return new RowCollection(\is_array($rows) ? $rows : [], $model::class, $model);
        }
        if (in_array($method, ['getPrepareSql', 'getSql'], true)) {
            return $query_data;
        }
        return $model;
    }

    /**
     * 是否为「取单条实体」语义 —— 只有这种查询保留模型对象返回。
     *
     * find() 全仓 416 处依赖返回模型实例（`->getId()` / `->getData()` 等），不能改。
     * 多行 select()/pagination() 走数组形态。
     */
    private function isSingleRowFetch(AbstractModel $model): bool
    {
        $query = $model->getQuery();
        $ref = new \ReflectionProperty($query, 'fetch_type');
        $ref->setAccessible(true);

        return $ref->getValue($query) === 'find';
    }
    /**
     * Apply an already fetched result using the standard model lifecycle.
     * The caller records queryData before this step, as delegate() does. This
     * entry point performs no SQL or delete events.
     */
    public function hydrateFetchResult(AbstractModel $model, mixed $queryData): mixed
    {
        return $this->hydrateFetchResultInternal($model, $queryData, true);
    }

    /**
     * @param bool $materializeItems 是否把结果灌进 $model->items。
     *        items 的写入走 {@see AbstractModel::setItems()}，而 setItems() 对**每一行**都
     *        `clone $this` + `addData()`——实测 2085 行 = 9.73ms / +58.90MB。
     *        多行 fetch() 走数组形态时不需要这份对象副本，故跳过（数据由 RowCollection 承载）。
     */
    private function hydrateFetchResultInternal(AbstractModel $model, mixed $queryData, bool $materializeItems): mixed
    {
        $model->fetch_before();
        if (is_object($queryData)) {
            if ($materializeItems) {
                $model->setFetchData($queryData->getData());
            }
            $model->setObjectData($queryData->getData());
        } elseif (is_array($queryData)) {
            if ($materializeItems) {
                $model->setFetchData($queryData);
            }
            $model->setObjectData($queryData);
        } elseif ($model->getIsInsert() && (is_numeric($queryData) || is_string($queryData))) {
            $model->setId($queryData);
        }
        $model->fetch_after();
        $model->clearQuery();
        $model->setDeleteFlag(false);
        if ($model->getFindFieldsValue() !== '') {
            $find_fields = explode(',', $model->getFindFieldsValue());
            $model->setFindFieldsValue('');
            $model->clearData();
            foreach ($find_fields as $find_field) {
                $model->setData($find_field, $queryData[$find_field] ?? null);
            }
            return $queryData;
        }
        return $model;
    }
}
