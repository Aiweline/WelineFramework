<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\SchedulerSystem;

/**
 * HTTP GET that yields the WLS request Fiber while curl is in flight.
 * CLI/FPM without a request Fiber may block in curl_multi_select.
 */
final class FpcWarmCooperativeHttp
{
    /**
     * @param list<string> $headers
     * @return array{body:string,status:int,error:string}
     */
    public static function get(string $url, array $headers, int $timeoutSec, int $connectTimeoutSec): array
    {
        if (!\function_exists('curl_init') || !\function_exists('curl_multi_init')) {
            return ['body' => '', 'status' => 0, 'error' => 'curl_unavailable'];
        }
        $ch = \curl_init($url);
        if ($ch === false) {
            return ['body' => '', 'status' => 0, 'error' => 'curl_init_failed'];
        }
        $mh = \curl_multi_init();
        if ($mh === false) {
            \curl_close($ch);

            return ['body' => '', 'status' => 0, 'error' => 'curl_multi_init_failed'];
        }
        \curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_TIMEOUT => $timeoutSec,
            \CURLOPT_CONNECTTIMEOUT => $connectTimeoutSec,
            \CURLOPT_NOSIGNAL => true,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        \curl_multi_add_handle($mh, $ch);

        $deadline = \microtime(true) + \max(1, $timeoutSec);
        $running = 0;
        $status = \CURLM_OK;
        do {
            $status = \curl_multi_exec($mh, $running);
            if ($running > 0) {
                if (\microtime(true) >= $deadline) {
                    break;
                }
                if (Runtime::isPersistent() && \Fiber::getCurrent() instanceof \Fiber) {
                    SchedulerSystem::usleep(20_000);
                } else {
                    \curl_multi_select($mh, 0.2);
                }
            }
        } while ($running > 0 && $status === \CURLM_OK);

        $stillRunning = $running > 0;
        $body = (string)\curl_multi_getcontent($ch);
        $httpStatus = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
        $err = (string)\curl_error($ch);
        \curl_multi_remove_handle($mh, $ch);
        \curl_multi_close($mh);
        \curl_close($ch);

        if ($stillRunning && $err === '') {
            $err = 'timeout';
        }
        if ($body === '' && $err === '' && \microtime(true) >= $deadline) {
            $err = 'timeout';
        }

        return ['body' => $body, 'status' => $httpStatus, 'error' => $err];
    }
}
