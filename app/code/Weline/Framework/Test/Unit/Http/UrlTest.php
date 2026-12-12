<?php

namespace Weline\Framework\Http\Test;

use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Url;
use Weline\Framework\Test\TestCore;
use Weline\Framework\Manager\ObjectManager;

class UrlTest extends TestCore
{
    private array $originalServer = [];
    private array $originalCurrencyMaps = [];
    private array $originalLanguageMaps = [];
    private mixed $originalBackendDefaultLanguage = null;
    private ?object $originalRequest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['SERVER_PORT'] = '80';
        // Context 是请求事实权威：用例通过公共 API 驱动它，而不是裸改 $_SERVER。
        Context::enter(Context::fromGlobals());
        // Url::getRequest() 读进程单例；用绑定当前 Context 的实例替换并在 tearDown 还原。
        $this->originalRequest = ObjectManager::_getInstance(\Weline\Framework\Http\Request::class);
        $request = new \Weline\Framework\Http\Request();
        ObjectManager::setInstance(\Weline\Framework\Http\Request::class, $request);
        $this->originalBackendDefaultLanguage = Env::getInstance()->getConfig('backend_default_language');
        Env::getInstance()->setConfig('backend_default_language', 'en_US');
        WelineEnv::set('website.language', 'en_US', 'url test fixture');
        WelineEnv::set('website.currency', 'USD', 'url test fixture');
        WelineEnv::set('user.lang', 'en_US', 'url test fixture');
        WelineEnv::set('user.currency', 'USD', 'url test fixture');

        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $this->originalCurrencyMaps = (array)$currencyMaps->getValue();
        $this->originalLanguageMaps = (array)$languageMaps->getValue();
        $scope = (string)(new \ReflectionMethod(State::class, 'currentWebsiteScopeKey'))->invoke(null);
        $currencyMaps->setValue(null, [$scope => ['CNY' => true, 'USD' => true]] + $this->originalCurrencyMaps);
        $languageMaps->setValue(null, [$scope => ['zh_hans_cn' => true, 'en_us' => true]] + $this->originalLanguageMaps);
        State::resetLangLocalCache();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))
            ->setValue(null, $this->originalCurrencyMaps);
        (new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))
            ->setValue(null, $this->originalLanguageMaps);
        Env::getInstance()->setConfig('backend_default_language', $this->originalBackendDefaultLanguage);
        if ($this->originalRequest !== null) {
            $request = $this->originalRequest;
            ObjectManager::setInstance(\Weline\Framework\Http\Request::class, $request);
        } else {
            ObjectManager::removeInstance(\Weline\Framework\Http\Request::class);
        }
        State::resetLangLocalCache();
        Context::leave();
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testUrl()
    {
        /**@var Url $url */
        // 用绑定当前 Context 的局部 Request，而不是可能残留旧 server 事实的进程单例。
        $url = new Url(new \Weline\Framework\Http\Request());
        $key = \Weline\Backend\Config\KeysInterface::key_start_page_path;
        $path = 'backend/system/config/set?key=' . $key . '&value=1';
        $backend = Env::getAreaRoutePrefix('backend');

        // 1) 当前语言/货币 = 站点默认 → 不加前缀。
        $this->assertEquals('http://localhost/' . $backend . '/' . $path, $url->getBackendUrl($path));

        // 2) 非默认语言 + 公开端口。
        WelineEnv::setServer('HTTP_HOST', 'localhost:8080', 'url test fixture');
        WelineEnv::setServer('SERVER_PORT', '8080', 'url test fixture');
        WelineEnv::setLang('zh_Hans_CN');
        $this->assertEquals('http://localhost:8080/' . $backend . '/zh_Hans_CN/' . $path, $url->getBackendUrl($path));

        // 3) 非默认货币（允许表已在 setUp 种好）。
        WelineEnv::setServer('HTTP_HOST', 'localhost', 'url test fixture');
        WelineEnv::setServer('SERVER_PORT', '80', 'url test fixture');
        Context::current()->set('route.currency', 'CNY');
        State::resetLangLocalCache();
        $this->assertEquals('http://localhost/' . $backend . '/CNY/zh_Hans_CN/' . $path, $url->getBackendUrl($path));

        // 4) 站点公开 URL（https 源）。
        WelineEnv::setServer('HTTP_HOST', 'www.aiweline.com', 'url test fixture');
        Context::current()->set('route.website_url', 'https://www.aiweline.com');
        $this->assertEquals('https://www.aiweline.com/' . $backend . '/CNY/zh_Hans_CN/' . $path, $url->getBackendUrl($path));
    }
}
