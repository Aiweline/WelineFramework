# AI-INDEX · Weline_AlibabaDropship

- 依赖壳；勿在本模块写 listing 真源；**壳零改动**（勿碰 `app/code/Weline/Dropship`）。
- 入口：`AlibabaProvider` / `AlibabaApiClient` / `AlibabaOAuthService` / `AlibabaOrderMapper`
- M2 现状：骨架+凭证+OAuth+契约测试；业务 API 全部占位，**M4 填实前先调研签名与端点**（见 需求.md 待调研清单）。
- 占位纪律：`quoteFreight`/`searchProducts` 空列表、`getProduct` null、`createFulfillment` 结构化 `{ok:false}`——勿抛异常、勿造假价格。
- OAuth 回调走壳统一 ProviderGateway：`action=oauth-callback`；勿自建货源业务控制器。
