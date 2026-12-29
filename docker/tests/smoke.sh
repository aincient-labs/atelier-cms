#!/usr/bin/env bash
#
# Integration smoke test for the appliance — the REAL container, real Drupal.
# Codifies the critical user experiences verified by hand on 2026-05-31:
#   fresh install (from config/sync) · console reachability · upgrade branch · rollback.
#
# Heavier than the bats unit tests (builds + runs Docker); meant for a CI lane.
# Runs in an ISOLATED compose project so it never touches a running dev stack.
#
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
COMPOSE=(docker compose -p atelier_smoke -f "$DOCKER_DIR/compose.yaml")
NET=atelier_smoke_default
export AINCIENT_IMAGE=aincient/cms:smoke
export HASH_SALT="smoke-$(openssl rand -hex 16)"
export DB_PASSWORD="smoke-$(openssl rand -hex 16)"   # prove a non-default DB password works end to end
export HTTP_PORT=8099

pass=0; fail=0
ok()   { echo "  ✓ $1"; pass=$((pass+1)); }
bad()  { echo "  ✗ $1"; fail=$((fail+1)); }
drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
http()  { docker run --rm --network "$NET" curlimages/curl:latest -s -o /dev/null -w '%{http_code}' "$1" 2>/dev/null; }

# SMOKE_NO_TEARDOWN leaves the stack up so a FAILING run can be inspected while
# it is still broken. Added 2026-08-07: a reachability failure here proved
# impossible to diagnose because the trap destroyed the container at exit, and
# every attempt to recreate the state by hand came back clean — the evidence only
# exists inside the run. Mirrors E2E_NO_TEARDOWN in the sibling e2e scripts.
cleanup() {
  if [ -n "${SMOKE_NO_TEARDOWN:-}" ]; then
    echo "== teardown SKIPPED (SMOKE_NO_TEARDOWN) — stack left up =="
    echo "   inspect: docker compose -p atelier_smoke -f $DOCKER_DIR/compose.yaml exec app sh"
    echo "   remove:  docker compose -p atelier_smoke -f $DOCKER_DIR/compose.yaml down -v"
    return 0
  fi
  echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "== build image =="
# SMOKE_SKIP_BUILD: test the $AINCIENT_IMAGE already loaded instead of building one. The release
# lane's tools/lane/build.sh builds the image it will push (release build args, reproducible
# timestamps) and smoke-tests exactly that image (decision 0545, E-01).
if [ -n "${SMOKE_SKIP_BUILD:-}" ]; then
  docker image inspect "$AINCIENT_IMAGE" >/dev/null 2>&1 \
    || { echo "SMOKE_SKIP_BUILD is set but $AINCIENT_IMAGE is not loaded" >&2; exit 1; }
  echo "   SMOKE_SKIP_BUILD: testing the loaded $AINCIENT_IMAGE ($(docker image inspect "$AINCIENT_IMAGE" --format '{{.Id}}'))"
else
# The Dockerfile vendor stage authenticates composer to the GitHub API with a
# BuildKit secret (github-oauth token) to dodge the 60/hr anonymous rate limit.
# All deps (incl. flowdrop, from public drupal.org) are public, so any
# GITHUB_TOKEN works; locally it falls back to `gh auth token` if present, and
# an empty token just means anonymous. Diagnostic: report the token LENGTH
# (never the value) so a missing/empty secret is visible in the log.
_tok="${GITHUB_TOKEN:-$(gh auth token 2>/dev/null || true)}"
export GITHUB_TOKEN="$_tok"
echo "   GITHUB_TOKEN present in build env: length=${#_tok}"
build_secret=()
if [ -n "$_tok" ]; then
  build_secret=(--secret "id=composer_github_token,env=GITHUB_TOKEN")
fi
# CI opts into BuildKit layer caching by setting AINCIENT_BUILD_CACHE (e.g. "gha"
# in GitHub Actions, with buildx + the cache runtime token exposed). The vendor
# (composer) + apt layers then cache-hit whenever composer.lock is unchanged,
# shaving minutes off every run. The cache scope defaults to "appliance" but is
# overridable via AINCIENT_BUILD_CACHE_SCOPE — the release workflow's multi-arch
# matrix sets it per-arch (appliance-amd64 / appliance-arm64) so the two native
# runners don't clobber each other's layers, and so its by-digest push step
# cache-hits this build. Left unset locally → a plain single-arch build, exactly
# as before.
#
# ignore-error=true STAYS: the cache is a pure optimization, and a backend outage
# must not turn an otherwise-green release red. What it must not do is fail in
# SILENCE — it did exactly that from the v1 cache service's retirement until cms
# d783ee3, and every build in between paid ~8 minutes recompiling ImageMagick and
# re-resolving Composer while looking perfectly healthy. So: tolerate the failure,
# but surface it as a GitHub annotation on the run, and make the build log the
# evidence rather than throwing it away with >/dev/null.
if [ -n "${AINCIENT_BUILD_CACHE:-}" ]; then
  build_scope="${AINCIENT_BUILD_CACHE_SCOPE:-appliance}"
  build_log="$(mktemp)"
  if ! docker buildx build --load \
    --cache-from "type=${AINCIENT_BUILD_CACHE},scope=${build_scope}" \
    --cache-to "type=${AINCIENT_BUILD_CACHE},scope=${build_scope},mode=max,ignore-error=true" \
    "${build_secret[@]}" \
    -f "$DOCKER_DIR/Dockerfile" -t "$AINCIENT_IMAGE" "$DOCKER_DIR/.." > "$build_log" 2>&1; then
    cat "$build_log" >&2
    exit 1
  fi
  # A cache-layer ERROR is not fatal to the build, so grep for it explicitly.
  cache_err="$(grep -iE '^#[0-9]+ ERROR: .*(cache|failed to parse error response)' "$build_log" | head -3 || true)"
  if [ -n "$cache_err" ]; then
    echo "::warning title=Build cache degraded::buildx could not use the ${AINCIENT_BUILD_CACHE} cache — this build was cold. ${cache_err//$'\n'/ | }"
    echo "!! build cache DEGRADED (build was cold):" >&2
    echo "$cache_err" >&2
  else
    echo "  ✓ build cache reachable ($(grep -c '^#[0-9]* CACHED' "$build_log" || true) layers cached)"
  fi
  rm -f "$build_log"
else
  DOCKER_BUILDKIT=1 docker build "${build_secret[@]}" \
    -f "$DOCKER_DIR/Dockerfile" -t "$AINCIENT_IMAGE" "$DOCKER_DIR/.." >/dev/null
fi
fi   # SMOKE_SKIP_BUILD

echo "== fresh install (clean DB) =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
"${COMPOSE[@]}" up -d db app >/dev/null
# Wait for converge to finish (health check passes → container healthy).
for _ in $(seq 1 60); do
  "${COMPOSE[@]}" logs app 2>&1 | found "converge OK" && break
  sleep 3
done

echo "== assert: install-from-config brought up the stack =="
for m in aincient_core aincient_chat aincient_assistant_ui key; do
  if drush pm:list --status=enabled --field=name 2>/dev/null | found -x "$m"; then ok "module enabled: $m"; else bad "module NOT enabled: $m"; fi
done
# The inverse assertion, and it is the point of the two above it being shorter:
# inference runs on our own adapters over symfony/ai, so `ai` and the per-vendor
# `ai_provider_*` modules must NOT be on an installed site. They are still in
# composer.json for the uninstall window, which is exactly why a stray dependency
# or an `.info.yml` line could quietly switch one back on.
for m in ai ai_provider_anthropic; do
  if drush pm:list --status=enabled --field=name 2>/dev/null | found -x "$m"; then bad "module unexpectedly enabled: $m"; else ok "module absent as intended: $m"; fi
done
if drush php:eval 'print \Drupal::entityTypeManager()->getStorage("user_role")->load("content_editor")->hasPermission("use aincient operator console") ? "Y" : "N";' 2>/dev/null | found Y; then
  ok "console permission granted to content_editor"; else bad "console permission NOT granted"; fi

echo "== assert: console reachability =="
[ "$(http http://app/)" = "200" ]           && ok "front page 200"            || bad "front page not 200"
[ "$(http http://app/user/login)" = "200" ] && ok "/user/login 200"           || bad "/user/login not 200"
[ "$(http http://app/atelier)" = "403" ]    && ok "/atelier 403 for anon"    || bad "/atelier not 403 for anon"
[ "$(http http://app/core/install.php)" = "403" ] && ok "web installer denied (403)" || bad "/core/install.php not 403"

echo "== assert: the worker pool is capped and queues (DECISIONS 0542) =="
# 32 concurrent requests against a 16-worker pool: every one must still answer
# 200 (queued, not refused), and Apache must never run more than 16 children.
# `-o` binds to one URL, so each URL gets its own: otherwise 31 page bodies
# land in stdout among the status codes.
codes="$(docker run --rm --network "$NET" curlimages/curl:latest -s -w '%{http_code}\n' \
  --parallel --parallel-max 32 $(for _ in $(seq 1 32); do printf -- '-o /dev/null http://app/user/login '; done) 2>/dev/null || true)"
n200="$(printf '%s\n' "$codes" | grep -c '^200$' || true)"
[ "$n200" = "32" ] && ok "32 concurrent requests all 200" || bad "concurrent burst: $n200/32 answered 200"
kids="$("${COMPOSE[@]}" exec -T app sh -c 'grep -lx apache2 /proc/[0-9]*/comm 2>/dev/null | wc -l' | tr -d ' \r')"
[ "${kids:-99}" -le 17 ] && ok "apache2 processes after burst: $kids (≤ 16 workers + parent)" || bad "apache2 processes: $kids (> 17)"

echo "== assert: the edge sends the baseline security headers =="
# docker/edge.conf: every response carries them, once. Drupal's own nosniff and
# X-Frame-Options are hidden at the edge so the proxied paths don't double up.
# HSTS only when the request came in over TLS ($edge_proto = https).
"${COMPOSE[@]}" up -d edge >/dev/null
for _ in $(seq 1 30); do [ "$(http http://edge/)" = "200" ] && break; sleep 2; done
hdrs() { docker run --rm --network "$NET" curlimages/curl:latest -s -o /dev/null -D - "$@" 2>/dev/null | tr -d '\r'; }
for path in / /atelier; do
  h="$(hdrs "http://edge$path")" || h=""
  for want in "X-Content-Type-Options: nosniff" \
              "Referrer-Policy: strict-origin-when-cross-origin" \
              "X-Frame-Options: SAMEORIGIN" \
              "Permissions-Policy: camera=(), microphone=(self), geolocation=(), payment=()"; do
    name="${want%%:*}"
    n="$(printf '%s\n' "$h" | grep -ci "^$name:" || true)"
    if [ "$n" = "1" ] && printf '%s\n' "$h" | found -iF "$want"; then
      ok "edge $path: $want (once)"
    else
      bad "edge $path: expected '$want' exactly once, got $n:"; printf '%s\n' "$h" | grep -i "^$name:" | sed 's/^/      /'
    fi
  done
  if printf '%s\n' "$h" | found -i '^Strict-Transport-Security:'; then bad "edge $path: HSTS sent over plain http"; else ok "edge $path: no HSTS over plain http"; fi
  hs="$(hdrs -H 'X-Forwarded-Proto: https' "http://edge$path")" || hs=""
  if [ "$(printf '%s\n' "$hs" | grep -ci '^Strict-Transport-Security: max-age=31536000$' || true)" = "1" ]; then
    ok "edge $path: HSTS once behind https"; else bad "edge $path: HSTS missing behind X-Forwarded-Proto: https"; fi
done

echo "== assert: every studio manifest in the image is discovered =="
# Regression guard for 0.16.0, which passed install, upgrade and owner-data checks
# yet shipped with every built-in studio dropped: the manifest validator required
# `ui.entry` sources that .dockerignore strips from the image, so discovery logged
# a warning and skipped them. Only the image shows this — the dev tree has the
# sources. Assert discovery found every studio an installed module's
# `<module>.studios.yml` declares, and that no manifest has errors in the image.
studio_check="$(drush php:eval '
  $m = \Drupal::service("plugin.manager.aincient.studios");
  $found = array_keys($m->getDefinitions());
  $out = [];
  foreach (\Drupal::moduleHandler()->getModuleDirectories() as $module => $dir) {
    if (!is_file("$dir/$module.studios.yml")) { continue; }
    foreach ($m->manifestErrors($module) as $id => $errors) {
      if ($errors !== []) { $out[] = "$module:$id invalid: " . implode("; ", $errors); }
      elseif (!in_array($id, $found, TRUE)) { $out[] = "$module:$id not discovered"; }
      else { $out[] = "ok $id"; }
    }
  }
  print implode("\n", $out);
' 2>&1)" || true
studio_ok="$(printf '%s\n' "$studio_check" | grep -c '^ok ' || true)"
studio_bad="$(printf '%s\n' "$studio_check" | grep -v '^ok ' | grep -v '^$' || true)"
if [ -z "$studio_bad" ] && [ "$studio_ok" -gt 0 ]; then
  ok "all $studio_ok manifest studios discovered, no manifest errors"
else
  bad "studio discovery in the image (found $studio_ok ok):"; printf '%s\n' "$studio_bad" | sed 's/^/      /'
fi

echo "== assert: a phone photo (more than PHP's default 2 MB) can be uploaded =="
login="$(drush uli --uid=1 --no-browser --uri=http://localhost 2>/dev/null | tail -1 | tr -d '\r')" || login=""
upload="$(drush php:eval '
  $im = imagecreatetruecolor(1100, 1100);
  for ($x = 0; $x < 1100; $x++) { for ($y = 0; $y < 1100; $y++) { imagesetpixel($im, $x, $y, random_int(0, 0xFFFFFF)); } }
  imagepng($im, "/tmp/photo.png");
  $http = \Drupal::httpClient();
  $o = ["cookies" => new \GuzzleHttp\Cookie\CookieJar(), "http_errors" => FALSE];
  $http->get("'"$login"'", $o);
  $token = (string) $http->get("http://localhost/session/token", $o)->getBody();
  $r = $http->post("http://localhost/atelier/media/upload", $o + ["headers" => ["X-CSRF-Token" => $token], "multipart" => [["name" => "file", "contents" => fopen("/tmp/photo.png", "r"), "filename" => "photo.png"]]]);
  print intdiv(filesize("/tmp/photo.png"), 1048576) . " MB: " . $r->getStatusCode() . " " . substr((string) $r->getBody(), 0, 200);
' 2>&1)" || true
case "$upload" in "3 MB: 201 "*) ok "a 3 MB picture is taken" ;; *) bad "a 3 MB picture is refused: $upload" ;; esac

