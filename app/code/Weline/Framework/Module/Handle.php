<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Module;

use Weline\Framework\Database\Model\ModelManager;
use Weline\Framework\Module\Dependency\Checker;
use Weline\Framework\Module\Model\Module;
use Weline\Framework\Register\RegisterInterface;
use Weline\Framework\System\File\Compress;
use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\App\System;
use Weline\Framework\Console\ConsoleException;
use Weline\Framework\Helper\HandleInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Module\Helper\Data;
use Weline\Framework\Module\Must\DataInterface;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Setup\Helper\Data as SetupHelper;
use Weline\Framework\Setup\Data\Setup as SetupData;
use Weline\Framework\Setup\Data\Context as SetupContext;
use const _PHPStan_4afa27bf8\__;

class Handle implements HandleInterface, RegisterInterface
{
    public const api_DIR = 'Api';// api特殊目录，注册api路由

    public const pc_DIR = 'Controller';// pc特殊目录，注册pc路由

    /**
     * 是否延迟注册表更新（在批量升级时设置为true，避免每个模块注册都触发完整注册表更新）
     * 遵循SOLID原则：通过静态标志控制行为，减少不必要的重复操作
     * @var bool
     */
    private static bool $deferRegistryUpdate = false;

    /**
     * 设置是否延迟注册表更新
     * 在系统升级开始时调用 setDeferRegistryUpdate(true)
     * 在系统升级结束时调用 setDeferRegistryUpdate(false)
     * 
     * @param bool $defer 是否延迟
     * @return void
     */
    public static function setDeferRegistryUpdate(bool $defer): void
    {
        self::$deferRegistryUpdate = $defer;
    }
    
    /**
     * 检查是否处于延迟注册表更新模式
     * 
     * @return bool
     */
    public static function isDeferRegistryUpdate(): bool
    {
        return self::$deferRegistryUpdate;
    }

    private Printing $printer;

    private array $modules;
    private array $old_modules;

    /**
     * @var Data
     */
    private Data $helper;

    /**
     * @var System
     */
    private System $system;

    /**
     * @var SetupData
     */
    private SetupData $setup_data;

    /**
     * @var SetupHelper
     */
    private SetupHelper $setup_helper;

    /**
     * @var SetupContext
     */
    private SetupContext $setup_context;

    /**
     * @var Compress
     */
    private Compress $compress;

    /**
     * Handle 初始函数...
     *
     * @param Data $helper
     * @param Printing $printer
     * @param System $system
     * @param SetupHelper $setup_helper
     * @param SetupData $setup_data
     * @param Compress $compress
     */
    public function __construct(
        Data        $helper,
        Printing    $printer,
        System      $system,
        Compress    $compress,
        SetupHelper $setup_helper,
        SetupData   $setup_data,
    )
    {
        $this->modules = Env::getInstance()->getModuleList();
        $this->old_modules = $this->modules;
        $this->helper = $helper;
        $this->system = $system;
        $this->printer = $printer;
        $this->compress = $compress;
        $this->setup_helper = $setup_helper;
        $this->setup_data = $setup_data;
    }

