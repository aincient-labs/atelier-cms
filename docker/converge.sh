#!/usr/bin/env bash
#
# AIncient converge — make the site's STATE (database + config) match the CODE
# baked into this image. Idempotent: safe to run on every boot.
#
#   - Empty database      → fresh install from the baked-in config/sync.
#   - Existing database   → snapshot → run pending updates → rebuild → health
#                           check → roll back to the snapshot if anything fails.
#   - Populated database that cannot bootstrap → REFUSE. Never install.
#   - Empty database beside backups of a site → REFUSE. Never install.
#   - An update that was cut off → put its backup back first, then upgrade.
#
# That third state is not a nicety. Until 2026-08-06 the branch was binary and
# asked `drush status` — "can Drupal boot right now?" — so a populated database
# whose site could not boot (e.g. an installed module whose code this image no
# longer ships) was read as "there is no site here" and reinstalled over. It
# reported success, so nothing rolled it back, and it repeated on every restart,
# destroying restored snapshots too. The question that decides this branch must
# be "is the database EMPTY?", which is what database_state() asks.
#
# This is the Drupal-side of the appliance upgrade story. It does NOT pull new
# code — new PHP arrives only as a new image + restart (see docker/README.md).
# The migration engine is still Drupal's own hook_update_N / hook_post_update;
# converge just automates invoking it and wraps it in a snapshot + health gate.
#
set -euo pipefail

# --- Config (override via environment) --------------------------------------
DRUPAL_ROOT="${DRUPAL_ROOT:-/opt/drupal/web}"
DRUSH="${DRUSH:-/opt/drupal/vendor/bin/drush} --root=${DRUPAL_ROOT}"
SNAPSHOT_DIR="${AINCIENT_SNAPSHOT_DIR:-/opt/drupal/private/snapshots}"
PRIVATE_DIR="${AINCIENT_PRIVATE_DIR:-/opt/drupal/private}"
ADMIN_USER="${AINCIENT_ADMIN_USER:-admin}"
ADMIN_PASS="${AINCIENT_ADMIN_PASS:-}"
INSTALL_PROFILE="${AINCIENT_INSTALL_PROFILE:-minimal}"
DB_MAX_WAIT="${AINCIENT_DB_MAX_WAIT:-60}"
# How many pre-converge snapshots to retain (see take_snapshot).
SNAPSHOT_KEEP="${AINCIENT_SNAPSHOT_KEEP:-5}"
# Overridable so tests can stub the health gate.
HEALTHCHECK_CMD="${HEALTHCHECK_CMD:-$(dirname "$0")/healthcheck.sh}"
# Pack seams (§6.6) — overridable so the bats tests can point them at a tmpdir.
PACKS_D="${AINCIENT_PACKS_D:-/opt/drupal/packs.d}"
PACKS_SRC="${AINCIENT_PACKS_SRC:-/opt/drupal/packs}"
PACKS_LINK_DIR="${AINCIENT_PACKS_LINK_DIR:-${DRUPAL_ROOT}/modules/packs}"
# The oldest site version this image will migrate a database from, and where that
# is baked. Overridable so tests can set a floor without rebuilding the image.
UPGRADE_FLOOR_FILE="${AINCIENT_UPGRADE_FLOOR_FILE:-/etc/atelier/upgrade-floor}"
# The State key recording which Atelier version last converged this database.
# The floor is meaningless without it: the image knows what it needs, only the
# site knows where it is coming from.
VERSION_STATE_KEY="aincient.appliance_version"
# The restart fast path: the build fingerprint this image carries, and the State
# key recording the fingerprint that last converged this database.
FINGERPRINT_FILE="${AINCIENT_FINGERPRINT_FILE:-/etc/atelier/build-fingerprint}"
FINGERPRINT_STATE_KEY="aincient.appliance_converged"
# When the updater mounts /shared, converge reports its outcome here so the
# sidecar can tell a healthy upgrade from one that rolled back (the server is
# started either way, so container-start alone can't signal failure).
SHARED_DIR="${AINCIENT_SHARED_DIR:-/shared}"
# What an update leaves for the next start when it is cut off (begin_update).
NOTE_FILE="${PRIVATE_DIR}/converge.note"
TOKEN_STATE_KEY="aincient.appliance_updating"
NOTE_KEYS="'${TOKEN_STATE_KEY}', '${VERSION_STATE_KEY}', '${FINGERPRINT_STATE_KEY}'"
LOCK_FILE="${PRIVATE_DIR}/converge.lock"

log() { printf '[converge] %s\n' "$*"; }
die() { printf '[converge] FATAL: %s\n' "$*" >&2; exit 1; }

# Printed when a first install ends up unhealthy: nothing of a site exists yet.
# The web server is still started (entrypoint.sh) so the state can be inspected;
# the health check has failed, so the container is marked unhealthy.
install_hint() {
  log "----------------------------------------------------------------"
  log "  This first install did not finish. The reason is in the log above."
  log "  A new install needs an empty database volume; nothing was in this"
  log "  one before."
  log "----------------------------------------------------------------"
}

# The backups a person can go back to, newest first, by their full path. The two
# kept under names of their own (keep_as) only where the plain one is gone.
# Sorted by their time, not their name; those of a site before this one go last.
list_backups() {
  local f name stamp group all=''
  for f in "$SNAPSHOT_DIR"/pre-converge-*.sql.gz "$SNAPSHOT_DIR"/unfinished-*.sql.gz "$SNAPSHOT_DIR"/first-try-*.sql.gz "$SNAPSHOT_DIR"/site-before-*.sql.gz; do
    [ -e "$f" ] || continue
    name="${f##*/}"; stamp="$(sed -E 's/^(pre-converge|unfinished|first-try|site-before)-//' <<<"$name")"; group=2
    case "$name" in
      pre-converge-*) ;;
      site-before-*) group=1 ;;
      *) [ ! -e "${SNAPSHOT_DIR}/pre-converge-${stamp}" ] || continue ;;
    esac
    [ "$group" = 2 ] || [ ! -e "${SNAPSHOT_DIR}/pre-converge-${stamp}" ] || continue
    all+="${group} ${stamp} ${f}"$'\n'
  done
  if [ -z "$all" ]; then log "      (none in ${SNAPSHOT_DIR})"; return 0; fi
  while read -r group stamp f; do
    if [ "$group" = 1 ]; then log "      ${f}  (another site, from before this one)"; else log "      ${f}"; fi
  done < <(printf '%s' "$all" | sort -r)
}
# The way that always works, with every backup of every release.
restore_by_hand() {
  log "  By hand, inside the app container, with the newest good backup:"
  list_backups
  # Tested first: a mistyped name must not end in an empty database. With the
  # extension that database still counts as a site's (had_site), should the second
  # line never be run.
  log "      gzip -t <backup> && echo 'DROP SCHEMA public CASCADE; CREATE SCHEMA public; CREATE EXTENSION vector;' | ${DRUSH} sql:cli"
  log "      zcat <backup> | ${DRUSH} sql:cli"
  log "  Then restart the container."
}

have_backups() { compgen -G "$SNAPSHOT_DIR/*.sql.gz" >/dev/null; }

# Record the convergence outcome (ok|rolledback|install-failed|too-old|
# missing-code|unbootable|no-database|no-snapshot|backups-exist|restoring) on the shared volume, if one is mounted. No-op
# otherwise (e.g. the slim curl topology). Anything that is not `ok` makes the
# updater sidecar re-pin the previous image, which is the correct response to
# every refusal here.
#
# Always also written to a container-local file, which the entrypoint reads to
# decide whether this image may serve the site (Manager sites mount no /shared).
LOCAL_RESULT="${AINCIENT_LOCAL_RESULT:-/run/atelier/converge.result}"
#
# Each write is a rename, so a reader (the updater polls the shared file) never
# sees a created-but-empty file. `restoring` is a passing state: readers wait
# for what follows it, unless converge is over (entrypoint.sh, updater.sh).
write_result() {
  # Run inside a container that shows the maintenance page (Manager's restore).
  [ "$1" != "ok" ] || rm -f "${AINCIENT_MAINTENANCE_FLAG:-/run/atelier/maintenance}" 2>/dev/null || true
  mkdir -p "$(dirname "$LOCAL_RESULT")" 2>/dev/null || true
  write_atomically "$LOCAL_RESULT" "$1"
  [ -d "$SHARED_DIR" ] || return 0
  write_atomically "${SHARED_DIR}/converge.result" "$1"
}
write_atomically() {
  printf '%s' "$2" > "$1.tmp" 2>/dev/null && mv -f "$1.tmp" "$1" 2>/dev/null || true
}

# Noted (container-locally, beside the result) when the database was last
# converged by this very version: a failed full converge then rolls back to data
# that is this version's own, and entrypoint.sh serves it rather than the
# maintenance page. Only a release stamp counts; `dev` and unstamped builds
# cannot tell, so they never note it.
note_same_version() {
  local site stamp="${ATELIER_VERSION:-}"
  # Of an earlier converge in this container: another backup may be in place now.
  rm -f "$(dirname "$LOCAL_RESULT")/same-version" 2>/dev/null || true
  case "$stamp" in ''|dev) return 0 ;; esac
  site="$(recorded_version)"
  [ "$site" = "$stamp" ] || return 0
  mkdir -p "$(dirname "$LOCAL_RESULT")" 2>/dev/null || true
  : > "$(dirname "$LOCAL_RESULT")/same-version" 2>/dev/null || true
}

