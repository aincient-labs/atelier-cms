#!/usr/bin/env bats
#
# Unit tests for the converge loop — the safety-critical appliance UX.
# Hermetic: converge.sh runs against a MOCK drush (no Drupal, no Docker), so
# these assert ORCHESTRATION (which branch, what order, does it roll back),
# not Drupal behaviour. The real-Drupal path is covered by tests/smoke.sh.

setup() {
  CONVERGE="$BATS_TEST_DIRNAME/../converge.sh"
  export DRUSH_LOG="$BATS_TEST_TMPDIR/drush.log"
  export AINCIENT_SNAPSHOT_DIR="$BATS_TEST_TMPDIR/snap"
  mkdir -p "$AINCIENT_SNAPSHOT_DIR"
  export DRUSH="$BATS_TEST_DIRNAME/mock-drush.sh"   # converge appends --root=…
  export DRUPAL_ROOT="/test"
  export AINCIENT_DB_MAX_WAIT=0                      # don't actually wait/sleep
  export HEALTHCHECK_CMD=true                        # healthy unless overridden
  export AINCIENT_SHARED_DIR="$BATS_TEST_TMPDIR/shared"  # the updater's volume
  export AINCIENT_PRIVATE_DIR="$BATS_TEST_TMPDIR/private"
  export AINCIENT_LOCAL_RESULT="$BATS_TEST_TMPDIR/run/converge.result"  # what entrypoint.sh reads
  mkdir -p "$AINCIENT_SHARED_DIR" "$AINCIENT_PRIVATE_DIR"
  : > "$DRUSH_LOG"
}

result() { cat "$AINCIENT_SHARED_DIR/converge.result" 2>/dev/null; }

# Order helper: line number of the first log entry matching a pattern.
line_of() { grep -n -- "$1" "$DRUSH_LOG" | head -1 | cut -d: -f1; }

@test "database never reachable → fatal, nothing installed" {
  export MOCK_DB_READY=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"database not reachable"* ]]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
}

@test "a database other than PostgreSQL → REFUSED before anything reads or writes it" {
  for scheme in mysql mariadb sqlite; do
    : > "$DRUSH_LOG"; rm -f "$AINCIENT_SHARED_DIR/converge.result"
    DATABASE_URL="$scheme://u:secretpw@db/site" run bash "$CONVERGE"
    [ "$status" -ne 0 ]
    [[ "$output" == *"Atelier needs PostgreSQL"* ]]
    [[ "$output" != *"secretpw"* ]]
    [ ! -s "$DRUSH_LOG" ]
    [ "$(result)" = "unbootable" ]   # → the updater re-pins the previous image
  done
}

@test "postgres:// and postgresql:// are PostgreSQL too" {
  for scheme in pgsql postgres postgresql; do
    export MOCK_INSTALLED=0
    DATABASE_URL="$scheme://u:p@db/site" run bash "$CONVERGE"
    [ "$status" -eq 0 ]
  done
}

@test "empty DB → fresh install from config/sync (NOT the recipe), and NO snapshot taken" {
  export MOCK_INSTALLED=0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "site:install" "$DRUSH_LOG"
  grep -q -- "--existing-config" "$DRUSH_LOG"   # install-from-config, not recipe
  ! grep -q "^recipe " "$DRUSH_LOG" || return 1             # the recipe is dev/demo-only now
  ! grep -q "sql:dump"  "$DRUSH_LOG" || return 1            # nothing to snapshot on a fresh DB
}

# --- The three-state branch -------------------------------------------------
# The 2026-08-06 data-loss defect: the branch asked "can Drupal boot?" and read
# "no" as "there is no site here". These tests pin the question to "is the
# database EMPTY?" — the only one that may authorise site:install.

@test "populated DB + unbootable site → REFUSED, nothing installed, result not ok" {
  export MOCK_INSTALLED=0        # cannot bootstrap…
  export MOCK_TABLE_COUNT=42     # …but the database is full of data
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"   # nothing missing to blame
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"REFUSING TO CONTINUE"* ]]
  [[ "$output" == *"HAS NOT BEEN TOUCHED"* ]]
  # The whole incident, asserted: no install, no migration, no drop.
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
  ! grep -q "updatedb"     "$DRUSH_LOG" || return 1
  ! grep -q "sql:cli"     "$DRUSH_LOG" || return 1
  [ "$(result)" = "unbootable" ]   # → the updater re-pins the previous image
  [ "$(result)" != "ok" ]
}

@test "the incident shape: populated DB, unbootable, module code missing → names the module" {
  # ee6a1cf → v0.4.2. Fourteen installed modules the new image no longer ships,
  # so the site cannot boot. This used to reinstall over it and report success.
  export MOCK_INSTALLED=0
  export MOCK_TABLE_COUNT=180
  stage_docroot node aincient_core
  export MOCK_CORE_EXTENSION="$(core_extension node aincient_core ai ai_agents)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"missing code your site uses"* ]]
  [[ "$output" == *"ai_agents"* ]]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
  [ "$(result)" = "missing-code" ]
}

@test "restart on an affected image is refused again — restored data survives repetition" {
  # The property that turned a bug into an incident: the destructive branch was
  # stable under repetition, so a restored snapshot was destroyed by the next
  # boot, every time. Three converges, three refusals, no install ever.
  export MOCK_INSTALLED=0
  export MOCK_TABLE_COUNT=180
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  for _ in 1 2 3; do
    run bash "$CONVERGE"
    [ "$status" -ne 0 ]
  done
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
  ! grep -q "sql:cli"     "$DRUSH_LOG" || return 1
}

@test "information_schema unavailable → key_value fallback still refuses a populated DB" {
  export MOCK_INSTALLED=0
  export MOCK_TABLE_COUNT=42
  export MOCK_TABLE_COUNT_FAIL=1     # forces the fallback probe
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
  [ "$(result)" = "unbootable" ]
}

@test "information_schema unavailable on a truly empty DB → fresh install still works" {
  export MOCK_INSTALLED=0
  export MOCK_TABLE_COUNT=0
  export MOCK_TABLE_COUNT_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "site:install" "$DRUSH_LOG"
  [ "$(result)" = "ok" ]
}

@test "a bootstrapping site upgrades even if the table count is unreadable" {
  export MOCK_INSTALLED=1
  export MOCK_TABLE_COUNT_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
  [ "$(result)" = "ok" ]
}

@test "existing DB → upgrade snapshots BEFORE running updatedb" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "sql:dump" "$DRUSH_LOG"
  grep -q "updatedb" "$DRUSH_LOG"
  [ "$(line_of sql:dump)" -lt "$(line_of updatedb)" ]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1        # don't reinstall an existing site
}

