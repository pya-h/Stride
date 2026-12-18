# stride/orm

Optional small, fast ORM for [Stride](../../README.md), on top of
`stride/db`. Entities are plain PHP classes with attributes; a typed client
is **generated at build time** (`stride build` / `stride orm:generate`), so
requests do no reflection and no runtime metadata discovery.

- No cost unless installed and used; the core framework never references
  this package (the client generator plugs into the generic compiler
  `Generator` hook).
- Dialects: SQLite (verified live), MySQL and PostgreSQL (portable schema
  builder + inspectors; generated DDL is unit-tested per dialect — see
  `.stuff/REMAININGS.md` for live-verification status).
- Migrations: hand-written PHP migrations (`db:make`), raw SQL
  (`db:make-sql`), or generated from entity diffs
  (`orm:generate-migration`). All run through the `stride/db` migrator.

## Install

```bash
composer require stride/orm
```

Requires `stride/db` and `ext-pdo` with a driver.

## Entities (TypeORM-style)

```php
use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\CreatedAt;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\ManyToOne;
use Stride\Orm\Attributes\OneToMany;

#[Entity] // table derived: users
final class User
{
    #[Id] public ?int $id = null;
    #[Column(length: 100)] public string $name = '';
    #[Column(unique: true)] public string $email = '';
    #[Column] public int $age = 18;
    #[Column] public bool $active = false;

    /** @var list<Post> */
    #[OneToMany(target: Post::class, mappedBy: 'author')]
    public array $posts = [];

    #[CreatedAt] public ?string $created_at = null;
}
```

Rules: mapped properties must be **public** and simply typed (`int`, `string`,
`bool`, `float`, `array` = json, backed enums, `DateTimeImmutable`, nullable
with `?T`). Entities must be instantiable without constructor arguments.
Column types/lengths/nullability/defaults come from `#[Column(...)]` plus the
PHP type. Table names derive as snake_case plural (`Category` → `categories`)
or via `#[Entity(table: '…')]`.

## Wire + generate

```php
// config/app.php
return [
    'database' => [/* stride/db connection */ 'migrations' => 'database/migrations'],
    'orm' => [
        'entities' => [User::class, Post::class],
        'client_class' => 'App\\Orm\\Client', // optional, this is the default
    ],
    'generators' => [\Stride\Orm\Codegen\ClientGenerator::class],
    'cli' => [
        'providers' => [
            \Stride\Db\Cli\DbCommandProvider::class,
            \Stride\Orm\Cli\OrmCommandProvider::class,
        ],
    ],
];
```

```bash
php bin/stride orm:generate   # first time, before the class is referenced by DI
php bin/stride build          # regenerates the client on every build
php bin/stride db:migrate
```

Then register the generated client as a provider like any other service
(its constructor takes the bound `Database`):

```php
#[Module(providers: [PdoDatabase::class, Client::class], bindings: [Database::class => PdoDatabase::class], controllers: [UserController::class])]
```

## Use (Prisma-style)

The generated client exposes one typed accessor per table — as a real
property and as a method — plus the generic runtime API:

```php
$client->users->findMany(where: ['age' => ['>=', 18]], orderBy: ['name' => 'asc'], with: ['posts']);
$client->users->findOne(['email' => 'ada@example.com']);
$client->users->create(['name' => 'Ada', 'email' => 'ada@example.com']);
$client->users->save($user);            // insert or update
$client->users->update(1, ['name' => 'Ada L.']);
$client->users->delete(1);
$client->users->count(['active' => true]);

$client->repository(User::class);        // same repository, typed for static analysis
```

Criteria: `['age' => 30]`, operators (`>=`, `like`, `in`, `between`, …),
`null` for `IS NULL`, relation objects for foreign keys. Relations load one
level deep via `with: [...]` using batched `IN` queries (no per-row N+1).
Without a build step, `new \Stride\Orm\Orm($db, [User::class])` works too
(metadata is then read from attributes once per process).

## Migrations

```bash
php bin/stride db:make create_users            # hand-written PHP migration (SchemaBuilder)
php bin/stride db:make-sql create_users        # hand-written SQL migration
php bin/stride orm:generate-migration add_bio  # generated from entity diffs — review it!
php bin/stride db:migrate / db:status / db:rollback [N]
```

Migration files are timestamp-ordered (`20261215_120000_create_users.php`) in
`database/migrations` and each runs in its own transaction. The generated
diff covers new tables and missing columns; type changes and drops are
reported as unsupported on purpose (write those by hand) — see
`.stuff/REMAININGS.md`.

Raw SQL remains available everywhere via the `Database` interface; the ORM
is a layer on top, not a replacement.
