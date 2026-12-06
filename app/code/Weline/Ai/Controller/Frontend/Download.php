<?php
declare(strict_types=1);

namespace Weline\Ai\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Http\DownloadException;
use Weline\Framework\Http\Response;

/**
 * AI Agent 桌面 APP 下载页：/ai/frontend/download
 *
 * 读取 pub/downloads/agent-app/latest.json（由 ai:app:build 生成），
 * 展示 macOS / Windows / Linux 三端安装包与版本信息；未构建的平台不展示。
 */
class Download extends FrontendController
{
    public function index(): Response
    {
        $manifestFile = BP . 'pub/downloads/agent-app/latest.json';
        $manifest = is_file($manifestFile) ? json_decode((string)file_get_contents($manifestFile), true) : null;
        if (!is_array($manifest)) {
            $manifest = ['version' => '', 'released_at' => '', 'notes' => '', 'downloads' => []];
        }

        $labels = ['mac' => 'macOS', 'win' => 'Windows', 'linux' => 'Linux'];
        $platforms = [];
        foreach ($labels as $key => $label) {
            $d = $manifest['downloads'][$key] ?? null;
            if (!is_array($d) || empty($d['file'])) {
                continue;
            }
            $platforms[$key] = [
                'label' => $label,
                'file' => (string)$d['file'],
                'url' => (string)($d['url'] ?? 'downloads/agent-app/' . $d['file']),
                'size' => (int)($d['size'] ?? 0),
                'sha256' => (string)($d['sha256'] ?? ''),
                'arch' => (string)($d['arch'] ?? ''),
            ];
        }

        $scheme = $this->request->isSecure() ? 'https' : 'http';
        $host = (string)($this->request->getServer('HTTP_HOST') ?: $this->request->getServer('SERVER_NAME') ?: 'localhost');
        $baseUrl = $scheme . '://' . $host . '/';

        \ob_start();
        include BP . 'app/code/Weline/Ai/view/templates/frontend/Download/index.phtml';

        $response = Response::text((string)\ob_get_clean(), 200, 'text/html; charset=utf-8');
        $response->setHeader('Cache-Control', 'no-store, max-age=0');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * GET /ai/frontend/download/file?f=<name>
     *
     * 走 DownloadException 流式下载。pub/ 静态大文件（>200MB）在 WLS 静态
     * 快路径下整文件 GET 会被 Worker 断连（Range 请求正常），必须走 PHP 流。
     * 仅放行 latest.json 清单内登记的文件名。
     */
    public function getFile(): never
    {
        $name = basename((string)$this->request->getGet('f', ''));
        $manifestFile = BP . 'pub/downloads/agent-app/latest.json';
        $manifest = is_file($manifestFile) ? json_decode((string)file_get_contents($manifestFile), true) : null;
        $allowed = [];
        foreach ((array)($manifest['downloads'] ?? []) as $d) {
            if (is_array($d) && !empty($d['file'])) {
                $allowed[basename((string)$d['file'])] = true;
            }
        }
        $path = BP . 'pub/downloads/agent-app/' . $name;
        if ($name === '' || !isset($allowed[$name]) || !is_file($path)) {
            throw new \RuntimeException((string)__('安装包不存在'), 404);
        }
        throw new DownloadException($path, $name, false);
    }
}
