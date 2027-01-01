# Componenta WebSocket App

Application integration for `componenta/websocket-server`. The package adds a WebSocket application, boot target, and bootloader for the `Scope::WEBSOCKET` runtime.

## Installation

```bash
composer require componenta/websocket-app
```

Requires PHP `^8.5.13`, App 6, Config 4.1, and WebSocket Server `^2.1`. Componenta Composer discovery loads the application and server config providers through each package's metadata.

## Registered Services

`App::createFromContainer()` takes `Componenta\Config\ContainerValue`. For direct construction, pass `new ContainerValue($services, $config)` with the PSR-11 container and the runtime configuration. The factory resolves the server, resolver and default application through `service()`. It reads `ConfigKey::APPLICATION` from the configuration.

`ConfigProvider` registers:

| Service or config key | Purpose |
|---|---|
| `App` | Runs the server for `Scope::WEBSOCKET` through `AppConfigKey::APPLICATIONS`. |
| `WebSocketBootTargetAdapter` | Creates the boot target for WebSocket configuration. |
| `WebSocketBootloader` | Loads `config/websocket.php` when it exists. |

## Configuration File

`WebSocketBootloader` requires `config/websocket.php` if it exists. The file receives `$app` as `WebSocketBootTargetInterface` and can set the application:

```php
use Componenta\App\WebSocket\Boot\Target\WebSocketBootTargetInterface;

/** @var WebSocketBootTargetInterface $app */
$app->application = App\WebSocket\ChatApplication::class;
```

The assigned value may be a `WebSocketApplicationInterface`, a container service id, a `MessageRouterInterface`, or a callable. WebSocket App starts with the default application service. Set `Componenta\WebSocket\Config\ConfigKey::APPLICATION` (`componenta.websocket.application`) to select another application. The optional boot file can override that choice before the server starts. The file is trusted application code and can use `$context` for container access.

Each assignment resolves the new application before replacing the current one. The server owns protocol handling and shutdown. An exception thrown by the server's `run()` propagates to the application runner.

## Revolt

The app uses the server's event-loop service. Select is the default. To use the optional Revolt adapter, install `revolt/event-loop:^1.0.8` and set the Componenta DI alias from `EventLoopInterface` to `RevoltEventLoop`. The app uses that same loop when it starts the server. See the [server configuration](https://github.com/componenta/websocket-server/blob/main/README.md#revolt-event-loop).

## Upgrading from 3.0

Update the app and server together. Server 2.1 propagates listener, polling and scheduler failures to the caller of `run()` after cleanup. Normal stops still return `null`. Applications handling `WebSocketErrorPhase` should cover `LISTEN`, `SELECT` and `LOOP`.

Run `composer test` with development dependencies to exercise the application providers and TCP heartbeat on both event loops. Revolt remains optional in production.

## Related Packages

- [`componenta/websocket-server`](https://github.com/componenta/websocket-server/blob/main/README.md) provides the server, protocol, connection, socket, and application contracts.
- [`componenta/skeleton`](https://github.com/componenta/skeleton/blob/main/README.md) has a WebSocket preset with `bin/websocket.php`.
