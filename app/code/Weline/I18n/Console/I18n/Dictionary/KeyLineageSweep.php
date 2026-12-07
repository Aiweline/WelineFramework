<?php

declare(strict_types=1);

namespace Weline\I18n\Console\I18n\Dictionary;

use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Output\Cli\Printing;
use Weline\I18n\Service\KeyLineageSweepService;

/**
 * D-FW-42 键谱系离线 sweep（两阶段保守设计——误归并比漏归并毒）：
 *   ① 默认（或 --dry-run）只产候选清单不写库——人工裁决；
 *   ② --apply --pairs-file=<json> 人工裁准的键对写谱系表。
 *
 * php bin/w i18n:dictionary:key-lineage-sweep [--limit=200]
 * php bin/w i18n:dictionary:key-lineage-sweep --apply --pairs-file=/tmp/pairs.json
 *   pairs.json 格式：[{"child":"新键","parent":"旧键"}, ...]
 */
class KeyLineageSweep implements CommandInterface
{
    public function __construct(
        private readonly KeyLineageSweepService $sweepService,
        private readonly Printing $printing,
    ) {
    }

    public function execute(array $args = [], array $data = []): void
    {
        $apply = in_array('--apply', $args, true) || (($data['apply'] ?? false) === true);
        if ($apply) {
            $pairsFile = $this->optionValue($args, $data, 'pairs-file');
            if ($pairsFile === '' || !is_file($pairsFile)) {
                $this->printing->error('--apply 需要 --pairs-file=<path>（人工裁准的键对 JSON）');
                return;
            }
            $pairs = json_decode((string)file_get_contents($pairsFile), true);
            if (!is_array($pairs)) {
                $this->printing->error('pairs-file 不是合法 JSON 数组');
                return;
            }
            $result = $this->sweepService->apply($pairs);
            $this->printing->success('谱系写入完成');
            $this->printing->printing(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '');
            return;
        }

        $limit = (int)($this->optionValue($args, $data, 'limit') ?: 200);
        $result = $this->sweepService->candidates(max(1, $limit));
        $count = count($result['candidates']);
        $this->printing->success("扫描 {$result['scanned']} 键 / {$result['groups']} 指纹组——候选 {$count} 对（不写库，人工裁准后 --apply）");
        $this->printing->printing(json_encode($result['candidates'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '');
    }

    private function optionValue(array $args, array $data, string $name): string
    {
        if (isset($data[$name]) && is_scalar($data[$name])) {
            return (string)$data[$name];
        }
        foreach ($args as $index => $arg) {
            $arg = (string)$arg;
            if (str_starts_with($arg, '--' . $name . '=')) {
                return substr($arg, strlen('--' . $name . '='));
            }
            if ($arg === '--' . $name && isset($args[$index + 1])) {
                return (string)$args[$index + 1];
            }
        }

        return '';
    }

    public function tip(): string
    {
        return (string)__('键漂移谱系离线扫描：候选呈批（默认）或人工裁准写库（--apply）');
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'i18n:dictionary:key-lineage-sweep',
            $this->tip(),
            [
                '--limit=N' => '候选上限（默认 200）',
                '--apply' => '写入模式（须配 --pairs-file）',
                '--pairs-file=<path>' => '人工裁准键对 JSON 文件',
                '-h, --help' => '显示帮助',
            ],
            [],
            []
        );
    }
}
