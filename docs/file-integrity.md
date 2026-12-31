# Project files changed outside a deploy (هشدار تغییر فایل‌ها)

The panel's code changes only through `./deploy.sh`. The `health-watchdog` container compares the files on
disk with the deployed version every minute and sends a Telegram alert about a file that was **changed,
deleted or added** since: an edited page, or a PHP file somebody managed to upload.

- Code: `app/FileIntegrity.php`, called from `health_watchdog_pass()`; by hand `cron/file-integrity.php`.
- No migration, no setting, no API route, no customer page.
- Off switch: `files` in `HEALTH_WATCHDOG_DISABLED_CHECKS`.

## What it compares with

`deploy.sh` writes git's own list of the deployed commit (`git ls-tree`, path and content hash), plus the
hash of `.env`, to `.git/ellsms-files.manifest` right after it switched to the new code. The list comes from
git and not from the disk, so a file that was tampered with before a deploy is still reported after it.
Checking starts with the first deploy that has this feature.

| Watched | |
|---|---|
| Every file in git, and `.env` | changed or deleted |
| `app`, `public`, `cron`, `db`, `docker`, `ops`, `mock` | any file git does not know |
| Top level of the project | an unknown script, `.htaccess`, `.user.ini` or YAML file |
| Upload folders (`public/assets/img/slides`, `public/assets/video`, `public/assets/img/landing-video-posters`) | anything that is not a picture or video |
| `storage/`, `vendor` | not watched: runtime data, not served by the web server |

## The messages

- One message per change, listing all files of that pass (at most 15, new files first), after two passes in
  a row saw it: within about two minutes. It is not repeated; what still differs is repeated once a day.
- ✅ when nothing unexplained is left.
- «وضعیت سرویس‌ها» (`/admin/system-status`) shows the current result as «فایل‌های پروژه».

A `git pull` without `deploy.sh`, or editing `.env` or a file on the server by hand, is a change outside a
deploy and is reported too. When it was you:

```bash
make integrity-check    # list the differences
make integrity-accept   # they are wanted: not reported again unless the file changes once more
```

Running `./deploy.sh` also takes over the current `.env`.

## What it does not catch

- Somebody with **root** on the server can rewrite the list or stop the watchdog. The web server's user
  (`www-data`) can do neither, as long as the checkout belongs to another user (it does when it was cloned
  as root).
- A file that existed for less than a minute, changes in the database, and changes inside the Docker images.

Tests: `tests/Unit/FileIntegrityTest.php`, `tests/Unit/DeployScriptTest.php`.
