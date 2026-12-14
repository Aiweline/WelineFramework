<?php
return [
    // ========== 应用生命周期事件 ==========
    'Weline_Framework::App::pre_route_gate' => [
        'name' => __('请求前置门禁'),
        'description' => __('在 URL 解析和 FPC 前执行维护模式等强制门禁；观察者不得派发控制器或执行业务集成。'),
        'doc' => 'app/请求前置门禁.md',
    ],
    'Weline_Framework::App::storefront_scope_ready_gate' => [
        'name' => __('店面范围就绪门禁'),
        'description' => __('Website、Store、SalesChannel 范围冻结后、任何 FPC 查询前执行店面强制门禁。'),
        'doc' => 'app/店面范围就绪门禁.md',
        'version' => '1.0.0',
        'type' => 'runtime',
        'data_contract' => [
            'navigation_scope' => ['type' => 'Weline\\Framework\\Runtime\\StorefrontNavigationScope|null', 'required' => false, 'description' => __('当前店面导航范围。')],
            'scope_identity' => ['type' => 'Weline\\Framework\\Runtime\\ScopeIdentity|null', 'required' => false, 'description' => __('当前已冻结范围身份。')],
        ],
    ],
    'Weline_Framework::App::application_context_ready' => [
        'name' => __('应用上下文就绪'),
        'description' => __('店面范围冻结后、缓存查询前，供使用方安装当前请求的应用上下文。'),
        'doc' => 'app/应用上下文就绪.md',
        'version' => '1.0.0',
        'type' => 'runtime',
        'data_contract' => [
            'area' => ['type' => 'string', 'required' => true, 'description' => __('当前区域。')],
            'navigation_scope' => ['type' => 'Weline\\Framework\\Runtime\\StorefrontNavigationScope|null', 'required' => false, 'description' => __('当前店面导航范围。')],
            'scope_identity' => ['type' => 'Weline\\Framework\\Runtime\\ScopeIdentity|null', 'required' => false, 'description' => __('当前已冻结范围身份。')],
        ],
    ],
    'Weline_Framework::App::run_before' => [
        'name' => __('应用运行前'),
        'description' => __('URL 已解析且 early response 未命中后、Session/Router 前执行。'),
        'doc' => 'app/应用运行前.md',
    ],
    'Weline_Framework::App::run_after' => [
        'name' => __('应用运行后'),
        'description' => __('应用运行后，你可以在这里做一些后续操作。'),
        'doc' => 'app/应用运行后.md',
    ],
    'Weline_Framework_Http::response_ready' => [
        'name' => __('最终 HTTP 响应就绪'),
        'description' => __('FPM 在最终 Response 发出前触发；观察者可通过 response 字段替换或装饰响应。持久运行时使用 App::run_after，避免重复处理。'),
        'doc' => 'http/最终响应就绪.md',
        'version' => '1.0.0',
        'type' => 'runtime',
        'data_contract' => [
            'response' => ['type' => 'Weline\\Framework\\Http\\Response', 'required' => true, 'description' => '可替换的最终 HTTP Response'],
        ],
    ],
    'Weline_Framework_Fpc::cache_hit_response' => [
        'name' => __('FPC 命中响应就绪'),
        'description' => __('FPC 早期命中已经构造 Response、但尚未返回客户端时触发；观察者可按请求上下文安全装饰 response。'),
        'doc' => 'fpc/缓存命中响应.md',
        'version' => '1.0.0',
        'type' => 'runtime',
        'data_contract' => [
            'response' => ['type' => 'Weline\\Framework\\Http\\Response', 'required' => true, 'description' => 'FPC 命中后可替换的 HTTP Response'],
        ],
    ],
    'Weline_Framework_Runtime::worker_bootstrap_after' => [
        'name' => __('WLS worker bootstrap after'),
        'description' => __('Triggered once after each WLS worker has loaded framework registries. Observers must only warm request-independent runtime caches.'),
        'doc' => 'runtime/worker_bootstrap_after.md',
    ],
    'Weline_Framework::telemetry::request_collected' => [
        'name' => __('请求遥测数据已采集'),
        'description' => __('在一次请求生命周期结束时触发。Framework 仅广播通用遥测快照（trace、request、runtime、summary、result），由上层模块（如 DeveloperWorkspace、监控模块）自行监听并处理。'),
        'doc' => 'app/请求遥测数据已采集.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'request' => ['type' => 'array', 'required' => true, 'description' => '请求快照：uri/method/is_backend/is_api_backend/is_api_frontend/is_ajax/is_iframe 等'],
            'runtime' => ['type' => 'array', 'required' => true, 'description' => '运行时快照：mode/timestamp'],
            'trace' => ['type' => 'array', 'required' => true, 'description' => '链路追踪数据：spans（含 category/parent/db_duration_ms）'],
            'summary' => ['type' => 'array', 'required' => true, 'description' => '汇总数据：total_duration_ms/db_total_ms/spans_total/category_totals 等'],
            'extensions' => ['type' => 'array', 'required' => false, 'description' => '扩展区：errors/external_calls 等非核心字段，供未来扩展'],
            'result' => ['type' => 'string', 'required' => false, 'description' => '当前响应字符串，监听者可按需修改（例如注入调试面板脚本）'],
        ],
    ],
    'Weline_Framework::telemetry::trace_flush' => [
        'name' => __('请求链路写入共享缓存'),
        'description' => __('在 request_collected 监听者（含面板注入）完成之后、响应返回之前触发一次。监听者应将当前请求的 compact 链路写入跨 Worker 共享缓存（非进程内存态），供任意 worker 按 request_id 读取。禁止边收集边写入。'),
        'doc' => 'app/请求链路写入共享缓存.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'request_id' => ['type' => 'string', 'required' => true, 'description' => '当前请求 id；写入键 trace:{request_id}'],
        ],
    ],
    'Weline_Framework::App::url_parsed_after' => [
        'name' => __('URL解析后'),
        'description' => __('URL解析后，你可以在这里做一些后续操作。'),
        'doc' => 'app/URL解析后.md',
    ],

    // ========== 店面路由权威门禁（2026-12-14 用户架构裁决）==========
    'Weline_Framework::storefront_route_invalid' => [
        'name' => __('店面非法路由前缀'),
        'description' => __('路径首段形似货币/语言但被站点启用清单拒绝时触发（确定性攻击信号）。WLS 观察者据此计数并执行 ban 阶梯；正规爬虫按 rDNS 双向验证豁免。'),
        'doc' => 'app/店面非法路由前缀.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'kind' => ['type' => 'string', 'required' => true, 'description' => __('bad_currency_prefix | bad_language_prefix')],
            'segment' => ['type' => 'string', 'required' => true, 'description' => __('被拒绝的前缀段原文。')],
            'uri' => ['type' => 'string', 'required' => true, 'description' => __('原始请求 URI（≤512 字节）。')],
            'host' => ['type' => 'string', 'required' => false, 'description' => __('请求 Host。')],
            'client_ip' => ['type' => 'string', 'required' => false, 'description' => __('规范化的客户端 IP（WLS_CANONICAL_REMOTE_ADDR 已落到 REMOTE_ADDR）。')],
            'mode' => ['type' => 'string', 'required' => true, 'description' => __('observe | enforce；observe 下 WLS 只观测不封禁。')],
            'rejected_currency' => ['type' => 'string', 'required' => false, 'description' => __('被拒货币码，无则空串。')],
            'rejected_language' => ['type' => 'string', 'required' => false, 'description' => __('被拒语言码，无则空串。')],
            'ts' => ['type' => 'int', 'required' => true, 'description' => __('触发时间戳。')],
        ],
    ],
    'Weline_Framework::storefront_route_not_found' => [
        'name' => __('店面路由未命中'),
        'description' => __('路由器在店面请求上给出权威 404 结论时触发（路由表 + 重写 + 动态匹配全部未命中）。WLS 观察者据此识别扫描面；陈旧死链与正规爬虫有豁免/宽阈值。'),
        'doc' => 'app/店面路由未命中.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'kind' => ['type' => 'string', 'required' => true, 'description' => __('固定 unknown_route。')],
            'uri' => ['type' => 'string', 'required' => true, 'description' => __('原始请求 URI。')],
            'host' => ['type' => 'string', 'required' => false, 'description' => __('请求 Host。')],
            'client_ip' => ['type' => 'string', 'required' => false, 'description' => __('规范化客户端 IP。')],
            'ts' => ['type' => 'int', 'required' => true, 'description' => __('触发时间戳。')],
        ],
    ],
    
    // ========== 国际化事件 ==========
    'Weline_Framework::get_words_file' => [
        'name' => __('获取翻译文件'),
        'description' => __('在获取国际化翻译文件时触发，允许其他模块自定义翻译文件路径。'),
        'doc' => 'phrase/获取翻译文件.md',
    ],
    'Weline_Framework_Phrase::dictionary_compile' => [
        'name' => __('Phrase 词典编译'),
        'description' => __('i18n:collect 读取 CSV 后、写入 generated/language 前触发。观察者（如 I18n）可 merge 源码扫描结果、DB 词条到 locals_words / words_by_module / source_translations。'),
        'doc' => 'phrase/词典编译.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'module' => ['type' => 'string|null', 'required' => false, 'description' => '限定模块名，null 表示全部'],
            'locals_words' => ['type' => 'array', 'required' => true, 'description' => 'locale => [word => translate]'],
            'words_by_module' => ['type' => 'array', 'required' => true, 'description' => 'locale => module => [word => translate]，含 all_words'],
            'source_translations' => ['type' => 'array', 'required' => true, 'description' => '源码扫描 flat 词表，merge 进默认语言'],
            'error_count' => ['type' => 'int', 'required' => true, 'description' => 'CSV 读取错误数'],
        ],
    ],
    'Weline_Framework_Phrase::dictionary_compile_after' => [
        'name' => __('Phrase 词典编译完成'),
        'description' => __('i18n:collect 写入 generated/language 完成后触发。扩展模块可清理自身缓存；Framework 不依赖具体实现。'),
        'doc' => 'phrase/词典编译完成.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'module' => ['type' => 'string|null', 'required' => false, 'description' => '限定模块名'],
            'locale_count' => ['type' => 'int', 'required' => true, 'description' => '编译产物 locale 数'],
        ],
    ],
    'Weline_Framework_Phrase::dictionary_register' => [
        'name' => __('Phrase 词典登记'),
        'description' => __('维护冷路径：业务模块登记词条到扩展词典（如 I18n DB）。Framework 只 dispatch，无 Observer 时为 no-op。'),
        'doc' => 'phrase/词典登记.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'entries' => ['type' => 'array', 'required' => true, 'description' => 'word/translate/module/locale/is_backend'],
            'translations' => ['type' => 'array', 'required' => false, 'description' => '与 entries 同义，兼容 shim'],
            'module' => ['type' => 'string|null', 'required' => false, 'description' => '默认模块名'],
        ],
    ],
    'Weline_Framework_Phrase::cli_language_options' => [
        'name' => __('CLI 短语语言选项'),
        'description' => __('收集 CLI 可选 Phrase 语种。Framework 先填入模块 CSV / generated/language 语种；观察者（如 I18n）可追加已安装语种与显示名；Framework 负责去重排序。'),
        'doc' => 'phrase/CLI短语语言选项.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'languages' => [
                'type' => 'array',
                'required' => true,
                'description' => 'list<{code:string,label?:string,source?:string}>',
            ],
        ],
    ],
    'Weline_Framework_Phrase::dictionary_translate' => [
        'name' => __('Phrase 词典批量翻译'),
        'description' => __('维护冷路径：批量 AI/机器翻译并 publish 到 generated/language。Framework 只 dispatch；I18n Observer 写 DB 与 locale 文件。'),
        'doc' => 'phrase/词典批量翻译.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'module' => ['type' => 'string', 'required' => true, 'description' => '业务模块名'],
            'target_locale' => ['type' => 'string', 'required' => true, 'description' => '目标语言'],
            'source_locale' => ['type' => 'string', 'required' => false, 'description' => '源语言，默认 zh_Hans_CN'],
            'word_prefix' => ['type' => 'string', 'required' => false, 'description' => '如 @meta::'],
            'publish' => ['type' => 'bool', 'required' => false, 'description' => '是否 publishLocale，默认 true'],
            'write_csv' => ['type' => 'bool', 'required' => false, 'description' => 'dev 写回模块 CSV'],
            'result' => ['type' => 'array', 'required' => false, 'description' => 'Observer 回填翻译结果'],
        ],
    ],
    
    // ========== 系统升级事件 ==========
    'Weline_Framework_Setup::before_schema_diff_commit' => [
        'name' => __('SchemaDiff 提交前'),
        'description' => __('在 SchemaDiff 执行 DDL 之前触发，允许 owning 模块做数据自愈（如唯一键去重）后再建索引。'),
        'doc' => 'setup/SchemaDiff提交前.md',
    ],
    'Weline_Framework_Setup::upgrade_after' => [
        'name' => __('系统升级后'),
        'description' => __('模块与数据库升级阶段完成后、优化和清理之前触发，允许其他模块执行升级后维护。'),
        'doc' => 'setup/系统升级后.md',
    ],
    'Weline_Framework_Setup::before_route_collection' => [
        'name' => __('路由收集前'),
        'description' => __('在收集路由之前触发，允许其他模块在路由收集前执行操作（如菜单收集，确保 ControllerAttributes 断言时 ACL 已有 type=menus 节点）。'),
        'doc' => 'setup/路由收集前.md',
    ],
    'Weline_Framework_Setup::after_route_collection' => [
        'name' => __('路由收集后'),
        'description' => __('在路由收集完成后触发，用于 ACL 等与路由阶段收集的数据做 diff（如清理已卸载模块的 type=pc 权限）。'),
        'doc' => 'setup/路由收集后.md',
    ],
    'Weline_Framework::controller_annotation_rules_collected' => [
        'name' => __('控制器注解规则已收集'),
        'description' => __('setup:upgrade 路由编译后 @Cdn/@Attack 解析完成，Cdn/WLS 各自监听并内部生效。'),
        'doc' => 'router/控制器注解规则已收集.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'schema_version' => ['type' => 'string', 'required' => true],
            'rules' => ['type' => 'array', 'required' => true],
        ],
    ],
    'Weline_Framework_Setup::collect_taglib_registry' => [
        'name' => __('收集标签注册表'),
        'description' => __('在 setup:upgrade 注册表阶段触发，允许外部模块执行标签注册表收集并通过 result 回传结果。'),
        'doc' => 'setup/收集标签注册表.md',
    ],
    'Weline_Framework_Setup::cleanup_missing_module_acl_residues' => [
        'name' => __('清理缺失模块 ACL 残留'),
        'description' => __('在 setup:upgrade 检测到异常卸载/搬迁模块时触发，允许外部模块清理 ACL/菜单残留并回填 cleaned_count。'),
        'doc' => 'setup/清理缺失模块ACL残留.md',
    ],
    'Weline_Framework_System::system_update_after' => [
        'name' => __('系统更新后'),
        'description' => __('系统更新完成后触发，允许其他模块执行更新后的操作。'),
        'doc' => 'system/系统更新后.md',
    ],
    
    // ========== 模块生命周期事件 ==========
    'Weline_Framework_Module::module_upgrade_before' => [
        'name' => __('模块升级前'),
        'description' => __('模块升级前触发，允许其他模块在升级前执行必要的操作。'),
        'doc' => 'module/模块升级前.md',
    ],
    'Weline_Framework_Module::module_upgrade' => [
        'name' => __('模块升级'),
        'description' => __('模块升级时触发，允许其他模块监听模块升级过程。'),
        'doc' => 'module/模块升级.md',
    ],
    'Weline_Framework_Module::module_install_after' => [
        'name' => __('模块安装后'),
        'description' => __('模块安装完成后触发，允许其他模块执行安装后的操作。'),
        'doc' => 'module/模块安装后.md',
    ],
    'Framework_Module::module_uninstall_after' => [
        'name' => __('模块卸载后'),
        'description' => __('模块卸载完成后触发，允许其他模块在卸载后执行清理和后续操作。'),
        'doc' => 'module/模块卸载后.md',
    ],
    'Weline_Framework_Module::remove_before_backup' => [
        'name' => __('模块移除前备份'),
        'description' => __('在 module:remove 卸载前触发，允许外部模块执行数据库等备份并通过 result 回传结果。'),
        'doc' => 'module/模块移除前备份.md',
    ],
    'Weline_Framework_Module::remove_after_taglib_collect' => [
        'name' => __('模块移除后标签收集'),
        'description' => __('在 module:remove 卸载后触发，允许外部模块执行 Taglib 注册表收集。'),
        'doc' => 'module/模块移除后标签收集.md',
    ],
    'Weline_Framework_Module::remove_acl_diff_begin' => [
        'name' => __('模块移除 ACL Diff 开始'),
        'description' => __('在 module:remove 的 ACL 差集处理开始前触发，允许外部模块初始化收集上下文。'),
        'doc' => 'module/模块移除ACL差集开始.md',
    ],
    'Weline_Framework_Module::remove_acl_diff_cleanup' => [
        'name' => __('模块移除 ACL Diff 清理'),
        'description' => __('在 module:remove 路由收集完成后触发，允许外部模块执行 ACL 差集清理并回传结果。'),
        'doc' => 'module/模块移除ACL差集清理.md',
    ],
    'Weline_Framework_Module::disable_after_registry_update' => [
        'name' => __('模块禁用后注册表更新'),
        'description' => __('在 module:disable 更新模块注册信息后触发，允许外部模块按禁用模块列表执行菜单等同步。'),
        'doc' => 'module/模块禁用后注册表更新.md',
    ],
    
    // 服务器启动/停止事件已迁移至 Weline_Server 模块（Weline_Server::start_after / Weline_Server::stop_after）
    
    // ========== 路由事件 ==========
    'Weline_Framework_Router::before_start' => [
        'name' => __('路由开始前'),
        'description' => __('在路由开始处理之前触发，允许其他模块在路由开始前执行操作（如维护模式检查、全局访问控制等）。'),
        'doc' => 'router/路由开始前.md',
    ],
    'Weline_Framework_Router::process_uri_before' => [
        'name' => __('URI处理前'),
        'description' => __('在处理URI之前触发，允许其他模块修改URI或执行预处理。'),
        'doc' => 'router/URI处理前.md',
    ],
    'Weline_Framework_Router::route_before' => [
        'name' => __('路由处理前'),
        'description' => __('在路由处理之前触发，允许其他模块在路由前执行操作。'),
        'doc' => 'router/路由处理前.md',
    ],
    'Weline_Framework_Router::route_after' => [
        'name' => __('路由处理后'),
        'description' => __('在路由处理完成后触发，允许其他模块修改路由结果。'),
        'doc' => 'router/路由处理后.md',
    ],
    'Weline_Framework_Router::backend_whitelist_url' => [
        'name' => __('后端白名单URL'),
        'description' => __('在后端控制器初始化时触发，允许其他模块添加后端白名单URL。'),
        'doc' => 'router/后端白名单URL.md',
    ],
    'Weline_Framework_Router::backend_no_login_redirect_url' => [
        'name' => __('后端未登录重定向URL'),
        'description' => __('在后端控制器初始化时触发，允许其他模块添加未登录时的重定向URL。'),
        'doc' => 'router/后端未登录重定向URL.md',
    ],
    'Weline_Framework_Router::guard::overflow' => [
        'name' => __('URL 越界拦截'),
        'description' => __('当 UrlGuardObserver 判定本次请求越界（如 max id 越界、参数白名单不通过等）时触发。事件数据包含 uri、guard_name、details、params_keys、timestamp，便于队列/CDN/告警模块订阅做后续处理（如把命中信息入队、推送 CDN 黑名单、通知告警）。'),
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'uri' => ['type' => 'string', 'required' => true, 'description' => '触发越界的请求 URI（不含 querystring）'],
            'guard_name' => ['type' => 'string', 'required' => true, 'description' => '触发的 Guard 名称'],
            'details' => ['type' => 'array', 'required' => true, 'description' => 'Guard 提供的诊断详情（如 actual/max/allowed）'],
            'params_keys' => ['type' => 'array', 'required' => true, 'description' => '本次请求参数的 key 列表（不含值，避免泄漏）'],
            'timestamp' => ['type' => 'int', 'required' => true, 'description' => '事件时间戳'],
        ],
    ],
    
    // ========== URL事件 ==========
    'Weline_Framework_Url::detect_language' => [
        'name' => __('检测语言'),
        'description' => __('在URL解析时检测语言时触发，允许其他模块自定义语言检测逻辑。'),
        'doc' => 'url/检测语言.md',
    ],
    'Weline_Framework_Url::detect_currency' => [
        'name' => __('检测货币'),
        'description' => __('在URL解析时检测货币时触发，允许其他模块自定义货币检测逻辑。'),
        'doc' => 'url/检测货币.md',
    ],
    'Weline_Framework_Url::detect_website' => [
        'name' => __('检测网站'),
        'description' => __('在URL解析时检测网站时触发，允许其他模块自定义网站检测逻辑。'),
        'doc' => 'url/检测网站.md',
    ],
    'Weline_Framework_Url::url_generate_rewrite' => [
        'name' => __('URL生成重写'),
        'description' => __('在生成URL重写规则时触发，允许其他模块自定义URL重写规则。'),
        'doc' => 'url/URL生成重写.md',
    ],
    'Weline_Framework_Url::url_generate_params' => [
        'name' => __('URL生成参数'),
        'description' => __('在 URL 字符串生成完成后始终触发（与是否开启 SEO 重写无关）。用于追加 query 身份参数；禁止在此改写 path。'),
        'doc' => 'url/URL生成参数.md',
    ],
    'Weline_Framework_Url::normalize_visitor_uri' => [
        'name' => __('规范化访客URI'),
        'description' => __('在网站匹配与 SEO 解码之前触发。观察者可保留访客 origin_uri，同时改写 routing_uri（例如剥除 /~preview/{token}/ 命名空间）。'),
        'doc' => 'url/规范化访客URI.md',
    ],
    'Weline_Framework_Url::seo_decode' => [
        'name' => __('SEO解码'),
        'description' => __('在URL SEO解码时触发。载荷为数组：url（可回写）、lookup_path（已剥币语的 pretty 路径）、website_id。'),
        'doc' => 'url/SEO解码.md',
    ],
    
    // ========== 视图事件 ==========
    'Weline_Framework_View::fetch_file' => [
        'name' => __('视图文件获取'),
        'description' => __('在获取视图文件时触发，允许其他模块自定义视图文件路径。可以通过修改 filename 字段来改变要加载的视图文件。'),
        'doc' => 'view/视图文件获取.md',
    ],
    'Weline_Framework_View::resolve_theme_asset_url' => [
        'name' => __('解析主题静态资源 URL'),
        'description' => __('Framework 通过该事件向外部模块请求主题资源 URL。观察者可读取 module_name/area/relative_path 并回填 url。'),
        'doc' => 'view/解析主题静态资源URL.md',
    ],
    'Weline_Framework_View::resolve_preview_token' => [
        'name' => __('解析预览 Token'),
        'description' => __('Framework 通过该事件向外部模块请求预览态信息。观察者可回填 is_preview 与 preview_token。'),
        'doc' => 'view/解析预览Token.md',
    ],
    'Weline_Framework_View::resolve_theme_cache_suffix' => [
        'name' => __('解析视图缓存主题后缀'),
        'description' => __('Framework 在视图编译文件缓存 key 中追加主题/预览相关后缀时触发。观察者可根据 filename/area 回填 suffix，用于按主题/预览隔离缓存。'),
        'doc' => 'view/解析视图缓存主题后缀.md',
    ],
    // 动态事件：使用 {position} 表示动态位置，可以匹配 Framework_View::head、Framework_View::footer 等
    'Framework_View::{position}' => [
        'name' => __('视图位置'),
        'description' => __('在渲染视图指定位置时触发，允许其他模块注入该位置的内容。position 可以是 head、footer 等。'),
        'doc' => 'view/视图位置.md',
    ],
    'Weline_Framework_Template::after_tags_config' => [
        'name' => __('标签配置后'),
        'description' => __('在模板标签配置完成后触发，允许其他模块修改标签配置。'),
        'doc' => 'template/标签配置后.md',
    ],
    'Weline_Framework_Template::before_compile' => [
        'name' => __('模板源码编译前'),
        'description' => __('普通文件、固定源字节和虚拟模板进入 Taglib 前触发，只允许转换源码，不执行页面业务渲染。'),
        'doc' => 'template/模板源码编译前.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'content' => ['type' => 'string', 'required' => true, 'description' => '可替换的模板源字节'],
            'tplFile' => ['type' => 'string', 'required' => true, 'description' => '原始逻辑源路径，供模块与相对引用解析'],
            'template' => ['type' => 'Weline\\Framework\\View\\Template', 'required' => true, 'description' => '当前请求的普通模板实例'],
        ],
    ],
    'Weline_Framework_Template::after_compile' => [
        'name' => __('模板编译后'),
        'description' => __('在模板编译完成后触发，允许其他模块处理编译后的模板内容。可以修改模板内容、提取信息、注入代码等。'),
        'doc' => 'template/模板编译后.md',
    ],
    'Weline_Framework_Template::after_render' => [
        'name' => __('模板渲染后'),
        'description' => __('在模板完成渲染（输出HTML）之后触发，允许其他模块对最终HTML进行分析、提取静态资源、注入追踪代码等操作。注意：此时不应再出现PHP代码，只能处理纯HTML字符串。'),
        'doc' => 'template/模板渲染后.md',
    ],
    'Weline_Framework::view::form::prepare' => [
        'name' => __('框架表单准备'),
        'description' => __('w:form 输出开始标签前触发；观察者只能在白名单内调整表单属性。'),
        'doc' => 'view/w-form.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'attributes' => ['type' => 'array', 'required' => true, 'description' => '已规范化的白名单表单属性'],
            'intent' => ['type' => 'string', 'required' => true, 'description' => '稳定业务意图'],
            'form_id' => ['type' => 'string', 'required' => true, 'description' => '表单 DOM ID'],
        ],
    ],
    'Weline_Framework::view::form::before_close' => [
        'name' => __('框架表单关闭前'),
        'description' => __('w:form 结束标签输出前触发；扩展模块可追加隐藏字段或安全验证组件。'),
        'doc' => 'view/w-form.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'attributes' => ['type' => 'array', 'required' => true, 'description' => '已规范化的白名单表单属性'],
            'intent' => ['type' => 'string', 'required' => true, 'description' => '稳定业务意图'],
            'form_id' => ['type' => 'string', 'required' => true, 'description' => '表单 DOM ID'],
            'html' => ['type' => 'string', 'required' => true, 'description' => '扩展模块追加的 HTML'],
        ],
    ],
    
    // ========== 控制器事件 ==========
    'Weline_Framework_Controller::fetch_file_before' => [
        'name' => __('控制器模板获取前'),
        'description' => __('在控制器获取模板文件前触发，允许其他模块修改模板文件路径或执行预处理操作。事件数据包含 fileName、controller、layoutType 等信息。'),
        'doc' => 'controller/控制器模板获取前.md',
    ],
    'Weline_Framework_Controller::fetch_file_after' => [
        'name' => __('控制器模板获取后'),
        'description' => __('在控制器获取模板文件后触发，允许其他模块修改渲染后的模板内容。事件数据包含 fileName、content 等信息。'),
        'doc' => 'controller/控制器模板获取后.md',
    ],
    
    // ========== 缓存事件 ==========
    'Weline_Framework_Cache::integration::cache_flushed' => [
        'name' => __('缓存清理完成'),
        'description' => __('当 CacheFactory 的 flush() 或 clear() 被调用后触发。允许其他模块（如 Server）监听缓存变更并执行后续操作（如通知 WLS Worker 重载内存缓存）。在 HTTP 请求和 CLI 环境下均会触发。'),
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'identity' => ['type' => 'string', 'required' => true, 'description' => '缓存实例标识（如 router_cache、theme_cache 等）'],
            'operation' => ['type' => 'string', 'required' => true, 'description' => '操作类型：flush 或 clear'],
            'tip' => ['type' => 'string', 'required' => false, 'description' => '缓存说明'],
        ],
    ],
    'Weline_Framework::resource_changed' => [
        'name' => __('资源已变更'),
        'description' => __('在 Framework 默认主库事务内发布版本化不可变资源变更，支持 critical sync 与可靠 async Observer。'),
        'doc' => 'framework/resource_changed.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'schema_version' => 1,
        'async_mapper' => \Weline\Framework\Event\ResourceChange\ResourceChangePayloadMapper::class,
        'async_data_contract' => 'resource_change.v1',
        'data_contract' => [
            'schema_version' => ['type' => 'int', 'required' => true, 'description' => 'ResourceChange schema，v1 固定为 1'],
            'event_id' => ['type' => 'string', 'required' => true, 'description' => '32 位小写十六进制幂等 ID'],
            'resource' => ['type' => 'array', 'required' => true, 'description' => 'type/id/action/revision'],
            'website' => ['type' => 'array', 'required' => true, 'description' => '网站范围，0/default 是有效默认站'],
            'impact' => ['type' => 'array', 'required' => true, 'description' => '当前/旧 namespace 与 URL'],
            'before' => ['type' => 'array', 'required' => true, 'description' => '变更前允许字段快照'],
            'after' => ['type' => 'array|null', 'required' => true, 'description' => '变更后快照，delete 为 null'],
            'context' => ['type' => 'array', 'required' => true, 'description' => 'Worker 可恢复白名单上下文'],
        ],
    ],
    'Weline_Framework_MarketplaceMeta::collect_translations' => [
        'name' => __('Marketplace Meta 翻译词收集'),
        'description' => __('Marketplace Meta 读取完成后触发，由已启用的翻译能力提供者消费 translations 数据；Framework 不依赖具体翻译模块。'),
        'version' => '2.0.0',
        'type' => 'integration',
        'data_contract' => [
            'module' => ['type' => 'string', 'required' => true, 'description' => '提交 Marketplace Meta 的模块名'],
            'translations' => ['type' => 'array', 'required' => true, 'description' => '待收集的翻译词列表'],
        ],
    ],
    'Weline_Framework_Message::system_notification' => [
        'name' => __('系统通知'),
        'description' => __('发布通用系统通知，由已启用的通知能力提供者持久化或分发；Framework 不依赖具体后台模块。'),
        'version' => '2.0.0',
        'type' => 'integration',
        'data_contract' => [
            'data' => ['type' => 'array', 'required' => true, 'description' => 'topic、type、title、content、priority、metadata、notify_users 等通知数据'],
        ],
    ],
    'Weline_Framework_Cache::driver_create_before' => [
        'name' => __('缓存驱动创建前'),
        'description' => __('在创建缓存驱动实例前触发，允许已注册的运行时提供者接管驱动，例如常驻内存运行时将 File 缓存替换为内存缓存。'),
        'doc' => 'cache/driver_create_before.md',
    ],
    'Weline_Framework_Session::driver_create_before' => [
        'name' => __('Session 驱动创建前'),
        'description' => __('在创建 Session 驱动实例前触发，允许已注册的运行时提供者接管驱动，例如常驻内存运行时将 File Session 替换为内存 Session。'),
        'doc' => 'session/driver_create_before.md',
    ],
    'Weline_Framework_Session::storage_resolve' => [
        'name' => __('Session 存储解析'),
        'description' => __('在 SessionFactory 解析存储类型时触发，允许外部模块（如 WLS）声明自己的存储类型和配置。实现 Session 模块与具体存储后端的解耦。'),
        'doc' => 'session/storage_resolve.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'storage_type' => ['type' => 'string|null', 'required' => false, 'description' => '存储类型（如 wls, file, redis 等），由 Observer 设置'],
            'storage_config' => ['type' => 'array', 'required' => false, 'description' => '存储配置数组，由 Observer 提供'],
        ],
    ],

    // ========== 日志事件 ==========
    'Weline_Framework_Log::resolve_runtime' => [
        'name' => __('日志运行模式解析'),
        'description' => __('在解析当前日志运行模式（fpm | wls）时触发。默认来自配置 log.runtime，已注册的运行时提供者可修改 data["runtime"]。'),
        'doc' => 'log/日志运行模式解析.md',
    ],
    
    // ========== 控制台事件 ==========
    'Weline_Framework_Console::compile' => [
        'name' => __('控制台编译'),
        'description' => __('在控制台编译时触发，允许其他模块执行编译相关操作。'),
        'doc' => 'console/控制台编译.md',
    ],
    'Weline_Framework::cli::command_executed' => [
        'name' => __('CLI命令执行完成'),
        'description' => __('在CLI命令执行完成后触发，允许其他模块监听命令执行并执行后续操作（如通知WLS Worker重载）。'),
        'doc' => 'console/CLI命令执行完成.md',
        'version' => '1.0.0',
        'type' => 'application',
        'data_contract' => [
            'command' => ['type' => 'string', 'required' => true, 'description' => '执行的命令名称'],
            'args' => ['type' => 'array', 'required' => true, 'description' => '命令参数'],
        ],
    ],
    
    
    // ========== REST控制器事件 ==========
    'Weline_Framework_RestController::init_before' => [
        'name' => __('REST控制器初始化前'),
        'description' => __('在REST控制器初始化前触发，允许其他模块在初始化前执行操作。'),
        'doc' => 'controller/REST控制器初始化前.md',
    ],
    'Weline_Framework_RestController::init_after' => [
        'name' => __('REST控制器初始化后'),
        'description' => __('在REST控制器初始化后触发，允许其他模块在初始化后执行操作。'),
        'doc' => 'controller/REST控制器初始化后.md',
    ],
    
    // ========== 应用控制器事件 ==========
    'Weline_Framework_App::backend_controller_init_before' => [
        'name' => __('后端控制器初始化前'),
        'description' => __('在后端控制器初始化前触发，允许其他模块在初始化前执行操作。'),
        'doc' => 'app/后端控制器初始化前.md',
    ],
    'Weline_Framework_App::backend_controller_init_after' => [
        'name' => __('后端控制器初始化后'),
        'description' => __('在后端控制器初始化后触发，允许其他模块在初始化后执行操作。'),
        'doc' => 'app/后端控制器初始化后.md',
    ],
    'Weline_Framework_FrontendController::init_before' => [
        'name' => __('前端控制器初始化前'),
        'description' => __('在前端控制器初始化前触发，允许其他模块在初始化前执行操作。'),
        'doc' => 'controller/前端控制器初始化前.md',
    ],
    'Weline_Framework_FrontendController::init_after' => [
        'name' => __('前端控制器初始化后'),
        'description' => __('在前端控制器初始化后触发，允许其他模块在初始化后执行操作。'),
        'doc' => 'controller/前端控制器初始化后.md',
    ],
    'Weline_Framework_FrontendRestController::init_before' => [
        'name' => __('前端REST控制器初始化前'),
        'description' => __('在前端REST控制器初始化前触发，允许其他模块在初始化前执行操作。'),
        'doc' => 'controller/前端REST控制器初始化前.md',
    ],
    'Weline_Framework_FrontendRestController::init_after' => [
        'name' => __('前端REST控制器初始化后'),
        'description' => __('在前端REST控制器初始化后触发，允许其他模块在初始化后执行操作。'),
        'doc' => 'controller/前端REST控制器初始化后.md',
    ],
    
    // ========== 模块事件 ==========
    'Weline_Framework_Module::controller_attributes' => [
        'name' => __('控制器属性'),
        'description' => __('在解析控制器属性时触发，允许其他模块修改控制器属性。'),
        'doc' => 'module/控制器属性.md',
    ],
    
    // ========== Cookie事件 ==========
    'Weline_Framework_Cookie::lang_local' => [
        'name' => __('Cookie语言本地化'),
        'description' => __('在设置Cookie语言本地化时触发，允许其他模块自定义语言本地化逻辑。'),
        'doc' => 'cookie/Cookie语言本地化.md',
    ],
    
    // ========== ACL事件 ==========
    'Weline_Framework_Acl::dispatch' => [
        'name' => __('ACL分发'),
        'description' => __('在ACL权限检查时触发，允许其他模块自定义权限检查逻辑。'),
        'doc' => 'acl/ACL分发.md',
    ],
    
    // ========== 数据库事件 ==========
    'Weline_Framework_Database::indexer' => [
        'name' => __('数据库索引器'),
        'description' => __('在数据库索引操作时触发，允许其他模块执行索引相关操作。'),
        'doc' => 'database/数据库索引器.md',
    ],
    'Weline_Framework_Database::indexer_listing' => [
        'name' => __('数据库索引器列表'),
        'description' => __('在获取数据库索引器列表时触发，允许其他模块添加自定义索引器。'),
        'doc' => 'database/数据库索引器列表.md',
    ],
    // 已废弃：ModelManager 不再 dispatch，请使用 Weline_Framework_Schema::table_ddl_before / table_ddl_after
    'Weline_Framework_Database::model_update_before' => [
        'name' => __('模型更新前（已废弃）'),
        'description' => __('已废弃，请使用 table_ddl_before。原在数据库模型更新前触发。'),
        'doc' => 'database/模型更新前.md',
    ],
    'Weline_Framework_Database::model_update_after' => [
        'name' => __('模型更新后（已废弃）'),
        'description' => __('已废弃，请使用 table_ddl_after。原在数据库模型更新后触发。'),
        'doc' => 'database/模型更新后.md',
    ],
    // Schema DDL 事件（替代 model_update_before/after）
    'Weline_Framework_Schema::table_ddl_before' => [
        'name' => __('表 DDL 执行前'),
        'description' => __('在执行表结构 DDL 前触发，允许其他模块（如 ModuleManager）做表名冲突检查。'),
        'doc' => 'database/table_ddl_before.md',
    ],
    'Weline_Framework_Schema::table_ddl_after' => [
        'name' => __('表 DDL 执行后'),
        'description' => __('在执行表结构 DDL 后触发，允许其他模块（如 ModuleManager）记录表映射、清理缓存等。'),
        'doc' => 'database/table_ddl_after.md',
    ],
    
    // ========== 模型动态事件 ==========
    // 动态事件：使用 {table_name} 表示动态表名，可以匹配任何表名的事件
    '{table_name}_model_load_before' => [
        'name' => __('模型加载前'),
        'description' => __('在模型加载数据前触发，允许其他模块在加载前执行操作。{table_name} 是动态表名，例如：user_model_load_before。'),
        'doc' => 'model/模型加载前.md',
    ],
    '{table_name}_model_load_after' => [
        'name' => __('模型加载后'),
        'description' => __('在模型加载数据后触发，允许其他模块在加载后执行操作。{table_name} 是动态表名，例如：user_model_load_after。'),
        'doc' => 'model/模型加载后.md',
    ],
    '{model_class}_model_save_before' => [
        'name' => __('模型保存前'),
        'description' => __('在模型保存数据前触发，允许其他模块在保存前执行操作。{model_class} 是模型类名（下划线格式），例如：Weline_Admin_Model_User_model_save_before。'),
        'doc' => 'model/模型保存前.md',
    ],
    '{model_class}_model_save_after' => [
        'name' => __('模型保存后'),
        'description' => __('在模型保存数据后触发，允许其他模块在保存后执行操作。{model_class} 是模型类名（下划线格式），例如：Weline_Admin_Model_User_model_save_after。'),
        'doc' => 'model/模型保存后.md',
    ],
    '{table_name}_model_delete_before' => [
        'name' => __('模型删除前'),
        'description' => __('在模型删除数据前触发，允许其他模块在删除前执行操作。{table_name} 是动态表名，例如：user_model_delete_before。'),
        'doc' => 'model/模型删除前.md',
    ],
    '{table_name}_model_delete_after' => [
        'name' => __('模型删除后'),
        'description' => __('在模型删除数据后触发，允许其他模块在删除后执行操作。{table_name} 是动态表名，例如：user_model_delete_after。'),
        'doc' => 'model/模型删除后.md',
    ],
    
    // ========== 注册事件 ==========
    'Weline_Framework_Register::register_installer' => [
        'name' => __('注册安装器'),
        'description' => __('在注册模块安装器时触发，允许其他模块自定义安装器路径。'),
        'doc' => 'register/注册安装器.md',
    ],
    
    // ========== HTTP事件 ==========
    'Weline_Framework_Http::integration::client_ip_keys' => [
        'name' => __('客户端IP头Keys收集'),
        'description' => __('在解析客户端真实IP前触发，允许CDN模块等通过观察者注册 $_SERVER keys。Framework 提供基础 keys，观察者应 prepend 其专有 keys（如 HTTP_CF_CONNECTING_IP），以实现任意 CDN 供应商兼容。'),
        'doc' => 'http/客户端IP头Keys收集.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'keys' => ['type' => 'array', 'required' => true, 'description' => '用于解析真实IP的 $_SERVER keys，按优先级排序。观察者应 array_unshift 追加其 keys。'],
        ],
    ],
    'Weline_Framework::response::shared_cache_forbidden' => [
        'name' => __('共享响应缓存已禁止'),
        'description' => __('SharedResponseCachePolicy::forbid() 已写入浏览器 Cache-Control: no-store 后触发。CDN/WLS 等供应商观察者可据此写各自边缘/旁路头；禁止业务模块直写供应商专用缓存头。'),
        'doc' => 'http/共享响应缓存已禁止.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'reason' => ['type' => 'string', 'required' => false, 'description' => '本次 forbid 原因码'],
            'reasons' => ['type' => 'array', 'required' => true, 'description' => '本请求累计 forbid 原因码列表'],
            'cache_control' => ['type' => 'string', 'required' => true, 'description' => '已写入的 Cache-Control 值（含 no-store）'],
        ],
    ],
    'Weline_Framework_Http::cookie_scope_resolve' => [
        'name' => __('HTTP Cookie 作用域解析'),
        'description' => __('在解析 Cookie 名/Path 作用域时触发。Framework 默认不做站点隔离；模块通过中立字段贡献 name_suffix、mount_path、expire_unscoped_aliases 等，禁止在 Framework 内硬编码 Website 业务语义。'),
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'active' => ['type' => 'bool', 'required' => true, 'description' => '是否启用 Cookie 作用域隔离'],
            'name_suffix' => ['type' => 'string', 'required' => true, 'description' => 'Cookie 名后缀（如 _w44）；空表示不改名'],
            'name_suffix_pattern' => ['type' => 'string', 'required' => false, 'description' => '可选 PCRE，用于把旧后缀替换为当前 name_suffix'],
            'mount_path' => ['type' => 'string', 'required' => true, 'description' => '当请求 Path 为 / 时改写到的挂载 Path'],
            'expire_unscoped_aliases' => ['type' => 'bool', 'required' => true, 'description' => '是否废止 Path=/ 的未限定同名 Cookie'],
            'revision' => ['type' => 'string', 'required' => false, 'description' => '观察者提供的作用域修订标记，供排障'],
        ],
    ],
    'Weline_Framework_Http::process_area' => [
        'name' => __('处理区域'),
        'description' => __('在处理HTTP请求区域时触发，允许其他模块自定义区域处理逻辑。'),
        'doc' => 'http/处理区域.md',
    ],
    'Weline_Framework_Http::http_response_no_router_before' => [
        'name' => __('响应无路由前'),
        'description' => __('在响应无路由请求前触发，允许其他模块处理无路由请求。'),
        'doc' => 'http/响应无路由前.md',
    ],
    'Weline_Framework_Http::error_page_render' => [
        'name' => __('HTTP 状态回执页渲染'),
        'description' => __('渲染 403/404/429/500/503 等状态页前触发；观察者可写入 data["html"] 整页覆盖，或改写 page_title/page_lead/page_hint。'),
        'doc' => 'http/状态回执页渲染.md',
    ],
    'Weline_Framework_Http::error_page_assets' => [
        'name' => __('错误页资源贡献'),
        'description' => __('内置错误页组装样式前触发。中立字段 font_face_css 可由其他模块写入 @font-face CSS；核心不硬绑主题字体实现。'),
    ],
    'Weline_Framework_Http::storefront_not_found_render' => [
        'name' => __('店面 404 页面渲染'),
        'description' => __('前台 404 特殊 FPC 未命中时触发；观察者用主题 not_found 布局渲染并写入 data["html"]，Framework 缓存并直接返回。payload 含 status_code/area/website_code/lang/request_*。'),
    ],
    'Weline_Framework_Deploy::static_asset_transform' => [
        'name' => __('静态资源发布变换'),
        'description' => __('deploy:upgrade 写入 pub/static 目标文件前触发。中立字段：source_path、target_path、extension、content（可写）、transformed。核心不包含 minify 语义。'),
    ],
    'Weline_Framework_Deploy::upgrade_after' => [
        'name' => __('静态资源升级后'),
        'description' => __('deploy:upgrade 双树铺平与 FPC bump（若未 skip）完成后触发。观察者可清主题布局固化物等派生缓存；核心不硬绑 Theme。'),
        'doc' => 'deploy/静态资源升级后.md',
    ],
    'Framework_Http::response_redirect_before' => [
        'name' => __('响应重定向前'),
        'description' => __('在HTTP响应重定向前触发，允许其他模块修改重定向URL。'),
        'doc' => 'http/响应重定向前.md',
    ],
    'Weline_Framework_Manager::result_bridge_url' => [
        'name' => __('结果桥接页地址'),
        'description' => __('获取 success/error/info/warning 结果桥接页 URL。观察者通过 data["bridge_url"] 返回地址，供 iframe 重定向后显示 Weline.UI.toast。'),
    ],
    
    // ========== 资源编译事件 ==========
    'Weline_Framework_Resource::compiler' => [
        'name' => __('资源编译器'),
        'description' => __('在编译资源文件时触发，允许其他模块监听并处理资源编译过程。事件数据包含区域、类型、资源列表等信息。'),
        'doc' => 'resource/资源编译器.md',
    ],
    'Framework_Resource::compiler_after' => [
        'name' => __('资源编译后'),
        'description' => __('在所有资源文件编译完成后触发，允许其他模块执行编译后的处理操作。事件数据包含资源类型和所有区域的资源内容。'),
        'doc' => 'resource/资源编译后.md',
    ],
    
    // ========== 卸载服务事件 ==========
    'Weline_Framework_UninstallService::uninstall' => [
        'name' => __('卸载服务'),
        'description' => __('在卸载服务执行卸载操作时触发，允许其他模块监听卸载过程并执行相应的清理操作。'),
        'doc' => 'uninstall/卸载服务.md',
    ],
    'Weline_Framework_UninstallService::module_db_backup' => [
        'name' => __('模块数据库备份'),
        'description' => __('在 UninstallService 卸载模块前触发，允许外部模块执行数据库表备份并通过 result 回传结果。'),
        'doc' => 'uninstall/模块数据库备份.md',
    ],
    'Weline_Framework_UninstallService::module_db_restore' => [
        'name' => __('模块数据库恢复'),
        'description' => __('在 UninstallService 回滚卸载时触发，允许外部模块执行数据库表恢复并通过 result 回传结果。'),
        'doc' => 'uninstall/模块数据库恢复.md',
    ],
    
    // ========== 部署模式事件 ==========
    'Weline_Framework_Deploy_Mode_Set::prod_after' => [
        'name' => __('部署模式切换到生产环境后'),
        'description' => __('在部署模式切换到生产环境(prod)后触发，允许其他模块执行生产环境相关的操作，如生成加密token等。'),
        'doc' => 'deploy/部署模式切换到生产环境后.md',
    ],

    // ========== 动态模块查询事件（无需各模块单独注册） ==========
    '{Module}::query' => [
        'name' => __('模块查询'),
        'description' => __('动态事件：任意 Module_Name::query 触发时，自动路由到 FrameworkQueryService::execute()，由 QueryProviderRegistry 中已注册的查询器处理。模块通过 extends 注册 QueryProviderInterface 实现即可。'),
        'doc' => 'query/模块查询动态事件.md',
    ],

    // ========== Query 统一查询事件 ==========
    'Weline_Framework_Query::before_execute' => [
        'name' => __('统一查询执行前'),
        'description' => __('统一查询执行前触发，可用于鉴权、参数校验、限流与拦截。'),
        'doc' => 'query/统一查询执行前.md',
    ],
    'Weline_Framework_Query::provider_execute' => [
        'name' => __('【已废弃】统一查询执行提供者'),
        'description' => __('已废弃：查询由 extends 注册的查询器（QueryProviderInterface）执行，不再通过事件分发。请实现 QueryProviderInterface 并在 extends/module/Weline_Framework/Query/ 下注册。'),
        'doc' => 'query/统一查询执行提供者.md',
    ],
    'Weline_Framework_Query::after_execute' => [
        'name' => __('统一查询执行后'),
        'description' => __('统一查询执行后触发，可用于结果过滤和审计。'),
        'doc' => 'query/统一查询执行后.md',
    ],
    
    // ========== 调度器事件 ==========
    'Weline_Framework::scheduler::wait' => [
        'name' => __('调度器等待'),
        'description' => __('由 SchedulerSystem 在 WLS 模式下 dispatch，通知调度器注册定时器或 fd 等待。Observer 根据 data.type 分支处理（sleep/usleep/waitFd 等）。FPM/CLI 下无 Observer 监听，不产生副作用。'),
        'doc' => 'scheduler/调度器等待.md',
        'version' => '1.0.0',
        'type' => 'integration',
        'data_contract' => [
            'type' => ['type' => 'string', 'required' => true, 'description' => '等待类型：sleep | usleep | waitFd'],
            'fiber' => ['type' => 'Fiber', 'required' => true, 'description' => '当前挂起的 Fiber 实例'],
            'seconds' => ['type' => 'int', 'required' => false, 'description' => 'type=sleep 时的秒数'],
            'microseconds' => ['type' => 'int', 'required' => false, 'description' => 'type=usleep 时的微秒数'],
        ],
    ],
    'Weline_Framework_Warmup::register_tasks' => [
        'name' => __('Worker 启动预热任务注册'),
        'description' => __('warmup:prime 与 server:start 前置时触发；模块观察者向 WarmupTaskRegistry 注册自己的启动预热任务（WarmupTaskInterface）。'),
        'version' => '1.0.0',
        'type' => 'integration',
    ],
];
