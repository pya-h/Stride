# Stride log example

Optional `stride/log` package (PSR-3 `ErrorLogLogger`) wired through DI.

Routes:

- `GET /log/hello` — logs a message and returns `{"ok":true}`.

Build and serve:

```bash
php bin/stride build --root examples/log
php -S 127.0.0.1:8080 examples/log/public/index.php
```
