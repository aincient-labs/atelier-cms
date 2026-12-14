#!/usr/bin/env bash
#
# End-to-end test for the one-click upgrade path — the updater SIDECAR driving a
# real image swap, the thing converge.bats (mock drush) and smoke.sh (no sidecar)
# can't cover. It exercises the full production protocol:
#
#   the test writes /shared/upgrade.request (stands in for a requester)
#     → updater pulls the new image + recreates `app`
#       → app entrypoint runs converge.sh (snapshot → updatedb → health)
#         → converge writes /shared/converge.result
#           → updater reads it: ok → status=done; rolledback → re-pin previous image
#
# It self-hosts an ephemeral registry (so `docker compose pull` does real work —
# a plain local tag is a pull no-op) and runs in an ISOLATED compose project, so
# it never touches a dev stack. Scenarios:
#
#   1. GOOD upgrade   — push a new digest → request → assert status=done, app on
#                       the new image, site healthy.
#   2. BROKEN upgrade — push an image whose health gate fails → request → assert
#                       converge rolls the DB back, the updater RE-PINS the app to
#                       the previous image (status=failed), and the site stays up.
#
# Heavy (builds + runs Docker + a registry); a CI lane, not a pre-commit hook.
#
#   E2E_BASE_IMAGE   skip the appliance build and use this local image as the
#                    base (must already carry the current converge/updater code).
#   E2E_REGISTRY_PORT / E2E_HTTP_PORT   override the host ports (defaults below).
#   E2E_NO_TEARDOWN  leave the stack + registry up on exit for inspection
#                    (default: tear everything down).
#
set -euo pipefail

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
REPO_ROOT="$(cd "$DOCKER_DIR/.." && pwd)"

PROJECT=atelier_e2e
REG_NAME=atelier_e2e_registry
REG_PORT="${E2E_REGISTRY_PORT:-36254}"
REG="localhost:${REG_PORT}"
IMAGE="${REG}/aincient/cms"
TAG="${IMAGE}:appliance"            # the single tag the operator pins; we re-push it
HTTP_PORT="${E2E_HTTP_PORT:-8097}"

export AINCIENT_IMAGE="$TAG"
export HASH_SALT="e2e-$(openssl rand -hex 16)"
export HTTP_PORT
export COMPOSE_PROJECT_NAME="$PROJECT"
# Test the PRODUCTION default: an empty admin password makes converge mint a
# random one (the hardening we assert below). Override the dev docker/.env, which
# pins ADMIN_PASS=admin for local convenience and would otherwise leak in here.
export ADMIN_PASS=""

COMPOSE=(docker compose -p "$PROJECT" -f "$DOCKER_DIR/compose.yaml")

pass=0; fail=0
ok()  { echo "  ✓ $1"; pass=$((pass+1)); }
bad() { echo "  ✗ $1"; fail=$((fail+1)); }
info(){ echo "== $1 =="; }

cleanup() {
  info "teardown"
  "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
  docker image ls --format '{{.Repository}}:{{.Tag}}' 2>/dev/null | grep -E "^${IMAGE}:e2e-hold-|^atelier-keep/${PROJECT}:" \
    | xargs -r docker rmi >/dev/null 2>&1 || true
  docker rm -f "$REG_NAME" >/dev/null 2>&1 || true
}
[ -n "${E2E_NO_TEARDOWN:-}" ] || trap cleanup EXIT

# --- helpers ----------------------------------------------------------------

app_cid()    { "${COMPOSE[@]}" ps -q app 2>/dev/null; }
app_image()  { local c; c="$(app_cid)"; [ -n "$c" ] && docker inspect --format '{{.Image}}' "$c"; }
in_app()     { "${COMPOSE[@]}" exec -T app sh -c "$1"; }
shared()     { in_app "cat /shared/$1 2>/dev/null" 2>/dev/null | tr -d '\r\n'; }
http_code()  { docker run --rm --network "${PROJECT}_default" curlimages/curl:latest \
                 -s -o /dev/null -w '%{http_code}' "$1" 2>/dev/null; }

