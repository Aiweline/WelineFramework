# AI 场景适配器扫描说明

> 以代码为准：`app/code/Weline/Ai/Service/AdapterScanner.php`、`app/code/Weline/Ai/Observer/ModuleUpgradeAdapterScanObserver.php`、`app/code/Weline/Ai/Console/Ai/Adapter/Scan.php`。

## 扫描来源

`AdapterScanner::scanAllAdapters()` 扫描两处：

1. **Weline_Ai 自身适配器**：`app/code/Weline/Ai/Adapter/*Adapter.php`
2. **扩展 Weline_Ai 的模块适配器**：从 `ExtendsData::getExtendedBy('Weline_Ai')` 解析模块列表，在各模块下扫描 `extends/module/Weline_Ai/Adapter/*`（也兼容 `Extends/` 大小写拼写）

扫描到的适配器会注册/更新到 `ai_scenario_adapter` 表；无效记录可在扫描时清理。

## 适配器契约

- 规范接口：`Weline\Ai\Api\ScenarioAdapterInterface`（`app/code/Weline/Ai/Api/ScenarioAdapterInterface.php`）
- 兼容接口：`Weline\Ai\Interface\ScenarioAdapterInterface`（继承 Api 接口，仅用于兼容）
- 新代码应实现 `Weline\Ai\Api\ScenarioAdapterInterface`。

## 在其他模块中提供适配器

1. 在模块内创建目录：`extends/module/Weline_Ai/Adapter/`
2. 新建适配器类，实现 `Weline\Ai\Api\ScenarioAdapterInterface`
3. 类命名空间遵循该模块自身命名空间（扫描器会从文件内容解析实际命名空间/类名）

示例（路径示意）：

```text
app/code/Vendor/Module/extends/module/Weline_Ai/Adapter/MyAdapter.php
```

```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Extends\Weline_Ai\Adapter;

use Weline\Ai\Api\ScenarioAdapterInterface;

class MyAdapter implements ScenarioAdapterInterface
{
    public function getCode(): string { return 'my_adapter'; }
    public function getName(): string { return 'My Adapter'; }
    public function getDescription(): string { return '...'; }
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

## 触发方式

- 自动：`ModuleUpgradeAdapterScanObserver` 在模块升级事件后扫描适配器与智能体（`setup:upgrade` / `module:upgrade` / `module:install` 流程中触发）
- 手动：

```bash
php bin/w ai:adapter:scan
php bin/w ai:adapter:scan --clean
php bin/w ai:adapter:scan -v
```

## 排查

- 适配器未被发现：确认模块已被系统识别且确实扩展了 `Weline_Ai`（`ExtendsData::getExtendedBy('Weline_Ai')` 可见）；确认文件在 `extends/module/Weline_Ai/Adapter/` 下。
- 命名空间不匹配：extends 目录下的类以文件内实际 namespace/class 为准。
- 扫描异常：查看日志中的 `场景适配器扫描失败` / `加载适配器失败` 记录。

## 相关文档

- `app/code/Weline/Ai/extends.md`
- `app/code/Weline/Ai/doc/开发/AI模块开发文档.md`
