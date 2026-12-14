/**
 * Agent 脱壳 worker 运行时（客户端模式，2026-12-10）
 *
 * 可在浏览器 Web Worker（ES module worker）与 Node 中运行：
 *  - 启动先验签 worker 清单（Ed25519）并校验有效期，失败即拒绝运行；
 *  - 通过 /agent/api/v1/detached/* 与壳交互：握手拿短期租约 → 回合 → 工具 RPC → 检查点 → 收口；
 *  - 模型在 worker 直接用模型租约调用网关（供应商 Key 永不下发）。
 *
 * 用法：
 *   const worker = new DetachedWorker({ baseUrl: 'http://127.0.0.1:9981' });
 *   await worker.boot();                       // 验签 + 有效期
 *   await worker.handshake({ project_id, model_code });
 *   await worker.startTurn('你好');
 *   const reply = await worker.chat([{role:'user', content:'你好'}]);
 *   await worker.toolCall('org.route', {action:'deliverable_publish_gate', deliverable_id: 1});
 *   await worker.checkpoint(turnId, 1, {step: 1});
 *   await worker.done(turnId, reply);
 */

function b64ToBytes(b64) {
    const bin = atob(b64);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
}

export class DetachedWorker {
    constructor(opts = {}) {
        this.baseUrl = (opts.baseUrl || '').replace(/\/$/, '');
        this.fetchImpl = opts.fetchImpl || ((...a) => fetch(...a));
        this.leases = null;
        this.modelCode = '';
        this.gatewayUrl = '';
        this.serverOffset = 0; // server_time - local_time（客户端时钟不可信）
        this.publicKey = '';
        this.manifestClaims = null;
        this.seq = 0;
    }

    serverNow() {
        return Math.floor(Date.now() / 1000) + this.serverOffset;
    }

    async json(path, body) {
        // Cache-Control: no-store 强制 FPC 旁路：API 帧不是页面，绝不能因整页缓存
        // 单飞构建锁争用被 503（Service Unavailable）挡下，否则长回合会被误判失败。
        const res = await this.fetchImpl(this.baseUrl + path, body === undefined ? {
            headers: { Accept: 'application/json', 'Cache-Control': 'no-store' },
            credentials: 'same-origin',
        } : {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Cache-Control': 'no-store' },
            body: JSON.stringify(body),
            credentials: 'same-origin',
        });
        return await res.json();
    }

    /**
     * 拉取并验证签名清单：Ed25519 验签 + 有效期（以服务端时间为准）。
     * 任一失败抛错 → worker 拒绝启动。
     */
    async boot(opts = {}) {
        const res = await this.json('/agent/api/v1/detached/manifest');
        if (!res || !res.success || !res.data) throw new Error('清单获取失败');
        const { manifest, signature, public_key, server_time } = res.data;
        if (server_time) this.serverOffset = Number(server_time) - Math.floor(Date.now() / 1000);
        const claims = JSON.parse(manifest);
        if (Number(claims.expires_at || 0) <= this.serverNow()) {
            throw new Error('worker 清单已过期（需在线签发）');
        }
        const subtle = (opts.cryptoSubtle) || (globalThis.crypto && globalThis.crypto.subtle);
        if (!subtle) throw new Error('当前环境缺少 WebCrypto，无法验签');
        const key = await subtle.importKey('raw', b64ToBytes(public_key), { name: 'Ed25519' }, false, ['verify']);
        const ok = await subtle.verify({ name: 'Ed25519' }, key, b64ToBytes(signature), new TextEncoder().encode(manifest));
        if (!ok) throw new Error('worker 清单验签失败（签名无效）');
        this.publicKey = public_key;
        this.manifestClaims = claims;
        return claims;
    }

    async handshake(params = {}) {
        this.handshakeParams = Object.assign({}, params);
        const res = await this.json('/agent/api/v1/detached/handshake', {
            worker_type: params.worker_type || 'agent.detached',
            project_id: params.project_id || 0,
            session_id: params.session_id || 0,
            run_id: params.run_id || 0,
            node_key: params.node_key || '',
            model_code: params.model_code || '',
            work_channel: params.work_channel || '',
        });
        if (!res || !res.success) throw new Error((res && res.msg) || '握手失败');
        this.leases = res.data;
        this.modelCode = params.model_code || '';
        this.gatewayUrl = res.data.gateway_url || '';
        if (res.data.server_time) this.serverOffset = Number(res.data.server_time) - Math.floor(Date.now() / 1000);
        return res.data;
    }