# Poll until the URL answers 200 (the app may still be converging). Echoes the
# final code; returns 0 only on 200.
wait_http() { # url timeout
  local url="$1" t="${2:-120}" waited=0 code
  while [ "$waited" -lt "$t" ]; do
    code="$(http_code "$url")"
    [ "$code" = "200" ] && { echo 200; return 0; }
    sleep 3; waited=$((waited + 3))
  done
  echo "${code:-000}"; return 1
}

# Logs are read whole before searching: `logs | grep -q` under pipefail fails
# when grep closes the pipe first.
logs_of() { "${COMPOSE[@]}" logs "$1" 2>&1 || true; }
log_has() { local l; l="$(logs_of "$1")"; grep -q -- "$2" <<<"$l"; }

wait_log() { # service marker timeout
  local svc="$1" marker="$2" t="${3:-180}" waited=0
  while [ "$waited" -lt "$t" ]; do
    log_has "$svc" "$marker" && return 0
    sleep 3; waited=$((waited + 3))
  done
  return 1
}

wait_status() { # expected timeout — poll /shared/upgrade.status
  local want="$1" t="${2:-300}" waited=0 cur
  while [ "$waited" -lt "$t" ]; do
    cur="$(shared upgrade.status)"
    [ "$cur" = "$want" ] && return 0
    case "$cur" in done|failed) [ "$cur" = "$want" ] && return 0 || return 1 ;; esac
    sleep 3; waited=$((waited + 3))
  done
  return 1
}

# Push a new digest under $TAG, derived from $1, with extra Dockerfile lines $2.
# A derived image keeps its base's build fingerprint, so converge would take the
# fast restart path (no upgrade, no health gate) and never exercise a rollback:
# each derived image gets its own fingerprint, as a real new release does.
#
# Afterwards the local tag points back at the image it named before, as on a
# real install: the new release is in the registry, not pulled yet, so the
# running image keeps its name and its registry digest (what the updater
# records as its way back).
push_derived() { # base extra_dockerfile
  local base="$1" extra="$2
RUN echo derived-$(openssl rand -hex 8) >> /etc/atelier/build-fingerprint" before
  before="$(docker image inspect --format '{{.Id}}' "$TAG" 2>/dev/null || true)"
  # Hold it under a second name first: the containerd store deletes an image the
  # moment its last name moves away while no container uses it.
  [ -z "$before" ] || docker tag "$before" "${IMAGE}:e2e-hold-$(openssl rand -hex 4)"
  printf 'FROM %s\n%s\n' "$base" "$extra" | docker build -q -t "$TAG" -f - "$DOCKER_DIR" >/dev/null
  docker push -q "$TAG" >/dev/null
  PUSHED="$(docker image inspect --format '{{.Id}}' "$TAG")"
  [ -z "$before" ] || docker tag "$before" "$TAG"
}

# --- 0. ephemeral registry + base image -------------------------------------

info "start ephemeral registry on :${REG_PORT}"
docker rm -f "$REG_NAME" >/dev/null 2>&1 || true
docker run -d --name "$REG_NAME" -p "${REG_PORT}:5000" registry:2 >/dev/null
for _ in $(seq 1 20); do curl -fsS "http://${REG}/v2/" >/dev/null 2>&1 && break; sleep 1; done

if [ -n "${E2E_BASE_IMAGE:-}" ]; then
  info "using base image ${E2E_BASE_IMAGE}"
  docker tag "$E2E_BASE_IMAGE" "$TAG"
else
  info "building appliance image (this is the slow part)"
  docker build -f "$DOCKER_DIR/Dockerfile" -t "$TAG" "$REPO_ROOT" >/dev/null