    /**
     * @DESC         |移除应用
     *
     * 参数区：
     *
     * @param string $module - >getName()
     *
     * @throws \Weline\Framework\App\Exception
     */
    public function remove($module)
    {
        $this->printer->note(__('1、正在执行卸载脚本...'));
        $remove_script = $this->setup_helper->getSetupClass($module, \Weline\Framework\Setup\Data\DataInterface::type_REMOVE);
        if ($remove_script) {
            $remove_object = ObjectManager::getInstance($remove_script);

            $version = $this->modules[$module]['version'] ?? '1.0.0';
            $setup_context = new \Weline\Framework\Setup\Data\Context($module, $version);
            $this->setup_data->setModuleContext($setup_context);
            $this->printer->note($remove_object->setup($this->setup_data, $setup_context));
        } else {
            $this->printer->warning(__('模块卸载脚本不存在，已跳过卸载脚本！'), __('卸载'));
        }
        $this->printer->note(__('2、备份应用程序...'));
        $module_path = $this->modules[$module]['base_path'] . DS;

        $zip = $this->compress->compression("{$module_path}", APP_CODE_PATH . $module, APP_CODE_PATH);

        $this->printer->note($zip);
        $this->printer->note(__('3、卸载应用代码...'));

        $this->printer->note($module_path);
        $this->system->exec('rm -rf -- ' . escapeshellarg(rtrim($module_path, "/\\")));
        $back_path = dirname($module_path);
        if ($this->system->getDirectoryObject()->is_empty(dirname($back_path))) {
            $this->system->exec('rm -rf -- ' . escapeshellarg($back_path));
        }
        
        // 更新注册表（模块卸载后）
        // 优化：如果处于延迟模式（批量升级时），跳过立即更新，由顶层统一处理
        if (!self::$deferRegistryUpdate) {
            try {
                /** @var \Weline\Framework\Registry\Service\RegistryUpdateService $registryService */
                $registryService = ObjectManager::getInstance(\Weline\Framework\Registry\Service\RegistryUpdateService::class);
                $registryService->updateAllRegistries(true); // 静默执行
            } catch (\Exception $e) {
                // 注册表更新失败不影响模块卸载，只记录日志
                w_log_warning(__('模块卸载后注册表更新失败: %{1}', [$e->getMessage()]), [], 'registry_update.log');
            }
        }
        
        $this->printer->success($module . __('模块已卸载完成！'));
    }

    /**
     * composer 注册遇到同名本地模块时返回被遮蔽的本地条目，否则 null。
     *
     * 来源优先级：app / system / framework（本地与开发路径）> composer（包管理路径）。
     * 无 position 字段的历史条目无法证明来自 composer，按本地处理（宁可跳过覆盖，不静默换源）。
     *
     * @param array<string, array<string, mixed>|mixed> $modules 模块注册表（Env::getModuleList()）
     * @return array<string, mixed>|null
     */
    public static function localModuleShadowingComposer(string $moduleName, string $position, array $modules): ?array
    {
        if ($position !== 'composer') {
            return null;
        }
        $existing = $modules[$moduleName] ?? null;
        if (!\is_array($existing)) {
            return null;
        }
        $existingPosition = (string)($existing['position'] ?? '');

        return \in_array($existingPosition, ['app', 'system', 'framework', ''], true) ? $existing : null;
    }

