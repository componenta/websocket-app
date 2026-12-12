<?php

declare(strict_types=1);

use Componenta\App\Boot\BootContext;
use Componenta\App\WebSocket\Boot\Target\WebSocketBootTargetInterface;
use Componenta\WebSocket\Application\WebSocketApplicationInterface;

/** @var WebSocketBootTargetInterface $app */
/** @var BootContext $context */
$app->application = $context->container->service('test.webSocketApplication', WebSocketApplicationInterface::class);
