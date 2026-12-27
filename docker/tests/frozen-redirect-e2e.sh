#!/usr/bin/env bash
#
# Frozen sites keep old addresses working (DECISIONS 0556, plan m3-4).
#
# A real appliance (db + app + edge), real Drupal, real nginx:
#   1. two pages; Web design moves under Services → /web-design redirects (live)
#   2. freeze → the edge answers /web-design with a 301 to /services/web-design
#      from the snapshot's own map; an unknown address still gets the snapshot's
#      404; the new address is served from the snapshot
#   3. app stopped (lockdown) → /web-design gets the snapshot's refresh page
#      (canonical + instant refresh), never a 502
#   4. /atelier/moved-address only ever answers a redirect or an empty 404
#
#   ./frozen-redirect-e2e.sh                               # builds the image (slow)
#   E2E_BASE_IMAGE=aincient/cms:dev ./frozen-redirect-e2e.sh   # reuse a built image
#   E2E_NO_TEARDOWN=1 ./frozen-redirect-e2e.sh             # leave the stack up
#
set -uo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PROJ=atelier_frozenredir
COMPOSE=(docker compose -p "$PROJ" -f "$DOCKER_DIR/compose.yaml")
NET="${PROJ}_default"
export COMPOSE_PROJECT_NAME="$PROJ"
export HASH_SALT="frz-$(openssl rand -hex 16)"
export DB_PASSWORD="frz-$(openssl rand -hex 16)"
export HTTP_PORT="${E2E_HTTP_PORT:-8097}"

pass=0; fail=0
ok()  { echo "  ✓ $1"; pass=$((pass+1)); }
bad() { echo "  ✗ $1"; fail=$((fail+1)); }
drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
# Headers + body of one anonymous GET through the edge.
get() { docker run --rm --network "$NET" curlimages/curl:latest -s -i --max-time 20 "http://edge$1" 2>/dev/null | tr -d '\r'; }
status() { printf '%s\n' "$1" | head -1 | awk '{print $2}'; }
header() { printf '%s\n' "$1" | grep -i "^$2:" | head -1 | cut -d' ' -f2-; }

cleanup() {
  if [ -n "${E2E_NO_TEARDOWN:-}" ]; then
    echo "== teardown SKIPPED (E2E_NO_TEARDOWN): ${COMPOSE[*]} down -v =="
    return 0
  fi
  echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
}
trap cleanup EXIT

if [ -n "${E2E_BASE_IMAGE:-}" ]; then
  export AINCIENT_IMAGE="$E2E_BASE_IMAGE"
  docker image inspect "$AINCIENT_IMAGE" >/dev/null 2>&1 || { echo "E2E_BASE_IMAGE $AINCIENT_IMAGE is not loaded" >&2; exit 1; }
else
  export AINCIENT_IMAGE=aincient/cms:frozenredir
  echo "== build image =="
  DOCKER_BUILDKIT=1 docker build -f "$DOCKER_DIR/Dockerfile" -t "$AINCIENT_IMAGE" "$DOCKER_DIR/.." >/dev/null || { echo "build failed" >&2; exit 1; }
fi

echo "== fresh install =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
"${COMPOSE[@]}" up -d db app >/dev/null
for _ in $(seq 1 80); do
  [ "$("${COMPOSE[@]}" exec -T app cat /shared/converge.result 2>/dev/null)" = "ok" ] && break
  sleep 3
done
[ "$("${COMPOSE[@]}" exec -T app cat /shared/converge.result 2>/dev/null)" = "ok" ] || { echo "install did not converge" >&2; "${COMPOSE[@]}" logs app | tail -40; exit 1; }
"${COMPOSE[@]}" up -d edge >/dev/null

echo "== two pages; Web design moves under Services =="
ids="$(drush php:eval '
  $s = \Drupal::entityTypeManager()->getStorage("node");
  $mk = function (string $t) use ($s) { $n = $s->create(["type" => "aincient_page", "title" => $t, "status" => 1, "moderation_state" => "published"]); $n->save(); return (int) $n->id(); };
  $services = $mk("Services"); $web = $mk("Web design");
  $structure = \Drupal::service("aincient_pages.site_structure");
  $structure->publish([["page" => $services, "children" => [["page" => $web]]]]);
  print "$services $web";
' 2>&1 | tail -1)"
echo "   pages: $ids"

r="$(get /web-design)"
if [ "$(status "$r")" = "301" ] && header "$r" Location | found '/services/web-design$'; then
  ok "live: /web-design → 301 /services/web-design"; else bad "live: /web-design gave $(status "$r") $(header "$r" Location)"; fi

echo "== freeze =="
drush aincient:freeze --label redirect-e2e --force --skip-link-check --base-url=http://edge 2>&1 | tail -2

r="$(get /web-design)"
if [ "$(status "$r")" = "301" ] && header "$r" Location | found '/services/web-design$' && [ "$(header "$r" X-Atelier-Served)" = "frozen-redirect" ]; then
  ok "frozen: /web-design → 301 /services/web-design from the snapshot map"
else bad "frozen: /web-design gave $(status "$r") Location=$(header "$r" Location) Served=$(header "$r" X-Atelier-Served)"; fi
printf '%s\n' "$r" | sed -n '1p;/^Location/p;/^X-Atelier/p' | sed 's/^/      /'

r="$(get '/web-design?utm_source=x')"
[ "$(status "$r")" = "301" ] && ok "frozen: old address with a query string → 301" || bad "frozen: /web-design?… gave $(status "$r")"

r="$(get /services/web-design)"
if [ "$(status "$r")" = "200" ] && [ "$(header "$r" X-Atelier-Served)" = "frozen" ]; then
  ok "frozen: /services/web-design served from the snapshot"; else bad "frozen: new address gave $(status "$r") $(header "$r" X-Atelier-Served)"; fi

r="$(get /no-such-address)"
[ "$(status "$r")" = "404" ] && ok "frozen: unknown address → the snapshot's 404" || bad "frozen: unknown address gave $(status "$r")"

r="$(docker run --rm --network "$NET" curlimages/curl:latest -s -i -H 'X-Atelier-Old-Address: /services/web-design' http://edge/atelier/moved-address | tr -d '\r')"
body="$(printf '%s\n' "$r" | sed '1,/^$/d')"
if [ "$(status "$r")" = "404" ] && [ -z "$body" ]; then
  ok "/atelier/moved-address: a page address → empty 404, never the page"; else bad "/atelier/moved-address leaked: $(status "$r") ${#body} bytes"; fi

echo "== app down (lockdown) =="
"${COMPOSE[@]}" stop app >/dev/null
r="$(get /web-design)"
if [ "$(status "$r")" = "200" ] && printf '%s' "$r" | found 'rel="canonical" href="http://edge/services/web-design"' && printf '%s' "$r" | found 'http-equiv="refresh"'; then
  ok "app down: /web-design → the snapshot's refresh page (canonical + refresh)"
else bad "app down: /web-design gave $(status "$r")"; printf '%s\n' "$r" | head -12 | sed 's/^/      /'; fi
r="$(get /services/web-design)"
[ "$(status "$r")" = "200" ] && ok "app down: the new address still serves" || bad "app down: new address gave $(status "$r")"

echo
echo "frozen-redirect-e2e: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
