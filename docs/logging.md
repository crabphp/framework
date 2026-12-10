# Logging

- [Introduction](#introduction)
- [Configuration](#configuration)
- [Writing to the log](#writing-to-the-log)
    - [Context](#context)
    - [Exceptions](#exceptions)
- [What the framework logs](#what-the-framework-logs)
- [Using another logger](#using-another-logger)

## Introduction

Crab includes a lightweight PSR-3 logger that writes timestamped messages and context to a file or stream, preserving newlines. Because it implements `Psr\Log\LoggerInterface`, any PSR-3-compatible library shares the same logger, and you can swap in Monolog without changing your logging calls.

## Configuration

| Setting | Default | |
| --- | --- | --- |
| `log.path` | `php://stderr` | A file, or a stream such as `php://stderr`. A relative path is inside the application. |
| `log.level` | `debug` | The least severe level written |

```php
// config/log.php
return [
    'path' => env('LOG_PATH', 'php://stderr'),
    'level' => env('LOG_LEVEL', 'debug'),
];
```

Log to `php://stderr` in containers so your platform collects it. On a standalone server, log to a file like `storage/logs/app.log`. Files are opened in append mode so copy-truncate log rotation works cleanly; if the file can't be opened, Crab falls back to `stderr`.

Levels from least to most severe are `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, and `emergency`. Set `log.level` to `info` or `warning` in production to keep logs focused.

## Writing to the log

Ask for the logger in a constructor:

```php
use Crab\Contracts\Log\Logger;
use Crab\Validation\Data;
use Crab\Validation\Fields;

// POST /orders/{orderId}/charge
final readonly class ChargeCard
{
    public function __construct(private Logger $logger)
    {
    }

    public function handle(int $orderId, #[Fields(['amount' => 'int'])] Data $charge): array
    {
        $this->logger->info('Charging order {order}', ['order' => $orderId, 'amount' => $charge->amount]);

        // ...

        return ['orderId' => $orderId, 'amount' => $charge->amount];
    }
}
```

There is a method per level: `debug()`, `info()`, `notice()`, `warning()`, `error()`, `critical()`, `alert()` and `emergency()`.

### Context

The second argument is context. A `{name}` in the message is replaced by a scalar or `Stringable` context value of that name; other values follow as JSON and leave their placeholders unchanged:

```text
2026-10-10T08:15:02.114+00:00 INFO Charging order 1042 {"amount":4900}
```

Put identifiers in the context, not in the message text, so that records can be searched by them.

> [!NOTE]
> The logger is shared by every request a worker serves, so it cannot know which request a record belongs to. Pass what identifies it yourself, such as the [request id](middleware.md#request-ids) or the user's id.

### Exceptions

Give an exception under the `exception` key and it is written after the line, with its trace:

```php
try {
    $this->gateway->charge($amount);
} catch (GatewayException $error) {
    $this->logger->error('Charge failed for order {order}: {message}', [
        'order' => $orderId,
        'message' => $error->getMessage(),
        'exception' => $error,
    ]);

    throw new HttpException(502, 'The payment provider did not answer.');
}
```

Crab never adds database bindings to messages or log lines, but it keeps the driver's own message, which may quote a value (MySQL names a duplicate entry). SQL literals are logged as written, so pass values as bindings and never log passwords, tokens or card numbers.

## What the framework logs

| Record | Level |
| --- | --- |
| A request that failed with an exception | `error` |
| A queue job that failed and will be tried again | `warning` |
| A queue job given up on | `error` |
| A scheduled task that failed | `error` |
| A cron task skipped because its last run is still going (interval skips are quiet) | `warning` |
| A task or timer that failed in a worker | `error` |
| A deprecated PHP feature, once per place | `warning` |

An `HttpException` below `500` is an answer, not a failure, and is not logged.

Add [AccessLog middleware](middleware.md#access-logging) to record every request's method, path, status and response time through the same logger.

## Using another logger

Bind your logger under the contract in a plugin. Everything, the framework included, then logs through it:

```php
// app/Setup.php
use Crab\Contracts\Log\Logger;
use Psr\Log\LoggerInterface;

$container->singleton(Logger::class, static fn (): Logger => new MyLogger(config('log.path')));
$container->singleton(LoggerInterface::class, Logger::class);
```

`Crab\Contracts\Log\Logger` is PSR-3's interface under Crab's name, so wrapping a PSR-3 logger takes a class of a few lines that implements it.
