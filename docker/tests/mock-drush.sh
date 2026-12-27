#!/usr/bin/env bash
#
# Mock drush for converge.sh unit tests. Records every invocation to $DRUSH_LOG
# and returns scripted outcomes driven by env vars:
#
#   MOCK_DB_READY=1       sql:query fails (database unreachable)
#   MOCK_INSTALLED=1      status reports a bootstrapped (installed) site
#   MOCK_UPDATEDB_FAIL=1  updatedb fails (simulates a bad migration)
#   MOCK_CIM_FAIL=1       config:import fails (simulates a bad config import)
#   MOCK_STATE_<key>      seeds State, e.g. MOCK_STATE_aincient_appliance_version
#                         (dots → underscores) — what the upgrade floor reads
#   MOCK_CORE_EXTENSION   serialized core.extension blob returned for the
#                         installed-extension read (unset = query returns nothing)
#   MOCK_CORE_EXTENSION_FAIL=1  that query fails outright
#   MOCK_TABLE_COUNT      how many tables the database holds — what decides the
#                         install/upgrade/refuse branch. Defaults to 0 when
#                         MOCK_INSTALLED=0 and 42 when it's 1, so the ordinary
#                         cases need only the one variable; set it explicitly to
#                         build the dangerous state (data present, site down).
#   MOCK_TABLE_COUNT_FAIL=1  information_schema is unavailable, forcing the
#                         key_value fallback in database_state(); with MOCK_DB_SILENT=1
#                         that one gets no answer either
#   MOCK_SQL_FAIL_PATTERN  a sql:query whose text contains this substring fails
#                         (e.g. cache_file_parsing → the bin's table is absent)
#   MOCK_STALE_COLLATION  databases whose collation version changed (space-separated
#                         names; unset = none) — what refresh_collation_versions reads
#   MOCK_DRAFTS_FAIL=1    aincient:prepare-shared-drafts fails; MOCK_DRAFTS_BEFORE=1: an earlier run worked
#   MOCK_DRAFTS_STATE=on  what it says they are (default: off)
#   MOCK_COLUMN_MISSING=1 the pages have no language field for versions, until the repair ran
#   MOCK_COLUMN_REPAIR_FAIL=1  … and the repair does not help
#   MOCK_RESTORE_FAIL=1   sql:cli fails (the snapshot restore itself dies)
#   MOCK_DUMP_FAIL=1      sql:dump writes half a file and fails (the disk is full)
#   MOCK_DB_KB            a third of the database's size in KB (no answer when unset)
#   MOCK_MARK_FAIL=1      the update token cannot be written
#   MOCK_NOTE_UNKNOWN=1   the token cannot be read (no answer); =marked: only once it is written
#   MOCK_VECTOR=0         the extension is not there: a new database volume
#   MOCK_NO_KEY_VALUE=1   tables, but not yet key_value
#   MOCK_HALF_LOADED=1    an older release's restore was cut off: rows, but no keys yet
#   MOCK_SCHEMAS          other schemas in the database, by name
#   MOCK_OLDER_RAN=1      an older release recorded its version after the token
#   MOCK_KILL_AT          a verb (e.g. updatedb, sql:cli) at which converge is killed
#
# The update token is kept in $DRUSH_LOG.token, as the database would; a restore
# takes it away, and what was restored lands in $DRUSH_LOG.restored.
#   MOCK_PM_INSTALL_FAIL  the one module machine name whose pm:install fails
#                         (a bad pack; everything else enables fine)
#
# For healthcheck.sh (tests/healthcheck.bats): the php:eval probes are matched by
# the marker each one prints.
#   MOCK_FRONT_STATUS     status of the anonymous render of `/` (default 200)
#   MOCK_LOGIN_STATUS     status of the anonymous render of /user/login (default 200)
#   MOCK_FRONT_CAUSE      what the front-page cause probe prints after FRONTCAUSE=
#                         (`unpublished:<title>`, `gone`; unset = nothing found)
#   MOCK_FRONT_CAUSE_FAIL=1  the cause probe itself fails (drush exits non-zero)
#   MOCK_FRONT_PATH       system.site page.front (default /node/2)
#   MOCK_PENDING_UPDATES  non-empty = updatedb:status lists pending updates
#   MOCK_AI_BOUND=0       the default model role has no binding (WARN only)
#
# On sql:dump it writes a real .gz so restore_snapshot's `[ -f ]` + zcat work.
#
: "${DRUSH_LOG:?DRUSH_LOG required}"

