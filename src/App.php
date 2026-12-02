<?php

declare(strict_types=1);

namespace Componenta\App\WebSocket;

use Componenta\App\AppInterface;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\WebSocket\Application\WebSocketApplicationInterface;
use Componenta\WebSocket\Application\WebSocketApplicationResolverInterface;
use Componenta\WebSocket\Config\ConfigKey;
use Componenta\WebSocket\Transport\WebSocketServerInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

final class App implements AppInterface
{
    private WebSocketApplicationInterface $application;

    public function __construct(
        private readonly WebSocketServerInterface $server,
        private readonly WebSocketApplicationResolverInterface $resolver,
        WebSocketApplicationInterface $defaultApplication,
    ) {
        $this->application = $defaultApplication;
    }

    public function run(): ?int
    {
        $this->server->run($this->application);

        return null;
    }

    public function setApplication(mixed $application): void
    {
        $this->application = $this->resolver->resolve($application);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws InvalidContainerValueException
     * @throws NotFoundExceptionInterface
     */
    public static function createFromContainer(ContainerInterface $container): self
    {
        $config = $container->get(Config::class);
        if (!$config instanceof Config) {
            throw InvalidContainerValueException::forService(Config::class, Config::class, $config);
        }

        $services = $container instanceof ContainerValue ? $container : new ContainerValue($container, $config);
        $app = new self(
            $services->get(WebSocketServerInterface::class, WebSocketServerInterface::class),
            $services->get(WebSocketApplicationResolverInterface::class, WebSocketApplicationResolverInterface::class),
            $services->get(WebSocketApplicationInterface::class, WebSocketApplicationInterface::class),
        );
        $application = $config->get(ConfigKey::APPLICATION, null);

        if ($application !== null) {
            $app->setApplication($application);
        }

        return $app;
    }
}
