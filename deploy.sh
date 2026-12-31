#!/usr/bin/env bash
# ELLSMS — pull the latest code from git and deploy it with Docker Compose.
#
#   ./deploy.sh          deploy what changed since the last deploy, doing only what that needs
#   ./deploy.sh --full   rebuild every image, apply the schema, recreate every container
#   ./deploy.sh --plan   pull nothing and change nothing: print what a deploy would do
#
# Why a deploy does not have to restart everything: every PHP container bind-mounts this checkout
# (docker-compose.yml, ./:/var/www/html), so the code a container RUNS is the code on disk, not the
# copy baked into its image.
#   - The web containers (app, app2) serve the new files as soon as the pull has written them (PHP
#     re-checks a file's timestamp every couple of seconds). They are never restarted for a code change.
#   - So what the new code needs is made ready BEFORE the pull: the image layers are built and the
#     schema and migrations applied from the fetched commit, while the old code keeps serving. If that
#     fails, the deploy stops with the old code untouched.
#   - When the web containers must be recreated, app goes first; app2 follows only once app answers
#     /health. nginx sends requests to the one that is up (docs/zero-downtime-deploy.md).
#   - The workers are long-running PHP processes that loaded the old code into memory: they are
#     restarted when app/ or cron/ changed. The API dispatcher replaces its children every few
#     seconds, so its supervisor only needs a code restart when its own file changed.
#   - An image is rebuilt only when what is baked into it changed: docker/ (Dockerfile, entrypoint,
#     Apache config) for the PHP image, smpp-bridge/, tg-worker/, wa-worker/ or mock/ for theirs.
#   - The schema is applied only when db/ changed.
#   - Documentation, tests, guides, PDFs, SDK sources and public/ assets need nothing after the pull.
#
# "What changed" is measured from the commit of the last successful deploy (.git/ellsms-deployed-rev),
# not from this pull alone, so a `git pull` done by hand in between is still deployed. When that
# cannot be trusted — first deploy, no record, history rewritten, the stack not running — the
# deploy is a full one. --full is always available and does exactly what this script always did.
#
# Telegram is told when a deploy starts, succeeds or fails (docs/telegram-messages.md). A message that
# cannot be sent never stops a deploy. DEPLOY_NOTIFY=0 in .env turns the messages off.
set -euo pipefail
cd "$(dirname "$0")"

MODE=auto
for arg in "$@"; do
  case "$arg" in
    --full) MODE=full ;;
    --plan|--dry-run) MODE=plan ;;
    -h|--help) sed -n '2,6p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "unknown option: $arg (see ./deploy.sh --help)" >&2; exit 2 ;;
  esac
done

DEPLOYED_REV_FILE="$(git rev-parse --git-dir)/ellsms-deployed-rev"
# Services that do not run the PHP code of this checkout: never restarted for an app/ or cron/ change.
NON_PHP_SERVICES=" app app2 mysql mongo mock-sms-gateway smpp-bridge tg-worker wa-worker prometheus node-exporter cadvisor grafana "

# ---------- Telegram notice ----------
STEP=pull
FINISHED=""
START_MESSAGE_ID=""
PREV_REV=""
export DEPLOY_STARTED_AT="${DEPLOY_STARTED_AT:-$(date +%s)}"

