<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\MaterialService;
use Weline\Agent\Service\ProjectWorkspaceService;

final class MaterialServiceTest extends TestCase
{
    public function testOrganizationMaterialIsReadonlyForProjectContext(): void
    {
        $this->assertTrue(MaterialService::canWriteScope(0, 'org', 0));
        $this->assertFalse(MaterialService::canWriteScope(0, 'project', 3));
        $this->assertFalse(MaterialService::canDeleteScope(0, 'project', 3));
    }

    public function testProjectMaterialWritableOnlyByOwningProject(): void
    {
        $this->assertTrue(MaterialService::canWriteScope(3, 'project', 3));
        $this->assertTrue(MaterialService::canDeleteScope(3, 'project', 3));
        $this->assertFalse(MaterialService::canWriteScope(3, 'project', 4));
        $this->assertFalse(MaterialService::canWriteScope(3, 'org', 0));
    }

    public function testParseMaterialMentionsAcceptsKeysAndChineseColon(): void
    {
        $text = '先看 @资料:hanfu_ops_sop，再参考@资料：seo-gap-20261126。';
        $this->assertSame(['hanfu_ops_sop', 'seo-gap-20261126'], MaterialService::parseMentionKeys($text));
    }

    public function testRenderReferenceStatesLocationAndReadonly(): void
    {
        $block = MaterialService::renderReferenceBlock([
            'material_id' => 9,
            'material_key' => 'hanfu_ops_sop',
            'title' => '长安汉服运营SOP',
            'type' => 'file',
            'path' => '/tmp/hanfu/sop.md',
            'url' => '',
            'content' => "第一行\n第二行",
        ]);
        $this->assertStringContainsString('【资料·长安汉服运营SOP】', $block);
        $this->assertStringContainsString('material_key=hanfu_ops_sop', $block);
        $this->assertStringContainsString('位置=/tmp/hanfu/sop.md', $block);
        $this->assertStringContainsString('只读——禁止修改', $block);
        $this->assertStringContainsString('第一行', $block);
    }

    public function testExternalReadWhitelistAllowsReadButWriteStillDeniedByAction(): void
    {
        $root = sys_get_temp_dir() . '/mat_root_' . bin2hex(random_bytes(3));
        $outside = sys_get_temp_dir() . '/mat_out_' . bin2hex(random_bytes(3));
        mkdir($root, 0755, true);
        mkdir($outside, 0755, true);
        $file = $outside . '/sop.md';
        file_put_contents($file, 'sop');

        $this->assertNull(ProjectWorkspaceService::resolvePath($root, $file, true));
        $this->assertTrue(ProjectWorkspaceService::isPathAllowedForRead($file, [$outside, $file]));
        $this->assertFalse(ProjectWorkspaceService::isWriteActionAllowedByMaterialWhitelist('write'));
        $this->assertTrue(ProjectWorkspaceService::isWriteActionAllowedByMaterialWhitelist('read'));

        unlink($file);
        rmdir($outside);
        rmdir($root);
    }
}
