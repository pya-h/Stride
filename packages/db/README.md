# stride/db

Optional PDO database support for [Stride](../../README.md).

- No ORM, no query builder, no runtime reflection.
- Lazy connection (connects on first use, not at construction).
- Worker-safe: single connection per provider instance, stale-connection reconnect (one retry), transaction leak guard.
- Zero cost for apps that do not require this package.

## Install

```bash
composer require stride/db
```

Requires `ext-pdo` and a PDO driver (`pdo_sqlite`, `pdo_mysql`, `pdo_pgsql`, ...).

## Configure

```php
// config/database.php
return [
    'default' => 'app',
    'connections' => [
        'app' => [
            'dsn' => 'sqlite:' . __DIR__ . '/../var/app.sqlite',
            'username' => null,
            'password' => null,
            'options' => [],
        ],
    ],
];
```

## Wire

```php
use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;

#[Module(
    providers: [PdoDatabase::class],
    bindings: [Database::class => PdoDatabase::class],
    controllers: [UserController::class],
)]
final class AppModule {}
```

`PdoDatabase` reads `database.connections.<name>` from config (default: `database.default`,
fallback `default`).

## Use

```php
final class UserController
{
    public function __construct(private readonly Database $db) {}

    #[Get('/users/{id:int}')]
    public function show(int $id): array
    {
        return $this->db->fetchOne('SELECT id, email FROM users WHERE id = ?', [$id]) ?? throw new HttpException(404);
    }
}
```

## Worker mode

Keep the provider as a worker singleton (default). The connection is opened lazily and
reconnected once after a disconnect error. Do not share a PDO connection across forked
workers manually; let each worker own its instance.

## Migrations

SQL (`.sql`) and PHP (`.php`) migrations live in `database/migrations` by default (config: `database.migrations`).

SQL format:

```sql
-- migrate:up
CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT NOT NULL);

-- migrate:down
DROP TABLE notes;
```

PHP migrations return a `Stride\Db\Migration\Migration` instance.

Register the optional CLI provider (only when the package is installed):

```php
// config/app.php
'cli' => [
    'providers' => [\Stride\Db\Cli\DbCommandProvider::class],
],
```

Commands:

```bash
php bin/stride db:make create_notes --root .
php bin/stride db:migrate --root .
php bin/stride db:status --root .
php bin/stride db:rollback --root .   # optional argument: number of migrations to roll back (default 1)
```

Migrations are recorded in `stride_migrations` and run inside a transaction per migration.