echo "== assert: default brand seeded (config/install is skipped by --existing-config) =="
# Regression guard: aincient_pages.brand is config-ignored, so it must ship in
# config/sync to survive a fresh install-from-config — a module config/install
# default alone is NEVER read on this path, leaving the site with no brand.
if drush config:get aincient_pages.brand tokens.neutral_surface --format=string 2>/dev/null | found "#fcfaf7"; then
  ok "default warm off-white brand present"
else
  bad "aincient_pages.brand missing on fresh install (warm surface not seeded)"
fi

echo "== assert: files tree is www-data-owned after converge (upload/derivative writability) =="
# Regression guard: converge runs drush AS ROOT (site:install, cache:rebuild,
# demo seed), creating root-owned subdirs inside sites/default/files. If the
# entrypoint's post-converge chown regresses, www-data can't write image-style
# derivatives → uploads render as broken images. Assert nothing under files/ is
# left owned by root, then prove www-data can actually write into styles/.
strays="$("${COMPOSE[@]}" exec -T app sh -c 'find /opt/drupal/web/sites/default/files ! -user www-data -printf "%u %p\n" 2>/dev/null | head -20')"
if [ -z "$strays" ]; then ok "no non-www-data paths under files/"; else bad "root-owned paths under files/ (uploads/derivatives will fail):"; printf '%s\n' "$strays" | sed 's/^/      /'; fi
# Prove www-data can write a fresh nested path under files/ — mirrors a real
# upload landing in a month dir / an image style writing a derivative subtree.
if "${COMPOSE[@]}" exec -T -u www-data app sh -c 'd=/opt/drupal/web/sites/default/files/.smoke/styles; mkdir -p "$d" && touch "$d/probe" && rm -rf /opt/drupal/web/sites/default/files/.smoke' 2>/dev/null; then
  ok "www-data can write a nested subtree under files/"; else bad "www-data CANNOT write under files/ (broken uploads/thumbnails)"; fi

