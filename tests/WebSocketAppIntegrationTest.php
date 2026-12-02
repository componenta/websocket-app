<?php

declare(strict_types=1);

namespace Componenta\App\WebSocket\Tests;

use Componenta\App\AppInterface;
use Componenta\App\Boot\BootContext;
use Componenta\App\Scope;
use Componenta\App\WebSocket\App;
use Componenta\App\WebSocket\Boot\Target\WebSocketBootTargetInterface;
use Componenta\App\WebSocket\Boot\WebSocketBootTargetAdapter;
use Componenta\App\WebSocket\Boot\WebSocketBootloader;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\Stdlib\PathResolver;
use Componenta\WebSocket\Application\Error\WebSocketErrorContextInterface;
use Componenta\WebSocket\Application\WebSocketApplicationInterface;
use Componenta\WebSocket\Application\WebSocketApplicationResolverInterface;
use Componenta\WebSocket\Connection\ConnectionInterface;
use Componenta\WebSocket\Config\ConfigKey;
use Componenta\WebSocket\Protocol\CloseInfo;
use Componenta\WebSocket\Protocol\Message;
use Componenta\WebSocket\Transport\WebSocketServerInterface;
use LogicException;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

final class WebSocketAppTestContainer implements ContainerInterface
{
    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(
        private readonly array $entries,
    ) {}

    public function get(string $id): mixed
    {
        return $this->entries[$id] ?? throw new RuntimeException("Missing test entry {$id}.");
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->entries);
    }
}

final class WebSocketAppTestServer implements WebSocketServerInterface
{
    public ?WebSocketApplicationInterface $application = null;

    public function run(WebSocketApplicationInterface $application): void
    {
        $this->application = $application;
    }

    public function stop(): void {}
}

final readonly class WebSocketAppTestResolver implements WebSocketApplicationResolverInterface
{
    public function resolve(mixed $application): WebSocketApplicationInterface
    {
        if (!$application instanceof WebSocketApplicationInterface) {
            throw new RuntimeException('Invalid WebSocket application.');
        }

        return $application;
    }
}

final readonly class WebSocketAppTestApplication implements WebSocketApplicationInterface
{
    public function connected(ConnectionInterface $connection): void {}

    public function received(ConnectionInterface $connection, Message $message): void {}

    public function disconnected(ConnectionInterface $connection, CloseInfo $close): void {}

    public function failed(WebSocketErrorContextInterface $context): void {}
}

final class WebSocketAppTestFallbackApp implements AppInterface
{
    public function run(): ?int
    {
        return 0;
    }
}

