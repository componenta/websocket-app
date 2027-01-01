<?php

declare(strict_types=1);

use Componenta\App\AppFactoryInterface;
use Componenta\App\Scope;
use Componenta\Config\ConfigKey as DependencyKey;
use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\WebSocket\Application\ConnectionRegistryInterface;
use Componenta\WebSocket\Application\Error\WebSocketErrorContextInterface;
use Componenta\WebSocket\Application\WebSocketApplicationInterface;
use Componenta\WebSocket\Config\ConfigKey;
use Componenta\WebSocket\Connection\ConnectionInterface;
use Componenta\WebSocket\Loop\EventLoopInterface;
use Componenta\WebSocket\Loop\RevoltEventLoop;
use Componenta\WebSocket\Loop\SelectEventLoop;
use Componenta\WebSocket\Protocol\CloseInfo;
use Componenta\WebSocket\Protocol\Frame;
use Componenta\WebSocket\Protocol\FrameCodec;
use Componenta\WebSocket\Protocol\Message;
use Componenta\WebSocket\Protocol\Opcode;
use Componenta\WebSocket\Socket\SocketListenerFactoryInterface;
use Componenta\WebSocket\Socket\SocketSelectorInterface;
use Componenta\WebSocket\Socket\StreamSocket;

function websocketRuntimeApp(array $settings, bool $revolt): array
{
    if ($revolt) {
        $settings[DependencyKey::DEPENDENCIES][DependencyKey::ALIASES][EventLoopInterface::class] = RevoltEventLoop::class;
    }
    $composition = (new ConfigFactory())->create(
        new Environment([]),
        new Componenta\App\ConfigProvider(),
        new Componenta\WebSocket\ConfigProvider(),
        new Componenta\App\WebSocket\ConfigProvider(),
        static fn (): array => $settings,
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $app = $container->service(AppFactoryInterface::class)->createApp(Scope::WEBSOCKET, $container);
    $loop = $container->service(EventLoopInterface::class);
    expect($loop)->toBeInstanceOf($revolt ? RevoltEventLoop::class : SelectEventLoop::class);

    return [$app, $loop, $container];
}

function websocketRuntimeAddress(): array
{
    // Bind only on loopback. The server will take over this ephemeral port.
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false);
    $port = (int) substr(strrchr($address, ':'), 1);
    fclose($probe);
    return [$address, $port];
}

it('delivers data after an exact reply to the server heartbeat', function (int $limit, bool $revolt): void {
    [$address, $port] = websocketRuntimeAddress();
    $received = [];
    $payload = $limit === 1 ? 'x' : 'ok';
    $registered = false;
    $route = static function (ConnectionInterface $connection, Message $message) use (&$received, &$registry, &$registered): void {
        $registered = $registry->get($connection->id) === $connection;
        $received[] = $message->payload;
        $connection->close();
    };
    [$app, $loop, $container] = websocketRuntimeApp([
        ConfigKey::PORT => $port,
        ConfigKey::APPLICATION => $route,
        ConfigKey::MAX_FRAME_PAYLOAD_SIZE => $limit,
        ConfigKey::HEARTBEAT_INTERVAL_MS => 10,
        ConfigKey::PONG_TIMEOUT_MS => 500,
        ConfigKey::SHUTDOWN_DRAIN_TIMEOUT_MS => 0,
    ], $revolt);
    expect($container->service(EventLoopInterface::class))->toBe($loop);
    $registry = $container->service(ConnectionRegistryInterface::class);

    $trace = [];
    $client = null;
    $watcher = null;
    $deadline = $loop->delay(2500, static fn () => $loop->stop());
    $loop->defer(static function () use ($address, $loop, $payload, &$client, &$watcher, &$trace): void {
        $stream = stream_socket_client('tcp://' . $address, timeout: 1.0);
        $client = new StreamSocket($stream, $address);
        $client->write("GET /ws HTTP/1.1\r\nHost: {$address}\r\nConnection: Upgrade\r\n"
            . "Upgrade: websocket\r\nSec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n");
        $codec = new FrameCodec();
        $bytes = '';
        $watcher = $loop->onReadable($client, static function () use ($client, $loop, $codec, $payload, &$trace, &$bytes): void {
            $bytes .= $client->read(8192)->bytes;
            if ($client->eof && $bytes === '') {
                $loop->stop();
                return;
            }
            if ($trace === []) {
                $end = strpos($bytes, "\r\n\r\n");
                if ($end === false) {
                    return;
                }
                $trace[] = substr($bytes, 9, 3);
                $bytes = substr($bytes, $end + 4);
            }
            while (($frame = $codec->decode($bytes, false)) !== null) {
                if ($frame->opcode === Opcode::PING) {
                    $trace[] = strlen($frame->payload);
                    $client->write($codec->encode(new Frame(Opcode::PONG, $frame->payload), true)
                        . $codec->encode(new Frame(Opcode::TEXT, $payload), true));
                }
                if ($frame->opcode === Opcode::CLOSE) {
                    $trace[] = unpack('n', $frame->payload)[1];
                    $loop->stop();
                }
            }
        });
    });

    try {
        $app->run();
        expect($trace)->toBe(['101', min(8, $limit), 1000])
            ->and($received)->toBe([$payload])
            ->and($registered)->toBeTrue()
            ->and(count($registry))->toBe(0);
    } finally {
        $deadline->cancel();
        $watcher?->cancel();
        $client?->close();
    }
})->with(['one byte' => 1, 'four bytes' => 4, 'seven bytes' => 7, 'eight bytes' => 8, 'default limit' => 1048576])
    ->with(['Select' => false, 'Revolt' => true]);