@test "fresh_install refuses a non-empty database even when called directly" {
  # The assertion inside the blast radius: no future caller can reintroduce the
  # 2026-08-06 branch bug without tripping this.
  export MOCK_TABLE_COUNT=42
  run bash -c "source '$CONVERGE'; fresh_install"
  [ "$status" -ne 0 ]
  [[ "$output" == *"non-empty database"* ]]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
}

@test "snapshots are timestamped and pruned to the retention count" {
  # They used to be one fixed pre-converge.sql.gz, overwritten every converge —
  # so during an incident each restart destroyed the previous attempt's copy.
  export MOCK_INSTALLED=1
  export AINCIENT_SNAPSHOT_KEEP=2
  for i in 1 2 3 4 5; do
    : > "$AINCIENT_SNAPSHOT_DIR/pre-converge-2026010${i}-000000.sql.gz"
  done
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(ls -1 "$AINCIENT_SNAPSHOT_DIR"/pre-converge-*.sql.gz | wc -l)" -eq 2 ]
  # The dump this run took is one of the survivors, and the oldest is gone.
  [ ! -e "$AINCIENT_SNAPSHOT_DIR/pre-converge-20260101-000000.sql.gz" ]
  [ -e "$AINCIENT_SNAPSHOT_DIR/pre-converge-20260105-000000.sql.gz" ]
}

@test "upgrade truncates the parsed-YAML cache BEFORE updatedb" {
  # The `file_parsing` bin (parsed *.routing.yml / *.libraries.yml) survives cache
  # clears by core's design and invalidates on filemtime alone — and the image
  # stamps a fixed mtime, so across an image swap a changed YAML file looks
  # unchanged and the site keeps the old image's parse. v0.8.2 shipped a route
  # that existed on disk and not in the router. cache:rebuild cannot fix it, so
  # the truncate must happen, and before anything bootstraps.
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "TRUNCATE cache_file_parsing" "$DRUSH_LOG"
  [ "$(line_of 'TRUNCATE cache_file_parsing')" -lt "$(line_of updatedb)" ]
}

@test "a missing file_parsing bin does not fail the upgrade" {
  # The bin is created lazily on first write, so a site that never populated it
  # has no table — the truncate must be advisory, never fatal.
  export MOCK_INSTALLED=1 MOCK_SQL_FAIL_PATTERN=cache_file_parsing
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(result)" = "ok" ]
}

@test "upgrade runs config:import AFTER updatedb (config_ignore keeps site config safe)" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "config:import" "$DRUSH_LOG"
  [ "$(line_of updatedb)" -lt "$(line_of config:import)" ]
}

@test "AINCIENT_IMPORT_CONFIG=0 skips config:import" {
  export MOCK_INSTALLED=1 AINCIENT_IMPORT_CONFIG=0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "config:import" "$DRUSH_LOG" || return 1
  [[ "$output" == *"config:import skipped"* ]]
}

@test "failed config:import rolls back and exits non-zero (under the same trap)" {
  export MOCK_INSTALLED=1 MOCK_CIM_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  grep -q "sql:cli" "$DRUSH_LOG"              # restore_snapshot ran
  [[ "$output" == *"rolled back"* ]]
}

@test "failed migration (updatedb) rolls back and exits non-zero" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  grep -q "sql:cli" "$DRUSH_LOG"              # restore_snapshot ran
  grep -q "sql:cli"  "$DRUSH_LOG"
  [[ "$output" == *"rolled back"* ]]
}

@test "a rollback empties the caches without booting the new code" {
  # A cache:rebuild after the restore ran the NEW image's code on the OLD
  # database: it cached the new container (hook map included), and the
  # previous image then served 500s calling a hook it does not have
  # (component-id-rewrite on cms 0556). The restore must clear caches by SQL.
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  cli_line=$(grep -n "sql:cli" "$DRUSH_LOG" | tail -1 | cut -d: -f1)
  ! tail -n +"$cli_line" "$DRUSH_LOG" | grep -q "cache:rebuild" || return 1
  tail -n +"$cli_line" "$DRUSH_LOG" | grep -q "TRUNCATE %I"
}

@test "UNHEALTHY upgrade rolls back too (regression guard: health under the trap)" {
  # Guards the exact bug found on 2026-05-31: a failing health check used to
  # NOT roll back because the ERR trap was cleared before the check ran.
  export MOCK_INSTALLED=1
  export HEALTHCHECK_CMD=false
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  grep -q "sql:cli" "$DRUSH_LOG"
  [[ "$output" == *"rolled back"* ]]
}

@test "rolled-back upgrade records converge.result=rolledback for the updater" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "rolledback" ]
}

@test "the outcome is also written container-locally, with no /shared mounted (Manager sites)" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  rm -rf "$AINCIENT_SHARED_DIR"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(cat "$AINCIENT_LOCAL_RESULT")" = "rolledback" ]
  [ ! -e "$AINCIENT_SHARED_DIR/converge.result" ]
}

@test "a restore that dies leaves result=restoring, never nothing and never rolledback" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1 MOCK_RESTORE_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(cat "$AINCIENT_LOCAL_RESULT")" = "restoring" ]
  [ "$(result)" = "restoring" ]
}

@test "a full converge on data this same release converged notes same-version" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1 ATELIER_VERSION=0.39.0 MOCK_STATE_aincient_appliance_version=0.39.0
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ -e "$(dirname "$AINCIENT_LOCAL_RESULT")/same-version" ]
}

@test "an upgrade from another release, or a dev build, never notes same-version" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1 ATELIER_VERSION=0.39.0 MOCK_STATE_aincient_appliance_version=0.38.1
  run bash "$CONVERGE"
  [ ! -e "$(dirname "$AINCIENT_LOCAL_RESULT")/same-version" ]
  export ATELIER_VERSION=dev MOCK_STATE_aincient_appliance_version=dev
  run bash "$CONVERGE"
  [ ! -e "$(dirname "$AINCIENT_LOCAL_RESULT")/same-version" ]
}

@test "the result file is replaced by a rename, never left as a .tmp" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$(cat "$AINCIENT_LOCAL_RESULT")" = "ok" ]
  [ ! -e "$AINCIENT_LOCAL_RESULT.tmp" ] && [ ! -e "$AINCIENT_SHARED_DIR/converge.result.tmp" ]
}

@test "healthy upgrade does NOT roll back" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "sql:cli" "$DRUSH_LOG" || return 1
  [[ "$output" == *"converge OK"* ]]
}

