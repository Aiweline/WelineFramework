<?php
declare(strict_types=1);

namespace Weline\Ai\Test\Unit\Service\Provider;

use PHPUnit\Framework\TestCase;
use Weline\Ai\Service\Provider\UserCustomModelService;

/**
 * 聊天界面自定义模型的入参校验与供应商代码映射（纯单测，无 DB）
 *
 * 校验失败必须发生在任何数据库访问之前：仓库跑法
 * php bin/w phpunit:run --phpunit --name=UserCustomModelServiceTest
 */
class UserCustomModelServiceTest extends TestCase
{
    private function service(): UserCustomModelService
    {
        return new UserCustomModelService();
    }

    public function testVendorCodeIsStablePerEndpoint(): void
    {
        $a = UserCustomModelService::vendorCodeFor('https://api.example.com/v1');
        $b = UserCustomModelService::vendorCodeFor('https://API.example.com/v1/');
        $c = UserCustomModelService::vendorCodeFor('https://other.example.com/v1');

        $this->assertSame($a, $b, '同一端点（大小写/尾斜杠差异）必须映射到同一供应商');
        $this->assertNotSame($a, $c, '不同端点必须分开');
        $this->assertStringStartsWith(UserCustomModelService::VENDOR_CODE_PREFIX, $a);
        $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $a);
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->upsert('', 'gpt-4o-mini', 'https://api.example.com/v1', 'sk-x');
    }

    public function testRejectsInvalidModelCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->upsert('My model', 'bad code with spaces', 'https://api.example.com/v1', 'sk-x');
    }

    public function testRejectsModelCodeStartingWithPunctuation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->upsert('My model', '-gpt', 'https://api.example.com/v1', 'sk-x');
    }

    public function testRejectsNonHttpBaseUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->upsert('My model', 'gpt-4o-mini', 'ftp://api.example.com/v1', 'sk-x');
    }

    public function testRejectsEmptyBaseUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->upsert('My model', 'gpt-4o-mini', '', 'sk-x');
    }
}
