# Componenta WebSocket App

Интеграция `componenta/websocket-server` с приложением. Пакет добавляет WebSocket-приложение, точку загрузки и загрузчик для рантайм-области `Scope::WEBSOCKET`.

## Установка

```bash
composer require componenta/websocket-app
```

Требуются PHP `^8.5.13`, App 6, Config 4.1 и WebSocket Server `^2.1`. Componenta Composer discovery загружает провайдеры приложения и сервера по метаданным каждого пакета.

## Что регистрирует пакет

`App::createFromContainer()` принимает `Componenta\Config\ContainerValue`. Для прямого вызова передайте `new ContainerValue($services, $config)`. Фабрика получает сервер, обработчик выбора приложения и приложение по умолчанию через `service()`, а настройку `ConfigKey::APPLICATION` читает из конфигурации.

`ConfigProvider` регистрирует:

| Сервис или ключ конфигурации | Назначение |
|---|---|
| `App` | Запускает сервер для `Scope::WEBSOCKET` через `AppConfigKey::APPLICATIONS`. |
| `WebSocketBootTargetAdapter` | Создает точку загрузки WebSocket-конфигурации. |
| `WebSocketBootloader` | Загружает `config/websocket.php`, если файл существует. |

## Файл конфигурации

`WebSocketBootloader` подключает `config/websocket.php`, если файл существует. Файл получает `$app` как `WebSocketBootTargetInterface` и может установить приложение:

```php
use Componenta\App\WebSocket\Boot\Target\WebSocketBootTargetInterface;

/** @var WebSocketBootTargetInterface $app */
$app->application = App\WebSocket\ChatApplication::class;
```

Значением может быть `WebSocketApplicationInterface`, идентификатор сервиса контейнера, `MessageRouterInterface` или callable. WebSocket App берёт приложение по умолчанию из контейнера. Для выбора другого приложения задайте `Componenta\WebSocket\Config\ConfigKey::APPLICATION` (`componenta.websocket.application`). Загрузочный файл может переопределить приложение до запуска сервера. Это доверенный код приложения, который может обращаться к контейнеру через `$context`.

При присваивании новое приложение сначала разрешается, затем заменяет прежнее. За протокол и завершение отвечает сервер. Исключение из `run()` сервера передаётся исполнителю приложения.

## Revolt

Приложение использует цикл событий сервера. По умолчанию выбран Select. Для подключения Revolt установите `revolt/event-loop:^1.0.8` и задайте в конфигурации Componenta алиас `EventLoopInterface` на `RevoltEventLoop`. Приложение запускает сервер с этим циклом. См. [настройку сервера](https://github.com/componenta/websocket-server/blob/main/README.md#revolt-event-loop).

## Обновление с 3.0

Обновляйте приложение и сервер вместе. Сервер 2.1 после очистки передаёт вызывающему коду исключения открытия слушателя, опроса сокетов и выполнения задач цикла. Штатная остановка по-прежнему возвращает `null`. В обработчиках `WebSocketErrorPhase` учитывайте фазы `LISTEN`, `SELECT` и `LOOP`.

Команда `composer test` с зависимостями разработки проверяет провайдеры приложения и обмен Ping/Pong по TCP на обоих циклах. В рабочей среде Revolt остаётся необязательной зависимостью.

## Связанные пакеты

- [`componenta/websocket-server`](https://github.com/componenta/websocket-server/blob/main/README.ru.md) дает сервер, протокол, соединения, сокеты и контракты приложения.
- [`componenta/skeleton`](https://github.com/componenta/skeleton/blob/main/README.ru.md) содержит WebSocket-пресет с `bin/websocket.php`.
