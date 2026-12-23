<?php

declare(strict_types=1);

namespace LearningMcp\Compliance;

/**
 * Generic compliance scanner: rulesets are data, this class is the small set
 * of checkers they compose. Findings always carry evidence.
 */
final class ComplianceScanner
{
    public function __construct(private readonly ComplianceStore $store)
    {
    }

    /**
     * @param list<array<string, mixed>> $products
     * @param list<string> $rulesetIds
     * @return array{scan: string, summary: array<string, mixed>, findings: list<array<string, mixed>>}
     */
    public function scan(array $products, array $rulesetIds, string $projectId = '', string $actor = 'cli'): array
    {
        $rulesets = [];
        foreach ($rulesetIds as $id) {
            $row = $this->store->ruleset($id);
            if ($row === null || !is_array($row['document'] ?? null)) {
                throw new \RuntimeException('Unknown ruleset: ' . $id);
            }
            $rulesets[] = $row['document'];
        }
        $scan = $this->store->startScan([
            'project_id' => $projectId,
            'ruleset_ids' => $rulesetIds,
            'input_hash' => hash('sha256', json_encode($products, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''),
        ]);
        $findings = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $reference = (string) ($product['sku'] ?? $product['id'] ?? '');
            foreach ($rulesets as $ruleset) {
                if (!$this->applies($ruleset, $product)) {
                    continue;
                }
                foreach ((array) ($ruleset['requirements'] ?? []) as $requirement) {
                    if (!is_array($requirement)
                        || !$this->conditionMatches((array) ($requirement['when'] ?? []), $product)
                    ) {
                        continue;
                    }
                    foreach ($this->check($requirement, $product) as $result) {
                        $findings[] = $this->store->addFinding([
                            'scan_id' => $scan['id'],
                            'rule_id' => (string) ($requirement['id'] ?? ''),
                            'product_ref' => $reference,
                            'severity' => (string) ($requirement['severity'] ?? 'medium'),
                            'message' => (string) ($result['message'] ?? $requirement['message'] ?? ''),
                            'evidence' => $result['evidence'] ?? [],
                            'remediation' => (string) ($requirement['remediation'] ?? ''),
                        ]);
                    }
                }
            }
        }
        $summary = $this->summarize($findings);
        $this->store->finishScan((string) $scan['id'], $summary);
        $this->store->audit($actor, 'compliance.scan', (string) $scan['id'], [
            'products' => count($products),
            'rulesets' => $rulesetIds,
            'summary' => $summary,
        ]);

        return ['scan' => $scan['id'], 'summary' => $summary, 'findings' => $findings];
    }