# --- Helpers ----------------------------------------------------------------

# True once the database is reachable (settings.php reads creds from the env).
db_ready() { $DRUSH sql:query 'SELECT 1;' >/dev/null 2>&1; }

# True once Drupal is installed and bootstraps cleanly.
#
# NOTE what this is and is not. It answers "can Drupal boot?", which is the right
# question for "may we run updatedb" and the WRONG question for "may we install".
# A populated database whose code is missing answers false here. Never branch to
# anything destructive on this predicate — use database_state().
site_installed() {
  # Read whole, then searched: `drush … | grep -q` under pipefail can fail on a
  # SIGPIPE when grep stops early, and this answer picks the branch.
  local answer
  answer="$($DRUSH status --field=bootstrap 2>/dev/null || true)"
  grep -qi 'Successful' <<<"$answer"
}

# --- Is there data here? ------------------------------------------------------
#
# The only question allowed to authorise an install. Bootstrap-free by necessity:
# the state we most need to detect (data present, site unbootable) is exactly the
# state in which nothing that boots Drupal can answer anything.

# Echo the number of tables in the site's schema, or fail when the question can't
# be answered. The excluded schemas are the server's own catalogs.
table_count() {
  local out
  out="$($DRUSH sql:query \
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND table_schema NOT IN ('pg_catalog', 'information_schema');" \
    2>/dev/null)" || return 1
  out="$(printf '%s' "$out" | grep -oE '[0-9]+' | head -1)"
  [ -n "$out" ] || return 1
  printf '%s' "$out"
}

# Echo `empty`, `populated`, or `unknown` when the database gives no answer: only
# a database that says so itself is empty.
#
# If the count fails, ask instead whether `key_value` is there, a table every
# installed Drupal site has and no empty database does. The incident database
# still had it even though the site could not boot.
database_state() {
  local n
  if n="$(table_count)"; then
    if [ "$n" -eq 0 ]; then printf 'empty'; else printf 'populated'; fi
    return 0
  fi
  case "$(key_value_table)" in
    '') printf 'unknown' ;;
    none) printf 'empty' ;;
    *) printf 'populated' ;;
  esac
}
# Its name, `none`, or nothing when the database does not answer.
key_value_table() {
  $DRUSH sql:query "SELECT 'kv:' || coalesce(to_regclass('key_value')::text, 'none');" 2>/dev/null | grep -o 'kv:.*' | sed 's/^kv://' | tr -d '[:space:]' || true
}
# entrypoint.sh tries again on this result. Manager up to 0.19 takes the first FATAL of a
# start for the reason it failed, so the first tries don't say that word.
no_answer() {
  local why="${1:-the database stopped answering; nothing was changed}"
  write_result no-database
  if [ "${AINCIENT_CONVERGE_TRY:-9}" -ge 4 ]; then die "$why"; fi
  log "$why"
  exit 1
}

# PostgreSQL is the only database Atelier runs on (0646). Asked before anything
# reads or writes the database, so a refusal costs nothing. Prints the scheme
# only: the URL holds the password.
require_postgres() {
  case "${DATABASE_URL:-pgsql://}" in
    pgsql:*|postgres:*|postgresql:*) return 0 ;;
  esac
  log "Atelier needs PostgreSQL, and DATABASE_URL points at: ${DATABASE_URL%%:*}"
  log "YOUR DATABASE HAS NOT BEEN TOUCHED."
  write_result unbootable
  die "refusing a database that is not PostgreSQL"
}

wait_for_db() {
  local waited=0
  until db_ready; do
    if [ "$waited" -ge "$DB_MAX_WAIT" ]; then
      no_answer "database not reachable after ${DB_MAX_WAIT}s"
    fi
    log "waiting for database… (${waited}s)"
    sleep 2; waited=$((waited + 2))
  done
  log "database is reachable"
}

# Activate the pgvector extension so `vector`-typed columns are usable the moment
# any module needs them. Idempotent (CREATE EXTENSION IF NOT EXISTS); runs on
# every boot, before an upgrade and after an install. The db image (pgvector/pgvector:pg16-trixie) ships
# the extension files; the `aincient` DB user owns its database, so it may create
# the extension. Not fatal: nothing uses vector yet (search integration is
# deferred — see plans/pgvector.md), so a failure here warns rather than
# gating boot.
# Whether Atelier has been in this database before, however empty it is now: only the
# line below creates the extension. Without an answer it counts as yes.
HAD_SITE=1
had_site() {
  case "$($DRUSH sql:query "SELECT 'vector:' || count(*) FROM pg_extension WHERE extname = 'vector';" 2>/dev/null)" in
    *vector:0*) HAD_SITE=0 ;;
  esac
}
ensure_pgvector() {
  if $DRUSH sql:query 'CREATE EXTENSION IF NOT EXISTS vector;' >/dev/null 2>&1; then
    log "pgvector extension present"
  else
    log "WARN: could not create the pgvector extension (continuing)"
  fi
}

# Rebuild indexes when the db image's C library changed under the data. Text is
# sorted by glibc's collation, so a new glibc (bookworm 2.36 → trixie 2.41 when
# the db image moved to pg16-trixie, cms #86) can order strings differently from
# the indexes built before it — lookups miss rows, unique indexes stop catching
# duplicates. Postgres records each database's collation version and warns on a
# mismatch; this answers the warning: REINDEX, then record the new version.
#
# Version-agnostic and on EVERY start (a fast restart too): the db image can
# change without the app image changing, and any future base move is covered
# without anyone predicting it. A matching database costs one query. template0
# has no recorded version and is left alone. Not fatal: a failed REINDEX (e.g. a
# unique index whose values now collide) leaves the site as it ran before and the
# version unrefreshed, so the next start tries again and the warning stays loud.
refresh_collation_versions() {
  local stale d
  if ! stale="$($DRUSH sql:query "SELECT string_agg(quote_ident(datname), ' ') FROM pg_database WHERE datcollversion IS NOT NULL AND datcollversion <> pg_database_collation_actual_version(oid);" 2>/dev/null)"; then
    log "WARN: could not read the database collation versions (continuing)"
    return 0
  fi
  stale="$(printf '%s' "$stale" | tr -d '\r' | xargs)"
  [ -n "$stale" ] || return 0
  log "the database's collation library changed (${stale}) → rebuilding indexes"
  if ! $DRUSH sql:query 'REINDEX DATABASE;' >/dev/null 2>&1; then
    log "WARN: REINDEX DATABASE failed; collation versions NOT refreshed, the next start retries"
    return 0
  fi
  for d in $stale; do
    $DRUSH sql:query "ALTER DATABASE ${d} REFRESH COLLATION VERSION;" >/dev/null 2>&1 \
      || log "WARN: could not refresh the collation version of ${d}"
  done
  log "indexes rebuilt; collation versions refreshed"
}

# --- Installed modules whose code this image no longer carries ---------------
#
# THE HAZARD THE VERSION FLOOR CANNOT REACH. A release that drops a package
# deletes the module's code, and a site that still has that module INSTALLED can
# no longer boot: Drupal resolves every installed extension's path at container
# compile time and fatals on the one it cannot find, before `updatedb` or `cim`
# get a chance to uninstall it. The floor is the general answer to "this state is
# too old", but it compares VERSIONS — and the sites most exposed here are on
# `edge` builds, whose `edge+<sha>` stamp has no position in the version order at
# all. Nothing version-shaped can gate them.
#
# This check needs no version: it asks the state and the filesystem directly, so
# it also covers every FUTURE release that removes a module without anyone having
# to predict which one. Concretely, it is what stands between a pre-0.1.0 `edge`
# install (which still has `ai`, `ai_agents`, `ai_provider_*` installed) and the
# release that finally drops those packages.
#
# BOOTSTRAP-FREE, and it has to be: the very condition it detects is the one that
# makes bootstrapping impossible, so `drush pm:list` would fatal instead of
# reporting. It reads `core.extension` out of the config table with `sql:query`
# (credentials only) and compares against the `*.info.yml` files on disk.

# Echo every installed extension name, one per line. Exit 3 when the answer can't
# be read at all — the caller treats that as "unknown", never as "nothing missing".
#
# `convert_from` asks Postgres for the serialized blob AS TEXT. `config.data` is a
# bytea, which otherwise comes back as `\x<hex>` and would need decoding; getting
# text out of the query instead of decoding it afterwards is what keeps this to
# grep, with no PHP and no hex tooling in the path. On a non-Postgres database the
# function doesn't exist, the query fails, and the check reports "unknown" and
# stands aside — the same way ensure_pgvector is Postgres-only.
installed_extensions() {
  local raw
  raw="$($DRUSH sql:query \
    "SELECT convert_from(data, 'UTF8') FROM config WHERE name = 'core.extension';" \
    2>/dev/null)" || return 3
  [ -n "$raw" ] || return 3
  # core.extension serializes as {module: {name: weight}, theme: {name: weight},
  # profile: "name"} — so every `s:LEN:"name";i:WEIGHT;` pair in it is an
  # extension name, and nothing else in it has that shape. Matching all of them
  # covers themes as well as modules, which is the same hazard for the same
  # reason. Names are `[a-z0-9_]` by Drupal's own rule.
  local names
  names="$(printf '%s' "$raw" | grep -oE 's:[0-9]+:"[a-z0-9_]+";i:[0-9]+;' \
    | sed -e 's/^s:[0-9]*:"//' -e 's/";i:[0-9]*;$//')"
  [ -n "$names" ] || return 3
  printf '%s\n' "$names"
}

