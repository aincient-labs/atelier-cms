#!/usr/bin/env bash
# Contract suite: run Schemathesis (Docker, pinned) against a running Atelier site,
# using docs/api/atelier-console.v1.openapi.yaml. Used by hand against DDEV and by CI.
#
# Required env:
#   CONTRACT_ORIGIN     scheme+host the container can reach, e.g. http://aincient-web
#   CONTRACT_LOGIN_URL  a one-time login link for an admin (`drush uli --uri=$CONTRACT_ORIGIN`;
#     the script follows it), or CONTRACT_COOKIE "SESSxxx=yyy" (never commit either).
# Optional env:
#   CONTRACT_NETWORK  docker network to join (DDEV: ddev-aincient_default; CI: atelier_contract_default)
#   CONTRACT_CSRF     X-CSRF-Token value (default: fetched from /session/token; every write needs it, 0511)
#   CONTRACT_OUT      report dir (default: $TMPDIR/atelier-contract)
#   CONTRACT_EXAMPLES max examples per operation (default 20)
#   CONTRACT_MAX_TIME seconds for the API pass (default 600; the shell pass gets 60)
#   CONTRACT_BASELINE_UPDATE=1  rewrite docs/api/schemathesis-baseline.json from this run
#
# NEVER fuzzed:
# - chatTurn (POST /chat) and resolveInterrupt (POST /chat/interrupt/{uuid}): both run a
#   FlowDrop turn = paid model calls. Every other v1 operation is model-free (checked: no
#   AiGateway / processTurn / flow dispatch on their paths; image generate/edit/alt/name
#   are agent tools reached only through /chat).
# - saveAccount (POST /account): an admin ('administer users') may change its own password
#   and mail without the current password, so fuzzing it rotates the run's own credentials
#   and kills the session mid-run. Covered once the suite runs as a non-admin persona.
set -euo pipefail

: "${CONTRACT_ORIGIN:?set CONTRACT_ORIGIN}"
IMAGE="schemathesis/schemathesis:v4.33.1"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${CONTRACT_OUT:-${TMPDIR:-/tmp}/atelier-contract}"   # cassettes run to ~100 MB: keep them out of git
mkdir -p "$OUT"
# The image runs as a non-root user; on a Linux host it must be able to write here.
chmod a+rwx "$OUT"

net=()
[ -n "${CONTRACT_NETWORK:-}" ] && net=(--network "$CONTRACT_NETWORK")

if [ -z "${CONTRACT_COOKIE:-}" ]; then
  : "${CONTRACT_LOGIN_URL:?set CONTRACT_LOGIN_URL (or CONTRACT_COOKIE)}"
  jar_dir="$(mktemp -d)"
  chmod a+rwx "$jar_dir"   # the curl image is non-root
  docker run --rm ${net[@]+"${net[@]}"} -v "$jar_dir:/w" curlimages/curl:8.11.1 \
    -sSf -o /dev/null -L -c /w/jar "$CONTRACT_LOGIN_URL"
  CONTRACT_COOKIE="$(awk '$6 ~ /^S?SESS/ {c = $6 "=" $7} END {print c}' "$jar_dir/jar")"
  rm -rf "$jar_dir"
  [ -n "$CONTRACT_COOKIE" ] || { echo "contract-suite: login produced no session cookie" >&2; exit 1; }
fi
if [ -n "${GITHUB_ACTIONS:-}" ]; then echo "::add-mask::${CONTRACT_COOKIE#*=}"; fi

# The session must be alive before AND after the run: every operation documents a 403,
# so a run whose session died mid-way would otherwise pass green on 403s alone.
session_ok() {
  local code
  code="$(docker run --rm ${net[@]+"${net[@]}"} curlimages/curl:8.11.1 -s -o /dev/null -w '%{http_code}' \
    -H "Cookie: $CONTRACT_COOKIE" "$CONTRACT_ORIGIN/atelier/account")"
  [ "$code" = 200 ] || { echo "contract-suite: session check $1 the run got HTTP $code (want 200)" >&2; return 1; }
}
session_ok before