@test "healthy converge records converge.result=ok for the updater" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(result)" = "ok" ]
}

# --- The upgrade floor ------------------------------------------------------
# The refusal is the interesting half: it must happen BEFORE the snapshot, leave
# the database untouched, and name the waypoint. Everything else about it is a
# question of "does it stay out of the way", which is most of these cases.

@test "site below the upgrade floor is REFUSED before the database is touched" {
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  export MOCK_STATE_aincient_appliance_version=v0.1.1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"REFUSING TO UPGRADE"* ]]
  [[ "$output" == *"0.3.0"* ]]                 # names the waypoint to go through
  # The whole point: no dump, no migration, no rollback — nothing happened.
  ! grep -q "sql:dump"    "$DRUSH_LOG" || return 1
  ! grep -q "updatedb"    "$DRUSH_LOG" || return 1
  ! grep -q "config:import" "$DRUSH_LOG" || return 1
  ! grep -q "sql:cli"    "$DRUSH_LOG" || return 1
  [ "$(result)" = "too-old" ]                  # updater re-pins the old image
}

@test "site AT the floor upgrades normally" {
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  export MOCK_STATE_aincient_appliance_version=0.3.0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
  [ "$(result)" = "ok" ]
}

@test "floor comparison is version-aware, not lexical (0.10.0 is above 0.9.0)" {
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.9.0
  export MOCK_STATE_aincient_appliance_version=0.10.0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "unrecorded site warns but still upgrades (pre-recording installs aren't stranded)" {
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  # No MOCK_STATE_… → State has no record, as on every install that converged
  # before the recording shipped.
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"no recorded Atelier version"* ]]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "an edge build compares as the release it descends from — floor MET" {
  # `v0.5.1+edge.a1b2c3d` is built from a commit descended from v0.5.1, so it
  # contains everything 0.5.1 shipped and satisfies a 0.3.0 floor.
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  export MOCK_STATE_aincient_appliance_version="v0.5.1+edge.a1b2c3d"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" != *"unreleased build"* ]]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "an edge build below the floor is REFUSED like any other site" {
  # The whole point of the stamp change: edge installs used to be ungateable.
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.6.0
  export MOCK_STATE_aincient_appliance_version="v0.5.1+edge.a1b2c3d"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"REFUSING TO UPGRADE"* ]]
  [ "$(result)" = "too-old" ]
}

@test "the OLD edge stamp still has no position in the version order → warns, upgrades" {
  # Installs stamped before the change. They must not be stranded.
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  export MOCK_STATE_aincient_appliance_version="edge+f8bdcb9"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"unreleased build"* ]]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "no floor declared → the floor check is inert" {
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_version=0.0.1
  unset AINCIENT_UPGRADE_FLOOR
  export AINCIENT_UPGRADE_FLOOR_FILE="$BATS_TEST_TMPDIR/absent"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "the floor is read from the baked file, comments and blank lines ignored" {
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_version=0.1.1
  unset AINCIENT_UPGRADE_FLOOR
  export AINCIENT_UPGRADE_FLOOR_FILE="$BATS_TEST_TMPDIR/floor"
  printf '# a comment\n\n0.4.0\n' > "$AINCIENT_UPGRADE_FLOOR_FILE"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"REFUSING TO UPGRADE"* ]]
  [[ "$output" == *"0.4.0"* ]]
}

@test "the SHIPPED floor file parses to a bare version" {
  run bash -c "sed -e 's/#.*//' -e '/^[[:space:]]*\$/d' '$BATS_TEST_DIRNAME/../upgrade-floor' | head -1 | tr -d '[:space:]'"
  [ "$status" -eq 0 ]
  [[ "$output" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
}

# --- Installed code missing from the image ----------------------------------
# The hazard the version floor structurally cannot reach: an `edge` install whose
# stamp has no position in the version order, still carrying modules a later
# release deleted. This check asks the state and the filesystem instead.

# Stage a docroot containing exactly the named extensions, as Drupal lays them out.
stage_docroot() {
  export DRUPAL_ROOT="$BATS_TEST_TMPDIR/web"
  mkdir -p "$DRUPAL_ROOT/modules/contrib" "$DRUPAL_ROOT/core/modules"
  for m in "$@"; do
    mkdir -p "$DRUPAL_ROOT/modules/contrib/$m"
    printf 'name: %s\ntype: module\n' "$m" > "$DRUPAL_ROOT/modules/contrib/$m/$m.info.yml"
  done
}

# Serialize a core.extension blob installing exactly the named extensions.
core_extension() {
  local out='a:2:{s:6:"module";a:0:{'
  for m in "$@"; do out+="s:${#m}:\"${m}\";i:0;"; done
  printf '%s' "${out}}s:5:\"theme\";a:0:{}}"
}

@test "an installed module whose code this image lacks is REFUSED, database untouched" {
  export MOCK_INSTALLED=1
  stage_docroot node aincient_core
  export MOCK_CORE_EXTENSION="$(core_extension node aincient_core ai ai_agents)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"missing code your site uses"* ]]
  [[ "$output" == *"ai"* ]]
  [[ "$output" == *"ai_agents"* ]]
  # Same contract as the floor refusal: nothing happened at all.
  ! grep -q "sql:dump"      "$DRUSH_LOG" || return 1
  ! grep -q "updatedb"      "$DRUSH_LOG" || return 1
  ! grep -q "config:import" "$DRUSH_LOG" || return 1
  ! grep -q "sql:cli"      "$DRUSH_LOG" || return 1
  [ "$(result)" = "missing-code" ]
}

@test "every installed module present → the check is silent and the upgrade proceeds" {
  export MOCK_INSTALLED=1
  stage_docroot node aincient_core aincient_pages
  export MOCK_CORE_EXTENSION="$(core_extension node aincient_core aincient_pages)"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" != *"missing code your site uses"* ]]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "themes count too — they fatal the same way for the same reason" {
  export MOCK_INSTALLED=1
  stage_docroot node aincient_theme
  # olivero installed but absent from this image.
  export MOCK_CORE_EXTENSION='a:2:{s:6:"module";a:0:{s:4:"node";i:0;}s:5:"theme";a:0:{s:14:"aincient_theme";i:0;s:7:"olivero";i:0;}}'
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"olivero"* ]]
  [ "$(result)" = "missing-code" ]
}

@test "an unreadable core.extension warns and stands aside (never refuses on a guess)" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"could not read the installed module list"* ]]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "an empty answer is unknown, not 'nothing is installed'" {
  # The dangerous misreading: treating no rows as an empty module list would make
  # every extension on disk look surplus and refuse nothing — or, inverted, make
  # a real install look entirely missing. Neither: it's unknown.
  export MOCK_INSTALLED=1
  stage_docroot node
  unset MOCK_CORE_EXTENSION
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"could not read the installed module list"* ]]
}