fi
docker push -q "$TAG" >/dev/null
V1_LOCAL="$(docker inspect --format '{{.Id}}' "$TAG")"

# --- 1. fresh install -------------------------------------------------------

info "fresh install via the repo compose (db + app + updater)"
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
# Rebuild the updater sidecar from this checkout — `up` alone reuses whatever
# image a previous run cached. NOT `up --build`: that would also rebuild `app`
# from the Dockerfile over the AINCIENT_IMAGE tag this test pins.
"${COMPOSE[@]}" build -q updater
"${COMPOSE[@]}" up -d >/dev/null
if wait_log app "converge OK" 240; then ok "fresh install converged"; else bad "fresh install did not converge"; fi
[ "$(shared converge.result)" = "ok" ] && ok "converge.result=ok recorded" || bad "converge.result not ok"
[ "$(wait_http http://app/ 120)" = "200" ] && ok "console reachable (200)" || bad "console not 200"
in_app "test -s /opt/drupal/private/INITIAL_ADMIN_PASSWORD" && ok "random admin password minted" || bad "no INITIAL_ADMIN_PASSWORD"
GOOD_IMAGE="$(app_image)"
echo "  · app running image: ${GOOD_IMAGE}"

# --- 2. GOOD upgrade --------------------------------------------------------

info "push a NEW digest under the same tag, then request an upgrade"
push_derived "$TAG" "LABEL com.aincient.e2e=\"v2-good\""
V2_LOCAL="$PUSHED"
[ "$V2_LOCAL" != "$V1_LOCAL" ] && ok "new image has a different digest" || bad "digest did not change"

in_app "rm -f /shared/upgrade.status; : > /shared/upgrade.request"
if wait_status done 300; then ok "updater reported status=done"; else bad "upgrade did not reach status=done (got '$(shared upgrade.status)')"; fi
[ "$(shared converge.result)" = "ok" ] && ok "upgrade converged (result=ok)" || bad "upgrade result not ok"
NEW_IMAGE="$(app_image)"
[ "$NEW_IMAGE" != "$GOOD_IMAGE" ] && ok "app recreated on the new image" || bad "app still on the old image"
[ "$(wait_http http://app/ 120)" = "200" ] && ok "console still reachable after upgrade" || bad "console not 200 after upgrade"
GOOD_IMAGE="$NEW_IMAGE"

# --- 3. BROKEN upgrade → image rollback -------------------------------------

info "push a HEALTH-BREAKING image, request upgrade, expect rollback to previous image"
push_derived "$TAG" "RUN printf '#!/usr/bin/env bash\\nexit 1\\n' > /usr/local/bin/healthcheck.sh && chmod +x /usr/local/bin/healthcheck.sh"

in_app "rm -f /shared/upgrade.status; : > /shared/upgrade.request"
if wait_status failed 300; then ok "updater reported status=failed"; else bad "broken upgrade did not reach status=failed (got '$(shared upgrade.status)')"; fi
ROLLED_IMAGE="$(app_image)"
[ "$ROLLED_IMAGE" = "$GOOD_IMAGE" ] && ok "app RE-PINNED to the previous image" || bad "app NOT rolled back (on '$ROLLED_IMAGE', expected '$GOOD_IMAGE')"
[ "$(wait_http http://app/ 120)" = "200" ] && ok "console still reachable after rollback" || bad "console not 200 after rollback"

# --- 4. previous image REMOVED during a broken upgrade → pulled by digest ----
#
# A clean-up or prune can delete the unused previous image while the new one
# converges (OSS Kerala lost both of its older images). The sidecar then pulls
# the same image back by its registry digest (updater.sh image_digest_ref).