# Every Atelier write route requires the session's X-CSRF-Token (0511).
if [ -z "${CONTRACT_CSRF:-}" ]; then
  CONTRACT_CSRF="$(docker run --rm ${net[@]+"${net[@]}"} curlimages/curl:8.11.1 -sSf \
    -H "Cookie: $CONTRACT_COOKIE" "$CONTRACT_ORIGIN/session/token")"
  [ -n "$CONTRACT_CSRF" ] || { echo "contract-suite: /session/token returned no token" >&2; exit 1; }
fi
if [ -n "${GITHUB_ACTIONS:-}" ]; then echo "::add-mask::$CONTRACT_CSRF"; fi
csrf=(-H "X-CSRF-Token: $CONTRACT_CSRF")

# Known issues (console-calls.md "Contract suite") are accepted via the baseline;
# anything new fails the run.
spec_mode=ro
baseline=()
if [ "${CONTRACT_BASELINE_UPDATE:-}" = 1 ]; then
  spec_mode=rw
  baseline=(--baseline /spec/schemathesis-baseline.json --baseline-update)
elif [ -f "$ROOT/docs/api/schemathesis-baseline.json" ]; then
  baseline=(--baseline /spec/schemathesis-baseline.json)
fi

# Two passes: the API (paths relative to apiBase) and the three shell routes that
# live at the site root (Schemathesis ignores path-level `servers`, so they need
# their own base URL).
pass_run() { # <name> <base-url> <max-time> <filter args…>
  local name="$1" url="$2" max_time="$3"; shift 3
  docker run --rm ${net[@]+"${net[@]}"} \
    -v "$ROOT/docs/api:/spec:$spec_mode" -v "$OUT:/out" \
    "$IMAGE" --config-file /spec/schemathesis.toml \
    run /spec/atelier-console.v1.openapi.yaml \
    --url "$url" "$@" ${baseline[@]+"${baseline[@]}"} \
    -H "Cookie: $CONTRACT_COOKIE" ${csrf[@]+"${csrf[@]}"} \
    --checks all \
    --exclude-checks ignored_auth,unsupported_method,negative_data_rejection,use_after_free,allow_header_conformance \
    --max-examples "${CONTRACT_EXAMPLES:-20}" \
    --max-time "$max_time" \
    --workers 1 \
    --request-timeout 30 \
    --seed 1 \
    --output-sanitize true \
    --report junit,vcr --report-dir /out \
    --report-junit-path "/out/$name.junit.xml" \
    --report-vcr-path "/out/$name.cassette.yaml" \
    2>&1 | tee "$OUT/$name.txt"
  return "${PIPESTATUS[0]}"
}

shell_ops=(--include-operation-id consoleShell --include-operation-id sessionCsrfToken --include-operation-id brandDemoPage)
set +e
# --max-time is a budget, not a cap: fuzzing repeats until it is spent.
pass_run api "$CONTRACT_ORIGIN/atelier" "${CONTRACT_MAX_TIME:-600}" \
  --exclude-operation-id chatTurn \
  --exclude-operation-id resolveInterrupt \
  --exclude-operation-id saveAccount \
  --exclude-operation-id consoleShell \
  --exclude-operation-id sessionCsrfToken \
  --exclude-operation-id brandDemoPage
rc_api=$?
pass_run shell "$CONTRACT_ORIGIN" 60 "${shell_ops[@]}"
rc_shell=$?
set -e
rc=$(( rc_api != 0 ? rc_api : rc_shell ))
session_ok after || rc=1

# Belt and braces: strip any session cookie / CSRF value that slipped into a report.
for f in "$OUT"/*; do
  [ -f "$f" ] || continue
  sed -i.bak -E 's/(S?SESS[0-9a-f]+)=[^;" ]+/\1=[REDACTED]/g; s/(X-CSRF-Token:? *)[A-Za-z0-9_-]{20,}/\1[REDACTED]/g' "$f" && rm -f "$f.bak"
done
exit "$rc"