@test "the missing-code scan runs BEFORE the branch decision, so it speaks first" {
  # Both refusals apply here. Missing code wins: it runs before the branch is
  # chosen (that's the fix — it has to be reachable by a site that can't boot),
  # and it is the more specific diagnosis, naming the module to uninstall.
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  export MOCK_STATE_aincient_appliance_version=0.1.1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node ai)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"missing code your site uses"* ]]
  [ "$(result)" = "missing-code" ]
  ! grep -q "sql:dump" "$DRUSH_LOG" || return 1
}

@test "the floor alone still refuses, before the database is touched" {
  export MOCK_INSTALLED=1
  export AINCIENT_UPGRADE_FLOOR=0.3.0
  export MOCK_STATE_aincient_appliance_version=0.1.1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"REFUSING TO UPGRADE"* ]]
  [ "$(result)" = "too-old" ]
  ! grep -q "sql:dump" "$DRUSH_LOG" || return 1
}

@test "a fresh install skips both refusals (there is no state to be wrong about)" {
  export MOCK_INSTALLED=0
  stage_docroot node
  export AINCIENT_UPGRADE_FLOOR=9.9.9
  export MOCK_CORE_EXTENSION="$(core_extension node ai)"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "site:install" "$DRUSH_LOG"
  [ "$(result)" = "ok" ]
}

@test "a successful converge records the version it converged at" {
  export MOCK_INSTALLED=1
  export ATELIER_VERSION=v0.4.0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "state:set aincient.appliance_version v0.4.0" "$DRUSH_LOG"
}

@test "a rolled-back upgrade does NOT record the new version" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  export ATELIER_VERSION=v0.4.0
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  ! grep -q "state:set aincient.appliance_version" "$DRUSH_LOG" || return 1
}

@test "an unstamped build records nothing rather than 'dev'" {
  export MOCK_INSTALLED=1
  export ATELIER_VERSION=dev
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "state:set aincient.appliance_version" "$DRUSH_LOG" || return 1
}

@test "a fresh install records its version too (so its first upgrade is checkable)" {
  export MOCK_INSTALLED=0
  export ATELIER_VERSION=v0.4.0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "state:set aincient.appliance_version v0.4.0" "$DRUSH_LOG"
}

@test "fresh install with no AINCIENT_ADMIN_PASS mints + records a random password" {
  export MOCK_INSTALLED=0
  unset AINCIENT_ADMIN_PASS
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  # site:install received a non-empty, non-'admin' --account-pass
  grep -q -- "--account-pass=" "$DRUSH_LOG"
  ! grep -qE -- "--account-pass=admin( |$)" "$DRUSH_LOG" || return 1
  [ -s "$AINCIENT_PRIVATE_DIR/INITIAL_ADMIN_PASSWORD" ]
  # The minted password must never reach the converge log (CRA hardening M2).
  pw="$(cat "$AINCIENT_PRIVATE_DIR/INITIAL_ADMIN_PASSWORD")"
  [ -n "$pw" ]
  [[ "$output" != *"$pw"* ]]
}

# --- Pack enablement (plans/byo-components.md §6.6, Phase 4) ------------------
# Declarative packs.d drop-ins, enabled AFTER config:import (a full-set cim
# syncs core.extension and would uninstall a pack enabled before it), never
# fatal, and mounted sources get linked into modules/packs.

# Call AFTER stage_docroot — reuses its DRUPAL_ROOT so the staged info.yml
# files (check_installed_code_present) stay visible.
pack_env() {
  export AINCIENT_PACKS_D="$BATS_TEST_TMPDIR/packs.d"
  export AINCIENT_PACKS_SRC="$BATS_TEST_TMPDIR/packs"
  export AINCIENT_PACKS_LINK_DIR="$DRUPAL_ROOT/modules/packs"
  mkdir -p "$AINCIENT_PACKS_D" "$AINCIENT_PACKS_SRC" "$DRUPAL_ROOT/modules/custom"
}

@test "packs.d drop-in → pm:install AFTER config:import, boot still ok" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  pack_env
  printf 'module: acme_pack\n' > "$AINCIENT_PACKS_D/acme.yml"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(result)" = "ok" ]
  grep -q "pm:install acme_pack -y" "$DRUSH_LOG"
  cim_line=$(line_of "config:import")
  pack_line=$(line_of "pm:install acme_pack")
  [ "$cim_line" -lt "$pack_line" ]
  # The boot hands over a catalog that already carries the pack: one rebuild
  # AFTER the enable loop (the web process has been seen serving a pre-enable
  # compiled catalog otherwise).
  rebuild_line=$(grep -n "cache:rebuild" "$DRUSH_LOG" | tail -1 | cut -d: -f1)
  [ "$pack_line" -lt "$rebuild_line" ]
}

@test "no packs.d entries → no pm:install, nothing breaks" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  pack_env
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "pm:install" "$DRUSH_LOG" || return 1
}

@test "a pack that fails to enable is SKIPPED — boot succeeds, others enable" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  pack_env
  printf 'module: bad_pack\n'  > "$AINCIENT_PACKS_D/bad.yml"
  printf 'module: good_pack\n' > "$AINCIENT_PACKS_D/good.yml"
  export MOCK_PM_INSTALL_FAIL=bad_pack
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(result)" = "ok" ]
  [[ "$output" == *"bad_pack failed to enable"* ]]
  grep -q "pm:install good_pack -y" "$DRUSH_LOG"
}

@test "a mounted pack source is symlinked into modules/packs before enabling" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  pack_env
  mkdir -p "$AINCIENT_PACKS_SRC/acme_pack"
  printf 'module: acme_pack\n' > "$AINCIENT_PACKS_D/acme.yml"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ -L "$AINCIENT_PACKS_LINK_DIR/acme_pack" ]
  [ "$(readlink "$AINCIENT_PACKS_LINK_DIR/acme_pack")" = "$AINCIENT_PACKS_SRC/acme_pack" ]
  grep -q "pm:install acme_pack -y" "$DRUSH_LOG"
}

