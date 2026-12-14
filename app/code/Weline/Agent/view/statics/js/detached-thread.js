/**
 * 脱壳 worker 线程（module worker，2026-12-10）
 *
 * 由聊天页 new Worker(..., {type:'module'}) 拉起：真正的独立线程执行
 * 验签 → 握手 → 模型循环（含工具 RPC）→ 检查点 → 收口，主线程只负责渲染与落账。
 *
 * 2026-12-11：工具接线（用户指出「worker 不能没有工具，否则不是智能体」）——
 * 工具表由聊天页随消息下发（服务端角色技能 ∩ 权限过滤），工具调用经
 * DetachedWorker.toolCall 走 /detached/frame 的 tool.call 由服务端代理执行。
 */
import { DetachedWorker } from './detached-worker.mjs';

const MAX_STEPS = 12;
const MAX_TOKENS = 2048;

self.onmessage = async (e) => {
    const { baseUrl, projectId, sessionId, modelCode, text, history, tools } = e.data || {};
    const post = (m) => self.postMessage(m);
    try {
        const w = new DetachedWorker({ baseUrl });
        post({ type: 'step', step: 'boot' });
        await w.boot();
        post({ type: 'step', step: 'handshake' });
        await w.handshake({ project_id: projectId, session_id: sessionId, model_code: modelCode });
        post({ type: 'step', step: 'turn' });
        const turnId = await w.startTurn(text);

        const toolList = Array.isArray(tools) ? tools : [];
        const messages = [];
        if (toolList.length) {
            const lines = toolList.map((t) => {
                const name = (t && t.name) || '';
                const desc = String((t && t.description) || '').replace(/\s+/g, ' ').slice(0, 140);
                return '- ' + name + (desc ? '：' + desc : '');
            });
            messages.push({
                role: 'system',
                content: '可用工具：\n' + lines.join('\n')
                    + '\n需要调用工具时使用原生工具调用；不支持时单独一行输出：<<tool <工具名> {"参数":"值"}>>，拿到 [tool:...] 结果后再继续。',
            });
        }
        (history || []).forEach((m) => messages.push(m));
        messages.push({ role: 'user', content: text });

        const nativeTools = w.nativeTools(toolList);
        const callRe = /<<tool\s+([A-Za-z0-9_.:-]+)\s+(\{[\s\S]*?\})>>/g;
        let reply = '';
        let toolsUsed = 0;
        for (let step = 0; step < MAX_STEPS; step++) {
            post({ type: 'step', step: 'model' });
            const r = await w.chatMessage(messages, { max_tokens: MAX_TOKENS, tools: nativeTools });
            reply = r.content || '';
            const assistant = { role: 'assistant', content: reply };
            if (r.toolCalls && r.toolCalls.length) assistant.tool_calls = r.toolCalls;
            messages.push(assistant);
            if (r.toolCalls && r.toolCalls.length) {
                for (const call of r.toolCalls) {
                    const fn = (call && call.function) || {};
                    let args = {};
                    try { args = JSON.parse(fn.arguments || '{}'); } catch (err) { args = {}; }
                    post({ type: 'step', step: 'tool:' + String(fn.name || '') });
                    const result = await w.toolCall(w.realToolName(fn.name || ''), args);
                    toolsUsed++;
                    messages.push({
                        role: 'tool',
                        tool_call_id: (call && call.id) || ('c' + toolsUsed),
                        content: JSON.stringify(result).slice(0, 4000),
                    });
                }
                continue;
            }
            // 文本协议回退（不支持原生 function calling 的模型）
            const calls = [...reply.matchAll(callRe)];
            if (!calls.length) break;
            for (const m of calls) {
                let args = {};
                try { args = JSON.parse(m[2]); } catch (err) { args = {}; }
                post({ type: 'step', step: 'tool:' + m[1] });
                const result = await w.toolCall(m[1], args);
                toolsUsed++;
                messages.push({ role: 'user', content: '[tool:' + m[1] + '] ' + JSON.stringify(result).slice(0, 4000) });
            }
        }
        await w.checkpoint(turnId, 1, { history_len: (history || []).length, tools: toolsUsed });
        await w.done(turnId, reply);
        post({ type: 'done', reply, turnId, tools: toolsUsed });
    } catch (err) {
        post({ type: 'error', error: String((err && err.message) || err) });
    }
};
