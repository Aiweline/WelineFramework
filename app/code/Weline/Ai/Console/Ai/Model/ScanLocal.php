<?php
declare(strict_types=1);

namespace Weline\Ai\Console\Ai\Model;

use Weline\Ai\Service\Provider\LocalProviderDiscoveryService;
use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandHelper;

/**
 * 本地/内网 AI 供应商自动发现 CLI 命令
 *
 * 扫描内置 presets（ollama/lmstudio/vllm/splash/strata 等 OpenAI 兼容本地端点）
 * 与 OPS conf.yaml providers（magpie/workbuddy/ai_work/pollinations/strata 等），
 * 探测存活后把模型注入 w_ai_model。同 base_url 候选按 kind|base_url 去重（先到先得）。
 */
class ScanLocal extends CommandAbstract
{
    private LocalProviderDiscoveryService $discovery;

    public function __construct(LocalProviderDiscoveryService $discovery)
    {
        $this->discovery = $discovery;
    }

    public function tip(): string
    {
        return 'ai:model:scan-local 扫描本地/内网 AI 供应商并注入可选模型';
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'ai:model:scan-local',
            $this->tip(),
            [
                '--dry-run' => '仅探测，不写入供应商/账户/模型',
                '--timeout <sec>' => '单端点探测超时秒数（默认 5）',
                '--max-models <n>' => '每个供应商最多注入模型数（0=全部）',
            ],
            [],
            [
                '扫描并注入' => 'php bin/w ai:model:scan-local',
                '干跑预览' => 'php bin/w ai:model:scan-local --dry-run',
            ]
        );
    }

    public function execute(array $args = [], array $data = [])
    {
        $dryRun = isset($args['dry-run']) || isset($data['dry-run']);
        $timeout = (int)($args['timeout'] ?? $data['timeout'] ?? 5);
        $maxModels = (int)($args['max-models'] ?? $data['max-models'] ?? 0);

        $this->printer->note(__('开始扫描本地/内网 AI 供应商...'));

        $results = $this->discovery->scan([
            'dry_run' => $dryRun,
            'timeout' => $timeout > 0 ? $timeout : 5,
            'max_models' => $maxModels,
        ]);

        $registered = 0;
        $modelsTotal = 0;
        foreach ($results as $r) {
            $code = (string)($r['code'] ?? '?');
            $status = (string)($r['status'] ?? '');
            $count = (int)($r['models'] ?? 0);
            $msg = (string)($r['message'] ?? '');
            switch ($status) {
                case 'registered':
                    $registered++;
                    $modelsTotal += $count;
                    $this->printer->success(sprintf('%s：注入 %d 个模型（%s）', $code, $count, $msg));
                    break;
                case 'dry_run':
                    $this->printer->note(sprintf('%s：可注入 %d 个模型（dry-run）', $code, $count));
                    break;
                case 'needs_key':
                    $this->printer->warning(sprintf('%s：需要 API Key，未注入（%s）', $code, $msg));
                    break;
                default:
                    $this->printer->warning(sprintf('%s：%s（%s）', $code, $status, $msg));
            }
        }

        $this->printer->success(sprintf(
            '扫描完成：注册 %d 个供应商，共 %d 个模型%s',
            $registered,
            $modelsTotal,
            $dryRun ? '（dry-run）' : ''
        ));
    }
}