it('propagates the original runtime failure through the application providers', function (
    string $phase, bool $revolt, bool $custom,
): void {
    [$address, $port] = websocketRuntimeAddress();
    $settings = [ConfigKey::PORT => $port, ConfigKey::SHUTDOWN_DRAIN_TIMEOUT_MS => 0];
    if ($custom) {
        $settings[ConfigKey::APPLICATION] = $application = new class implements WebSocketApplicationInterface {
            public array $errors = [];
            public function connected(ConnectionInterface $connection): void {}
            public function received(ConnectionInterface $connection, Message $message): void {}
            public function disconnected(ConnectionInterface $connection, CloseInfo $close): void {}
            public function failed(WebSocketErrorContextInterface $context): void { $this->errors[] = $context; }
        };
    }

    $cause = new RuntimeException($phase . ' failed');
    if ($phase !== 'loop') {
        $listen = $phase === 'listen';
        $contract = $listen ? SocketListenerFactoryInterface::class : SocketSelectorInterface::class;
        $fault = $this->createStub($contract);
        $fault->method($listen ? 'listen' : 'select')->willThrowException($cause);
        $settings[DependencyKey::DEPENDENCIES] = [
            DependencyKey::ALIASES => [$contract => 'fault'],
            DependencyKey::SERVICES => ['fault' => $fault],
        ];
    }

    [$app, $loop] = websocketRuntimeApp($settings, $revolt);
    if ($phase === 'loop') {
        $loop->defer($loop->stop(...));
        expect($app->run())->toBeNull();
        $loop->defer(static fn () => throw $cause);
    }

    $deadline = $loop->delay(2500, $loop->stop(...));
    $failure = null;
    try {
        $app->run();
    } catch (RuntimeException $error) {
        $failure = $error;
    } finally {
        $deadline->cancel();
    }
    expect($failure)->toBe($cause);
    $rebound = stream_socket_server('tcp://' . $address);
    expect($rebound)->toBeResource();
    fclose($rebound);
    if ($custom) {
        expect($application->errors)->toHaveCount(1)
            ->and($application->errors[0]->error)->toBe($cause)
            ->and($application->errors[0]->phase->value)->toBe($phase);
    }
})->with([
    'Select listener' => ['listen', false],
    'Revolt listener' => ['listen', true],
    'Select poll' => ['select', false],
    'Select deferred task' => ['loop', false],
    'Revolt deferred task' => ['loop', true],
])->with(['default application' => false, 'custom application' => true]);