# Echo every extension name this image actually ships, one per line. Deliberately
# not `find -printf` (GNU-only): the basename is stripped with sed so this runs
# anywhere, including the busybox find in the bats test image.
# Mounted packs are symlinks in $PACKS_LINK_DIR, which a plain find does not
# enter, so that directory alone is walked with -L.
available_extensions() {
  {
    find "$DRUPAL_ROOT" -name '*.info.yml' 2>/dev/null
    if [ -d "$PACKS_LINK_DIR" ]; then find -L "$PACKS_LINK_DIR" -name '*.info.yml' 2>/dev/null; fi
  } | sed -e 's|.*/||' -e 's/\.info\.yml$//' | sort -u
}

# Refuse, without side effects, if any installed module's code is gone.
check_installed_code_present() {
  local installed missing
  if ! installed="$(installed_extensions)"; then
    log "WARN: could not read the installed module list, so a module whose code is"
    log "WARN: missing from this image would not be caught here. Continuing."
    return 0
  fi

  # `comm -23` = in the installed list, not in what this image ships.
  missing="$(comm -23 <(printf '%s\n' "$installed" | sort -u) <(available_extensions) | tr -d '\r')"
  [ -n "$missing" ] || return 0

  log "----------------------------------------------------------------"
  log "  REFUSING TO UPGRADE — this image is missing code your site uses."
  log ""
  log "  These modules are installed on your site, but this release no longer"
  log "  contains them:"
  printf '%s\n' "$missing" | while IFS= read -r m; do
    [ -n "$m" ] && log "      ${m}"
  done
  log ""
  log "  Drupal cannot start without an installed module's code, so it cannot"
  log "  uninstall them from here either — that has to happen on a version that"
  log "  still ships them."
  log ""
  log "  Go back to the version you were running (or the newest release older"
  log "  than this one), let it start and converge — it will uninstall these as"
  log "  part of applying its own configuration — then upgrade again:"
  log ""
  log "      AINCIENT_IMAGE=<the previous image> docker compose up -d"
  log ""
  log "  YOUR DATABASE HAS NOT BEEN TOUCHED. Nothing was migrated, so running the"
  log "  previous image again is a clean revert."
  log "----------------------------------------------------------------"
  write_result missing-code
  die "refusing to migrate: installed modules absent from this image ($(printf '%s' "$missing" | tr '\n' ' '))"
}

# --- Shared drafts -----------------------------------------------------------
#
# Several people on one draft of a page (apps/cms docs/shared-drafts.md). Pages an
# older release wrote are made ready for it on every install and upgrade: a site may
# have run an older release in between. It needs the revision fields that updatedb and
# config:import bring, so it runs after them, and before the cache rebuild and the
# health check.
#
# There is no other way to edit a page (0656), so where it never worked the install or
# upgrade fails: an upgrade rolls back, and the site keeps editing on its old version.
# Where it worked before, people have work in the drafts: that is only a warning, and
# the build is not recorded as converged, so the next start tries again.
# One fresh install in 28 finished without the column that records the language a
# version was saved for (2026-12-25, cause unknown), and nothing adds it later: the
# update that would counts as done. So look, and run that update's own code, which
# does nothing where the field is there. Silent where the answer cannot be read.
language_column_missing() {
  local n
  n="$($DRUSH sql:query "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'node_field_revision' AND column_name = 'revision_graph_branch';" 2>/dev/null | tr -d '[:space:]')" || return 1
  [ "$n" = "0" ]
}
ensure_language_column() {
  language_column_missing || return 0
  log "WARNING: the pages have no field for the language of a version; adding it"
  $DRUSH php:eval '\Drupal::moduleHandler()->loadInclude("revision_graph", "install"); echo revision_graph_update_11001(), "\n", revision_graph_update_11002(), "\n";' || true
  if language_column_missing; then
    log "WARNING: the field could not be added"
  else
    log "the field was added"
  fi
}
SHARED_DRAFTS_OWED=0
prepare_shared_drafts() {
  local said
  ensure_language_column
  if said="$($DRUSH aincient:prepare-shared-drafts)"; then
    log "$said"
    return 0
  fi
  case "$said" in
    *"an earlier run was"*)
      SHARED_DRAFTS_OWED=1
      log "WARNING: pages written by an older release could not be made ready for shared drafts: such a page may open at an earlier version. The next start tries again." ;;
    *)
      log "ERROR: the pages could not be made ready for shared drafts"
      return 1 ;;
  esac
}

# --- Branch 1: fresh install ------------------------------------------------
#
# `site:install` DROPS EVERY TABLE. This function is the whole blast radius of
# this script, so it re-asks the only question that authorises it rather than
# trusting its caller — a caller can be rewritten, and the 2026-08-06 incident is
# precisely a caller that asked the wrong question. Nothing here is expected to
# fire; if it ever does, someone has reintroduced the bug and the die() is the
# difference between a bug report and a destroyed site.
#
# There is deliberately no snapshot on this path. A snapshot is what you take
# before a destructive step you intend to run; here the destructive step is
# refused outright unless there is provably nothing to lose.
fresh_install() {
  local now
  now="$(database_state)"
  [ "$now" != "unknown" ] || no_answer
  if [ "$now" != "empty" ]; then
    log "----------------------------------------------------------------"
    log "  ABORTING — asked to install over a database that is not empty."
    log "  This is a bug in converge.sh, not a state you can be in legitimately."
    log "  Nothing has been changed. Report this with the log above."
    log "----------------------------------------------------------------"
    write_result unbootable
    die "refusing to install over a non-empty database"
  fi

  # An emptied database beside backups is a site in the middle of a restore (an
  # older release's rollback, Manager's), not a new one. Emptying leaves the
  # extension (had_site). A new database volume has none: there Atelier installs, as
  # it always did, because Manager's restore onto a new volume begins like that.
  # The newest backup of the site before is then kept under a name of its own.
  if have_backups && [ "$HAD_SITE" = "1" ]; then
    log "----------------------------------------------------------------"
    log "  REFUSING TO INSTALL — the database is empty, but there are backups"
    log "  of a site here. Nothing has been changed."
    log ""
    log "  If Atelier Manager was restoring a backup, start that restore again."
    log "  Otherwise:"
    restore_by_hand
    log ""
    log "  To start a new site instead, move these files away first."
    log "----------------------------------------------------------------"
    write_result backups-exist
    die "refusing to install a new site beside the backups of another"
  fi
  if have_backups; then
    local newest
    newest="$(ls -1 "$SNAPSHOT_DIR"/pre-converge-*.sql.gz 2>/dev/null | sort | tail -1)" || true
    [ -z "$newest" ] || ln -f "$newest" "${newest/pre-converge-/site-before-}" 2>/dev/null || true
    log "WARN: this is a new, empty database, but there are backups of a site here. A new"
    log "      site is installed; the backups stay:"
    list_backups
  fi

  log "empty database → fresh install"
  INSTALLING=1

  # Never ship a known default credential. If the operator did not pin
  # AINCIENT_ADMIN_PASS, mint a random one and surface it (log + a private file)
  # so the site is not born with admin/admin.
  local generated=0
  if [ -z "$ADMIN_PASS" ]; then
    # 20 alnum chars from the kernel CSPRNG. Read a fixed 256-byte chunk first so
    # the `head -c`/`tr`/`cut` pipeline never SIGPIPEs under `set -o pipefail`,
    # and depend on nothing beyond coreutils (no openssl in minimal images).
    ADMIN_PASS="$(head -c 256 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | cut -c1-20)"
    generated=1
  fi

  # Install straight from the baked-in config/sync (install-from-config), NOT by
  # re-applying the recipe. config/sync is the appliance's desired state: it ships
  # the full AIncient site incl. the branded aincient_theme as the default front
  # end (the recipe leaves Olivero default + unbranded). The recipe is dev/demo
  # only now. See .dev DECISIONS 2026-06-16 "Appliance installs from config/sync".
  $DRUSH site:install "$INSTALL_PROFILE" --existing-config -y \
    --account-name="$ADMIN_USER" \
    --account-pass="$ADMIN_PASS" \
    --site-name="Atelier"
  # Not before: cut off without a table, the next start must still see a new
  # database (had_site).
  ensure_pgvector

  if [ "$generated" = "1" ]; then
    mkdir -p "$PRIVATE_DIR"
    printf '%s\n' "$ADMIN_PASS" > "${PRIVATE_DIR}/INITIAL_ADMIN_PASSWORD"
    chmod 600 "${PRIVATE_DIR}/INITIAL_ADMIN_PASSWORD" 2>/dev/null || true
    log "================================================================"
    log "  A random admin password was generated for '${ADMIN_USER}' (not logged)."
    log "  Saved to ${PRIVATE_DIR}/INITIAL_ADMIN_PASSWORD — change it after first login."
    log "================================================================"
  fi
  # On a cold first boot the module/extension registry is stale right after
  # install-from-config, so a follow-up pm:install can't see node/aincient_pages
  # as installed and tries to re-install them (PreExistingConfigException). Clear
  # caches first so the registry reflects the just-imported config.
  $DRUSH cache:rebuild

  # Seed the out-of-box branded front door. aincient_demo is deliberately NOT in
  # config/sync (it's one-shot showcase content — see its .install docstring), so
  # install-from-config doesn't enable it. Enable it explicitly here, exactly as
  # the recipe did: hook_install composes the branded homepage and repoints
  # page.front at it. Idempotent + cleanly uninstallable. Tolerate its absence so
  # a demo-less build still converges (log the reason rather than swallowing it).
  if demo_out="$($DRUSH pm:install aincient_demo -y 2>&1)"; then
    log "seeded the branded demo homepage (aincient_demo)"
  else
    log "WARN: demo seed skipped (site installs unbranded front page). drush said:"
    printf '%s\n' "$demo_out" | sed 's/^/[converge]   /'
  fi

  # Nothing is lost yet, and nobody could edit a page on such a site: say so now.
  if ! prepare_shared_drafts || language_column_missing; then
    die "the install is incomplete: its pages are not ready for shared drafts"
  fi

  $DRUSH cache:rebuild
  log "fresh install complete (from config/sync)"
}

