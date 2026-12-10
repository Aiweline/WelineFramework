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
        const res = await this.fetchImpl(this.baseUrl + path, body === undefined ? {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        } : {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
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
        供应商 Key 永不下发；租约过期/伪造由服务端拒绝。 */
    async chat(messages, opts = {}) {
        const res = await this.json('/agent/api/v1/detached/gateway', {
            lease: (this.leases.model_lease && this.leases.model_lease.token) || '',
            payload: {
                model_code: this.modelCode || opts.model || '',
                messages,
                params: { max_tokens: opts.max_tokens || 512 },
            },
        });
        if (!res || !res.success) throw new Error((res && res.msg) || '模型调用失败');
        const data = res.data;
        // /detached/gateway 转发返回 {content, usage, model_code}；
        // 兼容 OpenAI 形态（端侧直调供应商网关时）。
        if (data && typeof data.content === 'string') return data.content;
        if (data && data.choices && data.choices[0]) {
            return (data.choices[0].message && data.choices[0].message.content) || '';
        }
        throw new Error('模型调用失败：' + JSON.stringify(data).slice(0, 200));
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
        const toolList = Array.isArray(ctx.tools) ? ctx.tools.map((t) => (typeof t === 'string' ? t : (t && t.name) || '')).filter(Boolean) : [];
        if (toolList.length) {
            messages.push({ role: 'system', content: '可用工具：' + toolList.join(', ') + '。需要调用工具时，必须单独一行输出：<<tool <工具名> {"参数":"值"}>>，拿到 [tool:...] 结果后再继续。' });
        }
        if (Array.isArray(ctx.messages)) ctx.messages.forEach((m) => messages.push(m));
        if (opts.input) messages.push({ role: 'user', content: String(opts.input) });
        const maxSteps = Math.max(1, Math.min(8, opts.maxSteps || 4));
        let output = '';
        let steps = 0;
        let toolCount = 0;
        for (; steps < maxSteps; steps++) {
            const text = await this.chat(messages, { max_tokens: opts.max_tokens || 512 });
            output = text;
            messages.push({ role: 'assistant', content: text });
            const m = text.match(/<<tool\s+([A-Za-z0-9_.:-]+)\s+(\{[\s\S]*?\})>>/);
            if (!m) break;
            let args = {};
            try { args = JSON.parse(m[2]); } catch (e) { args = {}; }
            const result = await this.toolCall(m[1], args);
            toolCount++;
            messages.push({ role: 'user', content: '[tool:' + m[1] + '] ' + JSON.stringify(result).slice(0, 4000) });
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
