#!/usr/bin/env bash
#
# Shared drafts under load on the real appliance image (plans/shared-drafts.md m4-4):
# fresh install, seven pages, then docker/tests/drafts_load.py. Fails when a
# batch is lost, applied twice or refused, or when the push p95 is over 300 ms.
#
#   NEW_IMAGE=atelier-cms:candidate LOAD_SECONDS=60 bash $0
set -euo pipefail

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
HASH_SALT="drafts-$(openssl rand -hex 16)"
export HASH_SALT
export HTTP_PORT="${HTTP_PORT:-8090}"
COMPOSE=(docker compose -p atelier-draftspike -f "$DOCKER_DIR/compose.yaml")
cleanup() { echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT
drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }

echo "== fresh install =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
AINCIENT_IMAGE="$NEW_IMAGE" "${COMPOSE[@]}" up -d >/dev/null
r=''
for _ in $(seq 1 120); do
  r=$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' || true)
  case "$r" in ''|restoring) ;; *) break ;; esac
  sleep 5
done
[ "$r" = "ok" ] || { echo "FAIL install did not converge ($r)"; "${COMPOSE[@]}" logs --tail 80 app; exit 1; }
echo "  ok converged on $("${COMPOSE[@]}" exec -T app nproc) cpus"

echo "== pages =="
ids=$(drush php:eval '
  \Drupal::service("account_switcher")->switchTo(\Drupal\user\Entity\User::load(1));
  $out = [];
  for ($i = 1; $i <= 7; $i++) {
    $sections = array_map(static fn($n) => ["component" => "cta", "props" => ["heading" => "Start $n"]], range(1, 6));
    $out[] = \Drupal::service("aincient_pages.store")->saveDraft(["type" => "landing", "title" => "Load $i", "sections" => $sections])["node_id"];
  }
  echo "IDS=" . implode(",", $out);' | sed -n 's/.*IDS=\([0-9,]*\).*/\1/p' | tail -1)
[ -n "$ids" ] || { echo "FAIL no pages"; exit 1; }
echo "  pages: $ids"
login=$(drush uli --uid=1 --no-browser --uri="http://localhost:$HTTP_PORT" 2>/dev/null | tail -1)

BASE_URL="http://localhost:$HTTP_PORT" LOGIN_URL="$login" PAGE_IDS="$ids" python3 "$DOCKER_DIR/tests/drafts_load.py"
