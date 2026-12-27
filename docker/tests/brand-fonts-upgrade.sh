#!/usr/bin/env bash
#
# A released site whose heading font came from Google upgrades to fonts served
# from the site itself (DECISIONS 0663), on real Docker.
#
#   MODE=online   the upgrade downloads the font: the page links it from this
#                 site, names Google nowhere and shows no consent banner; a frozen
#                 snapshot carries the font files and their licence.
#   MODE=offline  the server can't reach Google: the upgrade still converges, the
#                 page shows the fallback font, the reason is recorded; once the
#                 connection is back, a retry brings the font.
#
#   MODE=offline OLD_IMAGE=ghcr.io/aincient-labs/atelier-cms:v0.44.0 NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
MODE="${MODE:-online}"
OLD_IMAGE="${OLD_IMAGE:-ghcr.io/aincient-labs/atelier-cms:v0.44.0}"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
export HASH_SALT="fonts-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8089}"
WORK="$(mktemp -d)"
BASE=(docker compose -p "atelier-fonts-$MODE" -f "$DOCKER_DIR/compose.yaml")
COMPOSE=("${BASE[@]}")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; exit 1; }
cleanup() { echo "== teardown =="; "${BASE[@]}" down -v >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT

drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
page() { curl -fsS "http://localhost:$HTTP_PORT/"; }

boot() { # boot <image>: swap the app image on the same volumes, wait for converge
  local r=''
  "${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' >/dev/null 2>&1 || true
  AINCIENT_IMAGE="$1" "${COMPOSE[@]}" up -d --force-recreate >/dev/null 2>&1
  for _ in $(seq 1 180); do
    r=$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' || true)
    case "$r" in ''|restoring) sleep 3 ;; *) break ;; esac
  done
  [ "$r" = ok ] || { "${COMPOSE[@]}" logs --tail 80 app; bad "$1 did not converge ('${r:-<none>}')"; }
  # The web server starts just after the result is written; until then the edge
  # answers 503 with its "updating" page.
  for _ in $(seq 1 60); do
    page >/dev/null 2>&1 && return 0
    sleep 2
  done
  "${COMPOSE[@]}" logs --tail 80 app; bad "$1 converged but the site does not answer"
}

echo "== a released site with a Google heading font ($MODE) =="
"${BASE[@]}" down -v >/dev/null 2>&1 || true
boot "$OLD_IMAGE"
drush php:eval '\Drupal::service("aincient_pages.brand")->update(["font_family_display" => "Cormorant Garamond"], ["Cormorant Garamond", "Lora"]);' >/dev/null
drush cache:rebuild >/dev/null 2>&1
page > "$WORK/before.html"
grep -q 'fonts.googleapis.com' "$WORK/before.html" || bad "the released site does not load the font from Google: nothing to test"
ok "before: the page loads the font from Google, behind the banner"

echo "== upgrade =="
if [ "$MODE" = offline ]; then
  cat > "$WORK/offline.yaml" <<'YAML'
services:
  app:
    extra_hosts: ["fonts.googleapis.com:127.0.0.1", "fonts.gstatic.com:127.0.0.1"]
YAML
  COMPOSE=("${BASE[@]}" -f "$WORK/offline.yaml")
fi
boot "$NEW_IMAGE"
ok "converged"

no_google() {
  ! grep -qE 'googleapis|gstatic' "$1" || bad "the page still names Google"
  ! grep -q 'aincient-consent-config' "$1" || bad "the page still has a consent banner"
  ok "the page names Google nowhere and has no consent banner"
}
page > "$WORK/after.html"
no_google "$WORK/after.html"

if [ "$MODE" = offline ]; then
  ! grep -q 'cormorant-garamond.css' "$WORK/after.html" || bad "the page links a font that is not there"
  grep -q 'Cormorant Garamond, Georgia' "$WORK/after.html" || bad "the heading font has no serif fallback"
  drush php:eval 'print json_encode(\Drupal::service("aincient_pages.brand")->fontStatus());' 2>/dev/null | found 'could not reach Google Fonts' || bad "the failure is not recorded with its reason"
  ok "offline: the fallback font shows and the reason is recorded"
  COMPOSE=("${BASE[@]}")
  boot "$NEW_IMAGE"
  drush php:eval '\Drupal::service("aincient_pages.brand")->fetchFonts();' >/dev/null
  page > "$WORK/after.html"
  no_google "$WORK/after.html"
  ok "back online: tried again"
fi

css=$(grep -oE '/[^"]*/cormorant-garamond\.css' "$WORK/after.html" | head -1)
[ -n "$css" ] || bad "the page does not link the downloaded font"
curl -fsS "http://localhost:$HTTP_PORT$css" > "$WORK/font.css"
file=$(grep -oE 'cormorant-garamond\.[0-9]+\.woff2' "$WORK/font.css" | head -1)
[ "$(curl -fsS "http://localhost:$HTTP_PORT$(dirname "$css")/$file" | head -c 4)" = wOF2 ] || bad "the font file is not served"
curl -fsS "http://localhost:$HTTP_PORT$(dirname "$(dirname "$css")")/licenses/cormorant-garamond.txt" | found 'SIL Open Font License' || bad "the licence is not beside the font"
ok "the font and its licence come from this site"

if [ "$MODE" = online ]; then
  echo "== a frozen snapshot =="
  drush --uri="http://localhost:$HTTP_PORT" aincient:freeze --label fonts --no-serve --force > "$WORK/freeze.log" 2>&1 || { tail -20 "$WORK/freeze.log"; bad "freeze failed"; }
  "${COMPOSE[@]}" exec -T app sh -c 'find / -xdev -path "*frozen*" \( -name "cormorant-garamond*" -o -name "fraunces.txt" \) 2>/dev/null; find /opt/drupal -path "*frozen*" \( -name "cormorant-garamond*" -o -name "fraunces.txt" \) 2>/dev/null' > "$WORK/frozen.txt"
  for want in 'cormorant-garamond\.0\.woff2' 'licenses/cormorant-garamond\.txt' 'licenses/fraunces\.txt'; do
    grep -q "$want" "$WORK/frozen.txt" || bad "the snapshot lacks $want"
  done
  ok "the snapshot carries the font files and the licences"
fi
echo "== PASS ($MODE) =="
