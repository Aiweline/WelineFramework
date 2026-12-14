<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\View;

use ReflectionMethod;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Test\TestCore;
use Weline\Framework\View\Template;

final class TemplateHookI18nContextTest extends TestCore
{
    protected function setUp(): void
    {
        parent::setUp();
        self::initRequest('/USD/en_US/index/get-index');
        WelineEnv::setLang('en_US');
        WelineEnv::setCurrency('USD');
    }

    public function testHookRenderingAddsHookSourceModuleToRequestI18nContext(): void
    {
        $request = ObjectManager::getInstance(Request::class);
        $request->setModules(['Weline_Theme']);

        $template = ObjectManager::getInstance(Template::class);
        $method = new ReflectionMethod($template, 'fetchHookHtml');
        $method->setAccessible(true);

        foreach ([
            'Weline_Customer::hooks/header-account-links.phtml' => 'Weline_Customer',
            'Weline_Order::hooks/header-account-links.phtml' => 'Weline_Order',
            'Weline_Shipping::hooks/header-account-links.phtml' => 'Weline_Shipping',
        ] as $hookFile => $moduleName) {
            $method->invoke($template, $hookFile);
            $this->assertContains($moduleName, $request->getModules());
        }

        // 区域词典在首个 hook 渲染时就会物化并缓存；清一次，让三个来源模块都进入
        // 请求模块表后重新按区域分区加载，再断言译文（否则先加载的模块会遮蔽后续模块）。
        \Weline\Framework\Phrase\Parser::clearWorkerCaches();
        \Weline\Framework\App\State::resetLangLocalCache();

        // 每个来源模块的词典必须进入本次请求的 i18n 上下文，中文源串才能译出英文。
        // 只钉一个稳定值，其余用「非源串」证明词典参与，避免把站点翻译数据写死。
        $this->assertSame('Security settings', (string) __('安全设置'));
        $this->assertNotSame('我的订单', (string) __('我的订单'));
        $this->assertNotSame('收货地址', (string) __('收货地址'));
        $this->assertNotSame('登录', (string) __('登录'));
    }
}
