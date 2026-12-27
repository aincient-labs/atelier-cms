#!/usr/bin/env bash
#
# Pages that cannot be made ready for shared drafts, on real Docker (umbrella
# DECISIONS 0528, 0656; plans/shared-drafts-hardening.md B6). converge.bats proves
# the wording against a mock drush; this proves what the real command says and does:
#   1. ready before: a warning, a healthy site, and the next start tries again;
#   2. never ready: the upgrade rolls back, because nobody could edit a page;
#   3. the next good start makes them ready;
#   4. a site without the field for the language of a version gets it (2026-12-25);
#   5. an error in a web request is in the container's log, without the values a
#      failed query was called with (0668).
#
#   NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
export AINCIENT_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
export HASH_SALT="notready-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8094}"
WORK="$(mktemp -d)"
IN_IMAGE=/opt/drupal/web/modules/custom/aincient_pages/src/WorkingCopy/UnrecordedVersions.php
BASE=(docker compose -p atelier-draftsnotready -f "$DOCKER_DIR/compose.yaml")
BROKEN=("${BASE[@]}" -f "$WORK/broken.yaml")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; exit 1; }
cleanup() { "${BASE[@]}" down -v >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT
drush() { "${BASE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
# A new container on the same volumes, without the last start's result.
restart() {
  "${BASE[@]}" exec -T app rm -f /shared/converge.result
  "$@" up -d --force-recreate app >/dev/null 2>&1
}
converged() {
  local r='' want="${1:-ok}"
  for _ in $(seq 1 150); do
    r=$("${BASE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' 2>/dev/null || true)
    case "$r" in ''|restoring) sleep 2 ;; *) break ;; esac
  done
  [ "$r" = "$want" ] || { "${BASE[@]}" logs app | tail -40; bad "converge.result='${r:-<none>}'"; }
}
said() { "${BASE[@]}" logs app 2>&1 | grep -F "$1" >/dev/null || { "${BASE[@]}" logs app | tail -40; bad "the log does not say: $1"; }; }
ready() { drush php:eval 'print "READY=" . (int) \Drupal::service("aincient_core.shared_drafts_preparation")->done();' 2>/dev/null | found 'READY=1'; }
fingerprint() { drush state:get aincient.appliance_converged --format=string 2>/dev/null | tr -d '[:space:]'; }

# The preparation as the image has it, but failing.
docker run --rm --entrypoint cat "$AINCIENT_IMAGE" "$IN_IMAGE" |
  sed 's/public function record(): int {/&\n    throw new \\LogicException("Broken for the test.");/' >"$WORK/UnrecordedVersions.php"
grep -q 'Broken for the test' "$WORK/UnrecordedVersions.php" || bad "could not break the preparation"
chmod 644 "$WORK/UnrecordedVersions.php"
printf 'services:\n  app:\n    volumes:\n      - %s:%s:ro\n' "$WORK/UnrecordedVersions.php" "$IN_IMAGE" >"$WORK/broken.yaml"

"${BASE[@]}" down -v >/dev/null 2>&1 || true
"${BASE[@]}" up -d >/dev/null 2>&1
converged
ready || bad "a fresh install is not ready for shared drafts"
[ -n "$(fingerprint)" ] || bad "the install recorded no fingerprint"
ok "installed, ready for shared drafts"

drush state:delete aincient.appliance_converged >/dev/null
restart "${BROKEN[@]}"
converged
said 'WARNING: pages written by an older release could not be made ready'
said 'Broken for the test.'
ready || bad "forgot that the pages were ready before"
[ -z "$(fingerprint)" ] || bad "recorded as converged: the next start would not try again"
ok "ready before: a warning, a healthy site, another try is owed"

drush state:delete aincient.shared_drafts >/dev/null
restart "${BROKEN[@]}"
converged rolledback
said 'ERROR: the pages could not be made ready for shared drafts'
ok "never ready: the upgrade rolls back"

restart "${BASE[@]}"
converged
ready || bad "the next start did not make the pages ready"
[ -n "$(fingerprint)" ] || bad "the good start recorded no fingerprint"
ok "the next good start makes them ready"

# As the one bad install in 28 left it: no column, and nothing knows of the field.
drush php:eval '$m = \Drupal::entityDefinitionUpdateManager(); $m->uninstallFieldStorageDefinition($m->getFieldStorageDefinition("revision_graph_branch", "node")); \Drupal::state()->delete("aincient.appliance_converged");' >/dev/null
column() { drush sql:query "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'node_field_revision' AND column_name = 'revision_graph_branch';" | tr -d '[:space:]'; }
[ "$(column)" = 0 ] || bad "could not take the language field away"
restart "${BASE[@]}"
converged
said 'the field was added'
[ "$(column)" = 1 ] || bad "the language field is still missing"
ready || bad "not ready after the repair"
[ -n "$(fingerprint)" ] || bad "the repaired start recorded no fingerprint"
ok "a missing language field is added at the next start"

drush sql:query 'ALTER TABLE path_alias RENAME TO path_alias_away;' >/dev/null
"${BASE[@]}" exec -T app curl -s -o /dev/null http://localhost/our-secret-words || true
drush sql:query 'ALTER TABLE path_alias_away RENAME TO path_alias;' >/dev/null
line="$("${BASE[@]}" logs app 2>&1 | grep -F 'Atelier error [php]' | tail -1)"
[ -n "$line" ] || { "${BASE[@]}" logs app | tail -20; bad "the error is not in the container's log"; }
case "$line" in *DatabaseExceptionWrapper*) ;; *) bad "the line has no kind: $line" ;; esac
# The access log names the address asked for; no other line may.
"${BASE[@]}" logs app 2>&1 | grep -F 'our-secret-words' | grep -vF '"GET /our-secret-words' && bad "the log holds what the query was called with"
ok "an error is in the container's log, without the values"