# --- The upgrade floor ------------------------------------------------------
#
# A release can reach a point where it CANNOT migrate arbitrarily old state: the
# clearest case is a release that deletes code a still-pending update needs (drop
# `drupal/ai` from composer.json and the hook_update_N that uninstalls it is gone
# with it, so a site that never ran it can never run it here). Before this guard
# such an upgrade was still attempted: updatedb or the health check failed, the
# database rolled back, and the operator got a stack trace with no path forward.
#
# So each image DECLARES the oldest version it can migrate from, and refuses
# anything older BEFORE it touches the database — naming the waypoint to go
# through. The manager plans that route automatically (`atelier app update` walks
# the chain), but the manager is not the only way in: people run `docker compose
# pull` and re-run install.sh, and for them this refusal IS the instruction.
#
# It is a REFUSAL, not a rollback: nothing has been changed, so the recovery is
# simply to run the old image again. Recorded as its own converge.result so the
# updater sidecar can tell it apart from a migration that actually broke.

# The floor this image declares, or empty if it declares none. Comments and
# whitespace stripped, so the file can document itself.
upgrade_floor() {
  if [ -n "${AINCIENT_UPGRADE_FLOOR:-}" ]; then
    printf '%s' "$AINCIENT_UPGRADE_FLOOR"
    return 0
  fi
  [ -f "$UPGRADE_FLOOR_FILE" ] || return 0
  sed -e 's/#.*//' -e '/^[[:space:]]*$/d' "$UPGRADE_FLOOR_FILE" \
    | head -1 | tr -d '[:space:]'
}

# The version that last converged this database, or empty if none is recorded.
recorded_version() {
  $DRUSH state:get "$VERSION_STATE_KEY" --format=string 2>/dev/null | tr -d '[:space:]'
}

# Echo $1 as a bare comparable release (leading `v` dropped, `+build.metadata`
# stripped), or nothing at all when it isn't one.
#
# The build metadata is what makes an EDGE build comparable. A rolling build is
# stamped `<last release tag>+edge.<sha7>` (e.g. `v0.5.1+edge.a1b2c3d`): it is
# built from a commit descended from v0.5.1, so it provably contains everything
# 0.5.1 shipped, and comparing it AS 0.5.1 is truthful and conservative — the
# unreleased work on top simply doesn't count towards a floor. Before this, edge
# stamps read `edge+<sha7>`, which has no position in the version order at all,
# so no floor could gate the very installs most exposed to one (see
# plans/channel-hardening.md).
#
# `dev` and an unstamped build still have no position, which is correct.
release_version() {
  local v="${1#v}"
  v="${v%%+*}"
  case "$v" in
    '' | *[!0-9.]*) return 0 ;;
  esac
  printf '%s' "$v"
}

# True when release $1 is strictly older than release $2.
version_lt() {
  [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -1)" = "$1" ]
}

# Record which version converged this database — the other half of the floor.
#
# Called only after the branch SUCCEEDED, so a rolled-back upgrade leaves the
# previous value in place. That is automatic rather than careful: the rollback
# restores a snapshot taken before this ran, and the value lives in that snapshot.
#
# An unstamped build (`dev`, or no stamp at all) records NOTHING. Absence already
# means "no released version has converged this site", which is exactly what a
# local build leaves behind, and a recorded 'dev' would only be a value the floor
# check has to special-case a second time.
record_version() {
  local stamp="${ATELIER_VERSION:-}"
  [ -n "$stamp" ] && [ "$stamp" != "dev" ] || return 0
  $DRUSH state:set "$VERSION_STATE_KEY" "$stamp" >/dev/null 2>&1 \
    && log "recorded this site as converged at ${stamp}" \
    || log "WARN: could not record the converged version (${stamp})"
}

# Refuse, loudly and without side effects, if this site is below the floor.
check_upgrade_floor() {
  local floor site
  floor="$(release_version "$(upgrade_floor)")"
  # No floor declared (or a local build with an unparseable one) → migrate as
  # before. The floor only ever ADDS a refusal; it can't gate the common path.
  [ -n "$floor" ] || return 0

  site="$(recorded_version)"
  if [ -z "$site" ]; then
    # Converged by an image from before this recording existed. We can't place
    # it in the version order, and refusing every unrecorded site would strand
    # installs that are perfectly current, so proceed under the snapshot: the
    # rollback is the net that was there all along. The manager covers this gap
    # from outside — it reads the version LABEL of the image already on the host,
    # which is recorded whether or not the site ever wrote State.
    log "WARN: this site has no recorded Atelier version, so the upgrade floor"
    log "WARN: (>= ${floor}) can't be verified. Continuing under the snapshot."
    return 0
  fi

  local comparable
  comparable="$(release_version "$site")"
  if [ -z "$comparable" ]; then
    log "site last converged at '${site}', an unreleased build — no position in the"
    log "version order, so the floor (>= ${floor}) can't be checked. Continuing."
    return 0
  fi

  version_lt "$comparable" "$floor" || return 0

  log "----------------------------------------------------------------"
  log "  REFUSING TO UPGRADE — this site is too old for this release."
  log ""
  log "    this site last converged at:  ${site}"
  log "    this image can migrate from:  ${floor} or newer"
  log ""
  log "  Upgrade to ${floor} FIRST, then to this version. With the manager"
  log "  this is one command, which walks the whole route for you:"
  log ""
  log "      atelier app update"
  log ""
  log "  By hand, run the waypoint image, let it converge, then come back:"
  log ""
  log "      AINCIENT_IMAGE=ghcr.io/aincient-labs/atelier-cms:v${floor} \\"
  log "        docker compose up -d"
  log ""
  log "  YOUR DATABASE HAS NOT BEEN TOUCHED. Nothing was migrated and there is"
  log "  nothing to restore — running the previous image again is a clean revert."
  log "----------------------------------------------------------------"
  write_result too-old
  die "refusing to migrate a ${site} site with an image that requires >= ${floor}"
}

# --- Branch 2: upgrade existing site ----------------------------------------
# Snapshot to a TIMESTAMPED file, keeping the last SNAPSHOT_KEEP. It used to be a
# single fixed `pre-converge.sql.gz`, overwritten by every converge — so during an
# incident, where the user restarts repeatedly, each attempt destroyed the copy
# taken before the previous one. The one file you want is the oldest.
#
# Written under another name and moved when complete, so a cut-off dump never
# lies among the good ones. Nothing has been changed yet when this fails.
take_snapshot() {
  mkdir -p "$SNAPSHOT_DIR"
  rm -f "${SNAPSHOT_DIR:?}"/pre-converge-*.part.gz
  if ! room_for_snapshot; then
    write_result no-snapshot
    die "no room for the backup before the update; nothing was changed"
  fi
  SNAPSHOT_FILE="${SNAPSHOT_DIR}/pre-converge-$(date -u +%Y%m%d-%H%M%S).sql.gz"
  log "snapshotting database → ${SNAPSHOT_FILE}"
  local part="${SNAPSHOT_FILE%.gz}.part"
  # A restore must run without a single error, also as an ordinary database user
  # beside other people's data: no DROP statements (--create-db omits them), no
  # comments on extensions, and only what is ours, the schema `public`.
  local foreign
  if ! foreign="$(foreign_schemas)"; then
    write_result no-snapshot
    die "the database has a schema that cannot be left out of the backup (only a-z, 0-9 and _ in its name can), or does not say; nothing was changed"
  fi
  if ! { $DRUSH sql:dump --gzip --create-db --extra-dump="--no-comments --no-publications --no-subscriptions${foreign}" --result-file="$part" >/dev/null \
      && gzip -t "${part}.gz" && mv "${part}.gz" "$SNAPSHOT_FILE"; }; then
    rm -f "${SNAPSHOT_DIR:?}"/pre-converge-*.part.gz
    write_result no-snapshot
    die "the backup before the update could not be written; nothing was changed"
  fi
  to_disk "$SNAPSHOT_FILE"
  # The backup from before the first try outlives the later tries.
  compgen -G "$SNAPSHOT_DIR/first-try-*.sql.gz" >/dev/null || keep_as first-try
  prune_snapshots
}

