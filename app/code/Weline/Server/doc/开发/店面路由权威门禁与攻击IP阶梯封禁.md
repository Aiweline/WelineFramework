# 店面路由权威门禁与攻击 IP 阶梯封禁

> 2026-12-14 用户架构裁决落地。触发案例：长安汉服生产站货币双前缀 URL 洪流
> （当日 67% 渲染流量）打爆 4 个 worker，批量 503。

## 目标

- 防止攻击者暴力扫描：非爬虫请求，框架凭路由表 / 重写表 / 货币语言白名单快速判定死。
- 放行真正爬虫：自称爬虫的 UA 只是「申请豁免」，必须 rDNS 双向验证 + 域名归属严格白名单。
- 不合法请求立即 404（不进渲染管线，零冷渲成本），并发事件给 WLS 计数：
  超阈值临时 ban，重犯 3 次永久 lock。

## 链路

```
请求 → App::synchronizeParsedLocalization
        ├─ 前缀段形似货币/语言但不在站点白名单（preload 的启用货币/激活语言）
        │     ├─ dispatch Weline_Framework::storefront_route_invalid
        │     └─ enforce 模式：立即 NoRouterException 404（observe 模式只观测）
        ↓
       路由器正常解析（静态路由表 + 重写表 + 动态匹配，一行不重写）
        ↓ 匹配不到（PROD）
       Router\Core 404 结论点
        └─ dispatch Weline_Framework::storefront_route_not_found
        ↓
WLS：Observer\StorefrontRouteInvalidObserver（Server/etc/event.xml 注册）
        ↓
      Security\RouteAuthorityGuard
        ├─ CrawlerIdentityVerifier：UA 自称爬虫 → PTR 反解 → 白名单域名 → 正解回同一 IP
        │     （googleusercontent.com 等云厂商默认 PTR 永不豁免）
        ├─ GlobalRateLimiter::allow(scope, ip, limit, window) 计数
        ├─ 超阈值 → ban(ip, block_duration)（共享内存 + IPC 全 worker 生效）
        └─ 重犯计数（共享内存 incr，24h TTL）≥3 → 永久封禁
              （SecurityPolicyStateStore 文件态 + 运行时一年长封）
```

## 关键文件

| 文件 | 职责 |
|---|---|
| `Framework/Router/StorefrontRouteInvalidSignal.php` | 事件载荷值对象（kind/segment/uri/host/client_ip/mode） |
| `Framework/App.php::rejectStorefrontRoutePrefix` | 框架侧判定接线（复用既有 rejection 结论） |
| `Framework/Router/Core.php` | 路由 404 权威结论点的第二个信号源 |
| `Server/Security/CrawlerIdentityVerifier.php` | rDNS 双向验证爬虫鉴别 |
| `Server/Security/RouteAuthorityLadder.php` | ban 阶梯纯决策（可穷举单测） |
| `Server/Security/RouteAuthorityGuard.php` | 计数 / ban / 永久锁执行器 |
| `Server/Observer/StorefrontRouteInvalidObserver.php` | 事件观察者（共享内存门面接线） |

## 配置

`var/server/security-rules.json` 可选段（缺省用代码默认值，保护默认开启）：

```json
"route_authority_gate": {
    "enabled": true,
    "prefix":         { "limit": 5,  "window": 60, "block_duration": 300 },
    "unknown_route":  { "limit": 20, "window": 60, "block_duration": 300 },
    "permanent_after_bans": 3
}
```

框架侧模式开关：站点 `env.php` 的 `storefront_route_gate`（`enforce` 默认 / `observe` 灰度）。

## 语义边界

- 只裁决「形似货币/语言」的前缀段；非形似段交给路由器（点2 信号源兜底）。
- backend / rest_backend 区域不启用。
- 环回与 CF 边缘等基础设施 IP 永不 ban（`GlobalRateLimiter::isNonBanableClientIp`）。
- 已被封 IP 不重复计数（真实链路里被封 IP 在内核层即被拦截）。
- 正规爬虫豁免 ban，但仍产生 404（爬死链是它们的索引职责）。
