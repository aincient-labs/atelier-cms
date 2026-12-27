#!/usr/bin/env bash
#
# A dev stack's mounted pack survives a container swap (umbrella DECISIONS 0528;
# plans/pack-extension-surface.md, found 2026-11-22).
#
# A pack author's stack bind-mounts the pack at /opt/drupal/packs/<module>;
# converge symlinks it into web/modules/packs. A NEW container (every image
# swap, every `up --force-recreate`) starts with that directory empty. The
# missing-code check used to run before the link was made, so the installed
# pack read as code the image lacks and every swap was refused.
#
# This proves on real Docker, with the candidate image:
#   1. a fresh install with the pack mounted + declared converges `ok` and
#      enables it;
#   2. recreating the app container (empty modules/packs, same database)
#      converges `ok` — not `missing-code` — and the pack is still enabled;
#   3. the site serves 200 and the database was not rolled back;
#   4. a component file of the pack that nobody can read does not stop the
#      next start: converge `ok`, front page and sign-in 200, the pack's name on
#      the status report.
#
#   NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
CMS_DIR="$(cd "$DOCKER_DIR/.." && pwd)"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
PACK=atelier_test_pair_pack
PACK_SRC="$CMS_DIR/web/modules/custom/aincient_pages/tests/modules/$PACK"
[ -d "$PACK_SRC" ] || { echo "pack fixture missing: $PACK_SRC" >&2; exit 1; }

export HASH_SALT="mpack-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8092}"
WORK="$(mktemp -d)"
mkdir -p "$WORK/packs.d"
# A copy, as step 4 breaks it.
cp -R "$PACK_SRC" "$WORK/$PACK"
chmod -R a+rX "$WORK"
printf 'module: %s\n' "$PACK" >"$WORK/packs.d/pack.yml"
# Mounted the DEV-STACK way: under /opt/drupal/packs, linked by converge.
cat >"$WORK/compose.pack.yaml" <<YAML
services:
  app:
    volumes:
      - $WORK/$PACK:/opt/drupal/packs/$PACK:ro
      - $WORK/packs.d:/opt/drupal/packs.d:ro
YAML
COMPOSE=(docker compose -p atelier-mpack -f "$DOCKER_DIR/compose.yaml" -f "$WORK/compose.pack.yaml")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; "${COMPOSE[@]}" logs --tail 60 app 2>/dev/null | sed 's/^/     /'; exit 1; }
cleanup() { echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT

drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }

await_converge() {
  local r=''
  for _ in $(seq 1 120); do
    r=$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' || true)
    case "$r" in ''|restoring) ;; *) break ;; esac
    sleep 5
  done
  printf '%s' "${r:-}"
}

pack_enabled() { drush php:eval "echo (int) \\Drupal::moduleHandler()->moduleExists('$PACK');" 2>/dev/null | tr -d '[:space:]'; }

echo "== fresh install, pack mounted at /opt/drupal/packs/$PACK =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
AINCIENT_IMAGE="$NEW_IMAGE" "${COMPOSE[@]}" up -d >/dev/null
r=$(await_converge)
[ "$r" = "ok" ] || bad "fresh install did not converge (converge.result='${r:-<none>}')"
[ "$(pack_enabled)" = "1" ] || bad "the mounted pack is not enabled after install"
"${COMPOSE[@]}" exec -T app test -L "/opt/drupal/web/modules/packs/$PACK" || bad "the pack was not linked into modules/packs"
ok "installed; $PACK linked and enabled"
marker="mpack-$(date +%s)"
drush state:set aincient.test_mpack_marker "$marker" >/dev/null

echo "== recreate the app container: empty modules/packs, same database =="
"${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' >/dev/null 2>&1 || true
AINCIENT_IMAGE="$NEW_IMAGE" "${COMPOSE[@]}" up -d --force-recreate app >/dev/null
r=$(await_converge)
[ "$r" = "ok" ] || bad "recreated container did not converge (converge.result='${r:-<none>}'; missing-code = the bug)"
"${COMPOSE[@]}" logs app 2>/dev/null | found "REFUSING TO UPGRADE" && bad "converge refused the swap as missing code"
ok "converged ok after the swap"
[ "$(pack_enabled)" = "1" ] || bad "the pack is no longer enabled after the swap"
got=$(drush state:get aincient.test_mpack_marker --format=string 2>/dev/null | tr -d '[:space:]')
[ "$got" = "$marker" ] || bad "database changed across the swap (marker '$got' != '$marker'): a restore ran"
ok "pack still enabled; database kept (no restore)"

code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}/user/login")
[ "$code" = "200" ] || bad "/user/login returned $code after the swap"
ok "site serves 200"
echo "== a component file of the pack is torn, and the app starts again =="
file=$(find "$WORK/$PACK/components" -name '*.component.yml' | sort | head -1)
printf 'name: Torn\nprops: {type: object\n  properties: [\n' >"$file"
"${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' >/dev/null 2>&1 || true
AINCIENT_IMAGE="$NEW_IMAGE" "${COMPOSE[@]}" up -d --force-recreate app >/dev/null
r=$(await_converge)
[ "$r" = "ok" ] || bad "a torn component file stops the start (converge.result='${r:-<none>}')"
drush cr >/dev/null || bad "the caches cannot be cleared with a torn component file"
for path in / /user/login; do
  code=$(curl -sL -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}$path")
  [ "$code" = "200" ] || bad "$path returned $code with a torn component file"
done
name=$(basename "$file" .component.yml)
drush core:requirements --format=json 2>/dev/null | found "$PACK:$name" || bad "the status report does not name $PACK:$name"
ok "site serves 200; the status report names $PACK:$name"
echo "PASS mounted-pack-restart"
