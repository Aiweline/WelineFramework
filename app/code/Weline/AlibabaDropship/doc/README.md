# Weline_AlibabaDropship

1688（阿里巴巴）分销货源 Provider，依赖壳 `Weline_Dropship`（extends 反向注册，壳零改动）。

## 里程碑状态

- **M2（当前）**：模块骨架 + 凭证配置 + OAuth 链路 + 契约测试。API 调用全部占位（SPI 形状正确）。
- **M4（待做）**：API 调研填实——签名算法核实、拉品/下单/运费端点、错误包络解析。

## 文档

- [需求.md](需求.md)
- [功能现状.md](功能现状.md)
- [AI-INDEX.md](AI-INDEX.md)

Provider：`extends/module/Weline_Dropship/DropshipProvider/AlibabaProvider.php`  
凭证：`dropship/channel/alibaba/*`  
OAuth 回调：壳统一 `dropship/frontend/provider-gateway/dispatch?provider_code=alibaba&action=oauth-callback`
