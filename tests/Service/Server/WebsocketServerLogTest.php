<?php

namespace ControleOnline\WebsocketServer\Tests\Service\Server;

use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\Server\WebsocketMessage;
use ControleOnline\Service\Server\WebsocketServer;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use React\Socket\ConnectionInterface;

final class WebsocketServerLogTest extends TestCase
{
    public function testIdentifyAndDisconnectLogOneLineEachWithTheConnectedCount(): void
    {
        $logger = new class extends AbstractLogger {
            public array $lines = [];
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
        $loggerService = $this->createStub(LoggerService::class);
        $loggerService->method('getLogger')->willReturn($logger);
        $server = new WebsocketServer(
            $this->createStub(WebsocketMessage::class),
            $this->createStub(WebsocketClient::class),
            $this->createStub(IntegrationService::class),
            $loggerService,
        );
        $connection = $this->createStub(ConnectionInterface::class);
        (new \ReflectionProperty(WebsocketServer::class, 'clients'))->setValue(null, []);
        (new \ReflectionProperty(WebsocketServer::class, 'pending'))->setValue(null, [spl_object_id($connection) => $connection]);

        $payload = json_encode(['command' => 'identify', 'device' => "dev-1\n2", 'domain' => 'shop.example']);
        $mask = 'abcd';
        $frame = chr(0x81) . chr(0x80 | strlen($payload)) . $mask;
        for ($i = 0; $i < strlen($payload); $i++) {
            $frame .= $payload[$i] ^ $mask[$i % 4];
        }
        (new \ReflectionMethod($server, 'processData'))->invoke($server, $connection, $frame);
        $cleanup = new \ReflectionMethod($server, 'cleanupConnection');
        $cleanup->invoke($server, $connection);
        $cleanup->invoke($server, $connection);

        self::assertSame([
            'WebSocket identify: {"device":"dev-1\n2","domain":"shop.example","connected":1}',
            'WebSocket disconnect: {"device":"dev-1\n2","domain":"shop.example","connected":0}',
        ], $logger->lines);
    }
}
