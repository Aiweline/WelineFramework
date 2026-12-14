<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\System\File\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\System\File\Scanner as FileScanner;

class ScannerTest extends TestCase
{
    public function testScanModules()
    {
        $scanner = new Scanner();
        $vendors = $scanner->scanAllAppVendors();
        $this->assertIsArray($vendors);
        $this->assertContains('Weline', $vendors, 'app/code 供应商列表应包含 Weline');

        // 模块扫描的现行契约：按 register.php 汇总活动模块（生产调用同路径）。
        $fileScanner = new FileScanner();
        $modules = $fileScanner->scanVendorModulesWithFiles('register.php');
        $this->assertIsArray($modules);
        $this->assertNotEmpty($modules);
        $this->assertArrayHasKey('Weline_Framework', $modules);
    }
}
