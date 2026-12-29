<?php

namespace ControleOnline\Service\Server;

use ControleOnline\Entity\Integration;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\LoggerService;
use ControleOnline\Utils\WebSocketUtils;
use Doctrine\ORM\EntityManagerInterface;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

class WebsocketServer
{
    use WebSocketUtils;

    private static array $clients = [];
    private static array $pending = [];
    /** deviceId => tenant hostname the device belongs to ('' = the server's own tenant) */
    private static array $clientDomains = [];
    /** connId => tenant hostname taken from the handshake Origin */
    private static array $pendingDomains = [];
    /** hostnames that are not a tenant (switch failed), served by the server's own tenant */
    private static array $unknownDomains = [];

    public function __construct(
        private WebsocketMessage $websocketMessage,
        private WebsocketClient $websocketClient,
        private IntegrationService $integrationService,
        private LoggerService $loggerService,
        private ?EntityManagerInterface $entityManager = null,
        private ?DatabaseSwitchService $databaseSwitchService = null,
    ) {
        self::$logger = $loggerService->getLogger('websocket');
    }

    public function init(string $bind, string $port): void
    {
        self::$logger->info("Servidor WebSocket iniciado no processo " . getmypid() . " em {$bind}:{$port}");
        $loop = Loop::get();
        $socket = new SocketServer($bind . ':' . $port, [], $loop);

        $socket->on('connection', function (ConnectionInterface $conn) {
            $handshakeDone = false;
            $buffer = '';
            $connId = spl_object_id($conn);

            self::$logger->info("Nova conexão de " . $conn->getRemoteAddress() . " (connId: {$connId})");

            $conn->on('data', function ($data) use ($conn, &$handshakeDone, &$buffer, $connId) {
                $buffer .= $data;

                if (!$handshakeDone) {
                    if (strpos($buffer, "\r\n\r\n") === false) return;

                    $headers = self::parseHeaders($buffer);
                    $response = self::generateHandshakeResponse($headers);
                    if (!$response) {
                        self::$logger->error("Handshake falhou para connId {$connId}");
                        $conn->close();
                        return;
                    }

                    $conn->write($response);
                    $handshakeDone = true;
                    self::$pending[$connId] = $conn;
                    self::$pendingDomains[$connId] = self::hostFromOrigin($headers['origin'] ?? '');
                    $pos = strpos($buffer, "\r\n\r\n") + 4;
                    $remaining = substr($buffer, $pos);
                    $buffer = '';
                    if ($remaining) $this->processData($conn, $remaining);
                } else {
                    $this->processData($conn, $buffer);
                    $buffer = '';
                }
            });

            $conn->on('close', fn() => $this->cleanupConnection($conn));
            $conn->on('error', fn($e) => $this->cleanupConnection($conn));
        });

        // Ping para manter conexões vivas
        $loop->addPeriodicTimer(20, function () {
            foreach (self::$clients as $deviceId => $client) {
                try {
                    $client->write(self::encodeWebSocketFrame('', 0x9));
                } catch (\Exception $e) {
                    $this->removeClient($client, $deviceId);
                }
            }
        });

        $this->consumeMessages($loop);

        // Like tenant:messenger:consume: leave after a deploy so the central cron starts the new code
        // within a minute (clients reconnect on their own) (api-platform-websocket-server#11).
        $deployStamp = self::deployStamp();
        $loop->addPeriodicTimer(30, function () use ($loop, $deployStamp) {
            if (self::deployStamp() !== $deployStamp) {
                self::$logger->info('Nova versao instalada: servidor WebSocket encerrando para o cron reiniciar.');
                $loop->stop();
            }
        });

        $loop->run();
    }