@test "an INSTALLED mounted pack on a fresh container is linked before the missing-code check" {
  # The dev-stack image swap: the site has acme_pack installed, the new
  # container's modules/packs is empty, the source is mounted. It used to be
  # linked only in enable_packs, after the check, so every swap was refused.
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node acme_pack)"
  pack_env
  mkdir -p "$AINCIENT_PACKS_SRC/acme_pack"
  printf 'name: acme\ntype: module\n' > "$AINCIENT_PACKS_SRC/acme_pack/acme_pack.info.yml"
  printf 'module: acme_pack\n' > "$AINCIENT_PACKS_D/acme.yml"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" != *"missing code your site uses"* ]]
  [ -L "$AINCIENT_PACKS_LINK_DIR/acme_pack" ]
  [ "$(result)" = "ok" ]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "an installed pack with NO source mounted is still refused as missing code" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node acme_pack)"
  pack_env
  printf 'module: acme_pack\n' > "$AINCIENT_PACKS_D/acme.yml"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"missing code your site uses"* ]]
  [ "$(result)" = "missing-code" ]
  ! grep -q "updatedb" "$DRUSH_LOG" || return 1
}

@test "a BAKED pack (modules/custom) is never shadowed by a mount link" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  pack_env
  mkdir -p "$AINCIENT_PACKS_SRC/acme_pack" "$DRUPAL_ROOT/modules/custom/acme_pack"
  printf 'module: acme_pack\n' > "$AINCIENT_PACKS_D/acme.yml"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ ! -e "$AINCIENT_PACKS_LINK_DIR/acme_pack" ]
  grep -q "pm:install acme_pack -y" "$DRUSH_LOG"
}

@test "a drop-in without a valid module key is skipped with a warning" {
  export MOCK_INSTALLED=1
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node)"
  pack_env
  printf 'name: whoops\n' > "$AINCIENT_PACKS_D/broken.yml"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"declares no valid 'module:' key"* ]]
  ! grep -q "pm:install" "$DRUSH_LOG" || return 1
}

# --- The restart fast path (C-03: a woken resting site boots in seconds) -----
# The fingerprint is recorded in State after a successful converge; the same
# build on the same database then skips the upgrade work. Anything else — a new
# build, a rolled-back or restored database, no fingerprint file — upgrades.

fp_setup() {
  export AINCIENT_FINGERPRINT_FILE="$BATS_TEST_TMPDIR/build-fingerprint"
  export AINCIENT_PACKS_SRC="$BATS_TEST_TMPDIR/packs-src"
  mkdir -p "$AINCIENT_PACKS_SRC"
  printf 'abc123\n' > "$AINCIENT_FINGERPRINT_FILE"
}
# What converge derives from the file (plus the import switch it reads).
fp_of() {
  local newest
  newest="$(ls "$AINCIENT_SNAPSHOT_DIR"/pre-converge-*.sql.gz 2>/dev/null | sort | tail -1)" || true
  { cat "$AINCIENT_FINGERPRINT_FILE"; printf 'import-config=%s\nbackup=%s\n' "${AINCIENT_IMPORT_CONFIG:-1}" "$(basename "${newest:-none}")"; } | sha256sum | cut -c1-64
}

@test "a successful upgrade records this build's fingerprint" {
  fp_setup
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "state:set aincient.appliance_converged $(fp_of)" "$DRUSH_LOG"
}

@test "a fresh install records the fingerprint too" {
  fp_setup
  export MOCK_INSTALLED=0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "state:set aincient.appliance_converged $(fp_of)" "$DRUSH_LOG"
}

@test "the same build on the same database restarts: no snapshot, updates, import, rebuild or health gate" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  export HEALTHCHECK_CMD=false   # would fail the converge if it ran
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"restart (no snapshot"* ]]
  ! grep -q "sql:dump" "$DRUSH_LOG" || return 1
  ! grep -q "updatedb" "$DRUSH_LOG" || return 1
  ! grep -q "config:import" "$DRUSH_LOG" || return 1
  ! grep -q "cache:rebuild" "$DRUSH_LOG" || return 1
  ! grep -q "TRUNCATE" "$DRUSH_LOG" || return 1
  ! grep -q "state:set" "$DRUSH_LOG" || return 1
  [ "$(result)" = "ok" ]
}

@test "a restart still runs the missing-code check first" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  stage_docroot node
  export MOCK_CORE_EXTENSION="$(core_extension node ai)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "missing-code" ]
}

@test "a changed db collation library is reindexed, even on a restart (cms #86)" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"   # same app build: db image moved alone
  export MOCK_STALE_COLLATION="aincient postgres template1"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"rebuilding indexes"* ]]
  # REINDEX first, then each stale database's version, and before Drupal work.
  [ "$(line_of 'REINDEX DATABASE')" -lt "$(line_of 'ALTER DATABASE aincient REFRESH')" ]
  grep -q "ALTER DATABASE postgres REFRESH COLLATION VERSION" "$DRUSH_LOG"
  grep -q "ALTER DATABASE template1 REFRESH COLLATION VERSION" "$DRUSH_LOG"
  [ "$(result)" = "ok" ]
}

@test "matching collation versions: no reindex" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "REINDEX" "$DRUSH_LOG" || return 1
  ! grep -q "REFRESH COLLATION" "$DRUSH_LOG" || return 1
}

@test "a failed reindex leaves the versions stale (next start retries) and still boots" {
  export MOCK_INSTALLED=1
  export MOCK_STALE_COLLATION="aincient"
  export MOCK_SQL_FAIL_PATTERN="REINDEX"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"NOT refreshed"* ]]
  ! grep -q "REFRESH COLLATION" "$DRUSH_LOG" || return 1
}

@test "a different build (or a restored older database) upgrades in full" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged=0000000000000000000000000000000000000000000000000000000000000000
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "sql:dump" "$DRUSH_LOG"
  grep -q "updatedb" "$DRUSH_LOG"
  grep -q "config:import" "$DRUSH_LOG"
}