    /**
     * @DESC         |注册模块
     *
     * @Author       秋枫雁飞
     * @Email        aiweline@qq.com
     * @Forum        https://bbs.aiweline.com
     * @Description  此文件源码由Aiweline（秋枫雁飞）开发，请勿随意修改源码！
     *
     * 参数区：
     *
     * @param string $type
     * @param string $module_name
     * @param array|string $param
     * @param string $version
     * @param string $description
     *
     * @return Module
     * @throws Exception
     * @throws \ReflectionException
     */
    public function register(string $type, string $module_name, array|string $param, string $version = '', string $description = '', array $dependencies = []): mixed
    {
        // 每次注册都读取刚落盘的模块列表。注册安装器可能跨事件作用域取得不同
        // Handle 实例；依赖实例内存会让后序模块用旧快照覆盖前序版本。
        $this->modules = Env::getInstance()->getModuleList(true);
        
        // 检测依赖
        foreach ($dependencies as $dependency) {
            if (!Checker::hasDependency($dependency)) {
                throw new Exception(__('%{1} 模组所需依赖尚 %{2} 未安装！请先安装模块后继续执行，或者删除此依赖。', [$module_name, $dependency]));
            }
        }

        if (DEV) {
            $this->printer->error($module_name . __('：处理...'), '开发');
        }
        if (!isset($param['base_path'])) {
            throw new Exception(__('尚未设置基础路径！%{1}', 'base_path'));
        }
        if (!isset($param['dir_path'])) {
            throw new Exception(__('尚未设置模组目录！%{1}', 'dir_path'));
        }
        if (!isset($param['module_name'])) {
            throw new Exception(__('尚未设置模组名！%{1}', 'module_name'));
        }
        # 检测位置
        $base_path = $param['base_path'] ?? $param;
        $position = 'app';
        if (str_contains($base_path, VENDOR_PATH)) {
            $position = 'composer';
        }
        if (str_contains($base_path, VENDOR_PATH . DS . 'weline' . DS . 'framework' . DS) || str_contains($base_path, APP_CODE_PATH . DS . 'Weline' . DS . 'Framework' . DS)) {
            $position = 'framework';
        }
        if (str_contains($base_path, APP_CODE_PATH . 'Weline' . DS)) {
            $position = 'system';
        }
        if (str_contains($base_path, VENDOR_PATH . 'weline' . DS)) {
            $position = 'system';
        }

        // P1：来源优先级 app/system/framework > composer。同名本地模块存在时，
        // vendor 里的副本不得覆盖它（否则站点会在不知情时换成 composer 版本）。
        $shadowedModule = self::localModuleShadowingComposer($module_name, $position, $this->modules);
        if ($shadowedModule !== null) {
            $this->printer->warning(
                str_pad($module_name, 45) . __(
                    '已存在本地同名模块（%{1}），跳过 composer 版本注册：本地模块优先。',
                    [(string)($shadowedModule['base_path'] ?? $shadowedModule['position'] ?? 'local')]
                )
            );
            $localModule = new Module();
            $localModule->setData($shadowedModule);

            return $localModule;
        }

        // 模块路径
        // 检测配置文件完整
        $router = '';
        $filepath = $param['base_path'] . DS . DataInterface::file_etc_Env;
        $env = [];
        if (is_file($filepath)) {
            $env = (array)require $filepath;
            if (!isset($env['router'])) {
                // 如果文件不存在则读取模块名字作为router
                $env = $this->getEnv($module_name, $env);
            }
        }
        if (empty($env)) {
            $env = $this->getEnv($module_name, $env);
        }
        // 检查 router 配置是否为正确的类型
        if (isset($env['router']) && !is_string($env['router']) && !is_null($env['router'])) {
            throw new ConsoleException(__('模块 %{1} 的 env.php 文件中 router 配置必须是字符串类型，当前类型：%{2}', [$module_name, gettype($env['router'])]));
        }
        if (isset($env['backend_router']) && !is_string($env['backend_router']) && !is_null($env['backend_router'])) {
            throw new ConsoleException(__('模块 %{1} 的 env.php 文件中 backend_router 配置必须是字符串类型，当前类型：%{2}', [$module_name, gettype($env['backend_router'])]));
        }
        // 如果文件不存在则读取模块名字作为router
        $router = strtolower($env['router'] ?: '');
        $backend_router = $router;
        if (!empty($env['backend_router'])) {
            $backend_router = strtolower($env['backend_router']);
        }
        $namespace = str_replace('_', '\\', $module_name);

        # 模块数据
        $module = new Module();
        $module->setStatus(true)
            ->setPosition($position)
            ->setName($module_name)
            ->setRouter($router)
            ->setBackendRouter($backend_router)
            ->setNamespacePath($namespace)
            ->setBasePath($param['base_path'])
            ->setPath($param['dir_path'])
            ->setVersion($version ?: '1.0.0')
            ->setDescription($description ?: '')
            ->setDependencies($dependencies);
        // 已经存在模块则更新
        if ($this->helper->isInstalled($this->modules, $module->getName())) {
            if ($this->helper->isDisabled($this->modules, $module->getName())) {
                $module->setStatus(false);
                $this->printer->warning(str_pad($module->getName(), 45) . __('已禁用！'));
            } else {
                $oldEntry = $this->modules[$module->getName()] ?? [];
                $old_version = (string)($oldEntry['version'] ?? '1.0.0');
                $pendingInstall = !empty($oldEntry['installing']);
                if ($pendingInstall) {
                    // Registration may run twice before ModuleSetupStage commits Install.
                    $module['installing'] = true;
                }
                // setup_version：上次脚本成功完成的版本；缺省时回退为旧 version（历史兼容）
                $setup_version = (string)($oldEntry['setup_version'] ?? ($pendingInstall ? '0.0.0' : $old_version));
                $needsUpgrade = !$pendingInstall && ($this->helper->isUpgrade($setup_version, $module->getVersion())
                    || $this->helper->isUpgrade($old_version, $module->getVersion()));
                $module['upgrading'] = $needsUpgrade;
                $module['setup_version'] = $setup_version;
                if ($needsUpgrade) {
                    $module['pending_setup_upgrade'] = true;
                }
                $this->setupModel($module);
            }
        } else {
            $this->printer->setup(__("扩展%{1}安装中...", $module->getName()));
            // 全新安装：setup_version 待 Install 成功后再推进
            $module->setStatus(true);
            $module['installing'] = true;
            $this->modules[$module->getName()] = $module->getData();
            // 安装模块的 Model 数据库表
            $this->setupModel($module);
        }
        $this->modules[$module->getName()] = $module->getData();
        // 更新模块（updateModules 在非 defer 模式下会统一触发注册表刷新）
        $this->helper->updateModules($this->modules);

        return $module;
    }

