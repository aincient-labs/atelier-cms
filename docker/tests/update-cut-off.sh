#!/usr/bin/env bash
#
# An update that is killed at any step ends in the owner's site, updated, after
# the next start; one that cannot work leaves the owner's data and says where the
# backup is (review of 2026-12-26, B2-1 to B2-3, B2-8, B2-9).
#
# A released image with content, then the candidate, in real Docker and real
# PostgreSQL. One group or part per run, so they can run side by side:
#
# A group runs all of its parts; a part can run on its own.
#
#   GROUP=early
#     backup           killed while the backup is written
#     note             killed right after the note
#     updates          killed in the updates
#     updates-twice    killed twice in the updates
#   GROUP=late
#     config           killed during the config import
#     health           killed at the health check
#     rollback         the update fails and the rollback is killed; then back on
#                      the old version, and updated again
#   GROUP=other
#     no-room          no room for the backup
#     maintenance      maintenance mode on before the update
#     old-version      cut off, back to the old version in between
#     restore-cut      cut off, and the old version's restore as well
#     restore-no-note  the same without a note that says so
#     plain-user       a database user without special rights; then, on its
#                      backups, an empty database and a new volume
#
#   OLD_IMAGE=ghcr.io/…:v0.44.0 NEW_IMAGE=atelier-cms:candidate GROUP=early bash $0
set -euo pipefail

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
OLD_IMAGE="${OLD_IMAGE:-ghcr.io/aincient-labs/atelier-cms:latest}"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
GROUP="${GROUP:-early}"
export HASH_SALT="cutoff-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8290}"
PROJECT="atelier-cutoff-${GROUP}"
OVERRIDE="$(mktemp)"
printf 'services: {}\n' > "$OVERRIDE"
C=(docker compose -p "$PROJECT" -f "$DOCKER_DIR/compose.yaml" -f "$OVERRIDE")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; echo "--- log"; app_log | tail -60; exit 1; }
cleanup() { "${C[@]}" down -v >/dev/null 2>&1 || true; rm -f "$OVERRIDE"; }
trap cleanup EXIT

app()     { "${C[@]}" ps -aq app; }
app_log() { "${C[@]}" logs --no-log-prefix app 2>&1; }
in_app()  { "${C[@]}" exec -T app "$@"; }
sql()     { "${C[@]}" exec -T db psql -At -U aincient -d aincient -c "$1"; }
up()      { AINCIENT_IMAGE="$1" "${C[@]}" up -d app >/dev/null 2>&1; }
code()    { curl -s -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}$1" || true; }

# The result of the start that runs now. Read inside the container: it is empty
# again at every start.
result() {
  local r=''
  for _ in $(seq 1 300); do
    r="$(in_app cat /run/atelier/converge.result 2>/dev/null || true)"
    case "$r" in ''|restoring|no-database) ;; *) break ;; esac
    # `restoring` stays when a restore fails; after one that worked it is there
    # for a moment beside the maintenance page, until `rolledback` is written.
    if [ "$r" = restoring ] && in_app test -e /run/atelier/maintenance 2>/dev/null; then
      sleep 5
      r="$(in_app cat /run/atelier/converge.result 2>/dev/null || true)"
      break
    fi
    sleep 1
  done
  sleep 2
  printf '%s' "$r"
}

# Start the candidate, kill it as soon as its log says $1, start it again.
cut_at() {
  local log=''
  up "$NEW_IMAGE"
  for _ in $(seq 1 1200); do
    log="$(app_log)"
    case "$log" in *"$1"*) break ;; esac
    sleep 0.1
  done
  docker kill "$(app)" >/dev/null
  case "$log" in *"$1"*) ;; *) bad "never saw '$1'" ;; esac
  echo "     cut at: $(app_log | grep -v '^ *$' | tail -1 | cut -c1-110)"
}
again() { docker start "$(app)" >/dev/null; }

# The site as it was before: the same pages, versions and accounts.
CONTENT="select (select count(*) from node_field_data) || '/' || (select count(*) from node_revision) || '/' || (select count(*) from users) || '/' || (select string_agg(title || langcode, ',' order by nid, langcode) from node_field_data)"

reset() {
  "${C[@]}" rm -sf app >/dev/null 2>&1
  printf 'services: {}\n' > "$OVERRIDE"
  "${C[@]}" exec -T db sh -c 'psql -q -U aincient -d aincient -c "drop schema public cascade; create schema public;" >/dev/null 2>&1; pg_restore -U aincient -d aincient /tmp/base.dump >/dev/null 2>&1' || true
  docker run --rm -v "${PROJECT}_private:/p" --entrypoint bash "$NEW_IMAGE" -c 'rm -rf /p/snapshots/* /p/converge.*'
  [ "$(sql "$CONTENT")" = "$WANT" ] || bad "the starting point could not be made"
}

