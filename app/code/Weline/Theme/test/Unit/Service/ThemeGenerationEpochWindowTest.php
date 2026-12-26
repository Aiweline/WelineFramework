<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Service\ThemePublishedVersionRuntimeResolver;
use Weline\Theme\Service\ThemeScopeGenerationCode;
use Weline\Theme\Service\ThemeScopeVersionService;

\defined('BP') || \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);

/**
 * Regression: FPC html-disk / CDN pages baked under epoch 144 (e.g. assist-warm host epoch
 * ahead of target's current epoch 142) must not be rejected with 409 deploy_reload_required
 * when their Scope-published version row is inside the sealed-version tolerance window.
 */
final class ThemeGenerationEpochWindowTest extends TestCase
{
    public function testVersionBaseCodeStripsOnlyTrailingTuEpoch(): void
    {
        self::assertSame(
            't2.frontend.normal.f361f407d069.v13',
            ThemePublishedVersionRuntimeResolver::versionBaseCode('t2.frontend.normal.f361f407d069.v13.e144'),
        );
        self::assertSame(
            't2.frontend.normal.f361f407d069.v13',
            ThemePublishedVersionRuntimeResolver::versionBaseCode('  t2.frontend.normal.f361f407d069.v13  '),
        );
    }

    public function testAcceptableWindowMatchesBaseVersionAcrossEpochSkew(): void
    {
        $scope = 'www_fcdcmotor_com.__store__.__channel__';
        $v13 = $this->makeVersion(83, 2, $scope, 13);
        $v12 = $this->makeVersion(81, 2, $scope, 12);
        $v11 = $this->makeVersion(79, 2, $scope, 11);

        $fakeService = new class($v13, [$v13, $v12, $v11]) {
            public function __construct(private ThemeScopeVersion $published, private array $recent)
            {
            }
            public function getPublished(...$args): ?ThemeScopeVersion
            {
                return $this->published;
            }
            public function listRecentSealedVersions(...$args): array
            {
                return $this->recent;
            }
        };
        $previous = ObjectManager::_getInstance(ThemeScopeVersionService::class);
        ObjectManager::setInstance(ThemeScopeVersionService::class, $fakeService);
        try {
            $resolver = (new \ReflectionClass(ThemePublishedVersionRuntimeResolver::class))
                ->newInstanceWithoutConstructor();
            $baseV13 = ThemeScopeGenerationCode::fromVersion($v13);
            $baseV12 = ThemeScopeGenerationCode::fromVersion($v12);

            // Ahead-of-server epoch (assist warm pushed e144 HTML to host at e142).
            self::assertTrue($resolver->isAcceptableStorefrontGenerationId($baseV13 . '.e144'));
            // Previous epoch after a normal theme:update epoch bump (e141 -> e142).
            self::assertTrue($resolver->isAcceptableStorefrontGenerationId($baseV12 . '.e141'));
            // Base-only stamp remains acceptable.
            self::assertTrue($resolver->isAcceptableStorefrontGenerationId($baseV13));
            // Malformed or non-conforming strings are still refused.
            self::assertFalse($resolver->isAcceptableStorefrontGenerationId('not-a-generation.e144'));
        } finally {
            if ($previous === null) {
                ObjectManager::removeInstance(ThemeScopeVersionService::class);
            } else {
                ObjectManager::setInstance(ThemeScopeVersionService::class, $previous);
            }
        }
    }

    public function testPublishedCodeFallbackAndCollectListUseBaseCodeWithoutCurrentEpochSuffix(): void
    {
        $source = file_get_contents(
            \dirname(__DIR__, 3) . '/Service/ThemePublishedVersionRuntimeResolver.php'
        );
        self::assertIsString($source);
        // isPublishedStorefrontGenerationCode and recent-window loop must not append current epoch before compare.
        $fallbackPos = strpos($source, 'private function isPublishedStorefrontGenerationCode');
        self::assertNotFalse($fallbackPos);
        $fallbackBody = substr($source, $fallbackPos, 2800);
        self::assertStringNotContainsString("'.e' . \$epoch", $fallbackBody);

        // Client scope-bootstrap comparison normalizes epoch on both sides.
        $apiJs = file_get_contents(
            \BP . 'app/code/Weline/Frontend/view/statics/js/weline-api.js'
        );
        self::assertIsString($apiJs);
        self::assertStringContainsString('const stripTuEpoch = (id)', $apiJs);
    }

    private function makeVersion(int $id, int $themeId, string $scope, int $number): ThemeScopeVersion
    {
        $model = (new \ReflectionClass(ThemeScopeVersion::class))->newInstanceWithoutConstructor();
        $model->setData([
            'version_id' => $id,
            'theme_id' => $themeId,
            'area' => 'frontend',
            'store_mode' => 'normal',
            'scope' => $scope,
            'version_number' => $number,
            'lifecycle' => ThemeScopeVersion::LIFECYCLE_SEALED,
        ]);
        return $model;
    }
}