    leaseToken() {
        return (this.leases && this.leases.session_lease && this.leases.session_lease.token) || '';
    }

    async renew(kind = 'session', ttl = 120) {
        const token = kind === 'model'
            ? (this.leases.model_lease && this.leases.model_lease.token)
            : kind === 'tool'
                ? (this.leases.tool_lease && this.leases.tool_lease.token)
                : this.leaseToken();
        const res = await this.json('/agent/api/v1/detached/renew', { kind, lease: token, ttl });
        if (!res || !res.success) throw new Error((res && res.msg) || '续签失败');
        const key = kind === 'model' ? 'model_lease' : kind === 'tool' ? 'tool_lease' : 'session_lease';
        if (this.leases) this.leases[key] = res.data;
        return res.data;
    }

    leaseOf(kind) {
        if (!this.leases) return null;
        return kind === 'model' ? this.leases.model_lease : kind === 'tool' ? this.leases.tool_lease : this.leases.session_lease;
    }

    /**
     * 在线续签（fail-closed 的「必须一直在线签发」）：剩余不足阈值即续。
     * 续签失败（旧租约已过期）→ 重新握手换一套新租约；仍失败则抛错让回合停下。
     * 节点回合可能跑很久（视频渲染/发布），不续签必然中途 lease_expired。
     */
    async ensureLease(kind) {
        const lease = this.leaseOf(kind);
        if (!lease || !lease.expires_at) return;
        const remaining = Number(lease.expires_at) - this.serverNow();
        if (remaining > 240) return;
        try {
            // 服务端续签上限 300s：尽量续满，减少长模型/长工具调用期间过期的暴露面。
            await this.renew(kind, 300);
        } catch (e) {
            if (!this.handshakeParams) throw e;
            // 续签失败（旧租约已过期/服务端抖动）→ 带退避重试重新握手换一套新租约。
            let lastErr = e;
            for (let i = 0; i < 3; i++) {
                try {
                    await this.handshake(this.handshakeParams);
                    return;
                } catch (he) {
                    lastErr = he;
                    await new Promise((res) => setTimeout(res, 3000 * (i + 1)));
                }
            }
            throw lastErr;
        }
    }

    async ensureLeases(kinds) {
        for (const kind of kinds) await this.ensureLease(kind);
    }

    async frame(f, d) {
        this.seq += 1;
        const res = await this.json('/agent/api/v1/detached/frame', { f, s: this.seq, d: Object.assign({ lease: this.leaseToken() }, d || {}) });
        if (!res || !res.success) throw new Error((res && res.msg) || ('帧失败：' + f));
        return res.data;
    }

    async startTurn(input, turnId) {
        this.turnId = turnId || ('t' + Date.now().toString(36));
        await this.frame('turn.start', { turn_id: this.turnId, input });
        return this.turnId;
    }

    /** 模型调用（同源通道）：worker 只打本站 /detached/gateway，服务端验模型租约后转发网关。
        供应商 Key 永不下发；租约过期/伪造由服务端拒绝。
        @return {Promise<{content:string,message:object|null,toolCalls:Array,usage:object,finishReason:string,modelCode:string}>} */
    async chatMessage(messages, opts = {}) {
        const params = { max_tokens: opts.max_tokens || 512 };
        if (Array.isArray(opts.tools) && opts.tools.length) {
            params.tools = opts.tools;
            params.tool_choice = opts.tool_choice || 'auto';
        }
        const res = await this.json('/agent/api/v1/detached/gateway', {
            lease: (this.leases.model_lease && this.leases.model_lease.token) || '',
            payload: {
                model_code: this.modelCode || opts.model || '',
                messages,
                params,
            },
        });
        if (!res || !res.success) throw new Error((res && res.msg) || '模型调用失败');
        const data = res.data || {};
        const message = data.message && typeof data.message === 'object' ? data.message : null;
        const toolCalls = Array.isArray(data.tool_calls)
            ? data.tool_calls
            : (message && Array.isArray(message.tool_calls) ? message.tool_calls : []);
        return {
            content: typeof data.content === 'string' ? data.content : '',
            message,
            toolCalls,
            usage: data.usage && typeof data.usage === 'object' ? data.usage : {},
            finishReason: String(data.finish_reason || ''),
            modelCode: String(data.model_code || this.modelCode || ''),
        };
    }

    /** 兼容旧调用：只要文本内容。 */
    async chat(messages, opts = {}) {
        const reply = await this.chatMessage(messages, opts);
        return reply.content;
    }

