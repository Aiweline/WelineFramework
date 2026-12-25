# Weline_Ai 模块扩展点

> 以代码为准：`app/code/Weline/Ai/extends.php`（扩展声明）、`app/code/Weline/Ai/Service/AdapterScanner.php`、`app/code/Weline/Ai/Service/AgentScanner.php`。

## 扩展点总览

| 扩展点 | 路径（模块内） | 接口 | required | multiple | 说明 |
|---|---|---|---:|---:|---|
| Adapter | `extends/module/Weline_Ai/Adapter` | `Weline\Ai\Api\ScenarioAdapterInterface` | 是 | 是 | 场景适配器：按场景适配 prompt/响应 |
| Agent | `extends/module/Weline_Ai/Agent` | `Weline\Ai\Api\AgentInterface` | 是 | 是 | 智能体：支持 tool 调用编排 |
| Skill | `extends/module/Weline_Ai/Skill` | `Weline\Ai\Api\SkillProviderInterface` | 否 | 是 | 受治理的 prompt skill 提供者 |
| Style | `extends/module/Weline_Ai/Style` | `Weline\Ai\Api\StyleProviderInterface` | 否 | 是 | 受治理的网站风格提供者 |

## 使用方式

1. 在你的模块中创建对应目录，例如：`extends/module/Weline_Ai/Adapter/`。
2. 实现对应接口（见上表）。
3. 运行 `php bin/w setup:upgrade` 或对应扫描命令，让框架/模块完成注册与发现。

### Adapter 示例

```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Extends\Weline_Ai\Adapter;

use Weline\Ai\Api\ScenarioAdapterInterface;

class CodeGenerationAdapter implements ScenarioAdapterInterface
{
    public function getCode(): string { return 'code_generation'; }
    public function getName(): string { return '代码生成适配器'; }
    public function getDescription(): string { return '用于代码生成场景'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getSupportedModelTypes(): array { return []; }
    public function adaptPrompt(string $prompt, array $params = []): string { return $prompt; }
    public function processResponse(string $response, array $params = []): string { return $response; }
    public function validateParams(array $params = []): array { return []; }
    public function getParamTemplate(): array { return []; }
    public function getExamples(): array { return []; }
    public function supportsModel(string $modelCode): bool { return true; }
}
```

## 说明

- `extends.php` 是扩展点声明的权威来源；本文档只做说明，不重复定义契约细节。
- 适配器/智能体的扫描与注册见 `README_ADAPTER_SCAN.md` 与 `doc/开发/AI模块开发文档.md`。
- 旧文档中出现的 `Handler` / `Validator` 扩展点当前未在 `extends.php` 中声明，亦无对应接口契约；不要按旧文档实现。
