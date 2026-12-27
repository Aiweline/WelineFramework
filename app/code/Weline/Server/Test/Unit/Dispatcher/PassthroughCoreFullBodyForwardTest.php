<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Dispatcher;

use PHPUnit\Framework\TestCase;
use Weline\Server\Dispatcher\PassthroughCore;

final class PassthroughCoreFullBodyForwardTest extends TestCase
{
    public function testDispatcherForwardsFullContentLengthBodyWhenClientReadsSlowly(): void
    {
        $workerServer = \socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertInstanceOf(\Socket::class, $workerServer);
        \socket_set_option($workerServer, SOL_SOCKET, SO_REUSEADDR, 1);
        self::assertTrue(\socket_bind($workerServer, '127.0.0.1', 0));
        self::assertTrue(\socket_listen($workerServer, 8));
        \socket_set_nonblock($workerServer);
        $workerPort = 0;
        $workerHost = '';
        self::assertTrue(\socket_getsockname($workerServer, $workerHost, $workerPort));
        self::assertGreaterThan(0, $workerPort);

        $clientServer = \socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertInstanceOf(\Socket::class, $clientServer);
        \socket_set_option($clientServer, SOL_SOCKET, SO_REUSEADDR, 1);
        self::assertTrue(\socket_bind($clientServer, '127.0.0.1', 0));
        self::assertTrue(\socket_listen($clientServer, 8));
        $clientPort = 0;
        $clientHost = '';
        self::assertTrue(\socket_getsockname($clientServer, $clientHost, $clientPort));

        $client = \socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertInstanceOf(\Socket::class, $client);
        self::assertTrue(\socket_connect($client, '127.0.0.1', $clientPort));
        $acceptedClient = \socket_accept($clientServer);
        self::assertInstanceOf(\Socket::class, $acceptedClient);
        \socket_set_nonblock($acceptedClient);
        \socket_set_nonblock($client);

        $core = new PassthroughCore('127.0.0.1', $workerPort, 1);
        $core->setWorkerPortsFromMasterReady([$workerPort]);
        self::assertTrue($core->handleNewConnection($acceptedClient, '127.0.0.1'));

        $body = \str_repeat('ABCDEFGH', 20000); // 160000 bytes
        $response = "HTTP/1.1 200 OK\r\nContent-Length: " . \strlen($body)
            . "\r\nConnection: close\r\n\r\n" . $body;
        $request = "GET / HTTP/1.1\r\nHost: example.test\r\nConnection: close\r\n\r\n";
        self::assertSame(\strlen($request), \socket_write($client, $request));

        $workerConn = null;
        $workerWrote = 0;
        $received = '';
        $deadline = \microtime(true) + 3.0;
        $clientReadEnabled = false;
        while (\microtime(true) < $deadline) {
            if ($workerConn === null) {
                $acceptedWorker = @\socket_accept($workerServer);
                if ($acceptedWorker instanceof \Socket) {
                    $workerConn = $acceptedWorker;
                    \socket_set_nonblock($workerConn);
                }
            }

            $core->forwardToWorker($acceptedClient);
            if ($workerConn instanceof \Socket) {
                $req = '';
                while (true) {
                    $chunk = @\socket_read($workerConn, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $req .= $chunk;
                    if (\str_contains($req, "\r\n\r\n")) {
                        break;
                    }
                }
                if ($workerWrote < \strlen($response)) {
                    $slice = \substr($response, $workerWrote, 65536);
                    $written = @\socket_write($workerConn, $slice);
                    if (\is_int($written) && $written > 0) {
                        $workerWrote += $written;
                    }
                    if ($workerWrote >= \strlen($response)) {
                        \socket_shutdown($workerConn, 1);
                        $clientReadEnabled = true;
                    }
                }
            }

            $core->forwardToClient($acceptedClient);
            if ($clientReadEnabled && $core->hasBufferedData($acceptedClient)) {
                $core->flushClientBuffer($acceptedClient);
            }

            if ($clientReadEnabled) {
                $chunk = @\socket_read($client, 8192);
                if (\is_string($chunk) && $chunk !== '') {
                    $received .= $chunk;
                }
            }

            $headerEnd = \strpos($received, "\r\n\r\n");
            if ($headerEnd !== false) {
                $gotBody = \substr($received, $headerEnd + 4);
                if (\strlen($gotBody) >= \strlen($body)) {
                    break;
                }
            }
        }

        $headerEnd = \strpos($received, "\r\n\r\n");
        self::assertNotFalse($headerEnd, 'response headers missing');
        $gotBody = \substr($received, $headerEnd + 4);
        self::assertSame(\strlen($body), \strlen($gotBody), 'dispatcher dropped response bytes');
        self::assertSame($body, $gotBody);

        $core->closeConnection($acceptedClient);
        \socket_close($client);
        \socket_close($acceptedClient);
        if ($workerConn instanceof \Socket) {
            \socket_close($workerConn);
        }
        \socket_close($clientServer);
        \socket_close($workerServer);
    }
}
