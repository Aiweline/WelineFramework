<?php

declare(strict_types=1);

namespace Weline\Websites\Test\Unit\Controller\Admin;

use Weline\Framework\App\Env;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Test\TestCore;
use Weline\Websites\Controller\Admin\Website;
use Weline\Websites\Model\Website as WebsiteModel;

class WebsiteTest extends TestCore
{
    private ?Website $controller = null;
    private ?WebsiteModel $websiteModel = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareBackendRequest();
        $this->controller = ObjectManager::getInstance(Website::class);
        $this->websiteModel = ObjectManager::getInstance(WebsiteModel::class);
    }

    protected function tearDown(): void
    {
        $this->controller = null;
        $this->websiteModel = null;
        parent::tearDown();
    }

    public function testControllerClassExists(): void
    {
        $this->assertTrue(class_exists(Website::class));
    }

    public function testControllerHasAddMethod(): void
    {
        $reflection = new \ReflectionClass(Website::class);
        $this->assertTrue($reflection->hasMethod('add'));
    }

    public function testAddReturnsFormOnGetRequest(): void
    {
        $request = ObjectManager::getInstance(Request::class);
        $request->setMethod('GET');
        $request->setData('router/class/method', 'add');

        $bufferLevel = ob_get_level();
        ob_start();
        try {
            $result = $this->controller->add();
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
        }

        $this->assertIsString($result);
    }

    public function testAddClearsWebsiteId(): void
    {
        $reflection = new \ReflectionClass(Website::class);
        $sourceCode = file_get_contents($reflection->getFileName());

        $this->assertStringContainsString("unset(\$data['website_id'])", $sourceCode);
    }

    public function testAddErrorRedirectsToHomepage(): void
    {
        $reflection = new \ReflectionClass(Website::class);
        $sourceCode = file_get_contents($reflection->getFileName());

        $this->assertStringContainsString("'url' => '/'", $sourceCode);
        $this->assertStringContainsString("'reload' => '0'", $sourceCode);
    }

    public function testAddSuccessRedirectsToSuccessPage(): void
    {
        $reflection = new \ReflectionClass(Website::class);
        $sourceCode = file_get_contents($reflection->getFileName());

        $this->assertStringContainsString('component/backend/offcanvas/getSuccess', $sourceCode);
    }

    public function testWebsiteSaveRedirectsUseBackendOffcanvasResultPages(): void
    {
        $reflection = new \ReflectionClass(Website::class);
        $sourceCode = file_get_contents($reflection->getFileName());

        $this->assertStringContainsString('component/backend/offcanvas/getSuccess', $sourceCode);
        $this->assertStringContainsString('component/backend/offcanvas/getError', $sourceCode);
        $this->assertStringNotContainsString('/component/offcanvas/success', $sourceCode);
        $this->assertStringNotContainsString('/component/offcanvas/error', $sourceCode);
    }

    public function testWebsiteDeleteCatchRethrowsResponseTerminateException(): void
    {
        // 删除成功后运行时会以 ResponseTerminateException 收口；Throwable catch 不得把它改写成删除失败 JSON。
        $methodCode = $this->getMethodSource(Website::class, 'deleteDelete');
        $terminateCatch = strpos($methodCode, 'catch (ResponseTerminateException');
        $throwableCatch = strpos($methodCode, 'catch (\\Throwable');
        $this->assertNotFalse($terminateCatch, 'deleteDelete must catch ResponseTerminateException');
        $this->assertNotFalse($throwableCatch, 'deleteDelete must catch Throwable for mutation errors');
        $this->assertLessThan(
            $throwableCatch,
            $terminateCatch,
            'deleteDelete must rethrow ResponseTerminateException before the Throwable catch',
        );
    }

    public function testWebsiteSaveCatchRethrowsResponseTerminateException(): void
    {
        // add/edit 的 try 内只做数据变更，错误页走 catch；成功页 finishWebsiteMutation 必须在
        // Throwable catch 之外执行，redirect 抛出的 ResponseTerminateException 才不会被吞掉。
        foreach (['add', 'edit'] as $method) {
            $methodCode = $this->getMethodSource(Website::class, $method);
            $catchStart = strpos($methodCode, 'catch (\\Throwable');
            $this->assertNotFalse($catchStart, $method . ' must catch Throwable for mutation errors');

            $catchEnd = $this->findCatchBlockEnd($methodCode, $catchStart);
            $successCallPos = strrpos($methodCode, '$this->finishWebsiteMutation(');
            $this->assertNotFalse($successCallPos, $method . ' must finish the mutation through finishWebsiteMutation()');
            $this->assertGreaterThan(
                $catchEnd,
                $successCallPos,
                $method . ' must redirect to offcanvas success outside the Throwable catch block',
            );

            $successCall = substr($methodCode, $successCallPos, 300);
            $this->assertMatchesRegularExpression(
                '/false,\s*\n\s*\);/',
                $successCall,
                $method . ' must pass isError=false on the success finish call',
            );
            $this->assertStringNotContainsString('component/backend/offcanvas/getSuccess', $methodCode);
        }

        $finishCode = $this->getMethodSource(Website::class, 'finishWebsiteMutation');
        $this->assertStringContainsString('component/backend/offcanvas/getSuccess', $finishCode);
        $this->assertStringNotContainsString('catch (\\Throwable', $finishCode);
    }

    private function findCatchBlockEnd(string $source, int $catchStart): int
    {
        $braceStart = strpos($source, '{', $catchStart);
        $this->assertNotFalse($braceStart, 'catch block must open a brace');

        $depth = 0;
        for ($i = $braceStart, $length = strlen($source); $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
                continue;
            }
            if ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        $this->fail('catch block must close its brace');
    }

    public function testAddRejectsNonPositivePersistedWebsiteId(): void
    {
        $addCode = $this->getMethodSource(Website::class, 'add');

        $this->assertStringContainsString('$websiteId = (int)$this->website->getId()', $addCode);
        $this->assertStringContainsString(
            '$websiteId <= \Weline\Websites\Model\Website::ID_DEFAULT',
            $addCode,
        );
        $this->assertStringContainsString('网站保存失败，未能获取网站ID', $addCode);
        $this->assertStringNotContainsString('empty($websiteId)', $addCode);
    }

    public function testAddDoesNotCheckWebsiteIdExists(): void
    {
        $reflection = new \ReflectionClass(Website::class);
        $sourceCode = file_get_contents($reflection->getFileName());
        $addMethodStart = strpos($sourceCode, 'public function add()');
        $addMethodEnd = strpos($sourceCode, 'public function edit()', $addMethodStart);
        $addMethodCode = substr($sourceCode, $addMethodStart, $addMethodEnd - $addMethodStart);

        $this->assertStringNotContainsString('getWebsiteId()', $addMethodCode);
    }

    public function testTemplateVariablesHaveDefaults(): void
    {
        $templatePath = BP . 'app/code/Weline/Component/view/blocks/off-canvas.phtml';
        $this->assertFileExists($templatePath);

        $templateContent = file_get_contents($templatePath);

        $this->assertStringContainsString("\$target_button_text ?? ''", $templateContent);
        $this->assertStringContainsString("\$submit_button_text ?? '保存'", $templateContent);
        $this->assertStringContainsString("\$flush_button_text ?? '刷新'", $templateContent);
        $this->assertStringContainsString("\$close_button_text ?? __('关闭')", $templateContent);
        $this->assertStringContainsString("\$drawerTitle !== '' ? \$drawerTitle : __('抽屉内容')", $templateContent);
    }

    public function testOffCanvasBlockSetsDefaultValues(): void
    {
        $reflection = new \ReflectionClass(\Weline\Component\Block\OffCanvas::class);

        $this->assertTrue($reflection->hasConstant('DEFAULT_DATA'));

        $defaultData = $reflection->getConstant('DEFAULT_DATA');
        $this->assertIsArray($defaultData);
        $this->assertArrayHasKey('target-button-text', $defaultData);
        $this->assertArrayHasKey('submit-button-text', $defaultData);
        $this->assertArrayHasKey('title', $defaultData);
    }

    public function testSearchAjaxUsesFrameworkJsonWithoutTerminatingWorker(): void
    {
        $searchAjaxCode = $this->getMethodSource(Website::class, 'searchAjax');

        $this->assertStringContainsString('return $this->fetchJson($payload)', $searchAjaxCode);
        $this->assertStringContainsString("template('Weline_Websites::templates/Admin/Website/datatable.phtml')", $searchAjaxCode);
        $this->assertStringNotContainsString('exit;', $searchAjaxCode);
        $this->assertStringNotContainsString('echo json_encode', $searchAjaxCode);
        $this->assertStringNotContainsString('header(', $searchAjaxCode);
    }

    public function testWebsiteSearchBuildsOrConditionAcrossFields(): void
    {
        $method = new \ReflectionMethod(Website::class, 'applyWebsiteSearch');
        $method->setAccessible(true);

        $websiteModel = ObjectManager::getInstance(WebsiteModel::class, [], false);
        $method->invoke($this->controller, $websiteModel, 'OpsFlow');
        $websiteModel->select();

        $sql = $websiteModel->getQuery()->getSql(false);
        $this->assertMatchesRegularExpression('/name.*LIKE.*OR.*code.*LIKE.*OR.*url.*LIKE/s', $sql);
    }

    public function testSearchUsesNormalGetAndResetsToFirstPage(): void
    {
        $templatePath = BP . 'app/code/Weline/Websites/view/templates/Admin/Website/index.phtml';
        $this->assertFileExists($templatePath);

        $templateContent = file_get_contents($templatePath);

        $this->assertStringContainsString('method="get"', $templateContent);
        $this->assertStringContainsString('data-testid="website-admin-filter-form"', $templateContent);
        $this->assertStringContainsString("name=\"search\"", $templateContent);
        $this->assertStringContainsString('*/admin/website/index', $templateContent);
        // 搜索走普通 GET 提交且不携带 page 参数 → 总是回到第一页。
        $this->assertStringNotContainsString('name="page"', $templateContent);
        $this->assertStringNotContainsString('window.location.assign', $templateContent);
        $this->assertStringNotContainsString('fetch(ajaxUrl', $templateContent);
        $this->assertStringNotContainsString('X-Requested-With', $templateContent);
        $this->assertStringNotContainsString('XMLHttpRequest', $templateContent);
        $this->assertStringNotContainsString('$.ajax', $templateContent);
    }

    private function getMethodSource(string $className, string $methodName): string
    {
        $method = new \ReflectionMethod($className, $methodName);
        $fileName = $method->getFileName();
        $this->assertIsString($fileName);

        $lines = file($fileName);
        $this->assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
    }

    private function prepareBackendRequest(): void
    {
        $backendKey = trim((string)(Env::getAreaRoutePrefix('backend') ?? ''), '/');
        self::assertNotSame('', $backendKey);
        $requestPath = '/' . $backendKey . '/websites/admin/website/add';
        self::initRequest($requestPath);
        WelineEnv::set('request.uri', $requestPath, 'WebsiteTest backend request');
        WelineEnv::set('origin_request_uri', $requestPath, 'WebsiteTest backend request');
        WelineEnv::set('full_request_uri', 'http://localhost' . $requestPath, 'WebsiteTest backend request');
        WelineEnv::set('area', 'backend', 'WebsiteTest backend request');
        WelineEnv::set('is_backend', true, 'WebsiteTest backend request');
        /** @var Request $request */
        $request = ObjectManager::getInstance(Request::class);
        // SERVER values come straight from the request Context; no snapshot to reset.
        $request->setBackend();
        $request->setServer('WELINE_AREA', 'backend');
        $request->setServer('WELINE_IS_BACKEND', '1');
        $request->setServer('REQUEST_URI', $requestPath);
        $request->setServer('WELINE_ORIGIN_REQUEST_URI', $requestPath);
        $request->setServer('WELINE_FULL_REQUEST_URI', 'http://localhost' . $requestPath);
        $request->setMethod('GET');
        $request->setData('router/module', 'Weline_Websites');
        $request->setData('router/module_path', BP . 'app/code/Weline/Websites/');
        $request->setData('router/class/controller_name', 'Admin/Website');
        $request->setData('router/class/method', 'add');
        $request->setData('router/backend_router', 'admin');
    }
}
