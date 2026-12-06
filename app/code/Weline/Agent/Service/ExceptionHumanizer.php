<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * 异常文案人化器（BUG-196）
 *
 * API 层 catch 分支此前大量裸透传 $e->getMessage() 给用户——SQLSTATE/文件路径/
 * 堆栈首行/provider 内部串直接渲染 toast，人话度与信息泄露双输。
 *
 * 判定规则：
 * - 含中日韩字符的消息视为服务层有意抛出的人话（本框架业务异常约定中文文案），
 *   截断透传；
 * - 否则视为机器串：error_log 留证完整消息，返回通用中文人话。
 * 「吞没型 catch 必须留证」立法在本器内强制执行——机器串永不无声。
 */
final class ExceptionHumanizer
{
    /**
     * @param \Throwable $e      原始异常
     * @param string     $action 动作名（通用文案的宾语，如「发送消息」「查询角色」）
     * @param string     $channel 日志通道前缀
     */
    public static function humanize(\Throwable $e, string $action = '', string $channel = 'weline-agent-api'): string
    {
        $detail = self::detail($e, $channel);
        if ($detail !== '') {
            return $detail;
        }
        return $action !== ''
            ? (string)__('%{1}失败，请稍后重试或联系管理员', [$action])
            : (string)__('操作失败，请稍后重试或联系管理员');
    }

    /**
     * 吞没留证原语（BUG-197）：辅助数据降级 catch 合法静默的前提是留证可挖矿。
     * 返回 void——调用方一行替换空 catch 体即完成合规。
     *
     * @param string $what 失败的操作名（机器可读 snake 短语，如 stats_for_flows）
     */
    public static function swallow(\Throwable $e, string $what, string $channel = 'weline-agent-api'): void
    {
        error_log('[' . $channel . '] swallowed ' . $what . ': '
            . mb_substr(trim((string)$e->getMessage()) !== '' ? trim((string)$e->getMessage()) : get_class($e), 0, 200));
    }

    /**
     * 详情模式（warnings 拼接用）：服务层人话返回原文截断；机器串 error_log 留证后
     * 返回空串——调用方自行渲染通用文案，避免「加载失败：操作失败」式语义重复。
     */
    public static function detail(\Throwable $e, string $channel = 'weline-agent-api'): string
    {
        $raw = trim((string)$e->getMessage());
        if ($raw !== '' && preg_match('/[\x{4e00}-\x{9fff}]/u', $raw) === 1) {
            // 服务层人话透传（截断防巨型载荷）
            return mb_substr($raw, 0, 300);
        }
        error_log('[' . $channel . '] operation failed: '
            . mb_substr($raw !== '' ? $raw : get_class($e), 0, 300));
        return '';
    }
}