    /** 模型调用带短重试：网关路由抖动（HTTP 400/503）不应整回合报废。 */
    async chatRetry(messages, opts = {}, attempts = 3) {
        let lastErr = null;
        for (let i = 1; i <= attempts; i++) {
            try {
                return await this.chatMessage(messages, opts);
            } catch (e) {
                lastErr = e;
                if (i < attempts) await new Promise((res) => setTimeout(res, 3000 * i));
            }
        }
        throw lastErr;
    }

    /**
     * 工具表 → 原生 function 定义（OpenAI 协议）。
     * 技能名含点（shell.execute），而 function name 只允许 [A-Za-z0-9_-]，
     * 故做可逆转义（点 → __），调用回来时用 toolNameMap 还原。
     */
    nativeTools(tools) {
        this.toolNameMap = {};
        const out = [];
        for (const t of (Array.isArray(tools) ? tools : [])) {
            const name = typeof t === 'string' ? t : (t && t.name) || '';
            if (!name) continue;
            const safe = name.replace(/[^A-Za-z0-9_-]/g, '__');
            this.toolNameMap[safe] = name;
            out.push({
                type: 'function',
                function: {
                    name: safe,
                    description: String((t && t.description) || name).slice(0, 500),
                    parameters: (t && t.parameters && typeof t.parameters === 'object') ? t.parameters : { type: 'object', properties: {} },
                },
            });
        }
        return out;
    }

    realToolName(name) {
        return (this.toolNameMap && this.toolNameMap[name]) || name;
    }

    /** 认领队列中的脱壳回合（channel 来自握手租约 scope）：返回 work 或 null */
    async workRequest() {
        const res = await this.frame('work.request', {});
        const work = res && res.data ? res.data.work : null;
        if (work && work.turn_id) this.turnId = work.turn_id;
        return work || null;
    }