echo "== assert: the image's ImageMagick can WRITE avif + webp =="
# image_convert_avif silently falls back to its WebP extension when the toolkit
# can't encode AVIF, so a delegate regression is invisible without this check.
# Dockerfile builds ImageMagick 7 (`magick`) WITHOUT modules, so `-list format`
# has no module column (`AVIF  rw+`); a modular build (Debian IM6) prints one
# (`AVIF  HEIC  rw+`) — accept both. Then actually ENCODE each format (as www-data,
# the user that renders derivatives) and check the magic bytes: a listed coder
# can still lack its encoder plugin at runtime.
im_formats="$("${COMPOSE[@]}" exec -T app magick -list format 2>&1)" || true
im_listed() { printf '%s\n' "$im_formats" | found -E "^[[:space:]]*$1\\*?[[:space:]]+([A-Z0-9]+[[:space:]]+)?rw"; }
im_encode() {
  "${COMPOSE[@]}" exec -T -u www-data app sh -c \
    "magick -size 8x8 xc:red /tmp/smoke-probe.$1 && od -An -c -N 12 /tmp/smoke-probe.$1 | tr -d ' \\n'; rm -f /tmp/smoke-probe.$1" 2>/dev/null
}
for fmt in avif webp; do
  FMT="$(printf '%s' "$fmt" | tr '[:lower:]' '[:upper:]')"
  head="$(im_encode "$fmt")" || head=""
  case "$fmt:$head" in
    avif:*ftypavif*|avif:*ftypavis*|webp:RIFF*WEBP*) enc=1 ;;
    *) enc=0 ;;
  esac
  if im_listed "$FMT" && [ "$enc" = 1 ]; then
    ok "ImageMagick lists and encodes $FMT"
  else
    bad "ImageMagick in the image cannot write $FMT (listed: $(im_listed "$FMT" && echo yes || echo no), header: ${head:-none}) — image styles would silently fall back or fail"
    printf '%s\n' "$im_formats" | grep -iE "^[[:space:]]*$FMT" | sed 's/^/      /'
  fi
