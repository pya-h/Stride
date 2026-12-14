# Database

The optional `stride/db` package (`packages/db`, Composer name `stride/db`) wired through
normal DI. The framework core has no database dependency; only apps that install and bind
the package pay for it.

`config/app.php` defines a PDO connection:

```php
'database' => [
    'default' => 'app',
    'connections' => [
        'app' => ['dsn' => 'sqlite::memory:'], // use a file DSN for persistence
    ],
],
```

`AppModule` binds the interface to the lazy PDO implementation:

```php
#[Module(
    providers: [PdoDatabase::class, NoteStore::class],
    bindings: [Database::class => PdoDatabase::class],
    controllers: [NotesController::class],
)]
```

`PdoDatabase` connects lazily on first use and is safe as a long-lived worker singleton
(reconnect once on a lost connection, outside a transaction).

| Method | Path | Description |
|---|---|---|
| GET | `/notes` | list notes |
| POST | `/notes` | create a note (`{"body":"..."}`) |

## Run it

```bash
php bin/stride build --root examples/database
php -S 127.0.0.1:8080 examples/database/public/index.php
```

```bash
curl http://127.0.0.1:8080/notes
curl -X POST http://127.0.0.1:8080/notes -H 'content-type: application/json' -d '{"body":"hello"}'
curl http://127.0.0.1:8080/notes
```

> The example uses SQLite (`ext-pdo_sqlite`). Swap the DSN for `mysql:`/`pgsql:` and install
> the matching PDO driver for other databases.
