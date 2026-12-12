<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\App\Exception;
use Weline\Framework\System\File\Io\File;

/**
 * 配置文件写入（无状态）。
 *
 * 单一职责：打开文件并写入内容；不读 Env 配置。
 */
final class FileWriter
{
    /**
     * @throws Exception
     */
    public function write(string $filename, string $content): bool
    {
        try {
            $file = new File();
            $file->open($filename, $file::mode_w);
            $file->write($content);
            $file->close();
            return true;
        } catch (Exception $exception) {
            if (\defined('DEV') && DEV) {
                throw $exception;
            }
            return false;
        }
    }

    public function open(string $filename, string $content): bool
    {
        try {
            $file = new File();
            $file->open($filename, $file::mode_w);
            $file->write($content);
            $file->close();
            return true;
        } catch (Exception $exception) {
            return false;
        }
    }
}