# The deploy as `key=value` lines for cron/deploy-notify.php. $1: start, success or failed.
deploy_facts() {
  local stat repo
  echo "event=$1"
  echo "step=$STEP"
  echo "exit_code=${2:-0}"
  echo "seconds=$(( $(date +%s) - DEPLOY_STARTED_AT ))"
  echo "reply_to=$START_MESSAGE_ID"
  echo "by=$(id -un 2>/dev/null || true)@$(hostname 2>/dev/null || true)"
  echo "bot_token=${DEPLOY_TELEGRAM_BOT_TOKEN:-}"
  echo "chat_id=${DEPLOY_TELEGRAM_CHAT_ID:-}"
  echo "branch=$(git rev-parse --abbrev-ref HEAD)"
  # owner/name only: a remote URL can carry an access token.
  repo="$(git remote get-url origin 2>/dev/null | sed -nE 's#^(https?://([^@/]*@)?|git@|ssh://git@)github\.com[:/]([^/]+/[^/]+)$#\3#p')"
  echo "repo=${repo%.git}"
  # Before the plan is made (a failed pull), there is no new version to describe.
  [ -n "${PLAN_READY:-}" ] || return 0
  echo "to=$(git rev-parse --short=8 HEAD)"
  if [ -n "$FULL_REASON" ]; then echo "mode=full"; else echo "mode=quick"; fi
  echo "plan=$PLAN"
  [ -n "$PREV_REV" ] || return 0
  echo "from=$(git rev-parse --short=8 "$PREV_REV")"
  stat="$(git diff --numstat "$PREV_REV" HEAD | awk '{f++; a+=$1; d+=$2} END {printf "files=%d\nadded=%d\nremoved=%d\n", f, a, d}')"
  echo "$stat"
  echo "commits=$(git rev-list --count --no-merges "$PREV_REV..HEAD")"
  git log --no-merges -n 12 --format='commit=%h|%an|%s' "$PREV_REV..HEAD"
  git diff --name-only --diff-filter=A "$PREV_REV" HEAD -- db/migrations | sed 's#.*/#migration=#'
}

# notify EVENT [EXIT_CODE] [extra key=value lines]: prints the Telegram message id. Never fails.
notify() {
  (
    set +e
    # A deploy that failed at the pull has not read .env yet.
    if [ -z "${BACKEND_DB_HOST:-}" ] && [ -f .env ]; then set -a; . ./.env; set +a; fi
    [ "${DEPLOY_NOTIFY:-1}" != "0" ] || exit 0
    if stack_running; then
      run=(docker compose exec -T app)
    elif docker image inspect "${ELLSMS_APP_IMAGE:-ellsms-app:latest}" >/dev/null 2>&1 </dev/null; then
      run=(docker compose run --rm --no-deps -T app)
    else
      echo "!! No running app container and no image: no Telegram message for this deploy." >&2
      exit 0
    fi
    { deploy_facts "$1" "${2:-0}"; printf '%s\n' "${3:-}"; } | timeout 60 "${run[@]}" php cron/deploy-notify.php
  ) || echo "!! The Telegram message of this deploy ($1) was not sent." >&2
}

on_exit() {
  local code=$?
  if [ "$code" -ne 0 ] && [ -z "$FINISHED" ] && [ "$MODE" != "plan" ]; then
    echo "!! Deploy failed at step '$STEP' (exit code $code)." >&2
    notify failed "$code" >/dev/null
  fi
}
trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

stack_running() { service_running app; }

service_running() {
  docker compose ps --status running --services 2>/dev/null </dev/null | grep -qx "$1"
}

# --ssl-verify-server-cert=0 by default, same reasoning and same BACKEND_DB_SSL_VERIFY=1 opt-out as
# app/bootstrap.php's db(): the server may offer TLS with a self-signed/internal-CA certificate
# (common on an internal network) independent of whether it's mandatory, and the client otherwise
# aborts on an unverifiable chain rather than just connecting encrypted-but-unverified.
#
# apply_schema RUNNER...: feeds the schema on stdin to the mysql CLI of an app container.
apply_schema() {
  local ssl=()
  if [ "${BACKEND_DB_SSL_VERIFY:-0}" != "1" ]; then ssl=(--ssl-verify-server-cert=0); fi
  "$@" mysql "${ssl[@]}" -h"${BACKEND_DB_HOST}" -P"${BACKEND_DB_PORT:-3306}" -u"${BACKEND_DB_USER}" -p"${BACKEND_DB_PASS}" "${BACKEND_DB_NAME}"
}

