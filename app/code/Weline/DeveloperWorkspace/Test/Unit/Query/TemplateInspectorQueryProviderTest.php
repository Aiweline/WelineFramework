<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Test\Unit\Query;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query\TemplateInspectorQueryProvider;
use Weline\DeveloperWorkspace\Service\TemplateInspectorSession;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Runtime\DeveloperAccessPolicy;

final class TemplateInspectorQueryProviderTest extends TestCase
{
    public function testDeniesBothOperationsWithoutPanelAccess(): void
    {
        $registry = (string)\tempnam(\sys_get_temp_dir(), 'weline-template-inspector-');
        \file_put_contents($registry, '<?php return ' . \var_export([
            'format' => 1,
            'order' => [],
            'modules' => [],
        ], true) . ';');
        $session = $this->createMock(TemplateInspectorSession::class);
        $session->expects(self::never())->method('start');
        $session->expects(self::never())->method('stop');

        try {
            $provider = new TemplateInspectorQueryProvider(
                new DeveloperAccessPolicy(new ServiceProviderRegistry($registry)),
                $session
            );
            self::assertFalse($provider->execute('start')['success']);
            self::assertFalse($provider->execute('stop')['success']);
        } finally {
            \unlink($registry);
        }
    }
}