# A second name for the backup (a hard link, no second copy), one that no
# release's clean-up of pre-converge-* files touches.
keep_as() {
  local kept="${SNAPSHOT_FILE/pre-converge-/$1-}"
  ln -f "$SNAPSHOT_FILE" "$kept" 2>/dev/null || return 0
  if [ "$1" = unfinished ]; then SNAPSHOT_FILE="$kept"; fi
}

# ` --exclude-schema=…` for every schema that is not ours. Fails when one cannot be
# named: a backup with a foreign schema in it could never be restored beside it.
foreign_schemas() {
  local names
  names="$($DRUSH sql:query "SELECT 'schemas:' || coalesce(string_agg(nspname, ' '), '') || ':end' FROM pg_namespace WHERE nspname NOT IN ('public', 'information_schema') AND nspname !~ '^pg_';" 2>/dev/null | grep -o 'schemas:.*:end')" || return 1
  names="${names#schemas:}"; names="${names%:end}"
  [[ "$names" =~ ^[a-z0-9_\ ]*$ ]] || return 1
  [ -z "$names" ] || printf ' --exclude-schema=%s' $names
}

# Whether the backup fits: the size of the last one and half as much again, or a
# third of the database when there is none. Says how much is missing. A size
# that cannot be read does not stop an update: a failed dump will.
room_for_snapshot() {
  local last free need
  last="$(ls -1 "$SNAPSHOT_DIR"/pre-converge-*.sql.gz 2>/dev/null | sort | tail -1)" || true
  if [ -n "$last" ]; then
    need=$(( $(wc -c < "$last") * 3 / 2 / 1024 ))
  else
    need="$($DRUSH sql:query 'SELECT pg_database_size(current_database()) / 3 / 1024;' 2>/dev/null | grep -oE '[0-9]+' | head -1)" || true
  fi
  free="$(df -Pk "$SNAPSHOT_DIR" 2>/dev/null | awk 'NR==2 {print $4}')" || true
  case "${need:-x}${free:-x}" in *[!0-9]*) return 0 ;; esac
  [ "$free" -lt "$need" ] || return 0
  log "----------------------------------------------------------------"
  log "  NOT UPDATED — the disk is too full for the backup before the update."
  log ""
  log "    needed for the backup:  $(( need / 1024 + 1 )) MB"
  log "    free:                   $(( free / 1024 )) MB"
  log ""
  log "  Make room (at least $(( (need - free) / 1024 + 1 )) MB more), then restart the container."
  log "  Your site is unchanged; the version before runs it as it was."
  log "----------------------------------------------------------------"
  return 1
}

# Keep the newest SNAPSHOT_KEEP pre-converge dumps; delete older ones. Names sort
# chronologically (UTC, fixed width), so `ls` order is age order; the one just
# taken stays even when the clock was set back. Best-effort: failing to prune
# must never fail a converge.
prune_snapshots() {
  local old f
  old="$(ls -1 "$SNAPSHOT_DIR"/pre-converge-*.sql.gz 2>/dev/null \
    | sort -r | tail -n +"$((SNAPSHOT_KEEP + 1))")" || return 0
  [ -n "$old" ] || return 0
  while IFS= read -r f; do
    if [ "$f" != "$SNAPSHOT_FILE" ] && rm -f "$f"; then log "pruned old snapshot $(basename "$f")"; fi
  done <<<"$old"
}

# --- The note: an update that has begun and not ended --------------------------
#
# A container can be killed at any moment of an update (a reboot, `docker stop`,
# too little memory). What it was doing then lies in two places that survive it:
#
#   - $NOTE_FILE on the private volume: the backup to go back to and the version
#     that wrote the data;
#   - the same token in the database, and with it no word any more on which build
#     converged this database.
#
# Both together mean "half updated". Every other state of the database says so by
# itself: the backup put back has no token; a database restored by a person has
# none; and an older release that ran in between has written its own version, so
# what people did there since is not thrown away for an old backup.
#
# The token is written after the backup is complete and before the first change.
# Restoring is one transaction, so the token disappears with the last table.
write_note() {
  printf '%s\n' "$2" > "$1.tmp" && to_disk "$1.tmp" && mv -f "$1.tmp" "$1" && to_disk "$(dirname "$1")"
}
to_disk() { sync "$1" 2>/dev/null || sync || true; }
noted() { sed -n "s/^$1=//p" "$NOTE_FILE" 2>/dev/null | head -1; }

begin_update() {
  local token
  token="$(head -c 512 /dev/urandom | LC_ALL=C tr -dc 'a-f0-9' | cut -c1-20)"
  keep_as unfinished
  write_note "$NOTE_FILE" "token=${token}
backup=$(basename "$SNAPSHOT_FILE")
version=$(recorded_version)" || { write_result no-snapshot; die "the note about this update could not be written; nothing was changed"; }
  # State is cached as a whole; an older release must not find its fingerprint
  # there and take the site for its own.
  $DRUSH sql:query "BEGIN; DELETE FROM key_value WHERE collection = 'state' AND name IN (${NOTE_KEYS}); INSERT INTO key_value (collection, name, value) VALUES ('state', '${TOKEN_STATE_KEY}', convert_to('s:${#token}:\"${token}\";', 'UTF8')); DO \$\$ BEGIN IF to_regclass('cache_bootstrap') IS NOT NULL THEN DELETE FROM cache_bootstrap WHERE cid = 'state'; END IF; END \$\$; COMMIT;" >/dev/null || true
  # Drush does not report a failed statement, so look.
  local state
  state="$(update_state)"
  if [ "$state" != "unfinished" ]; then
    # No answer: it may be marked. The note stays, and the next try begins with
    # the backup; the site must not be served and worked on until then.
    [ "$state" != "unknown" ] || no_answer
    forget_update
    write_result no-snapshot
    die "the database could not be marked as being updated; nothing was migrated"
  fi
  # For the updater: from here on the data is not the old image's any more.
  [ ! -d "$SHARED_DIR" ] || : > "${SHARED_DIR}/converge.updating" 2>/dev/null || true
}

# What the note and the database say together: `unfinished` (they agree, or the
# data is not complete), `other` (complete data that is not what that update
# left), or `unknown` (no answer).
#
# An older release's rollback empties the database and fills it again step by step.
# Killed in between it leaves neither, and what it would have restored is the
# half-updated state. Keys are made after all rows are in, so the key of `users`,
# one of the last, says that the data is complete.
update_state() {
  local token found
  token="$(noted token)"
  found="$($DRUSH sql:query "SELECT 'note:' || coalesce(string_agg(name || ':' || convert_from(value, 'UTF8'), '|'), '') || ':end:' || EXISTS (SELECT 1 FROM pg_index WHERE indrelid = to_regclass('users') AND indisprimary) FROM key_value WHERE collection = 'state' AND name IN (${NOTE_KEYS});" 2>/dev/null | grep -oE 'note:.*:end:(true|false)')" || true
  case "$found" in
    '') if [ "$(key_value_table)" = "none" ]; then printf 'unfinished'; else printf 'unknown'; fi ;;
    "note:${TOKEN_STATE_KEY}:s:${#token}:\"${token}\";:end:"*) printf 'unfinished' ;;
    *:end:true) printf 'other' ;;
    *) printf 'unfinished' ;;
  esac
}

# The update has ended well: the version goes back to where it stood (main()
# records this image's over it), then the token goes, then the note.
end_update() {
  local version
  version="$(noted version)"
  if [ -n "$version" ]; then $DRUSH state:set "$VERSION_STATE_KEY" "$version" >/dev/null; fi
  $DRUSH state:delete "$TOKEN_STATE_KEY" >/dev/null
  forget_update
  rm -f "${SNAPSHOT_DIR:?}"/first-try-*.sql.gz
}
# The note goes first: without it the second name of the backup means nothing.
forget_update() {
  rm -f "$NOTE_FILE" "${SHARED_DIR}/converge.updating"
  rm -f "${SNAPSHOT_DIR:?}"/unfinished-*.sql.gz
}