# prepare_release COMMIT: builds and migrates for a fetched commit that is not checked out yet. The
# steps after the pull stay as they are: the build is then a cache hit and the migrations a no-op.
prepare_release() {
  local new="$1" base files next=/tmp/ellsms-next
  git merge-base --is-ancestor "$new" HEAD && return 0   # nothing to pull
  stack_running || return 0                               # nobody is being served
  if [ -f .env ]; then set -a; . ./.env; set +a; fi
  base="$(cat "$DEPLOYED_REV_FILE" 2>/dev/null || true)"
  if [ "$MODE" = full ] || [ -z "$base" ] || ! git merge-base --is-ancestor "$base" "$new" 2>/dev/null; then
    files="$(git ls-tree -r --name-only "$new")"
  else
    files="$(git diff --name-only "$base" "$new")"
  fi

  if grep -qE '^(docker/(Dockerfile|entrypoint\.sh|apache)|\.dockerignore$)' <<<"$files"; then
    STEP=prebuild
    echo "==> Building the new image while the current version keeps serving..."
    git archive "$new" | docker build -t "${ELLSMS_APP_IMAGE:-ellsms-app:latest}-next" -f docker/Dockerfile -
  fi
  if grep -qx 'db/ellsms_extra.sql' <<<"$files"; then
    STEP=premigrate
    echo "==> Applying the new schema before the new code..."
    git show "$new:db/ellsms_extra.sql" | apply_schema docker compose exec -T app
    ELLSMS_SCHEMA_APPLIED="$(git rev-parse "$new:db/ellsms_extra.sql")"
    export ELLSMS_SCHEMA_APPLIED
  fi
  if grep -q '^db/migrations/' <<<"$files"; then
    STEP=premigrate
    echo "==> Applying the new migrations before the new code..."
    git archive "$new" db/migrations | docker compose exec -T app sh -c "rm -rf $next && mkdir -p $next && tar -x -C $next"
    docker compose exec -T -e "DB_MIGRATIONS_DIR=$next/db/migrations" app php cron/db-migrate.php --apply </dev/null
  fi
  STEP=pull
}

# The files this version consists of, for the alert on a file changed outside a deploy
# (app/FileIntegrity.php, docs/file-integrity.md). Written again after .env may have been completed.
write_file_manifest() {
  local file
  file="$(git rev-parse --git-dir)/ellsms-files.manifest"
  {
    git ls-tree -r -z HEAD
    if [ -f .env ]; then printf '100600 blob %s\t.env\0' "$(git hash-object --no-filters .env)"; fi
  } > "$file.tmp" && mv "$file.tmp" "$file" || echo "!! The list of project files was not written." >&2
}

if [ "$MODE" != "plan" ]; then
  echo "==> Fetching latest code..."
  SELF_BEFORE="$(git rev-parse HEAD:deploy.sh 2>/dev/null || true)"
  git fetch || exit 1
  NEW_REV="$(git rev-parse '@{u}')"
  # Checked before anything is migrated for a commit that could not be checked out anyway.
  if ! git merge-base --is-ancestor HEAD "$NEW_REV" && ! git merge-base --is-ancestor "$NEW_REV" HEAD; then
    echo "!! This checkout and its upstream branch have diverged; nothing was changed." >&2
    exit 1
  fi
  prepare_release "$NEW_REV"
  echo "==> Switching to the new code..."
  git merge --ff-only "$NEW_REV"
  write_file_manifest
  # The pull may have brought a newer deploy.sh: run that one, not the copy bash already has open.
  if [ -z "${ELLSMS_DEPLOY_REEXEC:-}" ] && [ "$SELF_BEFORE" != "$(git rev-parse HEAD:deploy.sh 2>/dev/null || true)" ]; then
    echo "==> deploy.sh itself changed; continuing with the new one."
    ELLSMS_DEPLOY_REEXEC=1 exec bash "./$(basename "$0")" "$@"
  fi
fi

STEP="env"
if [ "$MODE" = "plan" ]; then
  # Read-only: use the settings that are there, generate nothing.
  if [ -f .env ]; then set -a; . ./.env; set +a; fi
else
# docker-compose.override.yml requires an authenticated private MongoDB for Audit. Generate the
# password once on first deploy and persist it in .env without ever printing it to stdout/history.
touch .env
set -a; . ./.env; set +a
if [ -z "${AUDIT_MONGO_PASSWORD:-}" ]; then
  if command -v openssl >/dev/null 2>&1; then
    AUDIT_MONGO_PASSWORD="$(openssl rand -hex 32)"
  else
    AUDIT_MONGO_PASSWORD="$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 48)"
  fi
  printf '\nAUDIT_MONGO_PASSWORD=%s\n' "$AUDIT_MONGO_PASSWORD" >> .env
  export AUDIT_MONGO_PASSWORD
  echo "==> Generated private MongoDB audit password in .env"
