# Tasks

A multi-module REST API over an in-memory repository. Every route on the controller
requires a bearer token.

## What it demonstrates

- **Modules and DI**: `AppModule` imports `TasksModule`; `TaskService` depends on the
  `TaskRepository` interface, which is bound to `InMemoryTaskRepository` in
  `bindings:`.
- **DTO validation**: `CreateTaskDto` and `UpdateTaskDto` are DTO parameters (inferred as JSON body
  parameters on `POST`/`PATCH`);
  `Priority` is a backed enum and `MinLength` rules are checked by the generated
  validator (422 on failure).
- **Error mapping**: `TaskNotFound` extends `HttpException`; `#[Throws(TaskNotFound::class, 404)]`
  generates the per-route catch.
- **Response contracts**: `#[Returns(200, TaskDto::class)]` filters the JSON to the
  DTO shape; `#[Returns(204)]` on the delete route. Route names default to
  `<controller prefix>.<handler>` (`tasks.show`, etc.); `#[Name]` overrides them.
- **Middleware**: `RequireToken` is declared on the controller and runs for every route.
- **Named routes and URLs**: route names are derived automatically (`tasks.show`,
  `tasks.index`, ...); `Urls::to('tasks.show', ['id' => ...])` uses them.
- **Request scope**: `RequestContext` is `#[Provider(scope: 'request')]` and injected as a
  handler parameter; it is built once per request.
- **Cache headers**: `#[Cache(maxAge: 30)]` on the list route.

## Endpoints

`Authorization: Bearer dev-token` is required for all of them (token in `config/app.php`).

| Method | Path | Description |
|---|---|---|
| GET | `/tasks?done=` | list tasks, optional `done` filter |
| GET | `/tasks/{id:int}` | one task (`TaskDto` shape) |
| GET | `/tasks/{id:int}/link` | the `tasks.show` URL and the request id |
| POST | `/tasks` | create from `CreateTaskDto` |
| PATCH | `/tasks/{id:int}` | update from `UpdateTaskDto` |
| DELETE | `/tasks/{id:int}` | delete (204) |

## Run it

```bash
php bin/stride build --root examples/tasks
php -S 127.0.0.1:8080 examples/tasks/public/index.php
```

```bash
AUTH='authorization: Bearer dev-token'
curl -H "$AUTH" http://127.0.0.1:8080/tasks
curl -H "$AUTH" http://127.0.0.1:8080/tasks/1
curl -H "$AUTH" -H 'x-request-id: req-42' http://127.0.0.1:8080/tasks/1/link
curl -H "$AUTH" -H 'content-type: application/json' \
     -d '{"title":"Ship it","priority":"high"}' http://127.0.0.1:8080/tasks
curl -X PATCH -H "$AUTH" -H 'content-type: application/json' \
     -d '{"done":true}' http://127.0.0.1:8080/tasks/2
curl -X DELETE -H "$AUTH" -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/tasks/3
```

**The repository is in-memory and per process.** Under `php -S` each request boots a
fresh app, so writes do not survive to the next request; use the framework's
`TestClient` (see [`../testing/`](../testing/)) to exercise state across requests.
