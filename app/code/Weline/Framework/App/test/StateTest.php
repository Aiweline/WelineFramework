<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\App\test;

use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Test\TestCore;

class StateTest extends TestCore
{
    private array $currencyMapBackup = [];
    private array $languageMapBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        // 允许表是进程袋：全套件里恰好被别的用例种过，单独跑就是空的。
        // 本文件自己种、自己还原，才能不依赖执行顺序。
        $this->currencyMapBackup = (array)(new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))->getValue();
        $this->languageMapBackup = (array)(new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))->getValue();
        $currencyMap = $this->currencyMapBackup;
        $languageMap = $this->languageMapBackup;
        foreach (['none', 'id:0', 'website:0', 'global'] as $scope) {
            $currencyMap[$scope] = ['CNY' => true];
            $languageMap[$scope] = ['zh_hans_cn' => true];
        }
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))->setValue(null, $currencyMap);
        (new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))->setValue(null, $languageMap);
        State::resetLangLocalCache();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))->setValue(null, $this->currencyMapBackup);
        (new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))->setValue(null, $this->languageMapBackup);
        State::resetLangLocalCache();
        parent::tearDown();
    }

    public function testGetStateCode()
    {
        /**@var $ob State */
        $ob = ObjectManager::getInstance(State::class);
        self::assertIsObject($ob);
    }

    public function testLangAndCurrencyPreferUrlSegmentsOverDefaultContext(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/CNY/zh_Hans_CN/catalog/category/home',
                'HTTP_HOST' => 'example.test',
            ]);

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testIsAllowedLanguageCodeRejectsNonLocaleSegments(): void
    {
        self::assertFalse(State::isAllowedLanguageCode('api'));
        self::assertFalse(State::isAllowedLanguageCode('catalog'));
        self::assertFalse(State::isAllowedLanguageCode('CNY'));
    }

    public function testCurrencySkipsRestApiPathSegmentBeforeRealCurrencyCode(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/product/demo',
                'WELINE_ORIGIN_REQUEST_URI' => '/api/CNY/zh_Hans_CN/catalog/product/demo',
                'HTTP_HOST' => 'example.test',
            ]);

            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testLangAndCurrencyPreferOriginUriWhenRouterUriIsStripped(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/category/home/furniture/sofas',
                'WELINE_ORIGIN_REQUEST_URI' => '/CNY/zh_Hans_CN/catalog/category/home/furniture/sofas',
                'HTTP_HOST' => 'example.test',
            ]);

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testResolveLocalizationSkipsEmptyAndBusinessOnlyPaths(): void
    {
        $empty = State::resolveLocalizationFromPathSegments([]);
        self::assertSame('', $empty['currency']);
        self::assertSame('', $empty['language']);

        $business = State::resolveLocalizationFromPathSegments(['catalog']);
        self::assertSame('', $business['currency']);
        self::assertSame('', $business['language']);
    }

    public function testResolveLocalizationFollowsAreaCurrencyLanguageOrder(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/',
                'HTTP_HOST' => 'example.test',
            ]);

            $plain = State::resolveLocalizationFromPathSegments(['CNY', 'zh_Hans_CN']);
            self::assertSame('CNY', $plain['currency']);
            self::assertSame('zh_Hans_CN', $plain['language']);

            $withArea = State::resolveLocalizationFromPathSegments(['api', 'CNY', 'zh_Hans_CN']);
            self::assertSame('CNY', $withArea['currency']);
            self::assertSame('zh_Hans_CN', $withArea['language']);
        } finally {
            State::resetRequestPathLocalizationCache();
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }
}