    private function processData(ConnectionInterface $conn, string $data): void
    {
        $connId = spl_object_id($conn);
        $decoded = self::decodeWebSocketFrame($data);

        if (!$decoded) {
            return;
        }

        $opcode = $decoded['opcode'] ?? null;
        $payload = $decoded['payload'] ?? '';

        if ($opcode === 0x8) {
            $conn->close();
            return;
        }

        if ($opcode === 0x9) {
            $conn->write(self::encodeWebSocketFrame($payload, 0xA));
            return;
        }

        if ($opcode === 0xA) {
            return;
        }

        if (isset(self::$pending[$connId])) {
            if ($opcode !== 0x1) {
                $conn->close();
                return;
            }

            $identifyPayload = json_decode($payload, true);
            if (
                json_last_error() !== JSON_ERROR_NONE ||
                !isset($identifyPayload['command']) ||
                $identifyPayload['command'] !== 'identify'
            ) {
                $conn->close();
                return;
            }

            $deviceId = trim((string) ($identifyPayload['device'] ?? ''));
            if (!$deviceId) {
                $conn->write(self::encodeWebSocketFrame(json_encode([
                    'status' => 'error',
                    'message' => 'Device ID vazio'
                ]), 0x1));
                $conn->close();
                return;
            }

            if (isset(self::$clients[$deviceId]) && self::$clients[$deviceId] !== $conn) {
                $previousConnection = self::$clients[$deviceId];
                unset(self::$clients[$deviceId]);

                try {
                    $previousConnection->close();
                } catch (\Throwable $e) {
                    self::$logger->error("Falha ao substituir conexao anterior de {$deviceId}: " . $e->getMessage());
                }
            }

            self::$clients[$deviceId] = $conn;
            // Each device lives in its tenant database: the identify message may name the tenant hostname,
            // otherwise the browser's Origin does (api-platform-websocket-server#11).
            $domain = self::hostFromOrigin((string) ($identifyPayload['domain'] ?? ''))
                ?: (self::$pendingDomains[$connId] ?? '');
            self::$clientDomains[$deviceId] = $domain;
            unset(self::$pending[$connId], self::$pendingDomains[$connId]);

            $conn->write(self::encodeWebSocketFrame(json_encode([
                'status' => 'identified',
                'device' => $deviceId
            ]), 0x1));
            // Which devices still use this server, before it is retired (api-community#1023).
            $this->logDevice('identify', $deviceId, $domain);
            return;
        }

        if ($opcode !== 0x1) {
            return;
        }

        $this->websocketMessage->sendMessage($conn, self::$clients, $payload);
    }

    private function cleanupConnection(ConnectionInterface $conn): void
    {
        $connId = spl_object_id($conn);
        unset(self::$pending[$connId], self::$pendingDomains[$connId]);

        $deviceId = array_search($conn, self::$clients, true);
        if ($deviceId !== false) $this->forgetDevice((string) $deviceId);
    }

    private function removeClient(ConnectionInterface $client, ?string $deviceId): void
    {
        if ($deviceId && isset(self::$clients[$deviceId])) {
            $this->forgetDevice($deviceId);
        }
    }

    private function forgetDevice(string $deviceId): void
    {
        $domain = (string) (self::$clientDomains[$deviceId] ?? '');
        unset(self::$clients[$deviceId], self::$clientDomains[$deviceId]);
        $this->logDevice('disconnect', $deviceId, $domain);
    }