# Without a note, a database that is only half there: somebody else's restore (an
# older release's rollback, Manager's, one by hand) goes table by table and was cut
# off, or a first install was. All tables can be there and Drupal can start, with
# pages and accounts missing. Which backup it was to be is not known here, and the
# newest one of ours can be months old: a person decides.
refuse_half_database() {
  local table state
  table="$(key_value_table)"
  [ -n "$table" ] || no_answer
  if [ "$table" = "none" ]; then
    state="$(database_state)"
    [ "$state" = "populated" ] || return 0
  else
    state="$(update_state)"
    [ "$state" != "unknown" ] || no_answer
    [ "$state" = "unfinished" ] || return 0
  fi
  log "----------------------------------------------------------------"
  log "  THE DATABASE IS NOT COMPLETE. Nothing has been changed."
  log ""
  if have_backups; then
    log "  A restore was cut off. If Atelier Manager was restoring a backup, start"
    log "  that restore again. Otherwise:"
    restore_by_hand
  else
    log "  A first install was cut off, and there is no backup of a site here. A new"
    log "  install needs an empty database volume. If somebody was restoring a"
    log "  backup, restore it again."
  fi
  log "----------------------------------------------------------------"
  write_result backups-exist
  die "refusing to work on a database that is only half there"
}

# At the start: an update that was cut off goes back to its backup first, so the
# update begins again from data it knows.
resume_cut_off_update() {
  local state
  if [ ! -f "$NOTE_FILE" ]; then
    refuse_half_database
    return 0
  fi
  SNAPSHOT_FILE="${SNAPSHOT_DIR}/$(noted backup)"
  state="$(update_state)"
  if [ "$state" = "unknown" ]; then
    [ -n "$(key_value_table)" ] || no_answer
    write_result restoring
    give_up_restoring
  fi
  if [ "$state" = "other" ]; then
    # Restored, or run by another release since.
    forget_update
    return 0
  fi
  log "the last update was cut off → putting its backup back first"
  write_result restoring
  restore_snapshot || give_up_restoring
  # From here it is the backup of an ordinary try again.
  local plain="${SNAPSHOT_FILE/unfinished-/pre-converge-}"
  if [ "$plain" != "$SNAPSHOT_FILE" ]; then
    ln -f "$SNAPSHOT_FILE" "$plain" 2>/dev/null || mv -f "$SNAPSHOT_FILE" "$plain"
    SNAPSHOT_FILE="$plain"
  fi
  forget_update
  RESUMED=1
}

# The backup could not be put back. The database is as the cut-off update left
# it, whole but neither version's; the note stays, so the next start tries again.
give_up_restoring() {
  log "----------------------------------------------------------------"
  log "  THE BACKUP FROM BEFORE THE UPDATE COULD NOT BE PUT BACK."
  log ""
  if [ -f "$SNAPSHOT_FILE" ]; then
    log "  Your data is safe in it:"
    log "      ${SNAPSHOT_FILE}"
  else
    log "  This file is missing: ${SNAPSHOT_FILE}"
    log "  These backups are here:"
    list_backups
  fi
  log ""
  log "  The site shows its maintenance page until this works. The reason is in"
  log "  the log above; most often the disk is full. Remove the reason, then"
  log "  restart the container: it tries again by itself."
  restore_by_hand
  log "  Do not delete the volumes of this site: the backup is on one of them."
  log "----------------------------------------------------------------"
  die "the backup before the update could not be put back"
}

# Put the backup back in one transaction: afterwards the database holds exactly
# the backup, or exactly what it held before. Everything of ours goes first, in the
# same transaction, and the tables are counted before it ends. COMMIT is sent only
# when all of the backup was read: when anything in this chain dies, psql sees the
# end of its input inside the transaction, and PostgreSQL takes everything back.
restore_snapshot() {
  local tables
  log "ROLLBACK: restoring database from snapshot ${SNAPSHOT_FILE}"
  gzip -t "$SNAPSHOT_FILE" || return 1
  tables="$(zcat "$SNAPSHOT_FILE" | awk '/^COPY .* FROM stdin;$/ {data=1} /^\\\.$/ {data=0} !data && /^CREATE (UNLOGGED )?TABLE / {n++} END {print n+0}')" || return 1
  {
    printf '\\set ON_ERROR_STOP on\nBEGIN;\n'
    cat <<'SQL'
DO $$ DECLARE r record; BEGIN
  FOR r IN SELECT c.oid, c.oid::regclass AS name, CASE c.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END AS kind
    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
  LOOP
    -- One DROP can take another with it (a table and its sequence).
    IF EXISTS (SELECT 1 FROM pg_class c WHERE c.oid = r.oid) THEN
      EXECUTE format('DROP %s %s CASCADE', r.kind, r.name);
    END IF;
  END LOOP;
  FOR r IN SELECT p.oid, p.oid::regprocedure AS name FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
    WHERE n.nspname = 'public'
      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
  LOOP
    IF EXISTS (SELECT 1 FROM pg_proc p WHERE p.oid = r.oid) THEN
      EXECUTE format('DROP ROUTINE %s CASCADE', r.name);
    END IF;
  END LOOP;
  FOR r IN SELECT t.oid, t.oid::regtype AS name FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace LEFT JOIN pg_class c ON c.oid = t.typrelid
    WHERE n.nspname = 'public' AND (t.typtype IN ('e', 'd', 'r') OR c.relkind = 'c')
      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass AND d.objid = t.oid AND d.deptype = 'e')
  LOOP
    IF EXISTS (SELECT 1 FROM pg_type t WHERE t.oid = r.oid) THEN
      EXECUTE format('DROP TYPE %s CASCADE', r.name);
    END IF;
  END LOOP;
END $$;
SQL
    # A newer pg_dump sets an option this server does not know.
    zcat "$SNAPSHOT_FILE" | sed '1,60{/^SET transaction_timeout/d;}' || exit 1
    cat <<SQL
DO \$\$ BEGIN
  IF (SELECT count(*) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
      AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend d WHERE d.classid = 'pg_catalog.pg_class'::pg_catalog.regclass AND d.objid = c.oid AND d.deptype = 'e')) <> ${tables} THEN
    RAISE EXCEPTION 'the restored database does not have the ${tables} tables of the backup';
  END IF;
END \$\$;
COMMIT;
SQL
  } | $DRUSH sql:cli >/dev/null || return 1
  # The backup has no token: this is how it shows that it is back.
  [ "$(update_state)" = "other" ] || return 1
  clear_caches_without_booting
}

# After a rollback the database belongs to the PREVIOUS image again, but this
# process is still the NEW image. A `drush cache:rebuild` here would compile the
# new code's container (its hook map included) into cache_container and fill the
# other bins from it; the previous image then boots on those caches and calls a
# hook function its code does not have ("Class "<module>_<hook>" does not exist",
# a 500 on every page; found by component-id-rewrite on cms 0556, which adds a
# procedural hook). So empty every cache bin bootstrap-free and let the previous
# image build its own on its first boot.
clear_caches_without_booting() {
  log "emptying the caches for the restored site (no bootstrap)"
  $DRUSH sql:query "DO \$\$ DECLARE t text; BEGIN FOR t IN SELECT tablename FROM pg_tables WHERE schemaname = current_schema() AND (tablename LIKE 'cache\\_%' OR tablename = 'cachetags') LOOP EXECUTE format('TRUNCATE %I', t); END LOOP; END \$\$;" \
    || log "WARN: could not empty the cache bins"
  $DRUSH sql:query "DELETE FROM key_value WHERE collection = 'state' AND name = 'system.module.files';" >/dev/null 2>&1 || true
}

# However converge ends: an update that has begun goes back to its backup, and an
# install that has begun says so. On EXIT, not ERR: a failure inside a function
# ends the script without an ERR trap ever running.
#
# `restoring` goes down first: a restore that dies leaves it, so nothing reads
# the database as either version's (entrypoint.sh, updater.sh).
UPDATING=0 INSTALLING=0 RESUMED=0 OWNER_MAINTENANCE=""
on_exit() {
  local status=$?
  trap - EXIT
  [ "$status" -ne 0 ] || return 0
  if [ "$INSTALLING" = "1" ]; then
    write_result install-failed
    install_hint
  elif [ "$UPDATING" = "1" ] && [ "$(update_state)" = "unknown" ]; then
    # No answer: the note stays, and the next start puts the backup back.
    log "upgrade failed — the database does not answer"
    write_result no-database
  elif [ "$UPDATING" = "1" ]; then
    log "upgrade failed — the converged site is not healthy"
    write_result restoring
    restore_snapshot || give_up_restoring
    # Before the lock goes with this process: a health check that slips in would
    # fill the caches of the older version's data. entrypoint.sh decides likewise.
    if [ ! -e "$(dirname "$LOCAL_RESULT")/same-version" ]; then
      : > "${AINCIENT_MAINTENANCE_FLAG:-/run/atelier/maintenance}" 2>/dev/null || true
    fi
    write_result rolledback
    log "  Your content is as it was before the update. The backup stays here:"
    log "      ${SNAPSHOT_FILE/unfinished-/pre-converge-}"
    forget_update
    die "rolled back to pre-upgrade snapshot"
  fi
  exit "$status"
}