    /** @param array<string, mixed> $ruleset @param array<string, mixed> $product */
    private function applies(array $ruleset, array $product): bool
    {
        $markets = array_map('strtoupper', array_map('strval', (array) ($ruleset['market'] ?? [])));
        $productMarkets = array_map('strtoupper', array_map('strval', (array) ($product['market'] ?? [])));
        if ($markets !== [] && $productMarkets !== [] && array_intersect($markets, $productMarkets) === []) {
            return false;
        }
        $categories = (array) ($ruleset['category'] ?? []);
        $productCategory = (string) ($product['category'] ?? '');
        if ($categories !== [] && $productCategory !== '' && !in_array($productCategory, $categories, true)) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $condition @param array<string, mixed> $product */
    private function conditionMatches(array $condition, array $product): bool
    {
        foreach ($condition as $field => $expected) {
            $value = $this->field($product, (string) $field);
            if (is_array($expected)) {
                if (!in_array($value, $expected, true)) {
                    return false;
                }
            } elseif ($value !== $expected) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $requirement
     * @param array<string, mixed> $product
     * @return list<array{message: string, evidence: array<string, mixed>}>
     */
    private function check(array $requirement, array $product): array
    {
        return match ((string) ($requirement['kind'] ?? '')) {
            'required_field' => $this->checkRequiredField($requirement, $product),
            'forbidden_claim' => $this->checkForbiddenClaim($requirement, $product),
            'substance_limit' => $this->checkSubstanceLimit($requirement, $product),
            'required_document' => $this->checkRequiredDocument($requirement, $product),
            'label_element' => $this->checkLabelElement($requirement, $product),
            'attribute_consistency' => $this->checkAttributeConsistency($requirement, $product),
            'battery_transport' => $this->checkBatteryTransport($requirement, $product),
            'packaging_epr' => $this->checkPackagingEpr($requirement, $product),
            default => [],
        };
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkRequiredField(array $requirement, array $product): array
    {
        $field = (string) ($requirement['field'] ?? '');
        $value = $this->field($product, $field);
        if ($value !== null && $value !== '' && $value !== []) {
            return [];
        }

        return [[
            'message' => (string) ($requirement['message'] ?? '缺少必填字段：' . $field),
            'evidence' => ['field' => $field, 'value' => null],
        ]];
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkForbiddenClaim(array $requirement, array $product): array
    {
        $claims = array_map('strval', (array) ($product['claims'] ?? []));
        $text = implode(' ', array_filter([
            (string) ($product['name'] ?? ''),
            (string) ($product['description'] ?? ''),
            implode(' ', $claims),
        ]));
        $results = [];
        foreach ((array) ($requirement['patterns'] ?? []) as $pattern) {
            $pattern = (string) $pattern;
            $matched = false;
            set_error_handler(static fn (): bool => true);
            try {
                $matched = preg_match('~' . $pattern . '~iu', $text) === 1;
            } finally {
                restore_error_handler();
            }
            if (!$matched) {
                $matched = mb_stripos($text, $pattern) !== false;
            }
            if ($matched) {
                $results[] = [
                    'message' => (string) ($requirement['message'] ?? '发现禁用宣称：' . $pattern),
                    'evidence' => ['pattern' => $pattern, 'text' => mb_substr($text, 0, 200)],
                ];
            }
        }

        return $results;
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkSubstanceLimit(array $requirement, array $product): array
    {
        $substance = (string) ($requirement['substance'] ?? '');
        $limit = (float) ($requirement['limit_ppm'] ?? 0.0);
        $value = $this->field($product, 'substances.' . $substance);
        if ($value === null) {
            if (!empty($requirement['required'])) {
                return [[
                    'message' => (string) ($requirement['message_missing'] ?? '缺少物质检测数据：' . $substance),
                    'evidence' => ['substance' => $substance, 'value' => null, 'limit_ppm' => $limit],
                ]];
            }

            return [];
        }
        if (!is_numeric($value)) {
            return [[
                'message' => (string) ($requirement['message'] ?? '物质含量不是数值：' . $substance),
                'evidence' => ['substance' => $substance, 'value' => $value, 'limit_ppm' => $limit],
            ]];
        }
        if ((float) $value > $limit) {
            return [[
                'message' => (string) ($requirement['message'] ?? '物质超限：' . $substance),
                'evidence' => ['substance' => $substance, 'value' => (float) $value, 'limit_ppm' => $limit],
            ]];
        }

        return [];
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkRequiredDocument(array $requirement, array $product): array
    {
        $document = strtolower((string) ($requirement['document'] ?? ''));
        $documents = array_map(
            static fn (mixed $item): string => strtolower(trim((string) $item)),
            (array) ($product['documents'] ?? []),
        );
        if (in_array($document, $documents, true)) {
            return [];
        }

        return [[
            'message' => (string) ($requirement['message'] ?? '缺少合规文件：' . $document),
            'evidence' => ['document' => $document, 'present' => $documents],
        ]];
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkLabelElement(array $requirement, array $product): array
    {
        $element = strtolower((string) ($requirement['element'] ?? ''));
        $labels = array_map(
            static fn (mixed $item): string => strtolower(trim((string) $item)),
            (array) ($product['labels'] ?? []),
        );
        foreach ($labels as $label) {
            if ($label === $element || str_contains($label, $element)) {
                return [];
            }
        }

        return [[
            'message' => (string) ($requirement['message'] ?? '标签缺少要素：' . $element),
            'evidence' => ['element' => $element, 'labels' => $labels],
        ]];
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkAttributeConsistency(array $requirement, array $product): array
    {
        $leftField = (string) ($requirement['left'] ?? '');
        $rightField = (string) ($requirement['right'] ?? '');
        $left = $this->field($product, $leftField);
        $right = $this->field($product, $rightField);
        if ($left === null || $right === null || $left === '' || $right === '') {
            return [];
        }
        if (mb_strtolower(trim((string) $left)) === mb_strtolower(trim((string) $right))) {
            return [];
        }

        return [[
            'message' => (string) ($requirement['message'] ?? '字段不一致：' . $leftField . ' vs ' . $rightField),
            'evidence' => ['left' => [$leftField => $left], 'right' => [$rightField => $right]],
        ]];
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkBatteryTransport(array $requirement, array $product): array
    {
        $battery = $this->field($product, (string) ($requirement['battery_field'] ?? 'attributes.battery'));
        if (!$battery) {
            return [];
        }
        $documents = array_map(
            static fn (mixed $item): string => strtolower(trim((string) $item)),
            (array) ($product['documents'] ?? []),
        );
        if (in_array('un38.3', $documents, true)) {
            return [];
        }

        return [[
            'message' => (string) ($requirement['message'] ?? '含电池产品缺少 UN38.3 运输测试报告'),
            'evidence' => ['battery' => true, 'documents' => $documents],
        ]];
    }

    /** @param array<string, mixed> $requirement @param array<string, mixed> $product */
    private function checkPackagingEpr(array $requirement, array $product): array
    {
        $markets = array_map('strtoupper', array_map('strval', (array) ($product['market'] ?? [])));
        if ($markets !== [] && !in_array('EU', $markets, true)) {
            return [];
        }
        $field = (string) ($requirement['field'] ?? 'attributes.epr_registration');
        $value = $this->field($product, $field);
        if ($value !== null && $value !== '') {
            return [];
        }

        return [[
            'message' => (string) ($requirement['message'] ?? '缺少包装 EPR 注册号'),
            'evidence' => ['field' => $field, 'value' => null],
        ]];
    }

    /** @param array<string, mixed> $product */
    private function field(array $product, string $path): mixed
    {
        if ($path === '') {
            return null;
        }
        if (array_key_exists($path, $product)) {
            return $product[$path];
        }
        $attributes = is_array($product['attributes'] ?? null) ? $product['attributes'] : [];
        if (array_key_exists($path, $attributes)) {
            return $attributes[$path];
        }
        $cursor = $product;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * @param list<array<string, mixed>> $findings
     * @return array<string, mixed>
     */
    private function summarize(array $findings): array
    {
        $bySeverity = array_fill_keys(RulesetLoader::SEVERITIES, 0);
        foreach ($findings as $finding) {
            $severity = (string) ($finding['severity'] ?? 'medium');
            $bySeverity[$severity] = ($bySeverity[$severity] ?? 0) + 1;
        }

        return [
            'total' => count($findings),
            'by_severity' => $bySeverity,
            'products' => count(array_unique(array_column($findings, 'product_ref'))),
        ];
    }
}
