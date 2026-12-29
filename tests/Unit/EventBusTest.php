<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use Stride\Application;
use Stride\Events\CommandBus;
use Stride\Events\EventBus;
use Stride\Events\EventMiddleware;
use Stride\Events\QueryBus;
use Stride\Events\StoppableEvent;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\compileProject;
use function Stride\Tests\diagnosticText;
use function Stride\Tests\project;
use function Stride\Tests\test;

final class EventBusTestEvent
{
    public bool $stopped = false;
}

final class EventBusTestStoppableEvent implements StoppableEvent
{
    public bool $stopped = false;

    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }
}

final class EventBusTestCommand
{
    public function __construct(public int $value) {}
}

final class EventBusTestQuery
{
    public function __construct(public int $value) {}
}

final class EventBusTestMiddleware implements EventMiddleware
{
    /** @var list<string> */
    public array $calls = [];

    public function handle(object $event, \Closure $next): void
    {
        $this->calls[] = 'before';
        $next($event);
        $this->calls[] = 'after';
    }
}

final class EventBusTestReplacementMiddleware implements EventMiddleware
{
    public function __construct(private readonly object $replacement) {}

    public function handle(object $event, \Closure $next): void
    {
        $next($this->replacement);
    }
}

test('event bus dispatches exact event listeners in priority order', function (): void {
    $calls = [];
    $bus = new EventBus([
        EventBusTestEvent::class => [
            ['listener' => static function (object $event) use (&$calls): void {
                $calls[] = 'low';
            }, 'priority' => -10],
            ['listener' => static function (object $event) use (&$calls): void {
                $calls[] = 'high';
            }, 'priority' => 10],
        ],
    ]);

    $bus->publish(new EventBusTestEvent());
    $bus->publishAll([new EventBusTestEvent()]);

    assertSame(['high', 'low', 'high', 'low'], $calls);
});

test('event bus rejects invalid listener registrations', function (): void {
    /** @var mixed $listeners */
    $listeners = [EventBusTestEvent::class => [false]];
    assertThrows(\InvalidArgumentException::class, static function () use ($listeners): EventBus {
        return new EventBus($listeners);
    });
});

test('event bus middleware wraps dispatch and stoppable events stop propagation', function (): void {
    $calls = [];
    $middleware = new EventBusTestMiddleware();
    $bus = new EventBus([
        EventBusTestStoppableEvent::class => [
            static function (object $event) use (&$calls): void {
                if ($event instanceof EventBusTestStoppableEvent) {
                    $calls[] = 'first';
                    $event->stopped = true;
                }
            },
            static function (object $event) use (&$calls): void {
                $calls[] = 'second';
            },
        ],
    ], [$middleware]);

    $bus->publish(new EventBusTestStoppableEvent());

    assertSame(['first'], $calls);
    assertSame(['before', 'after'], $middleware->calls);
});

test('event bus middleware can replace the event passed to listeners', function (): void {
    $calls = [];
    $replacement = new EventBusTestStoppableEvent();
    $middleware = new EventBusTestReplacementMiddleware($replacement);
    $bus = new EventBus([
        EventBusTestStoppableEvent::class => [
            static function (object $event) use (&$calls, $replacement): void {
                $calls[] = $event === $replacement ? 'replacement' : 'original';
            },
        ],
    ], [$middleware]);

    $bus->publish(new EventBusTestStoppableEvent());

    assertSame(['replacement'], $calls);
});

test('command and query buses dispatch to exact typed handlers', function (): void {
    $commands = new CommandBus([
        EventBusTestCommand::class => static fn (object $command): int => $command instanceof EventBusTestCommand ? $command->value + 1 : 0,
    ]);
    $queries = new QueryBus([
        EventBusTestQuery::class => static fn (object $query): int => $query instanceof EventBusTestQuery ? $query->value * 2 : 0,
    ]);

    assertSame(3, $commands->dispatch(new EventBusTestCommand(2)));
    assertSame(6, $queries->ask(new EventBusTestQuery(3)));
});