# Two at once (Manager runs converge in a running container) would restore under
# each other's updates. The second waits, and then finds the work done. Docker's
# health check takes part (healthcheck.sh): one that waited on a restore booted
# this image's code on the restored data, and the caches it left broke the
# previous version.
one_at_a_time() {
  mkdir -p "$PRIVATE_DIR" 2>/dev/null || true
  { exec 9>>"$LOCK_FILE"; } 2>/dev/null || return 0
  flock -n 9 2>/dev/null && return 0
  log "another converge or a health check is running → waiting for it"
  flock 9 || true
}

upgrade() {
  log "existing site → upgrade"
  # BEFORE the snapshot: a refusal must cost nothing, not even a dump. The floor
  # asks whether this state is too OLD to migrate. Its sibling question — is this
  # image missing code the state depends on — is asked by main() before the branch
  # is even chosen, because a site in that condition cannot reach this function.
  check_upgrade_floor
  note_same_version
  # Read before drush updatedb sets it for itself: the owner's own wish.
  OWNER_MAINTENANCE="$($DRUSH state:get system.maintenance_mode --format=string 2>/dev/null | tr -d '[:space:]')" || OWNER_MAINTENANCE=""
  if [ "$RESUMED" = "1" ]; then
    log "using the backup of the first try: ${SNAPSHOT_FILE}"
  else
    take_snapshot
  fi
  begin_update
  UPDATING=1

  # Drop the caches that pin extension FILE PATHS before anything bootstraps.
  #
  # Drupal resolves a module's path by scanning the filesystem exactly once, when
  # the service container is compiled (DrupalKernel::setExtensionData), then bakes
  # the result into the compiled container's `container.modules` parameter and the
  # `system.module.files` state entry. Both live in the DATABASE, which is a
  # mounted volume that survives an image swap — so after an upgrade that MOVES a
  # module on disk, the first thing to bootstrap would load the old path and die
  # with a "failed to open stream" fatal before updatedb could run.
  #
  # That is not hypothetical: flowdrop moved from web/modules/contrib/flowdrop to
  # web/modules/engine/flowdrop (composer.json installer-paths, so the appliance
  # image can cache the fast-moving engine tier as its own layer). Any future
  # release that relocates a module has the same exposure.
  #
  # This must be bootstrap-free, which rules out `drush cache:rebuild` — that has
  # to boot the very container we are trying to invalidate. `sql:query` only needs
  # the DB credentials, so it works even when the cached container is unloadable.
  # Cheap and idempotent, so it runs on every upgrade rather than being special-
  # cased to one release.
  log "invalidating cached extension paths (pre-bootstrap)"
  $DRUSH sql:query "TRUNCATE cache_container; DELETE FROM key_value WHERE collection = 'state' AND name = 'system.module.files';" \
    || die "could not invalidate the extension-path caches"

  # Drop the parsed-YAML cache too — it is the one bin a cache rebuild CANNOT
  # clear, and an image swap is exactly when it goes wrong.
  #
  # Since 11.4 Drupal reads every *.routing.yml and *.libraries.yml through
  # YamlCacheCollector into the `file_parsing` bin, which core deliberately
  # leaves untagged as a cache bin so it SURVIVES cache clears
  # (core.services.yml, `cache.file_parsing`); it invalidates on filemtime
  # instead. Our image stamps every file with a fixed mtime for reproducible
  # builds (docker/Dockerfile, `touch -h -t 202401010000`), so the new image's
  # routing.yml is byte-different but mtime-identical
  # to the old one — the check says "unchanged" and Drupal keeps serving the
  # PREVIOUS image's parse. A release's new routes then do not exist at runtime
  # while the code that calls them does: v0.8.2 shipped
  # aincient_onboarding.refresh_recommendations and every console page load by
  # an admin threw RouteNotFoundException from Url::fromRoute(). Changed asset
  # libraries stale the same way, through the same bin.
  #
  # `drush cache:rebuild` below is powerless here by design, so this has to be an
  # explicit truncate, and pre-bootstrap so updatedb/config:import/the router
  # rebuild all read the shipped YAML. Cheap and idempotent — every upgrade, not
  # special-cased to one release.
  #
  # Deliberately advisory, and it cannot be otherwise: `drush sql:query` exits 0
  # and prints nothing even when the statement fails, so a missing table (the bin
  # is created lazily on first write, so a site that never wrote to it has none)
  # is indistinguishable from success. `|| true` states that rather than implying
  # a check we cannot perform. Nothing downstream depends on the outcome: a stale
  # parse costs a wrong route, an absent bin costs nothing.
  log "invalidating the parsed-YAML cache (routes + libraries)"
  $DRUSH sql:query 'TRUNCATE cache_file_parsing;' >/dev/null 2>&1 || true

  # The migration engine: runs every pending hook_update_N / hook_post_update
  # (schema changes, data migrations, anything config:import can't express).
  $DRUSH updatedb -y --no-cache-clear

  # Re-assert the product's canonical config from the baked-in config/sync, so a
  # release ships config changes (new studios, fields, flows, blocks) without
  # hand-writing a post_update hook for each. This is SAFE because config_ignore
  # fences off the site-owned objects (system.site, model_roles, pricing, model
  # preferences, disabled studios, the brand/chrome/identity trio, mail,
  # language) — cim never touches them, so a site's name, model picks, rates and
  # look survive every update. Credentials were never at risk:
  # they live in State, not config. See docker/README.md "Config on update" and
  # config/sync/config_ignore.settings.yml. Escape hatch: set
  # AINCIENT_IMPORT_CONFIG=0 to skip the import for a release.
  if [ "${AINCIENT_IMPORT_CONFIG:-1}" = "1" ]; then
    $DRUSH config:import -y
  else
    log "config:import skipped (AINCIENT_IMPORT_CONFIG=0)"
  fi

  prepare_shared_drafts

  $DRUSH cache:rebuild

  # Health check runs under the rollback too: an unhealthy upgrade rolls back,
  # not just a failed migration. An owner who switched maintenance mode on for the
  # update gets it back right after: the check must see the site itself.
  log "running health check"
  if [ "$OWNER_MAINTENANCE" = "1" ]; then $DRUSH state:set system.maintenance_mode 0 --input-format=integer >/dev/null; fi
  AINCIENT_IN_CONVERGE=1 "$HEALTHCHECK_CMD"
  if [ "$OWNER_MAINTENANCE" = "1" ]; then
    $DRUSH state:set system.maintenance_mode 1 --input-format=integer >/dev/null
    log "maintenance mode is on, as it was before the update"
  fi

  end_update
  UPDATING=0
  log "upgrade complete (healthy)"
}

# Apply any ATELIER_DEFAULT_<PROVIDER>_* credential seeds.
#
# Runs after both branches because a seed can be added to an EXISTING deployment,
# not just a fresh one. The command is idempotent — each provider is seeded once,
# ever, so an operator's Disconnect is not undone by the next restart — which is
# what makes it safe to call unconditionally on every boot.
#
# Deliberately NOT fatal: a seed that cannot be applied leaves the site keyless,
# and a keyless site shows the onboarding wizard. That is a worse start than
# intended, but it is a working site, and refusing to boot over it would turn a
# convenience default into a single point of failure.
seed_credentials() {
  $DRUSH aincient:seed-credentials || log "WARNING: credential seeding failed; the site will ask for a key in the wizard"
}

# --- The restart fast path ---------------------------------------------------
#
# Converge exists to bring a database to the code of a NEW image. Started again
# on the build that already converged it — a restart, a host reboot, a resting
# site woken by the Atelier engine (C-03: a working console in under 20 s on
# 2 vCPU) — there is nothing to bring it to: no pending update, config/sync
# unchanged, and every cache the upgrade drops is still the one this build
# wrote. The snapshot, updatedb, config:import, cache:rebuild and the health
# gate cost ~20 s on a 2-vCPU server and change nothing.
#
# "The same build" is a content hash of the image's code, config, recipes and
# these scripts, taken at build time (docker/Dockerfile → FINGERPRINT_FILE),
# plus the one runtime switch the upgrade reads (AINCIENT_IMPORT_CONFIG) and the
# newest backup: a release that ran here in between made one before it changed
# anything, whether it finished or not. It is
# recorded in the DATABASE after a converge succeeds, never in a file, so:
#   - a new image (any code or config change) has a new hash → full upgrade;
#   - a database restored from a backup or rolled back to a pre-converge
#     snapshot carries the hash of the build it was converged by → full upgrade
#     unless that is this very build;
#   - a failed converge never records one.
# No fingerprint file (an older or test image), a dev stack with mounted pack
# sources (their code changes without the image), or AINCIENT_FAST_RESTART=0
# (for this start: what it converged is recorded all the same)
# → always the full upgrade.

# Echo this start's fingerprint, or nothing when the fast path is unavailable.
converge_fingerprint() {
  [ -s "$FINGERPRINT_FILE" ] || return 0
  if [ -d "$PACKS_SRC" ] && [ -n "$(ls -A "$PACKS_SRC" 2>/dev/null)" ]; then
    return 0
  fi
  local newest
  newest="$(ls -1 "$SNAPSHOT_DIR"/pre-converge-*.sql.gz 2>/dev/null | sort | tail -1)" || true
  { cat "$FINGERPRINT_FILE"; printf 'import-config=%s\nbackup=%s\n' "${AINCIENT_IMPORT_CONFIG:-1}" "$(basename "${newest:-none}")"; } \
    | sha256sum | cut -c1-64
}