done

echo "== assert: upgrade branch (recreate on same DB) =="
# Clear the prior converge result so we read THIS upgrade's outcome, not the
# fresh-install one (converge writes /shared/converge.result = ok|rolledback on
# every boot; the upgrade-signal volume carries it across the recreate).
"${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' 2>/dev/null || true
# The same image converged this DB at install, so a plain recreate takes the
# fast restart path (asserted below); AINCIENT_FAST_RESTART=0 forces the full
# upgrade this section is about.
AINCIENT_FAST_RESTART=0 "${COMPOSE[@]}" up -d --force-recreate app >/dev/null
# Wait for the upgrade converge to record its deterministic result FILE — not a
# `compose logs` grep, which can buffer/drop the line under some Docker engines
# (the snapshot assert below already uses a file for this same reason). updatedb
# + a full config:import + rebuild + health gate is as heavy as a fresh install
# (which gets 180s), so give it a comparable window.
result=""
for _ in $(seq 1 80); do
  # `|| true`: the file is absent on early iterations, and a failing command
  # substitution would otherwise trip `set -e` and abort the whole script.
  result="$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' | tr -d '[:space:]')" || true
  [ -n "$result" ] && break
  sleep 3
done
# Assert the snapshot ARTIFACT (the rollback safety net) independently of outcome.
if "${COMPOSE[@]}" exec -T app sh -c 'ls /opt/drupal/private/snapshots/pre-converge-*.sql.gz >/dev/null 2>&1'; then ok "upgrade snapshotted the DB"; else bad "no snapshot on upgrade"; fi
if [ "$result" = "ok" ]; then
  ok "upgrade converged healthy"
