# Stride cache example

Optional `stride/cache` package (zero-dep `ArrayCache`) wired through DI.

Routes:

- `GET /counter/{key}` — increments a counter stored in the array cache
  (in-memory: a counter resets on every request/worker restart).

Build and serve:

```bash
php bin/stride build --root examples/cache
php -S 127.0.0.1:8080 examples/cache/public/index.php
```