# The end of every good story.
updated() {
  local r
  r="$(result)"
  [ "$r" = ok ] || bad "$1: result '$r' instead of ok"
  [ "$(sql "$CONTENT")" = "$WANT" ] || bad "$1: the content differs: $(sql "$CONTENT")"
  [ "$(code /)" = "${2:-200}" ] || bad "$1: / answers $(code /)"
  [ "$(code /interrupted-page)" = "${2:-200}" ] || bad "$1: the page answers $(code /interrupted-page)"
  [ -z "$(in_app sh -c 'ls /opt/drupal/private/converge.note /opt/drupal/private/snapshots/unfinished-* /opt/drupal/private/snapshots/first-try-* 2>/dev/null' || true)" ] || bad "$1: a note was left behind"
  [ "$(sql "select count(*) from key_value where name = 'aincient.appliance_updating'")" = 0 ] || bad "$1: the token was left behind"
  [ -z "$(in_app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web updatedb:status --format=string 2>/dev/null)" ] || bad "$1: updates are pending"
  ok "$1"
}

echo "== $OLD_IMAGE with content =="
"${C[@]}" down -v >/dev/null 2>&1 || true
AINCIENT_IMAGE="$OLD_IMAGE" "${C[@]}" up -d >/dev/null 2>&1
[ "$(result)" = ok ] || bad "the released image did not install"
in_app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web php:eval '
  \Drupal\language\Entity\ConfigurableLanguage::createFromLangcode("de")->save();
  $s = \Drupal::service("aincient_pages.store");
  $schema = ["type" => "landing", "title" => "Interrupted page", "sections" => [["component" => "hero", "props" => ["heading" => "Mine"]]]];
  $n = \Drupal::entityTypeManager()->getStorage("node")->create(["type" => "aincient_page", "uid" => 1, "moderation_state" => "published"]);
  $s->writeSchema($n, $schema); $n->save();
  $schema["sections"][0]["props"]["heading"] = "Waiting";
  $s->saveDraft($schema, (string) $n->id()); $s->saveDraft($schema, (string) $n->id(), "de");
' >/dev/null
[ "$(code /interrupted-page)" = 200 ] || bad "the page could not be made: $(code /interrupted-page)"
"${C[@]}" exec -T db pg_dump -U aincient -Fc -f /tmp/base.dump aincient
WANT="$(sql "$CONTENT")"
ok "installed: $WANT"

# Whether part $2 of group $1 runs.
part() { [ "$GROUP" = "$1" ] || [ "$GROUP" = "$2" ]; }
# Killed when the log says $1, then started again.
killed_at() {
  echo "== killed at: $1 =="
  reset; cut_at "$1"; again; updated "updated after a cut at '$1'"
}

case "$GROUP" in
early|backup|note|updates|updates-twice)
  if part early backup; then killed_at "snapshotting database"; fi
  if part early note; then killed_at "invalidating cached extension paths"; fi
  if part early updates; then killed_at "Update started: aincient"; fi

  if part early updates-twice; then
  echo "== killed twice in the updates =="
  reset; cut_at "Update started: aincient"; again
  sleep 12; docker kill "$(app)" >/dev/null; again; updated "updated after two cuts"
  fi
  ;;
late|config|health|rollback)
  if part late config; then killed_at "Synchronized configuration"; fi
  if part late health; then killed_at "running health check"; fi

  if part late rollback; then
  echo "== the update fails, and the rollback is killed =="
  reset
  printf 'services:\n  app:\n    environment:\n      HEALTHCHECK_CMD: "false"\n' > "$OVERRIDE"
  up "$NEW_IMAGE"
  # Waits inside the database: pg_dump copies TO, only the restore copies FROM.
  sql "do \$\$ begin for i in 1..12000 loop perform pg_stat_clear_snapshot(); exit when exists (select 1 from pg_stat_activity where query like 'COPY public.%FROM stdin%' and state = 'active'); perform pg_sleep(0.01); end loop; end \$\$" >/dev/null
  docker kill "$(app)" >/dev/null; sleep 1
  [ "$(sql "select count(*) from key_value where name = 'aincient.appliance_updating'")" = 1 ] || bad "the half-done restore was not taken back"
  ok "killed in the middle of the restore: the database is whole"
  again
  r="$(result)"; [ "$r" = rolledback ] || bad "result '$r' instead of rolledback"
  [ "$(sql "$CONTENT")" = "$WANT" ] || bad "the content differs after the rollback"
  [ "$(code /)" = 503 ] || bad "/ answers $(code /) instead of the maintenance page"
  log="$(app_log)"
  case "$log" in *"ERROR: "*) bad "the restore printed errors" ;; esac
  case "$log" in *"The backup stays here"*"/snapshots/pre-converge-"*) ;; *) bad "the log does not name the backup" ;; esac
  ok "rolled back, maintenance page, backup named"
  echo "== back on the old version, as the log says =="
  printf 'services: {}\n' > "$OVERRIDE"
  up "$OLD_IMAGE"; r="$(result)"; [ "$r" = ok ] || bad "the old version: '$r'"
  [ "$(code /interrupted-page)" = 200 ] || bad "the old version answers $(code /interrupted-page)"
  ok "the old version serves the site"
  up "$NEW_IMAGE"; updated "and the next try updates it"
  fi
  ;;
