<?php
declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\EgoBrowserService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;

/**
 * ego lite 浏览器技能
 *
 * 通过 ego-browser CLI 驱动真实浏览器：页面导航/快照/点击/填写/JS 求值，
 * 以及 Chrome 主浏览器数据导入（真同步）。
 * Web 项目验收应优先使用本技能而非纯 HTTP 抓取。
 */
class EgoBrowserSkill implements SkillInterface
{
    private ?EgoBrowserService $svc = null;

    public function getCode(): string
    {
        return 'browser.ego';
    }

    public function getName(): string
    {
        return __('ego 浏览器');
    }

    public function getDescription(): string
    {
        return __('驱动 ego lite 真实浏览器完成网页操作与验收（导航/快照/点击/填写/JS 求值/Chrome 数据导入）。Web 项目验收优先使用本技能。');
    }

    public function getCategory(): string
    {
        return 'browser';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['status', 'goto', 'snapshot', 'click', 'fill', 'type', 'evaluate', 'screenshot', 'import_chrome'],
                    'description' => __('操作类型'),
                ],
                'url' => ['type' => 'string', 'description' => __('goto：目标 URL')],
                'selector' => ['type' => 'string', 'description' => __('click/fill/type 目标：CSS/role 选择器或快照 @ref')],
                'text' => ['type' => 'string', 'description' => __('fill/type 输入文本；click 可省略')],
                'script' => ['type' => 'string', 'description' => __('evaluate：页面内 JS（可访问 document/window）')],
                'profile' => ['type' => 'string', 'description' => __('import_chrome：Chrome profile 目录名，默认 Default；空字符串=全部')],
                'scope' => ['type' => 'string', 'enum' => ['viewport', 'full_page'], 'default' => 'viewport', 'description' => __('snapshot 范围')],
                'timeout' => ['type' => 'integer', 'default' => 120, 'description' => __('超时秒数')],
            ],
            'required' => ['action'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return ['browser.ego'];
    }

    public function isDangerous(): bool
    {
        return true;
    }

    public function requiresConfirmation(): bool
    {
        return true;
    }

    public function isEnabled(): bool
    {
        return $this->svc()->isInstalled();
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $svc = $this->svc();
        if (!$svc->isInstalled()) {
            return SkillResult::error('ego-browser 未安装。' . $svc->installHint());
        }
        $action = (string)($params['action'] ?? '');
        $timeout = max(10, (int)($params['timeout'] ?? 120));

        // PHP 侧动作（不经 nodejs）
        if ($action === 'status') {
            return SkillResult::success($svc->status());
        }
        if ($action === 'import_chrome') {
            $profile = array_key_exists('profile', $params) ? (string)$params['profile'] : 'Default';
            $profile = $profile === '' ? null : $profile;
            $out = $svc->syncChromeWithReplacement($profile, $timeout);
            return $out['success']
                ? SkillResult::success(['stdout' => $out['stdout'], 'stderr' => $out['stderr'], 'reap' => $out['reap'] ?? null])
                : SkillResult::error('Chrome 导入失败：' . trim($out['stderr'] ?: $out['stdout']));
        }

        $js = $this->buildScript($action, $params);
        if ($js === null) {
            return SkillResult::error('未知 action：' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）');
        }
        $out = $svc->runScript($js, $timeout);
        if (!$out['success']) {
            return SkillResult::error('ego-browser 执行失败(exit=' . $out['exit_code'] . ')：' . trim($out['stderr'] ?: $out['stdout']));
        }
        return SkillResult::success([
            'stdout' => $out['stdout'],
            'stderr' => $out['stderr'],
        ]);
    }

    /** 构造 ego-browser nodejs 脚本（TaskSpace/Page API） */
    private function buildScript(string $action, array $params): ?string
    {
        // 任务空间恢复语义（2026-11-28 run#81 实证修复）：原实现每次裸
        // taskSpace("agent-web-acceptance")——首轮 finish 后空间归 user 所有，
        // 第二次调用必然撞「already exists and belongs to the user」整节点卡死。
        // 按 ego skill 指南恢复链：不存在→新建；user 所有→claim 收回；
        // agentDelegatedToUser→takeOver；agent 所有→按 id 续用。
        // 页面对象同理：claim 后无 label，adopt 第一个 tab；都没有才 newPage。
        $js = <<<'JS'
const __spaces = await listTaskSpaces();
const __entry = __spaces.find((s) => s.name === "agent-web-acceptance");
const task = !__entry
  ? await taskSpace("agent-web-acceptance")
  : __entry.ownership === "user"
    ? await claimTaskSpace(__entry.id)
    : __entry.ownership === "agentDelegatedToUser"
      ? await takeOverTaskSpace(__entry.id)
      : await taskSpace(__entry.id);
let page = (await task.pages())[0];
if (!page) {
  const __tabs = await task.tabs();
  page = __tabs.length ? await task.adopt(__tabs[0].page) : await task.newPage();
}
JS;
        $selector = isset($params['selector']) ? (string)$params['selector'] : '';
        $text = isset($params['text']) ? (string)$params['text'] : '';
        $scope = ($params['scope'] ?? 'viewport') === 'full_page' ? 'full_page' : 'viewport';

        switch ($action) {
            case 'goto':
                $url = (string)($params['url'] ?? '');
                if ($url === '') {
                    return null;
                }
                $js .= "\nawait page.goto(" . json_encode($url) . ");\nconsole.log(await page.url());\nconsole.log(await page.title());\nconsole.log(await page.snapshot());";
                break;
            case 'snapshot':
                $js .= "\nconsole.log(await page.snapshot({ scope: " . json_encode($scope) . " }));";
                break;
            case 'click':
                if ($selector === '') {
                    return null;
                }
                $js .= "\nawait page.click(" . json_encode($selector) . ");\nconsole.log('clicked');";
                break;
            case 'fill':
                if ($selector === '') {
                    return null;
                }
                $js .= "\nawait page.fill(" . json_encode($selector) . ", " . json_encode($text) . ");\nconsole.log('filled');";
                break;
            case 'type':
                if ($selector === '') {
                    return null;
                }
                $js .= "\nawait page.focus(" . json_encode($selector) . ");\nawait page.keyboard.type(" . json_encode($text) . ");\nconsole.log('typed');";
                break;
            case 'evaluate':
                $script = (string)($params['script'] ?? '');
                if ($script === '') {
                    return null;
                }
                $js .= "\nconst __r = await page.evaluate(" . json_encode($script) . ");\nconsole.log(JSON.stringify(__r));";
                break;
            case 'screenshot':
                $js .= "\nconst __shot = await page.screenshot();\nconsole.log(JSON.stringify(__shot));";
                break;
            default:
                return null;
        }
        $js .= "\nawait task.finish({ keep: \"all\" });";
        return $js;
    }

    private function svc(): EgoBrowserService
    {
        return $this->svc ??= new EgoBrowserService();
    }
}
