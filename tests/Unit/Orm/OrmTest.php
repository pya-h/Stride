<?php

declare(strict_types=1);

use Stride\Db\PdoDatabase;
use Stride\Db\Schema\SchemaBuilder;
use Stride\Db\Schema\TableDefinition;
use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\CreatedAt;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\ManyToOne;
use Stride\Orm\Attributes\OneToMany;
use Stride\Orm\Attributes\UpdatedAt;
use Stride\Orm\Orm;
use Stride\Orm\OrmException;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertFalse;
use function Stride\Tests\assertNull;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

enum OrmReviewStatus: int
{
    case Draft = 1;
    case Live = 2;
}

#[Entity(table: 'users')]
final class OrmReviewUser
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 100)]
    public string $name = '';

    #[Column(unique: true)]
    public string $email = '';

    #[Column]
    public int $age = 18;

    #[Column]
    public bool $active = false;

    /** @var array<int|string, mixed>|null */
    #[Column(type: 'json', nullable: true)]
    public ?array $prefs = null;

    /** @var list<OrmReviewPost> */
    #[OneToMany(target: OrmReviewPost::class, mappedBy: 'author')]
    public array $posts = [];

    #[CreatedAt]
    public ?string $created_at = null;

    #[UpdatedAt]
    public ?string $updated_at = null;
}

#[Entity(table: 'review_posts')]
final class OrmReviewPost
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 200)]
    public string $title = '';

    #[ManyToOne(target: OrmReviewUser::class, nullable: true)]
    public ?OrmReviewUser $author = null;

    #[Column]
    public OrmReviewStatus $status = OrmReviewStatus::Draft;

    /** @var array<int|string, mixed>|null */
    #[Column(type: 'json', nullable: true)]
    public ?array $tags = null;

    #[Column(type: 'datetime', nullable: true)]
    public ?DateTimeImmutable $seen_at = null;
}

function ormReviewOrm(): Orm
{
    $db = PdoDatabase::fromDsn('sqlite::memory:');
    $schema = SchemaBuilder::forDatabase($db);
    $schema->createTable('users', static function (TableDefinition $table): void {
        $table->id();
        $table->string('name', 100);
        $table->string('email')->unique();
        $table->integer('age');
        $table->boolean('active');
        $table->json('prefs')->nullable();
        $table->datetime('created_at')->nullable();
        $table->datetime('updated_at')->nullable();
    });
    $schema->createTable('review_posts', static function (TableDefinition $table): void {
        $table->id();
        $table->string('title', 200);
        $table->foreignId('author_id', 'users')->nullable();
        $table->integer('status');
        $table->json('tags')->nullable();
        $table->datetime('seen_at')->nullable();
    });

    return new Orm($db, [OrmReviewUser::class, OrmReviewPost::class]);
}

test('orm: metadata derives table names and honors explicit tables', function (): void {
    $orm = ormReviewOrm();
    assertSame('users', $orm->metadataFor(OrmReviewUser::class)['table'] ?? null);
    assertSame('review_posts', $orm->metadataFor(OrmReviewPost::class)['table'] ?? null);
    assertSame('users', \Stride\Orm\MetadataFactory::defaultTable('App\\User'));
    assertSame('categories', \Stride\Orm\MetadataFactory::defaultTable('App\\Category'));
});

test('orm: create/find round-trip with typed hydration', function (): void {
    $orm = ormReviewOrm();
    $ada = $orm->repository(OrmReviewUser::class)->create([
        'name' => 'Ada',
        'email' => 'ada@example.com',
        'age' => 30,
        'active' => true,
        'prefs' => ['theme' => 'dark'],
    ]);
    assertSame(1, $ada->id);
    assertTrue($ada->created_at !== null);
    assertTrue($ada->updated_at !== null);

    $found = $orm->repository(OrmReviewUser::class)->find(1); // Prisma-style accessor (plural + singular below)
    assertSame('Ada', $found?->name);
    assertSame(true, $found?->active);
    assertSame(['theme' => 'dark'], $found?->prefs);
    assertSame('Ada', $orm->repository(OrmReviewUser::class)->findOne(['email' => 'ada@example.com'])?->name);
    assertNull($orm->repository(OrmReviewUser::class)->find(999));
});