    /**
     * @DESC          # 方法描述
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/3/28 13:56
     * 参数区：
     *
     * @param $module_name
     * @param array $env
     *
     * @return array
     */
    public function getEnv($module_name, array $env): array
    {
        if (empty($env['router'])) {
            $env['router'] = strtolower($module_name);
        }
        if (DEV) {
            $this->printer->note($module_name . '：模块没有设定路由别名，因此沿用模块名称作为路由入口！', '开发');
            $this->printer->warning('{http://demo.com/' . $module_name . '}', '示例');
            $this->printer->warning('设置路由别名请到：模块目录下的etc/env.php,修改return ["router"=>"' . $module_name . '"];', '提示');
        }
        return $env;
    }

    /**
     * @DESC          # 升级模型
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2023/1/8 0:05
     * 参数区：
     */
    public function setupModel(Module $module): Module
    {
        $setup_context = ObjectManager::make(SetupContext::class, [
            'module_name' => $module->getName(),
            'module_version' => $module->getVersion(),
            'module_description' => $module->getDescription(),
            'from_setup_version' => $this->resolveFromSetupVersion($module),
        ], '__construct');
        // 已经存在模块则更新
        if ($this->helper->isInstalled($this->old_modules, $module->getName())) {
            if ($this->helper->isDisabled($this->modules, $module->getName())) {
                $module->setStatus(false);
                $this->printer->warning(str_pad($module->getName(), 45) . __('已禁用！'));
            } else {
                // 是否更新模块：是则加载模块下的Setup模块下的文件进行更新
                $old_version = $this->old_modules[$module->getName()]['version'] ?? '1.0.0';
                if ($this->helper->isUpgrade($old_version, $module->getVersion())) {
                    $this->printer->note(__('扩展 %{1} 升级中...', [$module->getName()]));
                    $this->printer->setup(__('升级 %{1} 到 %{2}', [$old_version, $module->getVersion()]));
                }
                // Phase 7：不再调用 ModelManager::update(install/upgrade/setup)，表结构由 SchemaDiffStage、业务初始化由 Setup 脚本负责
                $this->printer->success(str_pad($module->getName(), 45) . __('已更新！'));
            }
        } else {
            $this->printer->setup("扩展{$module->getName()}安装中...");
            $module->setStatus(true);
            // Phase 7：不再调用 ModelManager::update(install/setup)，表结构由 SchemaDiffStage、业务初始化由 Setup/Install.php 负责
            $this->printer->success(str_pad($module->getName(), 45) . __('已安装！'));
        }
        return $module;
    }

