# Deploying without an outage: two web containers

`docker-compose.yml` runs two web containers, `app` (port `APP_PORT`, 8080) and `app2` (port `APP2_PORT`,
8081). They use the same image, settings, checkout (`./`) and PHP sessions (`ellsms_sessions`), so it
does not matter which one answers a request. `app` serves; `app2` is the backup nginx uses while `app`
is down. The workers are separate containers, so a second web container never sends anything twice.
No migration is needed.

## What `./deploy.sh` does

1. `git fetch`. A checkout that has diverged from its upstream is refused here.
2. **Before the new code is live**, for what the fetched commit changed: build the new image layers
   (`docker/`), apply `db/ellsms_extra.sql` and apply the new `db/migrations/`. If one fails, the deploy
   stops with the old code untouched. The web containers read the checkout directly, so without this
   order new code would run against the old schema until the migrations finished.
3. `git merge --ff-only`: the new files are live.
4. If the web containers must be recreated (image, compose file or `.env` changed):
   1. `app2` is started first if it is not running;
   2. `app` is replaced, and must answer `/health` within `DEPLOY_HEALTH_TIMEOUT` seconds;
   3. after `DEPLOY_WEB_PAUSE_SECONDS`, `app2` is replaced and must answer too.
5. The other containers are updated and the workers restarted, as before.

If the new `app` is not healthy, the deploy stops and `app2` stays on the previous image. When `app2`
is healthy, `app` is also stopped, so that nginx uses `app2`. Fix the cause and run `./deploy.sh` again.

Migrations must stay additive: the old code serves for a while on the new schema. Drop or rename a column
only in a later deploy than the one that stops using it.

## nginx (once, by hand)

Without this, `app2` runs but nobody is sent to it. In the `http` context, with the ELLSMS server's own address:

```nginx
upstream ellsms {
    server 10.10.101.237:8080 max_fails=1 fail_timeout=10s;
    server 10.10.101.237:8081 backup max_fails=0;
}
```

In the existing `location`, change only `proxy_pass` and add two lines; keep every header:

```nginx
proxy_pass http://ellsms;
proxy_connect_timeout 2s;
proxy_next_upstream error timeout;
```

Then `nginx -t && systemctl reload nginx`.

- Keep `proxy_set_header Host $host;`: without it the application would see the host name `ellsms`.
- nginx must be able to reach port 8081: open it in the firewall for the nginx server only, as for 8080.
- **nginx on the same server: use the server's own IP, not `127.0.0.1`.** On loopback, Docker's proxy
  accepts the connection of a stopped container and then drops it, and nginx cannot safely repeat a
  POST it has already sent.
- Never add `non_idempotent` to `proxy_next_upstream`: a repeated POST could send an SMS twice.
- `DEPLOY_WEB_PAUSE_SECONDS` must be longer than `fail_timeout`.

## What is still possible

- A POST that arrives in the instant Apache closes can get a 502; nginx rightly does not repeat it.
- A request that needs more than 60 seconds (`stop_grace_period`) is cut when its container is replaced.
- Both containers share the code, so a PHP bug in a new version reaches both at once.
- While the merge writes the files (about a second or two), one request can load old and new files together.
- Both containers are on one server: a server or database outage still takes the site down.

Measured on 2026-12-29 with the real `deploy.sh`, Apache and nginx, a small test application and 11
parallel clients (GET, POST and 4-second POSTs): with the settings above, two deploys that replaced
both containers gave 0 errors in about 23,000 and 19,000 requests. A deploy of an image that does not
start gave 4 failed POSTs in about 12,600, and the site stayed up on `app2`.

## Settings (`.env`)

| Setting | Default | Meaning |
|---|---|---|
| `APP2_PORT` | 8081 | host port of `app2` |
| `DEPLOY_HEALTH_TIMEOUT` | 180 | seconds a replaced web container may take to answer `/health` |
| `DEPLOY_WEB_PAUSE_SECONDS` | 15 | wait between a healthy `app` and the replacement of `app2` |

Anything set on `app` in another compose file must be set on `app2` too (a YAML alias, as in
`docker-compose.override.yml`); `tests/Unit/WebContainersTest.php` checks it. The deploy order is covered by
`tests/Unit/DeployScriptTest.php`. The health watchdog warns when `app2` does not answer (`http:app2`).