    private function logDevice(string $event, string $deviceId, string $domain): void
    {
        // json_encode: the device id comes from the client and must not break the line.
        self::$logger->info("WebSocket {$event}: " . json_encode(
            ['device' => $deviceId, 'domain' => $domain, 'connected' => count(self::$clients)],
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }

    private function consumeMessages($loop): void
    {
        $loop->addPeriodicTimer(1, function () {
            try {
                if (!self::$clients) return;
                // The open "Websocket" rows live in each tenant database: poll every tenant that has a
                // connected device, not only the server's own one (api-platform-websocket-server#11).
                $byDomain = [];
                foreach (array_keys(self::$clients) as $deviceId) {
                    $domain = (string) (self::$clientDomains[$deviceId] ?? '');
                    if ($domain !== '' && isset(self::$unknownDomains[$domain])) {
                        $domain = '';
                    }
                    $byDomain[$domain][] = (string) $deviceId;
                }
                foreach ($byDomain as $domain => $devices) {
                    $this->pollTenant((string) $domain, $devices);
                }
            } finally {
                // The TCP socket remains open, but the tenant DB connection
                // must be released after each poll so one process does not
                // reserve a connection indefinitely.
                if (!$this->entityManager) {
                    return;
                }

                $connection = $this->entityManager->getConnection();
                if (!$connection->isTransactionActive()) {
                    $this->entityManager->clear();
                    if ($connection->isConnected()) {
                        $connection->close();
                    }
                }
            }
        });
    }

    private function pollTenant(string $domain, array $devices): void
    {
        $ownDomain = trim((string) ($_ENV['APP_DOMAIN'] ?? ''));
        $target = $domain !== '' ? $domain : $ownDomain;
        $switched = false;

        try {
            if ($this->databaseSwitchService && $target !== '' && $this->isMultiTenancy()) {
                try {
                    $this->databaseSwitchService->switchDatabaseByDomain($target);
                    $switched = $target !== $ownDomain;
                } catch (\Throwable $e) {
                    if ($domain === '') {
                        throw $e;
                    }
                    self::$unknownDomains[$domain] = true;
                    self::$logger->info("Dominio {$domain} nao e um tenant: dispositivos atendidos pelo tenant do servidor");

                    return;
                }
            }

            foreach ($this->integrationService->getWebsocketOpen($devices) as $integration) {
                $this->sendToClient($integration);
            }
        } catch (\Throwable $e) {
            self::$logger->error("Falha ao consultar websocket do tenant {$target}: " . $e->getMessage());
        } finally {
            if ($this->entityManager) {
                $this->entityManager->clear();
            }
            if ($switched && $ownDomain !== '') {
                try {
                    $this->databaseSwitchService->switchDatabaseByDomain($ownDomain);
                } catch (\Throwable) {
                }
            }
        }
    }

    /** Changes on every composer install/update of the API (vendor/composer/installed.json). */
    public static function deployStamp(?string $vendorDir = null): ?string
    {
        $file = ($vendorDir ?? dirname(__DIR__, 5)) . '/composer/installed.json';
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }

        return filemtime($file) . ':' . filesize($file);
    }

    private function isMultiTenancy(): bool
    {
        $value = $_ENV['MULTI_TENANCY'] ?? $_SERVER['MULTI_TENANCY'] ?? getenv('MULTI_TENANCY');

        return $value !== false && $value !== null && $value !== '' && $value !== '0' && strtolower((string) $value) !== 'false';
    }

    private static function hostFromOrigin(string $origin): string
    {
        $origin = trim($origin);
        if ($origin === '') {
            return '';
        }
        $host = parse_url(str_contains($origin, '://') ? $origin : 'https://' . $origin, PHP_URL_HOST);
        $port = parse_url(str_contains($origin, '://') ? $origin : 'https://' . $origin, PHP_URL_PORT);
        if (!is_string($host) || $host === '') {
            return '';
        }

        return strtolower($host) . ($host === 'localhost' && $port ? ':' . $port : '');
    }

    private function sendToClient(Integration $integration): void
    {
        $deviceId = $integration->getDevice()->getDevice();
        $message = $integration->getBody();

        if (isset(self::$clients[$deviceId])) {
            $client = self::$clients[$deviceId];
            try {
                $frame = self::encodeWebSocketFrame($message, 0x1);
                $client->write($frame);
                $this->integrationService->setDelivered($integration);
            } catch (\Exception $e) {
                self::$logger->error("Erro ao enviar mensagem para {$deviceId}");
                $this->removeClient($client, $deviceId);
                $this->integrationService->setError($integration);
            }
        }
    }
}
