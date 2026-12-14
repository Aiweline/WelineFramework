/**
 * 脱壳流程节点 worker 线程（module worker，2026-12-13）
 *
 * 与 detached-thread.js（交互聊天回合）不同：本线程是流程节点队列的消费者。
 * 画布页 agent-flow.js 在脱壳模式下按节点渠道 spawn：
 *   postMessage({ baseUrl, projectId, sessionId, nodeKey, channel })
 * 循环：握手（work_channel=节点渠道）→ runNodeTurn 认领执行 → 再认领，
 * 直到连续空转上限由主线程 terminate（或队空长轮询退出）。
 *
 * 定罪背景：detached-worker.mjs 的 runNodeTurn 实现完整但从未有调用者——
 * 脱壳节点执行缺浏览器消费侧，全部回合 90s 宽限后 no_worker 回退服务器路径。
 */
import { DetachedWorker } from './detached-worker.mjs';

const IDLE_SLEEP_MS = 5000; // 空认领节奏：worker 常驻，生命周期由主线程（页面关闭/切模式）控制

self.onmessage = async (e) => {
    const { baseUrl, projectId, sessionId, nodeKey, channel } = e.data || {};
    const post = (m) => self.postMessage(m);
    if (!channel) {
        post({ type: 'error', error: 'missing channel' });
        return;
    }
    try {
        const w = new DetachedWorker({ baseUrl });
        post({ type: 'step', step: 'boot', node: nodeKey });
        await w.boot();
        await w.handshake({
            project_id: projectId || 0,
            session_id: sessionId || 0,
            node_key: nodeKey || '',
            work_channel: channel,
        });
        post({ type: 'step', step: 'claiming', node: nodeKey });
        let done = 0;
        for (;;) {
            // 租约续命在 runNodeTurn 内部（ensureLeases）；空转期续 session 保认领资格。
            try {
                await w.ensureLease('session');
            } catch (e) {
                post({ type: 'step', step: 'lease-renew-failed:' + String((e && e.message) || e), node: nodeKey });
            }
            let result = null;
            try {
                result = await w.runNodeTurn({});
            } catch (err) {
                post({ type: 'step', step: 'turn-error:' + String((err && err.message) || err).slice(0, 200), node: nodeKey });
                // 回合异常不致命：短暂退避后继续认领（队列里可能还有别的回合）。
                await new Promise((res) => setTimeout(res, 4000));
                continue;
            }
            if (!result) {
                await new Promise((res) => setTimeout(res, IDLE_SLEEP_MS));
                continue;
            }
            done++;
            post({ type: 'step', step: 'turn-done:' + result.turn_id + ' steps=' + result.steps + ' tools=' + result.tools, node: nodeKey });
        }
    } catch (err) {
        post({ type: 'error', error: String((err && err.message) || err), node: nodeKey });
    }
};