else
  bad "upgrade did not converge (converge.result='${result:-<none>}')"
  # Self-diagnose: surface the converge/health log from the upgrade boot so a
  # real failure (rollback, pending updates, config:import error) is visible in
  # CI instead of just a red ✗.
  echo "---- converge/health log (upgrade boot) ----"
  "${COMPOSE[@]}" logs app 2>&1 | grep -E '\[converge\]|\[health\]|\[entrypoint\]' | tail -40
  echo "--------------------------------------------"
fi

echo "== assert: fast restart (recreate the same build) skips the upgrade =="
# The forced upgrade above recorded this build's fingerprint, so a plain recreate must skip snapshot, updates, import and gate.
"${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' 2>/dev/null || true
snaps_before="$("${COMPOSE[@]}" exec -T app sh -c 'ls /opt/drupal/private/snapshots/pre-converge-*.sql.gz 2>/dev/null | wc -l' | tr -d '[:space:]')" || true
"${COMPOSE[@]}" up -d --force-recreate app >/dev/null
result=""
for _ in $(seq 1 80); do
  result="$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' | tr -d '[:space:]')" || true
  [ -n "$result" ] && break
  sleep 3
done
snaps_after="$("${COMPOSE[@]}" exec -T app sh -c 'ls /opt/drupal/private/snapshots/pre-converge-*.sql.gz 2>/dev/null | wc -l' | tr -d '[:space:]')" || true
if [ "$result" = "ok" ]; then ok "fast restart converged ok"; else bad "fast restart did not converge (converge.result='${result:-<none>}')"; fi
if [ "$snaps_after" = "$snaps_before" ]; then ok "fast restart took no snapshot"; else bad "fast restart snapshotted ($snaps_before → $snaps_after)"; fi
# converge writes the result file a moment before it logs the line: poll briefly.
restart_logged=0
for _ in $(seq 1 10); do
  if "${COMPOSE[@]}" logs app 2>&1 | found 'restart of the build that converged this site'; then restart_logged=1; break; fi
  sleep 1
done
if [ "$restart_logged" = "1" ]; then ok "fast restart logged the restart path"; else bad "no restart-path log line"; fi

echo "== assert: rollback round-trip reverts a change =="
drush config:set system.site name "SMOKE-GOOD" -y >/dev/null
drush sql:dump --gzip --result-file=/opt/drupal/private/snapshots/smoke.sql >/dev/null
drush config:set system.site name "SMOKE-BROKEN" -y >/dev/null
drush sql:drop -y >/dev/null
"${COMPOSE[@]}" exec -T app sh -c 'zcat /opt/drupal/private/snapshots/smoke.sql.gz | /opt/drupal/vendor/bin/drush --root=/opt/drupal/web sql:cli' >/dev/null 2>&1
drush cache:rebuild >/dev/null
if drush config:get system.site name --format=string 2>/dev/null | found "SMOKE-GOOD"; then ok "rollback reverted the change"; else bad "rollback did NOT revert"; fi

echo "== result: $pass passed, $fail failed =="
[ "$fail" -eq 0 ]