# True when this build already converged this database.
already_converged() {
  local want have
  want="$1"
  [ -n "$want" ] && [ "${AINCIENT_FAST_RESTART:-1}" = "1" ] || return 1
  have="$($DRUSH state:get "$FINGERPRINT_STATE_KEY" --format=string 2>/dev/null | tr -d '[:space:]')"
  [ "$have" = "$want" ]
}

# Record that this build converged this database. Last, after every step
# succeeded; a failure to record only costs the next start a full upgrade.
record_fingerprint() {
  [ -n "$1" ] || return 0
  $DRUSH state:set "$FINGERPRINT_STATE_KEY" "$1" >/dev/null 2>&1 \
    || log "WARN: could not record the converged build (the next start upgrades in full)"
}

# --- Branch 3: data present, site unbootable → refuse -------------------------
#
# The state that used to be silently reinstalled over. We know there is data and
# we know Drupal cannot start on this image; check_installed_code_present() has
# already run and found nothing missing, so we cannot name the cause — but not
# knowing why is not a licence to install. Refuse, leave everything untouched,
# and hand over a recovery path. The updater sidecar re-pins the previous image
# on any non-`ok` result, so an update that lands here reverts by itself.
refuse_unbootable() {
  log "----------------------------------------------------------------"
  log "  REFUSING TO CONTINUE — your site's database is not empty, but"
  log "  Drupal cannot start on this image."
  log ""
  log "  This is NOT an empty install, so nothing here will reinstall over it."
  log "  YOUR DATABASE HAS NOT BEEN TOUCHED."
  log ""
  log "  Go back to the image you were running before — it will start and"
  log "  converge normally:"
  log ""
  log "      AINCIENT_IMAGE=<the previous image> docker compose up -d"
  log ""
  log "  With the manager, an update that lands here re-pins the previous"
  log "  image for you. If you are switching images by hand, do not run a"
  log "  newer one again until the site starts on the old one."
  log ""
  log "  The reason is in the container log above this message. If the version"
  log "  before does not start either, these backups are here:"
  list_backups
  log "----------------------------------------------------------------"
  write_result unbootable
  die "refusing to touch a populated database that cannot bootstrap"
}

# --- Pack enablement (plans/byo-components.md §6.6) ---------------------------
#
# Declarative, not config: each /opt/drupal/packs.d/<pack>.yml names a module
# to enable. Runs AFTER config:import in both branches — the full-set import
# syncs core.extension and would otherwise uninstall a pack on every boot — and
# BEFORE seed_credentials, so it lands in one place for fresh installs and
# upgrades alike.
#
# A DEV stack bind-mounts the pack source at /opt/drupal/packs/<module>; we
# symlink it into web/modules/packs so Drupal's extension discovery sees it
# while the repo root (Dockerfile, .github, compose files) stays outside the
# docroot. A PRODUCTION pack is baked into web/modules/custom by the client
# image and needs no link.
#
# Idempotent (pm:install on an enabled module is a no-op) and NEVER fatal: a
# pack that fails to enable logs and is skipped — a bad pack must not take the
# site down (§3.3 has the same rule for a bad component).
# The `module:` a packs.d drop-in declares, or nothing when it has no valid
# one. The one key we read; anything else in the drop-in is for future majors.
pack_module() {
  local module
  module="$(sed -n 's/^module:[[:space:]]*//p' "$1" | head -n 1 | tr -d '"'"'"'[:space:]')"
  printf '%s' "$module" | grep -Eq '^[a-z][a-z0-9_]*$' && printf '%s' "$module"
}

# Link one mounted pack source into modules/packs (never over a baked pack).
# A new image starts with an empty modules/packs, so this has to run before
# check_installed_code_present: otherwise an installed mounted pack reads as
# code the image lacks and every image swap is refused (missing-code).
link_mounted_pack() {
  local module="$1"
  [ -d "$PACKS_SRC/$module" ] || return 0
  [ -e "$PACKS_LINK_DIR/$module" ] && return 0
  [ -d "${DRUPAL_ROOT}/modules/custom/$module" ] && return 0
  mkdir -p "$PACKS_LINK_DIR" && ln -s "$PACKS_SRC/$module" "$PACKS_LINK_DIR/$module" || return 1
  log "linked mounted pack $module into modules/packs"
}

# Every declared pack's mount, linked. Touches only modules/packs, never the
# database, so it is safe before the branch decision. Never fatal.
link_mounted_packs() {
  local decl module
  [ -d "$PACKS_D" ] || return 0
  for decl in "$PACKS_D"/*.yml; do
    [ -e "$decl" ] || return 0
    module="$(pack_module "$decl")" || continue
    link_mounted_pack "$module" || log "WARNING: could not link mounted pack $module"
  done
}

enable_packs() {
  local decl module installed=0
  [ -d "$PACKS_D" ] || return 0
  for decl in "$PACKS_D"/*.yml; do
    [ -e "$decl" ] || return 0  # unmatched glob — no packs declared
    if ! module="$(pack_module "$decl")"; then
      log "WARNING: $decl declares no valid 'module:' key; pack skipped"
      continue
    fi
    link_mounted_pack "$module" \
      || { log "WARNING: could not link mounted pack $module; pack skipped"; continue; }
    if $DRUSH pm:install "$module" -y; then
      log "pack $module enabled"
      installed=1
    else
      log "WARNING: pack $module failed to enable; skipped (site boots without it)"
    fi
  done
  # One rebuild AFTER the loop: pm:install flushes drush-side, but the web
  # process has been observed serving a pre-enable compiled catalog until an
  # explicit rebuild — and the boot must hand over a site whose catalog
  # already carries the packs it just enabled.
  if [ "$installed" = "1" ]; then
    $DRUSH cache:rebuild || log "WARNING: post-pack cache rebuild failed"
  fi
}

# --- Main -------------------------------------------------------------------
#
# THREE states, not two. The branch turns on whether the database is EMPTY —
# never on whether Drupal can boot, which is a different question with the same
# answer only on a healthy site (see the header).
main() {
  local fingerprint restart=0
  one_at_a_time
  trap on_exit EXIT
  require_postgres
  wait_for_db
  resume_cut_off_update
  # Only now: putting a backup back changes which one is the newest.
  fingerprint="$(converge_fingerprint)"
  had_site
  refresh_collation_versions

  local db_state
  db_state="$(database_state)"
  log "database is ${db_state}"
  [ "$db_state" != "unknown" ] || no_answer

  if [ "$db_state" = "populated" ]; then
    ensure_pgvector
    # BEFORE the branch decision, because this is the check that can NAME the
    # cause of an unbootable site, and it is bootstrap-free precisely so it can
    # run here. It used to live inside upgrade(), i.e. only ever reachable by
    # sites that could already boot — unreachable in the one case it exists for.
    # A dev stack's mounted packs are linked first: they are code this image
    # has, just not in place yet on a fresh container.
    link_mounted_packs
    check_installed_code_present

    if site_installed; then
      if already_converged "$fingerprint"; then
        restart=1
        log "this build already converged this database → restart (no snapshot, updates, import, rebuild or health gate)"
      else
        # upgrade() runs its own health check under the rollback trap; on failure
        # it writes result=rolledback and exits non-zero before we reach here.
        upgrade
      fi
    else
      refuse_unbootable
    fi
  else
    fresh_install
    # No snapshot on a fresh DB — nothing to roll back to, so just gate. The
    # health check renders the front page, so an install that finished without a
    # working front door (e.g. the demo homepage seed failed and page.front was
    # never repointed off the empty /node) fails HERE rather than booting a site
    # that greets its first visitor with a 404. Strict: a fresh install's front
    # page is ours, so the owner-content exemption (healthcheck.sh check 4,
    # DECISIONS 0562) does not apply.
    log "running health check"
    AINCIENT_IN_CONVERGE=1 AINCIENT_HEALTH_STRICT_FRONT=1 "$HEALTHCHECK_CMD" || die "post-install health check failed"
    INSTALLING=0
  fi
  # Packs on every start: a drop-in that failed to enable last time is retried,
  # and pm:install on an enabled module is a no-op.
  enable_packs
  if [ "$restart" = "1" ]; then
    # Seeds are applied once per provider, ever, so a restart only has one to
    # apply when the environment names some.
    if [ -n "$(compgen -v ATELIER_DEFAULT_)" ]; then
      seed_credentials
    fi
    write_result ok
    log "converge OK — restart of the build that converged this site"
    return 0
  fi
  seed_credentials
  record_version
  if [ "$SHARED_DRAFTS_OWED" = "0" ]; then
    record_fingerprint "$(converge_fingerprint)"
  fi
  write_result ok
  log "converge OK — site is on $($DRUSH status --field=drupal-version 2>/dev/null || echo '?')"
}

# Run only when executed directly; sourcing (e.g. from tests) exposes the
# functions without invoking the whole flow.
if [ "${BASH_SOURCE[0]}" = "${0}" ]; then
  main "$@"
fi
