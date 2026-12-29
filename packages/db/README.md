# stride/db

Optional PDO database support for [Stride](../../README.md).

- Raw SQL by design (no query builder); the optional `stride/orm` package
  layers entities/repositories on top when wanted.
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
        return $this->db->fetchOne('SELECT id, email FROM users WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Not found.');
    }
}
```

## Worker mode

Keep the provider as a worker singleton (default). The connection is opened lazily and
reconnected once after a disconnect error. Do not share a PDO connection across forked
workers manually; let each worker own its instance.

## Migrations

SQL (`.sql`) and PHP (`.php`) migrations live in `database/migrations` by default (config: `database.migrations`),
ordered by their timestamped file names (`20261215_120000_create_notes.php`).

`db:make` creates a **PHP** migration (portable across dialects via the schema
builder); `db:make-sql` creates a raw SQL migration:

```sql
-- migrate:up
CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT NOT NULL);

-- migrate:down
DROP TABLE notes;
```

PHP migrations are classes implementing `Stride\Db\Migration\Migration`
with `up(Database $db)` / `down(Database $db)`. Use
`Stride\Db\Schema\SchemaBuilder::forDatabase($db)` for dialect-portable DDL
(`createTable` with a `TableDefinition` callback, `addColumn`, `dropTable`,
rename/drop column, indexes, foreign keys) or raw `$db->execute(...)`:

```php
final class CreateNotes20261215120000 implements Migration
{
    public function up(Database $db): void
    {
        SchemaBuilder::forDatabase($db)->createTable('notes', static function (TableDefinition $table): void {
            $table->id();
            $table->string('body');
        });
    }

    public function down(Database $db): void
    {
        SchemaBuilder::forDatabase($db)->dropTable('notes');
    }
}
```

Register the optional CLI provider (only when the package is installed):

```php
// config/app.php
'cli' => [
    'providers' => [\Stride\Db\Cli\DbCommandProvider::class],
],
```

Commands:

```bash
php bin/stride db:make create_notes --root .     # PHP migration (default)
php bin/stride db:make-sql create_notes --root . # SQL migration
php bin/stride db:migrate --root .
php bin/stride db:status --root .
php bin/stride db:rollback --root .   # optional argument: number of migrations to roll back (default 1)
php bin/stride schedule:install --root . # scheduler run history/retry table
```

Migrations are recorded in `stride_migrations` and run inside a transaction per migration.
`schedule:install` creates the optional `PdoScheduleStore` table used for durable
scheduler attempts and retries. MySQL and PostgreSQL additionally provide
cross-host per-schedule session locks; SQLite only uses the scheduler's
same-host lock. See [Service scheduling](../../docs/SCHEDULING.md) for binding,
configuration and delivery semantics.

## ORM

[`stride/orm`](../orm/README.md) builds entities, typed repositories and a
generated client on top of this package, and can generate migrations from
entity diffs (`orm:generate-migration`). Raw SQL via this package always
remains available.