describe('websocket app integration', function (): void {
    it('runs the configured WebSocket application through real providers and the shared app factory', function (): void {
        $server = new WebSocketAppTestServer();
        $application = new WebSocketAppTestApplication();
        $composition = (new \Componenta\Config\ConfigFactory())->create(
            new \Componenta\Config\Environment([]),
            new \Componenta\App\ConfigProvider(),
            new \Componenta\App\WebSocket\ConfigProvider(),
            static fn (): array => ['dependencies' => ['services' => [
                WebSocketServerInterface::class => $server,
                WebSocketApplicationResolverInterface::class => new WebSocketAppTestResolver(),
                WebSocketApplicationInterface::class => $application,
            ]]],
        );
        $container = (new \Componenta\DI\ContainerFactory())->create($composition->config, $composition->dependencies);
        $app = $container->get(\Componenta\App\AppFactoryInterface::class)->createApp(Scope::WEBSOCKET, $container);
        expect($app->run())->toBeNull()->and($server->application)->toBe($application);
    });
    it('wraps the websocket app in a narrow configuration adapter', function (): void {
        $server = new WebSocketAppTestServer();
        $defaultApplication = new WebSocketAppTestApplication();
        $configuredApplication = new WebSocketAppTestApplication();
        $app = new App(
            $server,
            new WebSocketAppTestResolver(),
            $defaultApplication,
        );

        $target = (new WebSocketBootTargetAdapter())->create($app, Scope::WEBSOCKET);

        expect($target)->toBeInstanceOf(WebSocketBootTargetInterface::class)
            ->not->toBe($app)
            ->not->toBeInstanceOf(AppInterface::class)
            ->and(is_callable([$target, 'run']))->toBeFalse();

        $target->application = $configuredApplication;
        $app->run();

        expect($server->application)->toBe($configuredApplication);
    });

    it('rejects non websocket apps for websocket scope', function (): void {
        expect(fn () => (new WebSocketBootTargetAdapter())->create(new WebSocketAppTestFallbackApp(), Scope::WEBSOCKET))
            ->toThrow(LogicException::class, 'expects app');
    });

    it('does not support non websocket boot target scopes', function (): void {
        $adapter = new WebSocketBootTargetAdapter();

        expect($adapter->supports(Scope::WEBSOCKET))->toBeTrue()
            ->and($adapter->supports(Scope::HTTP))->toBeFalse();
    });

    it('creates the websocket app from its container contract', function (bool $wrapped): void {
        $server = new WebSocketAppTestServer();
        $application = new WebSocketAppTestApplication();
        $config = new Config([], new Environment(['APP_ENV' => 'development']));
        $container = new WebSocketAppTestContainer([
            Config::class => $config,
            WebSocketServerInterface::class => $server,
            WebSocketApplicationResolverInterface::class => new WebSocketAppTestResolver(),
            WebSocketApplicationInterface::class => $application,
        ]);

        $webSocketApp = App::createFromContainer($wrapped ? new ContainerValue($container, $config) : $container);
        $webSocketApp->run();

        expect($webSocketApp)->toBeInstanceOf(App::class)
            ->and($server->application)->toBe($application);
    })->with(['PSR container' => false, 'Config container value' => true]);

    it('applies the WebSocket boot file after resolving the configured application', function (): void {
        $server = new WebSocketAppTestServer();
        $default = new WebSocketAppTestApplication();
        $configured = new WebSocketAppTestApplication();
        $fromScript = new WebSocketAppTestApplication();
        $config = new Config([ConfigKey::APPLICATION => $configured], new Environment([]));
        expect($config->get(ConfigKey::APPLICATION))->toBe($configured);
        $container = new WebSocketAppTestContainer([
            Config::class => $config,
            WebSocketServerInterface::class => $server,
            WebSocketApplicationResolverInterface::class => new WebSocketAppTestResolver(),
            WebSocketApplicationInterface::class => $default,
            'test.webSocketApplication' => $fromScript,
        ]);
        $app = App::createFromContainer($container);
        $app->run();
        expect($server->application)->toBe($configured);

        $paths = new PathResolver(__DIR__ . '/fixtures/boot-project');
        $target = (new WebSocketBootTargetAdapter())->create($app, Scope::WEBSOCKET);
        $services = new ContainerValue($container, $config);
        $bootloader = new WebSocketBootloader($paths);
        $webSocket = new BootContext($services, Scope::WEBSOCKET, $target);
        expect($bootloader->supports($webSocket))->toBeTrue()
            ->and($bootloader->supports(new BootContext($services, Scope::CLI, new stdClass())))->toBeFalse();

        $bootloader->boot($webSocket);
        $app->run();
        expect($server->application)->toBe($fromScript);

        expect(fn () => $target->application = 'missing-test-service')->toThrow(RuntimeException::class, 'Invalid WebSocket application.');
        $app->run();
        expect($server->application)->toBe($fromScript);
    });

    it('can boot without a WebSocket config script or a writable target', function (): void {
        $config = new Config([], new Environment([]));
        $services = new ContainerValue(new WebSocketAppTestContainer([]), $config);
        $context = new BootContext($services, Scope::WEBSOCKET, new stdClass());
        $bootloader = new WebSocketBootloader(new PathResolver(__DIR__));

        expect($bootloader->supports($context))->toBeTrue();
        $bootloader->boot($context);
    });

    it('reports the service id for an invalid WebSocket app binding', function (string $id): void {
        $services = [
            Config::class => new Config([], new Environment([])),
            WebSocketServerInterface::class => new WebSocketAppTestServer(),
            WebSocketApplicationResolverInterface::class => new WebSocketAppTestResolver(),
            WebSocketApplicationInterface::class => new WebSocketAppTestApplication(),
        ];
        $services[$id] = new stdClass();

        expect(fn () => App::createFromContainer(new WebSocketAppTestContainer($services)))
            ->toThrow(InvalidContainerValueException::class, $id);
    })->with([
        Config::class,
        WebSocketServerInterface::class,
        WebSocketApplicationResolverInterface::class,
        WebSocketApplicationInterface::class,
    ]);

    it('forwards the selected application and propagates the server failure', function (): void {
        $selected = new WebSocketAppTestApplication();
        $failure = new RuntimeException('Unable to start the test listener.');
        $server = $this->createMock(WebSocketServerInterface::class);
        $server->expects($this->once())->method('run')->with($selected)->willThrowException($failure);
        $app = new App($server, new WebSocketAppTestResolver(), $selected);

        try {
            $app->run();
        } catch (RuntimeException $error) {
            expect($error)->toBe($failure);
            return;
        }

        $this->fail('The WebSocket App swallowed a server failure.');
    });
});