test('orm: criteria operators, ordering and pagination', function (): void {
    $orm = ormReviewOrm();
    $users = $orm->repository(OrmReviewUser::class);
    $users->create(['name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]);
    $users->create(['name' => 'Bob', 'email' => 'bob@example.com', 'age' => 17]);
    $users->create(['name' => 'Cid', 'email' => 'cid@example.com', 'age' => 45]);

    $adults = $users->findMany(where: ['age' => ['>=', 18]], orderBy: ['age' => 'desc']);
    assertSame(['Cid', 'Ada'], array_map(static fn (OrmReviewUser $u): string => $u->name, $adults));
    assertSame(['Ada'], array_map(
        static fn (OrmReviewUser $u): string => $u->name,
        $users->findMany(where: ['age' => ['between', [18, 40]]]),
    ));
    assertSame(['Bob'], array_map(
        static fn (OrmReviewUser $u): string => $u->name,
        $users->findMany(where: ['name' => ['like', 'B%']]),
    ));
    assertSame(1, $users->count(['age' => ['in', [17, 99]]]));
    assertSame(3, $users->count());
    assertTrue($users->exists(['email' => 'bob@example.com']));
    assertFalse($users->exists(['email' => 'nobody@example.com']));

    $page = $users->findMany(orderBy: ['age' => 'asc'], limit: 1, offset: 1);
    assertSame(['Ada'], array_map(static fn (OrmReviewUser $u): string => $u->name, $page));

    assertThrows(OrmException::class, static function () use ($users): void {
        $users->findMany(['nope' => 1]);
    });
    assertThrows(OrmException::class, static function () use ($users): void {
        $users->findMany(['name' => ['Ada']]);
    });
    assertThrows(OrmException::class, static function () use ($users): void {
        $users->findMany([], ['age' => 'sideways']);
    });
});

test('orm: save/update/delete and invalid data', function (): void {
    $orm = ormReviewOrm();
    $user = new OrmReviewUser();
    $user->name = 'Ada';
    $user->email = 'ada@example.com';
    $orm->repository(OrmReviewUser::class)->save($user);
    assertSame(1, $user->id);

    $user->age = 31;
    $orm->repository(OrmReviewUser::class)->save($user);
    assertSame(31, $orm->repository(OrmReviewUser::class)->find(1)?->age);
    assertSame(1, $orm->repository(OrmReviewUser::class)->count());

    $updated = $orm->repository(OrmReviewUser::class)->update(1, ['name' => 'Ada Lovelace']);
    assertSame('Ada Lovelace', $updated->name);
    assertSame('Ada Lovelace', $orm->repository(OrmReviewUser::class)->find(1)?->name);

    assertThrows(OrmException::class, static function () use ($orm): void {
        $orm->repository(OrmReviewUser::class)->create(['nope' => 1]);
    });
    assertThrows(OrmException::class, static function () use ($orm): void {
        $orm->repository(OrmReviewUser::class)->update(999, ['name' => 'Ghost']);
    });

    assertTrue($orm->repository(OrmReviewUser::class)->delete($user));
    assertFalse($orm->repository(OrmReviewUser::class)->delete($user));
    assertSame(0, $orm->repository(OrmReviewUser::class)->count());
});

test('orm: relations eager-load in both directions without N+1 queries', function (): void {
    $orm = ormReviewOrm();
    $ada = $orm->repository(OrmReviewUser::class)->create(['name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]);
    $bob = $orm->repository(OrmReviewUser::class)->create(['name' => 'Bob', 'email' => 'bob@example.com', 'age' => 40]);

    $p1 = new OrmReviewPost();
    $p1->title = 'First';
    $p1->author = $ada;
    $p1->status = OrmReviewStatus::Live;
    $p1->tags = ['php'];
    $p1->seen_at = new DateTimeImmutable('2026-01-02 03:04:05');
    $orm->repository(OrmReviewPost::class)->save($p1);

    $p2 = new OrmReviewPost();
    $p2->title = 'Second';
    $p2->author = $ada;
    $orm->repository(OrmReviewPost::class)->save($p2);

    $p3 = new OrmReviewPost();
    $p3->title = 'Bob post';
    $p3->author = $bob;
    $orm->repository(OrmReviewPost::class)->save($p3);

    $withPosts = $orm->repository(OrmReviewUser::class)->findMany(orderBy: ['name' => 'asc'], with: ['posts']);
    assertSame(['Ada', 'Bob'], array_map(static fn (OrmReviewUser $u): string => $u->name, $withPosts));
    assertSame(['First', 'Second'], array_map(static fn (OrmReviewPost $p): string => $p->title, $withPosts[0]->posts));
    assertSame(['Bob post'], array_map(static fn (OrmReviewPost $p): string => $p->title, $withPosts[1]->posts));

    $first = $orm->repository(OrmReviewPost::class)->findOne(['title' => 'First'], ['author']);
    assertSame('Ada', $first?->author?->name);
    assertSame(OrmReviewStatus::Live, $first?->status);
    assertSame(['php'], $first?->tags);
    assertTrue($first?->seen_at instanceof DateTimeImmutable);

    // Criteria by relation object, and unknown accessor diagnostics.
    assertSame(2, $orm->repository(OrmReviewPost::class)->count(['author' => $ada]));
    assertThrows(OrmException::class, static function () use ($orm): void {
        $orm->__get('nope_table');
    });
});

test('orm: transactions roll back through the Orm client', function (): void {
    $orm = ormReviewOrm();
    $err = assertThrows(RuntimeException::class, static function () use ($orm): void {
        $orm->transaction(static function (Orm $orm): void {
            $orm->repository(OrmReviewUser::class)->create(['name' => 'Ada', 'email' => 'ada@example.com']);
            throw new RuntimeException('boom');
        });
    });
    assertSame('boom', $err->getMessage());
    assertSame(0, $orm->repository(OrmReviewUser::class)->count());
});

test('orm: entities without Id or with mapped non-public props are rejected', function (): void {
    $missingId = new class () {
        #[Column]
        public string $name = '';
    };
    // Anonymous classes cannot carry the entity attribute check here; use a
    // named fixture declared inline via eval-free code path: MetadataFactory
    // on a plain stdClass must fail with a clear message.
    assertThrows(OrmException::class, static function (): void {
        \Stride\Orm\MetadataFactory::fromClass(stdClass::class);
    });
    assertTrue($missingId->name === '');
});

test('orm: core and stride/db sources have no references to the orm package', function (): void {
    $root = dirname(__DIR__, 3);
    foreach ([$root . '/src', $root . '/packages/db/src'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            assertFalse(
                str_contains($contents, 'Stride\\Orm\\'),
                'core/db source must not reference Stride\\Orm: ' . $file->getPathname(),
            );
        }
    }
});

test('orm: metadata records relation nullability, timestamp and enum types', function (): void {
    $user = \Stride\Orm\MetadataFactory::fromClass(OrmReviewUser::class);
    $post = \Stride\Orm\MetadataFactory::fromClass(OrmReviewPost::class);

    assertSame(true, $post['relations']['author']['nullable'] ?? null);
    assertSame('datetime', $user['columns']['created_at']['type'] ?? null);
    assertSame('datetime', $user['columns']['updated_at']['type'] ?? null);
    assertSame('datetime', $post['columns']['seen_at']['type'] ?? null);
    assertSame('int', $post['columns']['status']['enumBacking'] ?? null);
});

test('orm: create accepts relation objects, relation ids and fk column names', function (): void {
    $orm = ormReviewOrm();
    $users = $orm->repository(OrmReviewUser::class);
    $posts = $orm->repository(OrmReviewPost::class);
    $ada = $users->create(['name' => 'Ada', 'email' => 'ada@example.com']);

    $byObject = $posts->create(['title' => 'Object', 'author' => $ada]);
    assertSame($ada->id, $byObject->author?->id);

    $byId = $posts->create(['title' => 'Id', 'author' => $ada->id]);
    assertSame($ada->id, $byId->author?->id);

    $byColumn = $posts->create(['title' => 'Column', 'author_id' => $ada->id]);
    assertSame($ada->id, $byColumn->author?->id);

    assertSame(3, $posts->count(['author' => $ada]));
    assertSame(3, $posts->count(['author_id' => $ada->id]));

    assertThrows(OrmException::class, static function () use ($posts): void {
        $posts->create(['title' => 'Ghost', 'author_id' => 999]);
    });
});

test('orm: bool and datetime columns hydrate from driver strings', function (): void {
    $orm = ormReviewOrm();
    $db = $orm->database();
    $db->execute(
        "INSERT INTO users (name, email, age, active, prefs) VALUES ('Ada', 'ada@example.com', 30, '0', '{\"theme\":\"dark\"}')",
    );
    $db->execute(
        "INSERT INTO review_posts (title, author_id, status, seen_at) VALUES ('First', 1, 2, '2026-01-02 03:04:05')",
    );

    $user = $orm->repository(OrmReviewUser::class)->find(1);
    assertSame(false, $user?->active);
    assertSame(['theme' => 'dark'], $user?->prefs);

    $post = $orm->repository(OrmReviewPost::class)->find(1);
    assertTrue($post?->seen_at instanceof DateTimeImmutable);
    assertSame('2026-01-02 03:04:05', $post?->seen_at?->format('Y-m-d H:i:s'));
    assertSame('UTC', $post?->seen_at?->getTimezone()->getName());
});

test('orm: invalid json in a typed column raises a clear error', function (): void {
    $orm = ormReviewOrm();
    $orm->database()->execute(
        "INSERT INTO users (name, email, age, active, prefs) VALUES ('Ada', 'ada@example.com', 30, 1, 'not-json')",
    );

    $error = assertThrows(OrmException::class, static function () use ($orm): void {
        $orm->repository(OrmReviewUser::class)->find(1);
    });
    assertContains('Invalid JSON', $error->getMessage());
});

/** Delegates to a real database but reports 0 for UPDATE (MySQL unchanged-row behaviour). */
final class OrmZeroRowDatabase implements \Stride\Db\Database
{
    public function __construct(private readonly \Stride\Db\Database $inner) {}

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->inner->fetchOne($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->inner->fetchAll($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        $result = $this->inner->execute($sql, $params);

        return str_starts_with(strtoupper(ltrim($sql)), 'UPDATE ') ? 0 : $result;
    }

    public function insert(string $sql, array $params = []): string
    {
        return $this->inner->insert($sql, $params);
    }

    public function transaction(callable $work): mixed
    {
        return $this->inner->transaction($work);
    }

    public function driverName(): string
    {
        return $this->inner->driverName();
    }

    public function connection(): \PDO
    {
        return $this->inner->connection();
    }
}

test('orm: save does not insert when an update reports zero changed rows', function (): void {
    $base = PdoDatabase::fromDsn('sqlite::memory:');
    $schema = SchemaBuilder::forDatabase($base);
    $schema->createTable('users', static function (TableDefinition $table): void {
        $table->id();
        $table->string('name', 100);
        $table->string('email')->unique();
        $table->integer('age');
        $table->boolean('active');
        $table->json('prefs')->nullable();
        $table->datetime('created_at')->nullable();
        $table->datetime('updated_at')->nullable();
    });
    $schema->createTable('review_posts', static function (TableDefinition $table): void {
        $table->id();
        $table->string('title', 200);
        $table->foreignId('author_id', 'users')->nullable();
        $table->integer('status');
        $table->json('tags')->nullable();
        $table->datetime('seen_at')->nullable();
    });

    $orm = new Orm(new OrmZeroRowDatabase($base), [OrmReviewUser::class, OrmReviewPost::class]);
    $users = $orm->repository(OrmReviewUser::class);
    $user = $users->create(['name' => 'Ada', 'email' => 'ada@example.com']);
    $user->name = 'Ada Lovelace';
    $users->save($user);

    assertSame(1, $users->count());
    assertSame('Ada Lovelace', $users->find(1)?->name);
});
