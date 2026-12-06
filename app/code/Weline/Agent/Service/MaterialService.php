<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentMaterial;
use Weline\Framework\Manager\ObjectManager;

/**
 * 资料管理服务：组织级/项目级资料、@资料 解析与只读授权。
 *
 * 权限语义：
 * - 组织级资料 project_id=0：只有 manage_scope=org 可写/删；项目上下文只读引用。
 * - 项目资料 project_id>0：只有同项目 project 上下文可写/删。
 */
class MaterialService
{
    private const MAX_INJECT_CHARS = 3000;

    public static function canWriteScope(int $materialProjectId, string $manageScope, int $actorProjectId): bool
    {
        if ($materialProjectId === 0) {
            return $manageScope === 'org' && $actorProjectId === 0;
        }
        return $manageScope === 'project' && $actorProjectId === $materialProjectId;
    }

    public static function canDeleteScope(int $materialProjectId, string $manageScope, int $actorProjectId): bool
    {
        return self::canWriteScope($materialProjectId, $manageScope, $actorProjectId);
    }

    /** @return string[] */
    public static function parseMentionKeys(string $text): array
    {
        if ($text === '' || !str_contains($text, '@资料')) {
            return [];
        }
        preg_match_all('/@资料[:：]([A-Za-z0-9_\-]{2,128})/u', $text, $m);
        $keys = [];
        foreach (($m[1] ?? []) as $key) {
            $key = trim((string)$key);
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /** @param array<string,mixed> $material */
    public static function renderReferenceBlock(array $material, int $maxChars = self::MAX_INJECT_CHARS): string
    {
        $title = trim((string)($material['title'] ?? $material['material_key'] ?? '未命名资料'));
        $key = trim((string)($material['material_key'] ?? ''));
        $id = (int)($material['material_id'] ?? 0);
        $type = trim((string)($material['type'] ?? 'text')) ?: 'text';
        $path = trim((string)($material['path'] ?? ''));
        $url = trim((string)($material['url'] ?? ''));
        $location = $path !== '' ? $path : ($url !== '' ? $url : ($id > 0 ? 'material:' . $id : 'material'));
        $scope = ((int)($material['project_id'] ?? 0)) === 0 ? '组织级' : '项目级';
        $content = trim((string)($material['content'] ?? ''));
        if ($content !== '') {
            $content = mb_substr($content, 0, $maxChars);
        }
        $lines = [
            "【资料·{$title}】（id={$id}，material_key={$key}，类型={$type}，层级={$scope}，位置={$location}，只读——禁止修改）",
        ];
        if ($content !== '') {
            $lines[] = $content;
        } elseif ($path !== '') {
            $lines[] = '内容未内嵌；如需正文，可按上方位置读取（只读）。';
        } elseif ($url !== '') {
            $lines[] = '内容未内嵌；如需正文，可访问上方链接获取（只读引用）。';
        } else {
            $lines[] = '（该资料暂无正文内容）';
        }
        $lines[] = '【资料完】';
        return implode("\n", $lines);
    }

    /** 列出当前项目可读资料：组织级 + 本项目资料。 */
    public function listAccessible(int $projectId, string $keyword = '', int $limit = 200): array
    {
        $rows = $this->selectAll();
        $out = [];
        foreach ($rows as $row) {
            $pid = (int)($row[AgentMaterial::schema_fields_PROJECT_ID] ?? 0);
            if ($pid !== 0 && $pid !== $projectId) {
                continue;
            }
            if (($row[AgentMaterial::schema_fields_STATUS] ?? '') !== AgentMaterial::STATUS_ACTIVE) {
                continue;
            }
            if ($keyword !== '' && !str_contains((string)$row[AgentMaterial::schema_fields_TITLE], $keyword) && !str_contains((string)$row[AgentMaterial::schema_fields_MATERIAL_KEY], $keyword)) {
                continue;
            }
            $row['readonly'] = $pid === 0;
            $row['scope_label'] = $pid === 0 ? '组织级' : '项目级';
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    public function create(array $data, string $manageScope, int $actorProjectId): array
    {
        $projectId = max(0, (int)($data['project_id'] ?? ($manageScope === 'org' ? 0 : $actorProjectId)));
        if (!self::canWriteScope($projectId, $manageScope, $actorProjectId)) {
            throw new \RuntimeException('权限拒绝：组织级资料只能由组织管理；项目资料只能由所属项目管理。');
        }
        $key = $this->normalizeKey((string)($data['material_key'] ?? ''), (string)($data['title'] ?? ''));
        if ($key === '') {
            throw new \RuntimeException('资料键不能为空。');
        }
        if ($this->findByKeyOrTitle($key, 0) !== null) {
            throw new \RuntimeException('资料键已存在：' . $key);
        }
        $material = ObjectManager::getInstance(AgentMaterial::class)->clearData();
        $material->setData(AgentMaterial::schema_fields_PROJECT_ID, $projectId);
        $material->setData(AgentMaterial::schema_fields_MATERIAL_KEY, $key);
        $material->setData(AgentMaterial::schema_fields_TITLE, trim((string)($data['title'] ?? $key)) ?: $key);
        $material->setData(AgentMaterial::schema_fields_TYPE, $this->normalizeType((string)($data['type'] ?? 'text')));
        $material->setData(AgentMaterial::schema_fields_CONTENT, (string)($data['content'] ?? ''));
        $material->setData(AgentMaterial::schema_fields_PATH, trim((string)($data['path'] ?? '')));
        $material->setData(AgentMaterial::schema_fields_URL, trim((string)($data['url'] ?? '')));
        $material->setData(AgentMaterial::schema_fields_STATUS, AgentMaterial::STATUS_ACTIVE);
        $material->setData(AgentMaterial::schema_fields_META_JSON, is_array($data['meta'] ?? null) ? $data['meta'] : []);
        $material->save();
        return $this->rowFromModel($material);
    }

    public function update(int $materialId, array $data, string $manageScope, int $actorProjectId): array
    {
        $material = $this->load($materialId);
        $projectId = (int)$material->getData(AgentMaterial::schema_fields_PROJECT_ID);
        if (!self::canWriteScope($projectId, $manageScope, $actorProjectId)) {
            throw new \RuntimeException('权限拒绝：被引用资料只读，项目上下文不能修改组织级或他人项目资料。');
        }
        foreach (['title', 'type', 'content', 'path', 'url', 'status'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $const = 'schema_fields_' . strtoupper($field);
            $value = $data[$field];
            if ($field === 'type') {
                $value = $this->normalizeType((string)$value);
            }
            if ($field === 'status') {
                $value = in_array($value, [AgentMaterial::STATUS_ACTIVE, AgentMaterial::STATUS_ARCHIVED], true) ? $value : AgentMaterial::STATUS_ACTIVE;
            }
            $material->setData(constant(AgentMaterial::class . '::' . $const), is_string($value) ? trim($value) : $value);
        }
        $material->save();
        return $this->rowFromModel($material);
    }

    public function delete(int $materialId, string $manageScope, int $actorProjectId): void
    {
        $material = $this->load($materialId);
        $projectId = (int)$material->getData(AgentMaterial::schema_fields_PROJECT_ID);
        if (!self::canDeleteScope($projectId, $manageScope, $actorProjectId)) {
            throw new \RuntimeException('权限拒绝：组织级资料项目只读引用，不能删除；项目资料只能由所属项目删除。');
        }
        $material->delete();
    }

    /** 将文本中的 @资料:key 就地展开；找不到保留引用并明示。 */
    public function resolveMentions(int $projectId, string $text): string
    {
        $keys = self::parseMentionKeys($text);
        if ($keys === []) {
            return $text;
        }
        foreach ($keys as $key) {
            $row = $this->findAccessibleByKeyOrTitle($projectId, $key);
            $replacement = $row === null
                ? '@资料:' . $key . '（⚠️未找到资料「' . $key . '」，请向用户确认或跳过）'
                : self::renderReferenceBlock($row);
            $text = preg_replace('/@资料[:：]' . preg_quote($key, '/') . '/u', str_replace('$', '\\$', $replacement), $text) ?? $text;
        }
        return $text;
    }

    /** 解析文本中 @资料 引用并返回注入块。 */
    public function buildMentionContext(int $projectId, string $text): string
    {
        $keys = self::parseMentionKeys($text);
        if ($keys === []) {
            return '';
        }
        $blocks = [];
        foreach ($keys as $key) {
            $row = $this->findAccessibleByKeyOrTitle($projectId, $key);
            if ($row !== null) {
                $blocks[] = self::renderReferenceBlock($row);
            }
        }
        return implode("\n\n", $blocks);
    }

    /** 返回显式 @资料 授权的外部 file 路径白名单（只读）。 */
    public function externalReadPathsFromText(int $projectId, string $text): array
    {
        $paths = [];
        foreach (self::parseMentionKeys($text) as $key) {
            $row = $this->findAccessibleByKeyOrTitle($projectId, $key);
            if ($row === null || ($row[AgentMaterial::schema_fields_TYPE] ?? '') !== AgentMaterial::TYPE_FILE) {
                continue;
            }
            $path = trim((string)($row[AgentMaterial::schema_fields_PATH] ?? ''));
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        return array_values(array_unique($paths));
    }

    public function findAccessibleByKeyOrTitle(int $projectId, string $keyOrTitle): ?array
    {
        foreach ($this->listAccessible($projectId, '', 2000) as $row) {
            if (($row[AgentMaterial::schema_fields_MATERIAL_KEY] ?? '') === $keyOrTitle || ($row[AgentMaterial::schema_fields_TITLE] ?? '') === $keyOrTitle) {
                return $row;
            }
        }
        return null;
    }

    private function findByKeyOrTitle(string $keyOrTitle, int $limitProjectId = -1): ?array
    {
        foreach ($this->selectAll() as $row) {
            if ($limitProjectId >= 0 && (int)($row[AgentMaterial::schema_fields_PROJECT_ID] ?? 0) !== $limitProjectId) {
                continue;
            }
            if (($row[AgentMaterial::schema_fields_MATERIAL_KEY] ?? '') === $keyOrTitle || ($row[AgentMaterial::schema_fields_TITLE] ?? '') === $keyOrTitle) {
                return $row;
            }
        }
        return null;
    }

    private function load(int $materialId): AgentMaterial
    {
        $material = ObjectManager::getInstance(AgentMaterial::class)->clearData()->load($materialId);
        if (!$material->getId()) {
            throw new \RuntimeException('资料不存在：' . $materialId);
        }
        return $material;
    }

    private function rowFromModel(AgentMaterial $material): array
    {
        return [
            'material_id' => (int)$material->getId(),
            'project_id' => (int)$material->getData(AgentMaterial::schema_fields_PROJECT_ID),
            'material_key' => (string)$material->getData(AgentMaterial::schema_fields_MATERIAL_KEY),
            'title' => (string)$material->getData(AgentMaterial::schema_fields_TITLE),
            'type' => (string)$material->getData(AgentMaterial::schema_fields_TYPE),
            'content' => (string)$material->getData(AgentMaterial::schema_fields_CONTENT),
            'path' => (string)$material->getData(AgentMaterial::schema_fields_PATH),
            'url' => (string)$material->getData(AgentMaterial::schema_fields_URL),
            'status' => (string)$material->getData(AgentMaterial::schema_fields_STATUS),
        ];
    }

    private function selectAll(): array
    {
        try {
            $rows = ObjectManager::getInstance(AgentMaterial::class)
                ->clear()
                ->limit(2000)
                ->select()
                ->fetchArray();
            return is_array($rows) ? $rows : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function normalizeType(string $type): string
    {
        return in_array($type, [AgentMaterial::TYPE_TEXT, AgentMaterial::TYPE_FILE, AgentMaterial::TYPE_LINK, AgentMaterial::TYPE_DATA], true) ? $type : AgentMaterial::TYPE_TEXT;
    }

    private function normalizeKey(string $key, string $title = ''): string
    {
        $key = trim($key);
        if ($key === '' && $title !== '') {
            $key = strtolower((string)preg_replace('/[^A-Za-z0-9_\-]+/u', '-', $title));
        }
        $key = trim((string)preg_replace('/[^A-Za-z0-9_\-]+/u', '-', $key), '-_');
        return mb_substr($key, 0, 128);
    }
}