test('command and query buses reject messages without handlers', function (): void {
    assertThrows(\InvalidArgumentException::class, static fn (): mixed => (new CommandBus())->dispatch(new EventBusTestCommand(1)));
    assertThrows(\InvalidArgumentException::class, static fn (): mixed => (new QueryBus())->ask(new EventBusTestQuery(1)));
});

test('compiler generates exact event, command and query wiring', function (): void {
    [, $result] = buildProject('event-cqrs-wiring', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module]
final class AppModule {}
PHP,
        'app/UserCreated.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Event;

#[Event]
final readonly class UserCreated
{
    public function __construct(public int $id) {}
}
PHP,
        'app/SendWelcome.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Listener;

#[Listener(UserCreated::class, priority: 10)]
final class SendWelcome
{
    public function __invoke(UserCreated $event): void {}
}
PHP,
        'app/CreateUser.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Command;

#[Command]
final readonly class CreateUser
{
    public function __construct(public string $email) {}
}
PHP,
        'app/CreateUserHandler.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\CommandHandler;

#[CommandHandler(CreateUser::class)]
final class CreateUserHandler
{
    public function __invoke(CreateUser $command): int
    {
        return strlen($command->email);
    }
}
PHP,
        'app/UserByEmail.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Query;

#[Query]
final readonly class UserByEmail
{
    public function __construct(public string $email) {}
}
PHP,
        'app/UserByEmailHandler.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\QueryHandler;

#[QueryHandler(UserByEmail::class)]
final class UserByEmailHandler
{
    public function __invoke(UserByEmail $query): bool
    {
        return $query->email !== '';
    }
}
PHP,
    ]);

    assertTrue(str_contains($result->appFile, 'new \Stride\Events\EventBus('), 'generated event bus');
    assertTrue(str_contains($result->appFile, 'UserCreated'), 'generated listener map');
    assertTrue(str_contains($result->appFile, 'new \Stride\Events\CommandBus('), 'generated command bus');
    assertTrue(str_contains($result->appFile, 'new \Stride\Events\QueryBus('), 'generated query bus');
});

test('compiler rejects event and handler contracts that cannot be wired safely', function (): void {
    $root = project('event-cqrs-invalid', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module]
final class AppModule {}
PHP,
        'app/UserCreated.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final readonly class UserCreated
{
    public function __construct(public int $id) {}
}
PHP,
        'app/SendWelcome.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Listener;

#[Listener(UserCreated::class)]
final class SendWelcome
{
    public function __invoke(UserCreated $event): void {}
}
PHP,
    ]);

    $result = compileProject($root);
    assertTrue(str_contains(diagnosticText($result), 'listener event is missing #[Event]'));
});

test('compiled event wiring runs through the application runtime', function (): void {
    [$root] = buildProject('event-cqrs-runtime', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module]
final class AppModule {}
PHP,
        'app/UserCreated.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Event;

#[Event]
final readonly class UserCreated
{
    public function __construct(public int $id) {}
}
PHP,
        'app/SendWelcome.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Listener;

#[Listener(UserCreated::class)]
final class SendWelcome
{
    /** @var list<int> */
    public static array $ids = [];

    public function __invoke(UserCreated $event): void
    {
        self::$ids[] = $event->id;
    }
}
PHP,
    ]);

    $config = require $root . '/config/app.php';
    $app = Application::create($config['app_module'], $root);
    $eventBus = $app->eventBus();
    if ($eventBus === null) {
        throw new \LogicException('compiled application did not expose its event bus');
    }
    $eventClass = $config['namespace'] . 'UserCreated';
    $listenerClass = $config['namespace'] . 'SendWelcome';
    $eventBus->publish(new $eventClass(7));

    assertSame([7], $listenerClass::$ids);
});