    /**
     * 节点回合循环（v1 最小实现）：认领 → turn.start 取节点上下文 →
     * 模型（可带工具）循环 → turn.done 回写。
     *
     * 工具意图协议（v1）：模型输出 <<tool <name> {json}>>，worker 经 tool.call
     * 交给服务端执行并把结果回填上下文；最多 maxSteps 次。
     *
     * @param {{input?:string,maxSteps?:number,max_tokens?:number}} opts
     * @return {Promise<{turn_id:string,output:string,steps:number,tools:number}|null>}
     */
    async runNodeTurn(opts = {}) {
        const work = await this.workRequest();
        if (!work) return null;
        const ctxRes = await this.frame('turn.start', { turn_id: work.turn_id, input: opts.input || 'node turn' });
        const ctx = (ctxRes && ctxRes.data) || {};
        const messages = [];
        if (ctx.system_prompt) messages.push({ role: 'system', content: String(ctx.system_prompt) });
        // 工具提示：把服务端下发的工具表写进系统消息，模型才知道能调什么、怎么调
        const toolLines = Array.isArray(ctx.tools) ? ctx.tools.map((t) => {
            if (typeof t === 'string') return '- ' + t;
            const name = (t && t.name) || '';
            if (!name) return '';
            const desc = String((t && t.description) || '').replace(/\s+/g, ' ').slice(0, 160);
            const params = t && t.parameters && typeof t.parameters === 'object' ? t.parameters : {};
            const props = params.properties && typeof params.properties === 'object' ? params.properties : {};
            const required = Array.isArray(params.required) ? params.required : [];
            const propLines = Object.entries(props).map(([k, v]) => {
                const type = v && v.type ? String(v.type) : '';
                return k + (required.includes(k) ? '*' : '') + (type ? ':' + type : '');
            });
            return '- ' + name + (propLines.length ? '（参数: ' + propLines.join(', ') + '）' : '') + (desc ? '：' + desc : '');
        }).filter(Boolean) : [];
        if (toolLines.length) {
            messages.push({ role: 'system', content: '可用工具：\n' + toolLines.join('\n') + '\n需要调用工具时，必须单独一行输出：<<tool <工具名> {"参数":"值"}>>，拿到 [tool:...] 结果后再继续。' });
        }
        if (Array.isArray(ctx.messages)) ctx.messages.forEach((m) => messages.push(m));
        if (opts.input) messages.push({ role: 'user', content: String(opts.input) });
        const limits = ctx.limits && typeof ctx.limits === 'object' ? ctx.limits : {};
        const maxSteps = Math.max(1, Math.min(80, opts.maxSteps || Number(limits.max_steps || 0) || 30));
        const maxTokens = Math.max(128, Math.min(32000, opts.max_tokens || Number(limits.max_tokens || 0) || 2000));
        let output = '';
        let steps = 0;
        let toolCount = 0;
        let nudges = 0;
        const callRe = /<<tool\s+([A-Za-z0-9_.:-]+)\s+(\{[\s\S]*?\})>>/g;
        const nativeTools = this.nativeTools(ctx.tools);
        for (; steps < maxSteps; steps++) {
            await this.ensureLeases(['session', 'model']);
            const reply = await this.chatRetry(messages, { max_tokens: maxTokens, tools: nativeTools });
            output = reply.content || '';
            // 原生工具协议：assistant 消息（含 tool_calls）原样回填上下文，再逐个执行
            const assistantMsg = { role: 'assistant', content: reply.content || '' };
            if (reply.toolCalls.length) assistantMsg.tool_calls = reply.toolCalls;
            messages.push(assistantMsg);
            // 服务端账本：模型输出落 AgentChatMessage/轨迹（只记录，失败不阻断节点）
            try {
                await this.frame('model.done', {
                    turn_id: work.turn_id,
                    assistant_message: output,
                    model_code: reply.modelCode,
                    usage: reply.usage,
                });
            } catch (e) {
                // 终态以 turn.done 为准
            }
            if (reply.toolCalls.length) {
                for (const call of reply.toolCalls) {
                    const fn = (call && call.function) || {};
                    let args = {};
                    try { args = JSON.parse(fn.arguments || '{}'); } catch (e) { args = {}; }
                    await this.ensureLeases(['session', 'tool']);
                    const result = await this.toolCall(this.realToolName(fn.name || ''), args);
                    toolCount++;
                    messages.push({
                        role: 'tool',
                        tool_call_id: (call && call.id) || ('c' + toolCount),
                        content: JSON.stringify(result).slice(0, 4000),
                    });
                }
                continue;
            }
            // 文本协议回退（不支持原生 function calling 的模型）
            const calls = [...output.matchAll(callRe)];
            if (!calls.length) {
                // 收尾判定：节点输出契约要求【交接背景】；没有收尾块就继续干活（有限次提醒，
                // 否则模型一句话就停 → 节点 done 但零产出，整条流程空转）。
                const finished = output.includes('【交接背景】') || /(^|\n)\s*(DONE|TASK_COMPLETE)\b/.test(output);
                if (finished || nudges >= 12) break;
                nudges++;
                messages.push({
                    role: 'user',
                    content: '继续执行本节点任务：你刚才回复的是「行动意图/计划旁白」，不是实际行动——'
                        + '系统只执行结构化 tool_calls（或文本协议 <<tool ...>>），叙述「我将做X」等于什么都没做。'
                        + '现在立刻真正调用工具推进；全部完成后输出含【交接背景】的收尾块。',
                });
                continue;
            }
            for (const m of calls) {
                let args = {};
                try { args = JSON.parse(m[2]); } catch (e) { args = {}; }
                await this.ensureLeases(['session', 'tool']);
                const result = await this.toolCall(m[1], args);
                toolCount++;
                messages.push({ role: 'user', content: '[tool:' + m[1] + '] ' + JSON.stringify(result).slice(0, 4000) });
            }
        }
        if (steps >= maxSteps) {
            // 迭代预算用尽：收回工具，要求基于已有结果收尾，避免空输出被记成 done
            messages.push({ role: 'user', content: '迭代预算已用尽：请立即基于已获得的结果输出最终交付物（含【交接背景】），不要再调用工具。' });
            try {
                await this.ensureLeases(['session', 'model']);
                const last = await this.chatMessage(messages, { max_tokens: maxTokens });
                if (last.content) output = last.content;
            } catch (e) {
                // 保留最后一次输出
            }
        }
        await this.done(work.turn_id, output);
        return { turn_id: work.turn_id, output, steps: steps + 1, tools: toolCount };
    }

    async toolCall(tool, args) {
        // 工具白名单绑定在 tool 租约 scope.tools 上（session 租约不携带），须随帧附带。
        const res = await this.frame('tool.call', {
            turn_id: this.turnId || '',
            call_id: 'c' + (this.seq + 1),
            tool,
            args,
            tool_lease: (this.leases && this.leases.tool_lease && this.leases.tool_lease.token) || '',
        });
        return res && res.data ? res.data : res;
    }

    async checkpoint(turnId, seq, state) {
        return this.frame('checkpoint', { turn_id: turnId || this.turnId || '', seq, state });
    }

    async done(turnId, output) {
        return this.frame('turn.done', { turn_id: turnId || this.turnId || '', output });
    }
}

export default DetachedWorker;