    /**
     * @DESC          # 安装脚本
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2023/1/8 0:05
     * 参数区：
     */
    public function setupInstall(Module $module): Module
    {
        // 重新加载模块列表，确保获取最新的模块状态
        $this->modules = Env::getInstance()->getModuleList();
        
        // 从重新加载的模块列表中获取最新的模块数据
        if (isset($this->modules[$module->getName()])) {
            $latestModuleData = $this->modules[$module->getName()];
            // 更新模块数据，保留 installing/upgrading 标志
            if (isset($latestModuleData['installing'])) {
                $module['installing'] = $latestModuleData['installing'];
            }
            if (isset($latestModuleData['upgrading'])) {
                $module['upgrading'] = $latestModuleData['upgrading'];
            }
        }
        
        $setup_context = ObjectManager::make(SetupContext::class, [
            'module_name' => $module->getName(),
            'module_version' => $module->getVersion(),
            'module_description' => $module->getDescription(),
            'from_setup_version' => $this->resolveFromSetupVersion($module),
        ], '__construct');
        $setup_dir = $module->getBasePath() . \Weline\Framework\Setup\Data\DataInterface::dir;
        $setup_namespace = $module->getNamespacePath() . '\\' . ucfirst(\Weline\Framework\Setup\Data\DataInterface::dir) . '\\';
        if (is_dir($setup_dir) && DEV) {
            $this->printer->setup($setup_dir . '：升级目录...', '开发');
        }
        # 检测是否禁用
        if ($this->helper->isDisabled($this->modules, $module->getName())) {
            $this->printer->warning(str_pad($module->getName(), 45) . __('已禁用！'));
            return $module;
        }
        # 更新
        if (isset($module['upgrading']) and $module['upgrading']) {
            // 是否更新模块：是则加载模块下的Setup模块下的文件进行更新
            $old_version = $this->old_modules[$module->getName()]['version'] ?? '1.0.0';
            $from_setup = (string)($this->modules[$module->getName()]['setup_version']
                ?? $this->old_modules[$module->getName()]['setup_version']
                ?? $old_version);
            if ($this->helper->isUpgrade($from_setup, $module->getVersion())
                || $this->helper->isUpgrade($old_version, $module->getVersion())) {
                $this->printer->note(__('扩展 %{1} 升级中...', [$module->getName()]));
                $this->printer->setup(__('升级 %{1} 到 %{2}', [$from_setup, $module->getVersion()]));

                foreach (\Weline\Framework\Setup\Data\DataInterface::upgrade_FILES as $upgrade_FILE) {
                    $setup_file = $setup_dir . DS . $upgrade_FILE . '.php';
                    if (file_exists($setup_file)) {
                        $setup = ObjectManager::getInstance($setup_namespace . $upgrade_FILE);
                        $this->setup_data->setModuleContext($setup_context);
                        $result = $setup->setup($this->setup_data, $setup_context);
                        $this->printer->note("{$result}");
                    }
                }
            }
            // Phase 7：不再调用 ModelManager::update(setup/upgrade)，表结构由 SchemaDiffStage、业务初始化由 Setup/Upgrade.php 负责
            $module->unsetData('upgrading');
            $module->unsetData('pending_setup_upgrade');
            $module['setup_version'] = $module->getVersion();
            $this->modules[$module->getName()] = $module->getData();
            unset($this->modules[$module->getName()]['upgrading'], $this->modules[$module->getName()]['pending_setup_upgrade']);
            $this->modules[$module->getName()]['setup_version'] = $module->getVersion();
            $this->printer->success(str_pad($module->getName(), 45) . __('已更新！'));
        }
        # 安装
        if (isset($module['installing']) and $module['installing']) {
            $this->printer->setup("扩展{$module->getName()}安装中...");
            $module->setStatus(true);
            // 安装模块：加载模块下的Setup模块下的安装文件进行安装
            foreach (\Weline\Framework\Setup\Data\DataInterface::install_FILES as $install_FILE) {
                $setup_file = $setup_dir . DS . $install_FILE . '.php';
                if (file_exists($setup_file)) {
                    $this->printer->note(__('执行安装文件：%{1}', [$setup_file]));
                    $setup = ObjectManager::getInstance($setup_namespace . $install_FILE);
                    $this->setup_data->setModuleContext($setup_context);
                    $setup->setup($this->setup_data, $setup_context);
                    $this->printer->success(__('安装文件执行完成：%{1}', [$install_FILE]));
                } else {
                    $this->printer->warning(__('安装文件不存在：%{1}', [$setup_file]));
                }
            }
            // Phase 7：不再调用 ModelManager::update(install)，表结构由 SchemaDiffStage、业务初始化由 Setup/Install.php 负责
            $this->printer->success(str_pad($module->getName(), 45) . __('已安装！'));
            $module->unsetData('installing');
            $module['setup_version'] = $module->getVersion();
            // setupInstall() reloads the persisted module list into this array
            // before running Install.php. Clear the same successful-install flag
            // from that write source, otherwise updateModules() below restores
            // installing=true and the next setup run executes Install.php again.
            unset($this->modules[$module->getName()]['installing']);
            $this->modules[$module->getName()]['setup_version'] = $module->getVersion();
            $this->modules[$module->getName()] = array_merge(
                $this->modules[$module->getName()] ?? [],
                $module->getData()
            );
            unset($this->modules[$module->getName()]['installing']);
            $this->modules[$module->getName()]['setup_version'] = $module->getVersion();
        } elseif (defined('DEV') && DEV && isset($module['dev_force_run_install']) && $module['dev_force_run_install']) {
            // 开发环境：强制执行 Install.php 的 setup()，不修改模块状态，使 Setup 内初始化/种子数据可被更新
            $this->printer->setup(__('开发环境：重跑安装脚本 %{1}...', [$module->getName()]));
            foreach (\Weline\Framework\Setup\Data\DataInterface::install_FILES as $install_FILE) {
                $setup_file = $setup_dir . DS . $install_FILE . '.php';
                if (file_exists($setup_file)) {
                    $this->printer->note(__('执行安装文件：%{1}', [$setup_file]));
                    $setup = ObjectManager::getInstance($setup_namespace . $install_FILE);
                    $this->setup_data->setModuleContext($setup_context);
                    $setup->setup($this->setup_data, $setup_context);
                    $this->printer->success(__('安装文件执行完成：%{1}', [$install_FILE]));
                }
            }
            $module->unsetData('dev_force_run_install');
            $this->printer->success(str_pad($module->getName(), 45) . __('开发环境重跑安装脚本完成'));
        } else {
            // 调试：如果没有 installing 标志，输出调试信息
            if (DEV) {
                $this->printer->warning(__('模块 %{1} 没有 installing 标志，跳过安装。模块数据：%{2}', [
                    $module->getName(),
                    json_encode($module->getData(), JSON_UNESCAPED_UNICODE)
                ]));
            }
        }
//        // 更新模块
        $this->helper->updateModules($this->modules); #FIXME 解决重复刷新modules文件导致更新不成功问题
        return $module;
    }