fi

# Re-read env after first-run generation so Compose and schema commands share the same values.
set -a; . ./.env; set +a
write_file_manifest
fi


# ---------- what does this deploy need? ----------

# Prints the plan for the files listed on stdin, one per line: the words build_app build_smpp
# build_tg build_wa build_mock build_monitor schema migrations workers dispatch_supervisor, each only when needed.
deploy_plan_for_files() {
  local plan="" f
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    case "$f" in
      docker/prometheus/*|docker/grafana/*) ;;                       # mounted into their containers, not baked in
      docker/*|.dockerignore)        plan="$plan build_app" ;;
      smpp-bridge/*)                 plan="$plan build_smpp" ;;
      tg-worker/*)                   plan="$plan build_tg" ;;
      wa-worker/*)                   plan="$plan build_wa" ;;
      mock/*)                        plan="$plan build_mock" ;;
      ops/api-monitor/*)             plan="$plan build_monitor" ;;
      db/ellsms_extra.sql)           plan="$plan schema" ;;
      db/migrations/*)               plan="$plan migrations" ;;
      cron/api-dispatch-supervisor.php) plan="$plan workers dispatch_supervisor" ;;
      app/*|cron/*|composer.json)    plan="$plan workers" ;;
    esac
  done
  for word in build_app build_smpp build_tg build_wa build_mock build_monitor schema migrations workers dispatch_supervisor; do
    case " $plan " in *" $word "*) printf '%s ' "$word" ;; esac
  done
}

STEP=plan
FULL_REASON=""
BASE_REV=""
if [ "$MODE" = "full" ]; then
  FULL_REASON="--full was given"
elif [ ! -s "$DEPLOYED_REV_FILE" ]; then
  FULL_REASON="there is no record of a previous deploy"
else
  BASE_REV="$(cat "$DEPLOYED_REV_FILE")"
  if ! git cat-file -e "${BASE_REV}^{commit}" 2>/dev/null || ! git merge-base --is-ancestor "$BASE_REV" HEAD; then
    FULL_REASON="the last deployed commit is not an ancestor of this one"
  elif ! stack_running; then
    FULL_REASON="the app container is not running"
  fi
fi

PLAN=""
if [ -z "$FULL_REASON" ]; then
  PLAN="$(git diff --name-only "$BASE_REV" HEAD | deploy_plan_for_files)"
  CHANGED_COUNT="$(git diff --name-only "$BASE_REV" HEAD | wc -l | tr -d ' ')"
  echo "==> ${CHANGED_COUNT} file(s) changed since the last deploy (${BASE_REV:0:8} -> $(git rev-parse --short=8 HEAD)). Needed: ${PLAN:-nothing but the new files}"
else
  echo "==> Full deploy: ${FULL_REASON}."
fi
needs() { [ -n "$FULL_REASON" ] || case " $PLAN " in *" $1 "*) true ;; *) false ;; esac; }

if [ "$MODE" = "plan" ]; then
  echo "==> --plan: nothing was pulled or changed."
  exit 0
fi

# What the message compares with: the last deployed commit, also on a full deploy.
if [ -s "$DEPLOYED_REV_FILE" ] && git merge-base --is-ancestor "$(cat "$DEPLOYED_REV_FILE")" HEAD 2>/dev/null; then
  PREV_REV="$(cat "$DEPLOYED_REV_FILE")"
fi
PLAN_READY=1
START_MESSAGE_ID="$(notify start | tail -n 1 | tr -cd '0-9')"

# ---------- build ----------
STEP=build
# Build first, migrate with the NEW image, and only then restart the workers: started before the
# migrations, a worker would run the new code against the old schema until they finished (failing
# its passes, or writing half-shaped rows, in that window). Migrations are additive, so the code
# that is still running keeps working against the new schema for those few seconds.
if [ -n "$FULL_REASON" ]; then
  echo "==> Building the images..."
  docker compose build
else
  BUILD_SERVICES=""
  needs build_app  && BUILD_SERVICES="$BUILD_SERVICES app"
  needs build_smpp && BUILD_SERVICES="$BUILD_SERVICES smpp-bridge"
  needs build_tg   && BUILD_SERVICES="$BUILD_SERVICES tg-worker"
  needs build_wa   && BUILD_SERVICES="$BUILD_SERVICES wa-worker"
  needs build_mock && BUILD_SERVICES="$BUILD_SERVICES mock-sms-gateway"
  # Optional overlay (docker-compose.api-monitor.yml): only where it is switched on.
  if needs build_monitor && docker compose config --services </dev/null | grep -qx api-monitor-reader; then
    BUILD_SERVICES="$BUILD_SERVICES api-monitor-reader api-monitor-collector"
  fi
  if [ -n "$BUILD_SERVICES" ]; then
    echo "==> Building:$BUILD_SERVICES"
    # shellcheck disable=SC2086
    docker compose build $BUILD_SERVICES
  fi
fi

# ---------- schema ----------
# Run the mysql CLI from INSIDE the app container (which already has default-mysql-client -- see
# docker/Dockerfile) and connects to BACKEND_DB_HOST over the network, rather than `docker exec`ing
# directly into a container assumed to BE the database. `docker exec -i "$BACKEND_DB_HOST"` only
# ever worked when the backend DB happened to be a local container sharing this host's Docker
# daemon and named exactly by BACKEND_DB_HOST -- it fails outright ("No such container: <ip>") for
# the equally common case of a separate/managed/remote database host, which is exactly what
# BACKEND_DB_HOST is FOR (a hostname or IP, not a container name). Also now honors
# BACKEND_DB_PORT, silently ignored before.

# A full deploy uses a throwaway container of the image just built. A quick one runs inside the
# app container that is already up: no container start, and the code it runs is this checkout.
in_app() {
  if [ -z "$FULL_REASON" ] && ! needs build_app; then
    docker compose exec -T app "$@"
  else
    docker compose run --rm --no-deps -T app "$@"
  fi
}

STEP=schema
if needs schema && [ "${ELLSMS_SCHEMA_APPLIED:-}" != "$(git rev-parse HEAD:db/ellsms_extra.sql)" ]; then
  echo "==> Applying ELLSMS supplementary schema (safe to re-run)..."
  apply_schema in_app < db/ellsms_extra.sql
fi

# cron/db-migrate.php --apply globs db/migrations/*.sql by each file's ACTUAL current name and
# tracks what's applied in a ledger table -- it fully replaced the two hardcoded
# "docker exec ... < db/migrations/<specific file>.sql" steps that used to live here (see the
# script's own docblock: "Replaces the previous bash loop"). Those two lines were never removed
# after that migration, and one of them (2026_08_26_registration_requests.sql) had gone stale --
# the file was later renamed to 2026_08_25_registration_requests.sql to fix migration ordering,
# breaking `./deploy.sh` outright for anyone who hadn't already applied it by the old name.
# Removed rather than fixed the filename again: a hardcoded filename here will only go stale the
# same way again on the next rename; the glob below is what's supposed to be the source of truth.
STEP=migrations
if needs migrations; then
  echo "==> Applying versioned DB migrations..."
  in_app php cron/db-migrate.php --apply

  # One-off data steps that belong to a migration but must run in PHP, in small chunks. Each records
  # that it ran and does nothing on later deploys. A failure is reported and does not stop the
  # deploy (the step can be run again by hand, see its script).
  #   - PishgamRayan: rows the old status mapping marked failed go back to «ارسال‌شده»
  #     (db/migrations/2026_11_16_pishgamrayan_status_sent.sql, docs/sms-gateway-connectors.md).
  echo "==> One-off data steps..."
  in_app php cron/gateway-status-reopen.php --gateway=pishgamrayan --apply --once \
    || echo "!! gateway-status-reopen failed — run it again: docker compose exec app php cron/gateway-status-reopen.php --gateway=pishgamrayan --apply --once"
fi

# ---------- web containers, one after the other ----------
# Changes when the container was recreated or started again.
web_instance() {
  local id
  id="$(docker compose ps -q "$1" 2>/dev/null </dev/null || true)"
  [ -z "$id" ] || docker inspect -f '{{.Id}} {{.State.StartedAt}}' "$id" 2>/dev/null </dev/null || true
}

# Apache, PHP and the database all answer inside this container.
web_healthy() {
  docker compose exec -T "$1" php -r \
    'exit(@file_get_contents("http://127.0.0.1/health", false, stream_context_create(["http" => ["timeout" => 5]])) === false ? 1 : 0);' \
    >/dev/null 2>&1 </dev/null
}

wait_web_healthy() {
  local deadline=$(( $(date +%s) + ${DEPLOY_HEALTH_TIMEOUT:-180} ))
  until web_healthy "$1"; do
    if [ "$(date +%s)" -ge "$deadline" ]; then
      echo "!! $1 did not answer /health within ${DEPLOY_HEALTH_TIMEOUT:-180}s. See: docker compose logs --tail=100 $1" >&2
      return 1
    fi
    sleep 1
  done
  echo "==> $1 is up and healthy."
}

roll_web() {
  local before
  # The first deploy with two web containers (or app2 was down): app2 must serve before app is touched.
  if stack_running && ! service_running app2; then
    echo "==> Starting app2, to serve while app is replaced..."
    docker compose up -d app2
    wait_web_healthy app2 || return 1
  fi

  before="$(web_instance app)"
  docker compose up -d app
  if ! wait_web_healthy app; then
    # app may accept connections and answer errors, which nginx would pass on. With app2 (still the
    # previous container) healthy, stopping app sends every request there.
    if web_healthy app2; then
      echo "!! app2 still works: stopping app, so that nginx uses app2. app2 was not touched." >&2
      docker compose stop app
    fi
    return 1
  fi
  if [ "$before" != "$(web_instance app)" ]; then
    # Let nginx see app again (its fail_timeout is 10 seconds by default) before app2 goes away.
    sleep "${DEPLOY_WEB_PAUSE_SECONDS:-15}"
  fi

  docker compose up -d app2
  wait_web_healthy app2 || return 1
}

STEP=web
roll_web

# ---------- the other containers ----------
STEP=containers
if [ -n "$FULL_REASON" ]; then
  echo "==> Restarting containers on the new code..."
  docker compose up -d
else
  # Recreates only a container whose image was just rebuilt or whose compose definition changed,
  # and starts one that is down. With nothing of that kind it changes nothing.
  docker compose up -d
  if needs workers && ! needs build_app; then
    # The PHP workers hold the old code in memory. `restart` stops each with its stop_grace_period
    # (SIGTERM, so a worker finishes the item it is on) and starts the same container again.
    WORKERS=""
    for service in $(docker compose ps --status running --services); do
      if [ "$service" = api-dispatch-worker ] && ! needs dispatch_supervisor; then
        continue
      fi
      case "$NON_PHP_SERVICES" in *" $service "*) ;; *) WORKERS="$WORKERS $service" ;; esac
    done
    if [ -n "$WORKERS" ]; then
      echo "==> Restarting the workers on the new code:$WORKERS"
      # shellcheck disable=SC2086
      docker compose restart $WORKERS
    fi
  fi
fi

git rev-parse HEAD > "$DEPLOYED_REV_FILE"

STEP=status
echo "==> Done. Status:"
docker compose ps

# Tell Telegram, with any service that did not come up. A worker that dies on the new code needs a few
# seconds to show it («restarting»), so look a little later when something was restarted.
if [ -n "$FULL_REASON" ] || needs workers || needs build_app || needs build_smpp || needs build_tg || needs build_wa; then
  sleep "${DEPLOY_SETTLE_SECONDS:-8}"
fi
SERVICES="$(docker compose ps --all --format '{{.Service}}|{{.State}}|{{.Health}}|{{.ExitCode}}' 2>/dev/null </dev/null \
  | awk -F'|' '
      $2 == "restarting" || $2 == "dead" || $3 == "unhealthy" || ($2 == "exited" && $4 != 0) {
        print "problem=" $1 "|" ($3 == "unhealthy" ? "unhealthy" : $2) ($2 == "exited" ? " (exit " $4 ")" : ""); next }
      $2 == "running" { n++ }
      END { if (NR) print "services=" n+0 }' || true)"
notify success 0 "$SERVICES" >/dev/null
FINISHED=1