other|no-room|maintenance|old-version|restore-cut|restore-no-note|plain-user)
  if part other no-room; then
  echo "== no room for the backup =="
  reset
  printf 'services:\n  app:\n    tmpfs:\n      - /opt/drupal/private/snapshots:size=64k\n' > "$OVERRIDE"
  up "$NEW_IMAGE"; r="$(result)"; [ "$r" = no-snapshot ] || bad "result '$r' instead of no-snapshot"
  [ "$(code /)" = 503 ] || bad "/ answers $(code /): the new version serves the old database"
  case "$(app_log)" in *"MB more"*) ;; *) bad "the log does not say how much is missing" ;; esac
  ok "maintenance page, and how much room is missing"
  printf 'services: {}\n' > "$OVERRIDE"
  up "$NEW_IMAGE"; updated "with room again it updates"
  fi

  if part other maintenance; then
  echo "== maintenance mode on before the update =="
  reset
  up "$OLD_IMAGE"; [ "$(result)" = ok ] || bad "the old version did not start"
  in_app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web state:set system.maintenance_mode 1 --input-format=integer >/dev/null
  up "$NEW_IMAGE"; updated "updated, maintenance mode still on" 503
  in_app /usr/local/bin/healthcheck.sh >/dev/null 2>&1 || in_app sh -c '$(find / -name healthcheck.sh -not -path "/proc/*" 2>/dev/null | head -1)' >/dev/null 2>&1 || bad "Docker calls the site unhealthy"
  ok "and Docker calls it healthy"
  fi

  if part other old-version; then
  echo "== cut off, back to the old version, people work there, updated again =="
  reset; cut_at "Update started: aincient"
  up "$OLD_IMAGE"; r="$(result)"; echo "     the old version on half an update: $r"
  if [ "$r" = ok ]; then
    in_app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web php:eval '\Drupal::state()->set("cutoff.worked", "yes"); \Drupal::state()->set("system.maintenance_mode", 0);' >/dev/null
    up "$NEW_IMAGE"; [ "$(result)" = ok ] || bad "the second update failed"
    [ "$(sql "select count(*) from key_value where name = 'cutoff.worked'")" = 1 ] || bad "work done on the old version was thrown away"
    ok "work done in between is kept"
  else
    up "$NEW_IMAGE"; updated "the old version refused; the next try updates"
  fi
  fi

  if part other restore-cut; then
  echo "== cut off, and the old version's own restore is cut off half way =="
  reset; cut_at "Update started: aincient"
  # As 0.44.0 does it: everything away, then row by row without a transaction.
  # Every table is there and key_value is filled; pages, accounts and keys are not.
  docker run --rm -v "${PROJECT}_private:/p" --entrypoint bash "$NEW_IMAGE" -c 'zcat /p/snapshots/unfinished-*.sql.gz | sed "/^COPY public.node /,\$d"' \
    | "${C[@]}" exec -T db sh -c 'psql -q -U aincient -d aincient -c "drop schema public cascade; create schema public;" >/dev/null 2>&1; grep -v transaction_timeout | psql -q -U aincient -d aincient >/dev/null 2>&1'
  [ "$(sql "select (select count(*) > 0 from key_value) || '/' || (select count(*) from node_field_data)")" = "true/0" ] || bad "the half-restored database could not be made"
  again; updated "the backup from before the first update came back"
  fi

  if part other restore-no-note; then
  echo "== the old version's restore is cut off, and no note says so =="
  reset
  printf 'services:\n  app:\n    environment:\n      AINCIENT_FAST_RESTART: "0"\n' > "$OVERRIDE"
  up "$OLD_IMAGE"; [ "$(result)" = ok ] || bad "the old version did not start"
  "${C[@]}" stop app >/dev/null 2>&1
  # Its own backup, with its DROP statements, half put back.
  docker run --rm -v "${PROJECT}_private:/p" --entrypoint bash "$NEW_IMAGE" -c 'zcat "$(ls /p/snapshots/pre-converge-*.sql.gz | sort | tail -1)" | sed "/^COPY public.node /,\$d"' \
    | "${C[@]}" exec -T db sh -c 'psql -q -U aincient -d aincient -c "drop schema public cascade; create schema public;" >/dev/null 2>&1; grep -v transaction_timeout | psql -q -U aincient -d aincient >/dev/null 2>&1'
  [ "$(sql "select (select count(*) > 0 from key_value) || '/' || (select count(*) from node_field_data)")" = "true/0" ] || bad "the half-restored database could not be made"
  printf 'services: {}\n' > "$OVERRIDE"
  up "$NEW_IMAGE"; r="$(result)"; [ "$r" = backups-exist ] || bad "result '$r' instead of backups-exist"
  [ "$(code /)" = 503 ] || bad "/ answers $(code /): half a site is served"
  # The steps from the log, as printed.
  backup="$(app_log | grep -o '/opt/drupal/private/snapshots/pre-converge-[^ ]*' | head -1)"
  app_log | sed -n "s/^\[converge\] *\(gzip -t <backup>.*\|zcat <backup>.*\)$/\1/p" | sed "s#<backup>#$backup#" > /tmp/steps.$$
  [ "$(wc -l < /tmp/steps.$$ | tr -d ' ')" = 2 ] || bad "the log does not name the two steps"
  # Only the first one, and then a restart: still no new site.
  in_app sh -c "$(sed -n 1p /tmp/steps.$$)" >/dev/null 2>&1 || bad "the first step from the log fails"
  "${C[@]}" restart app >/dev/null 2>&1; r="$(result)"; [ "$r" = backups-exist ] || bad "after the first step alone: result '$r' instead of backups-exist"
  in_app sh -c "$(cat /tmp/steps.$$)" >/dev/null 2>&1 || bad "the steps from the log fail"
  rm -f /tmp/steps.$$
  "${C[@]}" restart app >/dev/null 2>&1; updated "refused, and the steps from the log bring the site back"
  fi

  if part other plain-user; then
  echo "== a database user without special rights: the update fails and is rolled back =="
  reset
  "${C[@]}" exec -T db sh -c "psql -q -U aincient -d aincient -c \"create role plain login password 'plain'\" -c 'create database plain owner plain' && psql -q -U aincient -d plain -c 'create extension vector' && pg_dump -U aincient --no-owner --no-comments aincient | grep -v transaction_timeout | psql -q -v ON_ERROR_STOP=1 -U plain -d plain >/dev/null && psql -q -U plain -d plain -c 'create schema theirs' -c 'create table theirs.t (a int)' -c 'insert into theirs.t values (1)'" || bad "the ordinary database could not be made"
  plain() { "${C[@]}" exec -T db psql -At -U plain -d plain -c "$1"; }
  printf 'services:\n  app:\n    environment:\n      DATABASE_URL: pgsql://plain:plain@db/plain\n      HEALTHCHECK_CMD: "false"\n' > "$OVERRIDE"
  up "$NEW_IMAGE"; r="$(result)"; [ "$r" = rolledback ] || bad "result '$r' instead of rolledback"
  [ "$(plain "$CONTENT")" = "$WANT" ] || bad "the content differs"
  [ "$(plain 'select count(*) from theirs.t')" = 1 ] || bad "a schema that is not ours was touched"
  ok "rolled back without special rights, other schemas untouched"

  echo "== an empty database beside backups =="
  printf 'services: {}\n' > "$OVERRIDE"
  "${C[@]}" stop app >/dev/null 2>&1
  sql "drop schema public cascade; create schema public; create extension vector;" >/dev/null 2>&1
  up "$NEW_IMAGE"; r="$(result)"; [ "$r" = backups-exist ] || bad "result '$r' instead of backups-exist"
  [ "$(sql "select count(*) from information_schema.tables where table_schema = 'public'")" = 0 ] || bad "something was installed"
  [ "$(code /)" = 503 ] || bad "/ answers $(code /)"
  ok "refused, nothing installed"
  echo "== a new database volume beside backups (how Manager's restore begins) =="
  "${C[@]}" stop app >/dev/null 2>&1
  sql "drop schema public cascade; create schema public;" >/dev/null 2>&1
  up "$NEW_IMAGE"; r="$(result)"; [ "$r" = ok ] || bad "result '$r' instead of ok"
  [ "$(code /)" = 200 ] || bad "/ answers $(code /)"
  [ -n "$(in_app sh -c 'ls /opt/drupal/private/snapshots/site-before-*' 2>/dev/null)" ] || bad "the backup of the site before is not kept"
  ok "installed, the backup kept"
  fi
  ;;
*) bad "GROUP must be early, late, other or one of their parts" ;;
esac
echo "== all good ($GROUP) =="