    // setupUpgrade
    public function setupUpgrade(Module $module): Module{
        $this->modules = Env::getInstance()->getModuleList();
        $from_setup = $this->resolveFromSetupVersion($module);
        $setup_context = ObjectManager::make(SetupContext::class, [
            'module_name' => $module->getName(),
            'module_version' => $module->getVersion(),
            'module_description' => $module->getDescription(),
            'from_setup_version' => $from_setup,
        ], '__construct');
        $setup_dir = $module->getBasePath() . \Weline\Framework\Setup\Data\DataInterface::dir;
        $setup_namespace = $module->getNamespacePath() . '\\' . ucfirst(\Weline\Framework\Setup\Data\DataInterface::dir) . '\\';
        if (is_dir($setup_dir) && DEV) {
            $this->printer->setup(__('升级 %{1} 到 %{2}', [$from_setup, $module->getVersion()]));
        }
        foreach (\Weline\Framework\Setup\Data\DataInterface::upgrade_FILES as $upgrade_FILE) {
            $setup_file = $setup_dir . DS . $upgrade_FILE . '.php';
            if (file_exists($setup_file)) {
                $setup = ObjectManager::getInstance($setup_namespace . $upgrade_FILE);
                $this->setup_data->setModuleContext($setup_context);
                $result = $setup->setup($this->setup_data, $setup_context);
                $this->printer->note(__("{$result}"));
            }
        }
        // 脚本成功后推进 setup_version，并清除 upgrading 标志（不得依赖下次 register）
        $module->unsetData('upgrading');
        $module->unsetData('pending_setup_upgrade');
        $module['setup_version'] = $module->getVersion();
        if (!isset($this->modules[$module->getName()]) || !is_array($this->modules[$module->getName()])) {
            $this->modules[$module->getName()] = $module->getData();
        } else {
            $this->modules[$module->getName()] = array_merge($this->modules[$module->getName()], $module->getData());
        }
        unset($this->modules[$module->getName()]['upgrading'], $this->modules[$module->getName()]['pending_setup_upgrade']);
        $this->modules[$module->getName()]['setup_version'] = $module->getVersion();
        $this->modules[$module->getName()]['version'] = $module->getVersion();
        $this->helper->updateModules($this->modules);
        return $module;
    }

