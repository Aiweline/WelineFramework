<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Model\Equipment;
use Weline\MroParts\Model\Part;
use Weline\MroParts\Model\PartCross;
use Weline\MroParts\Model\PartUsage;
use Weline\MroParts\Model\RfqBatch;

/**
 * MRO 领域只读查询仓储（全部按 website_id 隔离，参数化 SQL）。
 */
class PartRepository
{
    /** @return int[] */
    public function websitesWithParts(): array
    {
        $pdo = $this->pdo();
        $stmt = $pdo->query('SELECT DISTINCT website_id FROM ' . $this->table(Part::class)
            . ' WHERE review_status = \'verified\' ORDER BY website_id');
        return array_values(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []));
    }

    public function findById(int $websiteId, int $partId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(Part::class)
            . ' WHERE website_id = ? AND part_id = ? LIMIT 1');
        $stmt->execute([$websiteId, $partId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findByOem(int $websiteId, string $oem): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(Part::class)
            . ' WHERE website_id = ? AND oem_no_norm = ? LIMIT 1');
        $stmt->execute([$websiteId, MroUrl::normalizeOem($oem)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findByProductId(int $websiteId, int $productId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(Part::class)
            . ' WHERE website_id = ? AND product_id = ? ORDER BY part_id LIMIT 1');
        $stmt->execute([$websiteId, $productId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $filters */
    public function allParts(int $websiteId, array $filters = []): array
    {
        $where = ['p.website_id = ?'];
        $params = [$websiteId];

        if (!empty($filters['verified_only'])) {
            $where[] = "p.review_status = 'verified'";
        }
        if (isset($filters['brand']) && trim((string)$filters['brand']) !== '') {
            $where[] = 'p.brand = ?';
            $params[] = trim((string)$filters['brand']);
        }
        if (isset($filters['system']) && trim((string)$filters['system']) !== '') {
            $where[] = 'p.system_slug = ?';
            $params[] = trim((string)$filters['system']);
        }
        if (isset($filters['page_type']) && trim((string)$filters['page_type']) !== '') {
            $where[] = 'p.page_type = ?';
            $params[] = trim((string)$filters['page_type']);
        }
        if (isset($filters['equipment_id']) && (int)$filters['equipment_id'] > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->table(PartUsage::class) . ' u WHERE u.part_id = p.part_id AND u.equipment_id = ?)';
            $params[] = (int)$filters['equipment_id'];
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . strtoupper((string)preg_replace('/\s+/', '', $q)) . '%';
            $nameLike = '%' . $q . '%';
            $where[] = '(p.oem_no_norm LIKE ? OR UPPER(p.name) LIKE UPPER(?) OR EXISTS ('
                . 'SELECT 1 FROM ' . $this->table(PartCross::class) . ' c WHERE c.part_id = p.part_id AND c.related_no_norm LIKE ?))';
            $params[] = $like;
            $params[] = $nameLike;
            $params[] = $like;
        }

        $sql = 'SELECT p.* FROM ' . $this->table(Part::class) . ' p WHERE ' . implode(' AND ', $where)
            . ' ORDER BY p.brand ASC, p.oem_no ASC LIMIT 2000';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function crossForPart(int $partId): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(PartCross::class)
            . ' WHERE part_id = ? ORDER BY relation_type ASC, related_no ASC');
        $stmt->execute([$partId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function usagesForPart(int $websiteId, int $partId): array
    {
        $sql = 'SELECT u.*, e.brand AS equipment_brand, e.model AS equipment_model, e.slug AS equipment_slug '
            . 'FROM ' . $this->table(PartUsage::class) . ' u '
            . 'INNER JOIN ' . $this->table(Equipment::class) . ' e ON e.equipment_id = u.equipment_id '
            . 'WHERE u.website_id = ? AND u.part_id = ? ORDER BY e.sort_order ASC, e.model ASC, u.system_slug ASC';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([$websiteId, $partId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * 按件号查交叉参考命中：返回 {primary_part:?array, matches:list<array>}。
     */
    public function crossLookup(int $websiteId, string $no): array
    {
        $norm = MroUrl::normalizeOem($no);
        $primary = $this->findByOem($websiteId, $norm);
        $sql = 'SELECT c.*, p.oem_no AS primary_oem, p.name AS primary_name, p.page_type AS primary_page_type, '
            . 'p.brand AS primary_brand, p.review_status AS primary_review_status '
            . 'FROM ' . $this->table(PartCross::class) . ' c '
            . 'INNER JOIN ' . $this->table(Part::class) . ' p ON p.part_id = c.part_id AND p.website_id = c.website_id '
            . 'WHERE c.website_id = ? AND c.related_no_norm = ? ORDER BY c.relation_type ASC';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([$websiteId, $norm]);
        $matches = array_values(array_filter(
            $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [],
            static fn(array $row): bool => ($row['primary_review_status'] ?? 'verified') === 'verified'
        ));

        return ['primary_part' => $primary, 'matches' => $matches, 'normalized' => $norm];
    }

    /** @return list<array<string, mixed>> */
    public function crossRowsForWebsite(int $websiteId, int $limit = 500): array
    {
        $sql = 'SELECT c.*, p.oem_no AS primary_oem, p.name AS primary_name '
            . 'FROM ' . $this->table(PartCross::class) . ' c '
            . 'INNER JOIN ' . $this->table(Part::class) . ' p ON p.part_id = c.part_id '
            . 'WHERE c.website_id = ? ORDER BY c.related_no_norm ASC LIMIT ' . max(1, min(5000, $limit));
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([$websiteId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function equipmentList(int $websiteId): array
    {
        $sql = 'SELECT e.*, (SELECT COUNT(DISTINCT u.part_id) FROM ' . $this->table(PartUsage::class) . ' u '
            . 'WHERE u.equipment_id = e.equipment_id) AS part_count '
            . 'FROM ' . $this->table(Equipment::class) . ' e WHERE e.website_id = ? '
            . 'ORDER BY e.sort_order ASC, e.brand ASC, e.model ASC';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([$websiteId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function equipmentByBrandSlug(int $websiteId, string $brandSlug): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(Equipment::class)
            . ' WHERE website_id = ? AND brand_slug = ? ORDER BY sort_order ASC, model ASC');
        $stmt->execute([$websiteId, $brandSlug]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    public function equipmentBySlug(int $websiteId, string $slug): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(Equipment::class)
            . ' WHERE website_id = ? AND slug = ? LIMIT 1');
        $stmt->execute([$websiteId, strtolower(trim($slug))]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function systemsForEquipment(int $websiteId, int $equipmentId): array
    {
        $sql = 'SELECT p.system_slug, MAX(p.system_label) AS system_label, COUNT(DISTINCT u.part_id) AS part_count '
            . 'FROM ' . $this->table(PartUsage::class) . ' u '
            . 'INNER JOIN ' . $this->table(Part::class) . ' p ON p.part_id = u.part_id '
            . 'WHERE u.website_id = ? AND u.equipment_id = ? AND p.review_status = \'verified\' '
            . 'GROUP BY p.system_slug ORDER BY part_count DESC, p.system_slug ASC';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([$websiteId, $equipmentId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function usagesForEquipmentSystem(int $websiteId, int $equipmentId, string $systemSlug): array
    {
        $sql = 'SELECT u.*, p.oem_no, p.name, p.page_type, p.material_text, p.dimensions_text, p.part_kind '
            . 'FROM ' . $this->table(PartUsage::class) . ' u '
            . 'INNER JOIN ' . $this->table(Part::class) . ' p ON p.part_id = u.part_id '
            . 'WHERE u.website_id = ? AND u.equipment_id = ? AND u.system_slug = ? AND p.review_status = \'verified\' '
            . 'ORDER BY u.position_no ASC, p.oem_no ASC';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([$websiteId, $equipmentId, $systemSlug]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function rfqBatchByNo(string $batchNo): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $this->table(RfqBatch::class)
            . ' WHERE batch_no = ? LIMIT 1');
        $stmt->execute([$batchNo]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? [$row] : [];
    }

    /** @return array<string, int> */
    public function stats(int $websiteId): array
    {
        $partRows = $this->allParts($websiteId, ['verified_only' => true]);
        $partCount = count($partRows);

        $stmtCross = $this->pdo()->prepare('SELECT COUNT(*) FROM ' . $this->table(PartCross::class) . ' WHERE website_id = ?');
        $stmtCross->execute([$websiteId]);
        $crossCount = (int)$stmtCross->fetchColumn();

        $systems = [];
        foreach ($partRows as $row) {
            $systems[(string)$row['system_slug']] = true;
        }

        return [
            'parts' => $partCount,
            'crosses' => $crossCount,
            'equipment' => count($this->equipmentList($websiteId)),
            'systems' => count($systems),
        ];
    }

    private function pdo(): \PDO
    {
        $model = ObjectManager::getInstance(Part::class);
        /** @var \PDO $pdo */
        $pdo = $model->getConnection()->getConnection()->getLink();
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function table(string $modelClass): string
    {
        /** @var \Weline\Framework\Database\Model $model */
        $model = ObjectManager::getInstance($modelClass);

        return $model->getTable();
    }
}