@test "pages are made ready for shared drafts after the config import and before the caches, on an upgrade and an install" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(line_of 'config:import')" -lt "$(line_of 'aincient:prepare-shared-drafts')" ]
  [ "$(line_of 'aincient:prepare-shared-drafts')" -lt "$(line_of 'cache:rebuild')" ]
  : > "$DRUSH_LOG"
  export MOCK_INSTALLED=0
  rm -f "$AINCIENT_SNAPSHOT_DIR"/*   # a new site: no backups
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(line_of 'pm:install aincient_demo')" -lt "$(line_of 'aincient:prepare-shared-drafts')" ]
}

@test "pages that were never made ready: the upgrade rolls back, the install fails" {
  fp_setup
  export MOCK_INSTALLED=1 MOCK_DRAFTS_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"ERROR: the pages could not be made ready for shared drafts"* ]]
  [ "$(result)" = "rolledback" ]
  grep -q "sql:cli" "$DRUSH_LOG"
  ! grep -q "state:set aincient.appliance_converged" "$DRUSH_LOG" || return 1
  export MOCK_INSTALLED=0
  rm -f "$AINCIENT_SNAPSHOT_DIR"/*   # a new site: no backups
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "install-failed" ]
}

@test "pages that were ready before and cannot be made ready again: a warning, a healthy site, another try" {
  fp_setup
  export MOCK_INSTALLED=1 MOCK_DRAFTS_FAIL=1 MOCK_DRAFTS_BEFORE=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"WARNING: pages written by an older release could not be made ready"* ]]
  [ "$(result)" = "ok" ]
  ! grep -q "sql:cli" "$DRUSH_LOG" || return 1
  ! grep -q "state:set aincient.appliance_converged" "$DRUSH_LOG" || return 1
}

@test "a missing language field is added before the pages are made ready, on an install and an upgrade" {
  export MOCK_COLUMN_MISSING=1
  for installed in 0 1; do
    : > "$DRUSH_LOG"
    export MOCK_INSTALLED=$installed
    run bash "$CONVERGE"
    [ "$status" -eq 0 ]
    [[ "$output" == *"the field was added"* ]]
    [ "$(line_of 'revision_graph_update_11002')" -lt "$(line_of 'aincient:prepare-shared-drafts')" ]
    [ "$(result)" = "ok" ]
  done
}

@test "an install whose language field cannot be added fails; an upgrade of a site that was ready only warns" {
  export MOCK_COLUMN_MISSING=1 MOCK_COLUMN_REPAIR_FAIL=1 MOCK_DRAFTS_FAIL=1 MOCK_DRAFTS_BEFORE=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "install-failed" ]
  [[ "$output" == *"the install is incomplete"* ]]
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"the field could not be added"* ]]
  [ "$(result)" = "ok" ]
}

@test "with the language field there, nothing is repaired" {
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "revision_graph_update" "$DRUSH_LOG" || return 1
}

@test "a rolled-back upgrade does NOT record the fingerprint" {
  fp_setup
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  ! grep -q "state:set aincient.appliance_converged" "$DRUSH_LOG" || return 1
}

@test "no fingerprint file → always the full upgrade, nothing recorded" {
  export MOCK_INSTALLED=1
  export AINCIENT_FINGERPRINT_FILE="$BATS_TEST_TMPDIR/absent"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
  ! grep -q "state:get aincient.appliance_converged" "$DRUSH_LOG" || return 1
  ! grep -q "state:set aincient.appliance_converged" "$DRUSH_LOG" || return 1
}

@test "mounted pack sources (a dev stack) → always the full upgrade" {
  fp_setup
  mkdir -p "$AINCIENT_PACKS_SRC/my_pack"
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "AINCIENT_FAST_RESTART=0 → always the full upgrade" {
  fp_setup
  export MOCK_INSTALLED=1 AINCIENT_FAST_RESTART=0
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
  # The update took the old record away: without a new one the next plain
  # restart would be a full upgrade too.
  grep -q "state:set aincient.appliance_converged $(fp_of)" "$DRUSH_LOG"
}

@test "another release ran here since (its backup is the newest) → full upgrade" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  mkdir -p "$AINCIENT_SNAPSHOT_DIR"
  echo x | gzip > "$AINCIENT_SNAPSHOT_DIR/pre-converge-20990101-000000.sql.gz"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "turning config import off changes the fingerprint → full upgrade" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  export AINCIENT_IMPORT_CONFIG=0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "updatedb" "$DRUSH_LOG"
}

@test "a restart applies credential seeds only when the environment names some" {
  fp_setup
  export MOCK_INSTALLED=1
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  run bash "$CONVERGE"
  ! grep -q "aincient:seed-credentials" "$DRUSH_LOG" || return 1
  : > "$DRUSH_LOG"
  export ATELIER_DEFAULT_OPENAI_KEY=x
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "aincient:seed-credentials" "$DRUSH_LOG"
}

@test "fresh install runs the health gate strict (0562); an upgrade does not" {
  probe="$BATS_TEST_TMPDIR/health-probe.sh"
  printf '#!/usr/bin/env bash\necho "strict=${AINCIENT_HEALTH_STRICT_FRONT:-0}" >> "%s/health.env"\n' "$BATS_TEST_TMPDIR" > "$probe"
  chmod +x "$probe"
  export HEALTHCHECK_CMD="$probe"

  export MOCK_INSTALLED=0
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -qx "strict=1" "$BATS_TEST_TMPDIR/health.env"

  : > "$BATS_TEST_TMPDIR/health.env"
  export MOCK_INSTALLED=1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -qx "strict=0" "$BATS_TEST_TMPDIR/health.env"
}

# --- An update that is cut off, and a backup that cannot be made ---------------
# Review of 2026-12-26, B2-1, B2-2, B2-3, B2-8, B2-9.

# The one backup's file name.
the_backup() { ls "$AINCIENT_SNAPSHOT_DIR" | grep pre-converge | head -1; }
note() { cat "$AINCIENT_PRIVATE_DIR/converge.note" 2>/dev/null; }

@test "killed during the updates → the next start puts that backup back first, then updates" {
  export MOCK_INSTALLED=1
  MOCK_KILL_AT=updatedb run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$(note)" == *"backup=unfinished-"* ]]
  # What an older release that runs now would prune.
  rm -f "$AINCIENT_SNAPSHOT_DIR"/pre-converge-*
  : > "$DRUSH_LOG"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [[ "$output" == *"putting its backup back first"* ]]
  [ "$(line_of sql:cli)" -lt "$(line_of updatedb)" ]
  grep -q snapshot-data "$DRUSH_LOG.restored"
  ! grep -q "sql:dump" "$DRUSH_LOG" || return 1          # the first try's backup is used again
  [ "$(ls "$AINCIENT_SNAPSHOT_DIR" | wc -l)" -eq 1 ]
  [[ "$(the_backup)" == pre-converge-* ]]
  [ -z "$(note)" ]
  [ ! -e "$DRUSH_LOG.token" ]
  [ "$(result)" = "ok" ]
}

@test "killed while restoring → the next start restores again; it never installs" {
  export MOCK_INSTALLED=1
  MOCK_UPDATEDB_FAIL=1 MOCK_KILL_AT=sql:cli run bash "$CONVERGE"
  [ -n "$(note)" ]
  [ "$(result)" = "restoring" ]
  # Whatever the site can do meanwhile, the restore comes first.
  : > "$DRUSH_LOG"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(line_of sql:cli)" -lt "$(line_of updatedb)" ]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
}

@test "a restore that fails keeps the note, names the backup, and is tried again" {
  export MOCK_INSTALLED=1
  MOCK_UPDATEDB_FAIL=1 MOCK_RESTORE_FAIL=1 run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"$AINCIENT_SNAPSHOT_DIR/unfinished-"* ]]
  [[ "$output" != *"down -v"* ]]
  [ "$(result)" = "restoring" ]
  MOCK_RESTORE_FAIL=1 run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "restoring" ]
  [ -n "$(note)" ]
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ -z "$(note)" ]
}

@test "an older release ran since, or somebody restored → the old backup is not put back" {
  export MOCK_INSTALLED=1
  MOCK_KILL_AT=updatedb run bash "$CONVERGE"
  cp "$DRUSH_LOG.token" "$BATS_TEST_TMPDIR/token"; note > "$BATS_TEST_TMPDIR/note"
  : > "$DRUSH_LOG"
  MOCK_OLDER_RAN=1 MOCK_KILL_AT=sql:dump run bash "$CONVERGE"
  ! grep -q "sql:cli" "$DRUSH_LOG" || return 1
  [ -z "$(note)" ]
  cp "$BATS_TEST_TMPDIR/note" "$AINCIENT_PRIVATE_DIR/converge.note"; rm -f "$DRUSH_LOG.token"
  : > "$DRUSH_LOG"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  ! grep -q "sql:cli" "$DRUSH_LOG" || return 1
}

@test "the restore is one transaction that stops at the first error and counts the tables" {
  export MOCK_INSTALLED=1 MOCK_UPDATEDB_FAIL=1
  run bash "$CONVERGE"
  [ "$(head -1 "$DRUSH_LOG.restored")" = '\set ON_ERROR_STOP on' ]
  [ "$(sed -n 2p "$DRUSH_LOG.restored")" = 'BEGIN;' ]
  [ "$(tail -1 "$DRUSH_LOG.restored")" = 'COMMIT;' ]
  grep -q "<> 2 THEN" "$DRUSH_LOG.restored"   # not the one inside the data
  ! grep -q "transaction_timeout" "$DRUSH_LOG.restored" || return 1
  grep -q -- "sql:dump.*--create-db.*--extra-dump=--no-comments" "$DRUSH_LOG"
  [ "$(result)" = "rolledback" ]
  [ -z "$(note)" ]
}

@test "a failure inside a step's own function rolls back too" {
  export MOCK_INSTALLED=1 MOCK_DRAFTS_FAIL=1
  run bash "$CONVERGE"
  [ "$(result)" = "rolledback" ]
}

@test "an empty database beside backups → REFUSED, nothing installed, the backup named" {
  export MOCK_INSTALLED=0
  echo x | gzip > "$AINCIENT_SNAPSHOT_DIR/pre-converge-20260101-000000.sql.gz"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
  [ "$(result)" = "backups-exist" ]
  [[ "$output" == *"pre-converge-20260101-000000.sql.gz"* ]]
}

@test "too little room for the backup → nothing changed, says how much is missing" {
  export MOCK_INSTALLED=1 MOCK_DB_KB=999999999999
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [[ "$output" == *"the disk is too full"* ]]
  [[ "$output" == *"MB more"* ]]
  [ "$(result)" = "no-snapshot" ]
  ! grep -q "sql:dump\|updatedb" "$DRUSH_LOG" || return 1
}

@test "a backup that cannot be written → nothing changed, no half file left" {
  export MOCK_INSTALLED=1 MOCK_DUMP_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "no-snapshot" ]
  [ -z "$(ls "$AINCIENT_SNAPSHOT_DIR")" ]
  ! grep -q "updatedb" "$DRUSH_LOG" || return 1
}

@test "a database that cannot be marked → nothing migrated, result says so" {
  export MOCK_INSTALLED=1 MOCK_MARK_FAIL=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "no-snapshot" ]
  ! grep -q "updatedb" "$DRUSH_LOG" || return 1
  [ -z "$(note)" ]
}

@test "the backup from before the first try outlives any number of tries" {
  export MOCK_INSTALLED=1 AINCIENT_SNAPSHOT_KEEP=1
  echo x | gzip > "$AINCIENT_SNAPSHOT_DIR/pre-converge-20260101-000000.sql.gz"
  MOCK_UPDATEDB_FAIL=1 run bash "$CONVERGE"
  first="$(ls "$AINCIENT_SNAPSHOT_DIR" | grep first-try)"
  sleep 1
  MOCK_UPDATEDB_FAIL=1 run bash "$CONVERGE"
  [ "$(ls "$AINCIENT_SNAPSHOT_DIR" | grep first-try)" = "$first" ]
  sleep 1
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(ls "$AINCIENT_SNAPSHOT_DIR" | wc -l)" -eq 1 ]
}

@test "maintenance mode the owner switched on is off for the check and on again after it" {
  export MOCK_INSTALLED=1 MOCK_STATE_system_maintenance_mode=1
  export HEALTHCHECK_CMD="$BATS_TEST_TMPDIR/health"
  printf '#!/bin/sh\necho HEALTH >> "%s"\n' "$DRUSH_LOG" > "$HEALTHCHECK_CMD"; chmod +x "$HEALTHCHECK_CMD"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ "$(line_of 'state:set system.maintenance_mode 0')" -lt "$(line_of HEALTH)" ]
  [ "$(line_of HEALTH)" -lt "$(line_of 'state:set system.maintenance_mode 1')" ]
}

@test "a database that never answers says so in the result (entrypoint.sh waits on it)" {
  MOCK_DB_READY=1 run bash "$CONVERGE"
  [ "$(cat "$AINCIENT_LOCAL_RESULT")" = "no-database" ]
}

@test "the token cannot be read → the note stays and nothing is migrated further" {
  export MOCK_INSTALLED=1
  MOCK_KILL_AT=updatedb run bash "$CONVERGE"
  : > "$DRUSH_LOG"
  MOCK_NOTE_UNKNOWN=1 run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "restoring" ]
  [ -n "$(note)" ]
  ! grep -q "updatedb\|sql:dump\|sql:cli" "$DRUSH_LOG" || return 1
}

@test "an older release's rollback left the database empty → the noted backup comes back" {
  export MOCK_INSTALLED=1
  MOCK_KILL_AT=updatedb run bash "$CONVERGE"
  : > "$DRUSH_LOG"
  MOCK_INSTALLED=0 MOCK_NOTE_UNKNOWN=1 run bash "$CONVERGE"
  grep -q "sql:cli" "$DRUSH_LOG"
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
}

@test "a database that stops answering is never taken for an empty one" {
  export MOCK_INSTALLED=0 MOCK_TABLE_COUNT_FAIL=1 MOCK_DB_SILENT=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "no-database" ]
  ! grep -q "site:install" "$DRUSH_LOG" || return 1
}

@test "a second converge waits for the first" {
  export MOCK_INSTALLED=1
  ( flock 9; sleep 2; echo FIRST-DONE >> "$DRUSH_LOG" ) 9>>"$AINCIENT_PRIVATE_DIR/converge.lock" &
  sleep 0.5
  run bash "$CONVERGE"
  wait
  [ "$status" -eq 0 ]
  [[ "$output" == *"waiting for it"* ]]
  [ "$(head -1 "$DRUSH_LOG")" = "FIRST-DONE" ]
}

@test "a restore run inside the maintenance page's container is not failed by the page, and ends it" {
  export MOCK_INSTALLED=1 AINCIENT_MAINTENANCE_FLAG="$BATS_TEST_TMPDIR/maintenance"
  : > "$AINCIENT_MAINTENANCE_FLAG"
  export HEALTHCHECK_CMD="$BATS_TEST_DIRNAME/../healthcheck.sh"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
}

@test "an older release's restore was cut off half way → the noted backup comes back" {
  export MOCK_INSTALLED=1
  MOCK_KILL_AT=updatedb run bash "$CONVERGE"
  rm -f "$DRUSH_LOG.token"
  : > "$DRUSH_LOG"
  MOCK_HALF_LOADED=1 run bash "$CONVERGE"
  grep -q "sql:cli" "$DRUSH_LOG"
}

@test "a restore was cut off, and there is no note → refused, nothing changed, the backups and the steps named" {
  fp_setup
  export MOCK_INSTALLED=1 MOCK_HALF_LOADED=1
  echo x | gzip > "$AINCIENT_SNAPSHOT_DIR/pre-converge-20200102-000000.sql.gz"
  # Also when the restored rows say that this build converged the site.
  export MOCK_STATE_aincient_appliance_converged="$(fp_of)"
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "backups-exist" ]
  [[ "$output" == *"20200102"*"gzip -t"*"DROP SCHEMA public CASCADE"*"CREATE EXTENSION vector"* ]]
  ! grep -qE "updatedb|sql:cli|sql:dump" "$DRUSH_LOG" || return 1
}

@test "cut off so early that key_value is not there yet → refused too" {
  export MOCK_INSTALLED=0 MOCK_TABLE_COUNT=5 MOCK_NO_KEY_VALUE=1
  run bash "$CONVERGE"
  [ "$(result)" = "backups-exist" ]
  [[ "$output" == *"empty database volume"* ]]
}

@test "a new database volume beside backups (Manager's restore) → installs, and keeps the newest backup" {
  export MOCK_INSTALLED=0 MOCK_VECTOR=0
  echo x | gzip > "$AINCIENT_SNAPSHOT_DIR/pre-converge-20260101-000000.sql.gz"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q "site:install" "$DRUSH_LOG"
  [ -e "$AINCIENT_SNAPSHOT_DIR/site-before-20260101-000000.sql.gz" ]
  [[ "$output" == *"pre-converge-20260101-000000.sql.gz"* ]]
}

@test "the first tries without a database are no FATAL (Manager keeps the first one as the reason)" {
  export MOCK_DB_READY=1
  AINCIENT_CONVERGE_TRY=1 run bash "$CONVERGE"
  [ "$status" -ne 0 ] && [[ "$output" == *"not reachable"* ]] && [[ "$output" != *"FATAL"* ]]
  AINCIENT_CONVERGE_TRY=4 run bash "$CONVERGE"
  [[ "$output" == *"FATAL: database not reachable"* ]]
}

@test "whether the database is complete cannot be read, and there is no note → no answer, nothing changed" {
  export MOCK_INSTALLED=1 MOCK_NOTE_UNKNOWN=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "no-database" ]
  ! grep -qE "updatedb|sql:cli|sql:dump" "$DRUSH_LOG" || return 1
}

@test "half a database and no backup → refused, nothing changed" {
  export MOCK_INSTALLED=1 MOCK_HALF_LOADED=1
  run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "backups-exist" ]
  ! grep -qE "updatedb|sql:cli|sql:dump" "$DRUSH_LOG" || return 1
}

@test "no answer right after the marking → the note stays, and nobody serves the site meanwhile" {
  export MOCK_INSTALLED=1
  MOCK_NOTE_UNKNOWN=marked run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "no-database" ]
  [ -n "$(note)" ]
}

@test "other schemas stay out of the backup; one that cannot be named stops the update first" {
  export MOCK_INSTALLED=1
  MOCK_SCHEMAS="theirs more_1" run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -q -- "--exclude-schema=theirs --exclude-schema=more_1" "$DRUSH_LOG"
  : > "$DRUSH_LOG"
  MOCK_SCHEMAS="My-Schema" run bash "$CONVERGE"
  [ "$status" -ne 0 ]
  [ "$(result)" = "no-snapshot" ]
  ! grep -q "sql:dump\|updatedb" "$DRUSH_LOG" || return 1
}

@test "rolled back to another version's data → the maintenance page is up before converge ends" {
  export MOCK_INSTALLED=1 AINCIENT_MAINTENANCE_FLAG="$BATS_TEST_TMPDIR/maintenance"
  MOCK_UPDATEDB_FAIL=1 run bash "$CONVERGE"
  [ "$(result)" = "rolledback" ]
  [ -e "$AINCIENT_MAINTENANCE_FLAG" ]
}

@test "the backups are listed by their time; another site's go last and are named so" {
  export MOCK_INSTALLED=1 MOCK_HALF_LOADED=1
  for f in site-before-20270101-000000 pre-converge-20200102-000000 unfinished-20210102-000000; do echo x | gzip > "$AINCIENT_SNAPSHOT_DIR/$f.sql.gz"; done
  run bash "$CONVERGE"
  [[ "$output" == *"unfinished-20210102"*"pre-converge-20200102"*"site-before-20270101-000000.sql.gz  (another site"* ]]
}

@test "a first install leaves the mark of a site only once there is one" {
  export MOCK_INSTALLED=0 MOCK_VECTOR=0
  MOCK_KILL_AT=site:install run bash "$CONVERGE"
  ! grep -q "CREATE EXTENSION" "$DRUSH_LOG" || return 1
  : > "$DRUSH_LOG"
  run bash "$CONVERGE"
  [ "$status" -eq 0 ]
  grep -A99 "site:install" "$DRUSH_LOG" | grep -q "CREATE EXTENSION"
}