    /**
     * @DESC          # 注册路由
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2023/1/8 0:08
     * 参数区：
     */
    /**
     * 批量收集路由时已处理的模块数（仅用于进度日志）。
     */
    private static int $batchRouteProgress = 0;

    public static function resetBatchRouteProgress(): void
    {
        self::$batchRouteProgress = 0;
    }

    public function registerRoute(Module $module): Module
    {
        // 已经存在模块则更新
        if ($this->helper->isDisabled($this->modules, $module->getName())) {
            $module->setStatus(false);
            $this->printer->warning(str_pad($module->getName(), 45) . __('已禁用！'));
        } else {
            /** @var \Weline\Framework\Router\Helper\Data $routerHelper */
            $routerHelper = ObjectManager::getInstance(\Weline\Framework\Router\Helper\Data::class);
            $batchCollect = $routerHelper->isBatchMode() || $this->helper->isDeferControllerAttributes();

            if (!$batchCollect && DEV) {
                $this->printer->setup($module->getName() . '：更新路由...', '开发');
            }
            $this->helper->registerModuleRouter($this->modules, $module);
            if ($batchCollect) {
                self::$batchRouteProgress++;
                // 全量收集期降噪：每 20 个模块打一行进度，避免「跑一个刷三行」假象
                if (DEV && (self::$batchRouteProgress === 1 || (self::$batchRouteProgress % 20) === 0)) {
                    $this->printer->note(__(
                        '   - 路由扫描进度：已收集 %{1} 个模块（内存缓冲，提交时一次写文件/ACL）...',
                        [self::$batchRouteProgress]
                    ));
                }
            } else {
                if (DEV) {
                    $this->printer->setup($module->getName() . '：更新路由完成...', '开发');
                }
                $this->printer->success(str_pad($module->getName(), 45) . __('已更新！'), __('路由更新：'));
            }
        }
        return $module;
    }

    /**
     * @DESC          # 获取模型管理器
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2023/1/8 0:19
     * 参数区：
     * @return ModelManager
     */
    private function getModelManager(): ModelManager
    {
        return ObjectManager::getInstance(ModelManager::class);
    }

    /**
     * @return array
     */
    public function getModules(): array
    {
        return $this->modules;
    }

    /**
     * 升级前 setup_version（from）。优先当前 modules 行，再 old_modules，缺省 0.0.0。
     */
    private function resolveFromSetupVersion(Module $module): string
    {
        $name = $module->getName();
        $from = (string)($this->modules[$name]['setup_version']
            ?? $this->old_modules[$name]['setup_version']
            ?? $this->old_modules[$name]['version']
            ?? '0.0.0');

        return $from !== '' ? $from : '0.0.0';
    }
}