# Drop a leading --root=… (converge always passes it); match on the real verb.
args=()
for a in "$@"; do
  case "$a" in --root=*) ;; *) args+=("$a") ;; esac
done
set -- "${args[@]}"
printf '%s\n' "$*" >> "$DRUSH_LOG"

if [ -n "${MOCK_KILL_AT:-}" ]; then
  case "$*" in "$MOCK_KILL_AT"*) kill -9 "$PPID"; exit 137 ;; esac
fi

case "$*" in
  *"INSERT INTO key_value"*)
    [ "${MOCK_MARK_FAIL:-0}" = 1 ] || sed 's/.*convert_to(.\(s:[^;]*;\).*/\1/' <<<"$*" > "$DRUSH_LOG.token"
    exit 0 ;;
  *"'note:'"*)
    [ "${MOCK_NOTE_UNKNOWN:-0}" = 1 ] && exit 1
    [ "${MOCK_NOTE_UNKNOWN:-0}" = marked ] && [ -f "$DRUSH_LOG.token" ] && exit 1
    found=""
    [ -f "$DRUSH_LOG.token" ] && found="aincient.appliance_updating:$(cat "$DRUSH_LOG.token")"
    [ "${MOCK_OLDER_RAN:-0}" = 1 ] && found="$found|aincient.appliance_version:s:7:\"v0.44.0\";"
    echo " note:$found:end:$([ "${MOCK_HALF_LOADED:-0}" = 1 ] && [ ! -f "$DRUSH_LOG.restored" ] && echo false || echo true)"
    exit 0 ;;
  *"'schemas:'"*) echo " schemas:${MOCK_SCHEMAS:-}:end" ; exit 0 ;;
  *"'vector:'"*) echo " vector:${MOCK_VECTOR:-1}" ; exit 0 ;;
  *"to_regclass('key_value')::text"*)
    [ "${MOCK_NO_KEY_VALUE:-0}" = 1 ] && { echo ' kv:none'; exit 0; }
    # The fallback probe: does an installed Drupal's key_value table exist?
    [ "${MOCK_DB_SILENT:-0}" = 1 ] && exit 1
    if [ "${MOCK_TABLE_COUNT:-$([ "${MOCK_INSTALLED:-0}" = "1" ] && echo 42 || echo 0)}" -gt 0 ]; then echo ' kv:key_value'; else echo ' kv:none'; fi
    exit 0 ;;
  *pg_database_size*) echo "${MOCK_DB_KB:-}" ; exit 0 ;;
  "state:delete aincient.appliance_updating"*) rm -f "$DRUSH_LOG.token" ; exit 0 ;;
  *"column_name = 'revision_graph_branch'"*)
    # Missing until the repair ran, unless it cannot repair either.
    if [ "${MOCK_COLUMN_MISSING:-0}" = "1" ] && { [ "${MOCK_COLUMN_REPAIR_FAIL:-0}" = "1" ] || ! grep -q revision_graph_update_11002 "$DRUSH_LOG"; }; then echo 0; else echo 1; fi
    exit 0 ;;
  *core.extension*)
    # The bootstrap-free installed-extension read. MOCK_CORE_EXTENSION holds the
    # serialized blob; unset means "the query returned nothing", which converge
    # must treat as unknown rather than as an empty install.
    printf '%s' "${MOCK_CORE_EXTENSION:-}"
    exit "${MOCK_CORE_EXTENSION_FAIL:-0}" ;;
  *information_schema.tables*)
    # The table count that decides the branch. Default from MOCK_INSTALLED so the
    # existing cases keep meaning what they say.
    [ "${MOCK_TABLE_COUNT_FAIL:-0}" = "1" ] && exit 1
    if [ -n "${MOCK_TABLE_COUNT:-}" ]; then
      printf '%s\n' "$MOCK_TABLE_COUNT"
    elif [ "${MOCK_INSTALLED:-0}" = "1" ]; then
      printf '42\n'
    else
      printf '0\n'
    fi
    exit 0 ;;
  *pg_database_collation_actual_version*)
    # The collation-version read: the databases whose recorded version differs.
    printf '%s\n' "${MOCK_STALE_COLLATION:-}"
    exit 0 ;;
  "sql:query"*)
    # An individual statement can be made to fail (a table that does not exist on
    # this site) without pretending the whole database is unreachable.
    if [ -n "${MOCK_SQL_FAIL_PATTERN:-}" ]; then
      case "$*" in *"$MOCK_SQL_FAIL_PATTERN"*) exit 1 ;; esac
    fi
    exit "${MOCK_DB_READY:-0}" ;;
  "status --field=bootstrap"*)      [ "${MOCK_INSTALLED:-0}" = "1" ] && echo "Successful" ; exit 0 ;;
  "status --field=drupal-version"*) echo "11.3.10" ; exit 0 ;;
  "site:install"*)                  exit 0 ;;
  "recipe "*)                       exit 0 ;;
  "sql:dump"*)
    f=""
    for a in "$@"; do case "$a" in --result-file=*) f="${a#--result-file=}" ;; esac; done
    [ "${MOCK_DUMP_FAIL:-0}" = 1 ] && { echo half > "${f}.gz"; exit 1; }
    [ -n "$f" ] && { printf 'SET transaction_timeout = 0;\nCREATE TABLE public.a (\nCREATE TABLE public.b (\nCOPY public.a (t) FROM stdin;\nCREATE TABLE no\n\\\\.\nsnapshot-data\n' | gzip > "${f}.gz"; }
    echo "Database dump saved"
    exit 0 ;;
  "state:get "*)
    # `state:get <key> --format=string` → the seeded value, or nothing.
    key="$2"
    var="MOCK_STATE_${key//./_}"
    printf '%s' "${!var:-}"
    [ -n "${!var:-}" ] && echo
    exit 0 ;;
  "state:set "*)                    exit 0 ;;
  "updatedb:status"*)               printf '%s' "${MOCK_PENDING_UPDATES:-}" ; exit 0 ;;
  "updatedb"*)                      exit "${MOCK_UPDATEDB_FAIL:-0}" ;;
  "pm:list"*)
    printf '%s\n' aincient_core aincient_chat aincient_assistant_ui aincient_pages
    exit 0 ;;
  "cget system.site page.front"*)   echo "${MOCK_FRONT_PATH:-/node/2}" ; exit 0 ;;
  "php:eval"*)
    case "$*" in
      *FRONTCAUSE=*)
        [ "${MOCK_FRONT_CAUSE_FAIL:-0}" = "1" ] && exit 1
        [ -n "${MOCK_FRONT_CAUSE:-}" ] && printf 'FRONTCAUSE=%s\n' "$MOCK_FRONT_CAUSE" ;;
      *FRONTDOOR=*)  printf 'FRONTDOOR=%s\n' "${MOCK_FRONT_STATUS-200}" ;;
      *DYNROUTE=*)   printf 'DYNROUTE=%s\n' "${MOCK_LOGIN_STATUS:-200}" ;;
      *AI_OK*)       [ "${MOCK_AI_BOUND:-1}" = "1" ] && printf 'AI_OK' ;;
    esac
    exit 0 ;;
  "pm:install "*)
    # MOCK_PM_INSTALL_FAIL names the one module whose enable fails.
    case "$*" in *" ${MOCK_PM_INSTALL_FAIL:-__none__} "*|*" ${MOCK_PM_INSTALL_FAIL:-__none__} -y"*) exit 1 ;; esac
    exit 0 ;;
  "aincient:prepare-shared-drafts"*)
    [ "${MOCK_DRAFTS_FAIL:-0}" = 1 ] || { echo "The pages are ready for shared drafts."; exit 0; }
    [ "${MOCK_DRAFTS_BEFORE:-0}" = 1 ] && echo "Not ready; an earlier run was." || echo "Not ready."
    exit 1 ;;
  "config:import"*)                 exit "${MOCK_CIM_FAIL:-0}" ;;
  "cache:rebuild"*)                 exit 0 ;;
  "sql:drop"*)                      exit 0 ;;
  "sql:cli"*)                       cat > "$DRUSH_LOG.restored" ; [ "${MOCK_RESTORE_FAIL:-0}" = 1 ] && exit 1; [ "$(tail -1 "$DRUSH_LOG.restored")" = "COMMIT;" ] && rm -f "$DRUSH_LOG.token"; exit 0 ;;
  *)                                exit 0 ;;
esac