info "broken upgrade while the previous image is deleted: expect a pull by digest"
push_derived "$TAG" "LABEL com.aincient.e2e=\"v3-broken\""
in_app "rm -f /shared/upgrade.status; : > /shared/upgrade.request"
waited=0
while [ "$waited" -lt 120 ] && [ "$(app_image)" = "$GOOD_IMAGE" ]; do sleep 1; waited=$((waited + 1)); done
if docker rmi -f "$GOOD_IMAGE" >/dev/null 2>&1; then
  ok "previous image deleted while the new one converges"
  if wait_status failed 300; then ok "updater reported status=failed"; else bad "no status=failed (got '$(shared upgrade.status)')"; fi
  log_has updater "previous image gone locally, pulling" \
    && ok "updater pulled the previous image by digest" || bad "updater did not pull by digest"
  [ "$(app_image)" = "$GOOD_IMAGE" ] && ok "app back on the previous image" || bad "app on '$(app_image)', expected '$GOOD_IMAGE'"
  [ "$(wait_http http://app/ 120)" = "200" ] && ok "site serves again (200)" || bad "site not 200 after the pull back"
else
  # The classic store keeps a locally built image's children (the derived test
  # images) tied to it, so it can't be deleted here; users pull, never build.
  echo "  · this store keeps the previous image (parent of the derived test images); pull-by-digest not exercised"
  wait_status failed 300 || true
fi

# --- 5. plain compose (no sidecar, no Manager): maintenance page -------------
#
# Someone runs a newer image by hand and its upgrade rolls back. The data is the
# previous version's again, so the app must not serve this image's Drupal on it
# (DECISIONS 0562): a static 503 page, static files only, Drupal never runs.

info "plain compose: a rolled-back upgrade serves the maintenance page"
"${COMPOSE[@]}" stop updater >/dev/null 2>&1 || true
docker pull -q "$TAG" >/dev/null
BROKEN="$(docker inspect --format '{{.Id}}' "$TAG")"
AINCIENT_IMAGE="$BROKEN" "${COMPOSE[@]}" up -d --no-deps --pull never --force-recreate app >/dev/null
if wait_log app "serving the maintenance page" 300; then ok "entrypoint chose the maintenance page"; else bad "no maintenance page decision in the log"; fi
log_has app "converge FAILED (rolledback)" && ok "the log names the rolled-back result" || bad "log lacks 'converge FAILED (rolledback)'"
in_app "test -e /run/atelier/maintenance" && ok "maintenance flag set in the container" || bad "no maintenance flag"
curl_full() { docker run --rm --network "${PROJECT}_default" curlimages/curl:latest -s -i "$1" 2>/dev/null | tr -d '\r'; }
page="$(curl_full http://app/)"
status_line="$(head -1 <<<"$page")"
grep -q " 503" <<<"$status_line" && ok "/ answers 503" || bad "/ answered: $status_line"
grep -q "Back soon" <<<"$page" && ok "the static maintenance page is served" || bad "maintenance page body missing"
grep -qi "^retry-after: 120" <<<"$page" && ok "Retry-After sent" || bad "no Retry-After"
grep -qi "^cache-control: no-store" <<<"$page" && ok "Cache-Control: no-store" || bad "no Cache-Control: no-store"
[ "$(http_code http://app/user/login)" = "503" ] && ok "/user/login answers 503 (no Drupal)" || bad "/user/login not 503"
[ "$(http_code http://app/index.php)" = "503" ] && ok "/index.php answers 503 (no PHP)" || bad "/index.php not 503"
[ "$(http_code http://app/core/misc/druplicon.png)" = "200" ] && ok "static files still served" || bad "static file not 200"

info "back on the previous image: the maintenance page goes away"
AINCIENT_IMAGE="$GOOD_IMAGE" "${COMPOSE[@]}" up -d --no-deps --pull never --force-recreate app >/dev/null
[ "$(wait_http http://app/ 240)" = "200" ] && ok "site serves again (200)" || bad "site not 200 on the previous image"
in_app "test ! -e /run/atelier/maintenance" && ok "no maintenance flag on the previous image" || bad "maintenance flag still set"

# --- result -----------------------------------------------------------------
info "result: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
