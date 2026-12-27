#!/usr/bin/env bash
# SC2016: jq and php programs are single-quoted on purpose. SC2329: jobs are called as "job_$1".
# shellcheck disable=SC2016,SC2329
# tools/lane/run.sh — run ONE job of the release gate (decisions 0544, 0545; plan M2).
#
#   tools/lane/run.sh <job> [arg]
#
# Jobs (tools/lane/plan.sh lists them):
#   phpunit <i>/<n>        shard i of n of the PHPUnit classes on PostgreSQL, the only database
#                          Atelier runs on (0646). Same class list, config and strictness as the test
#                          farm's cms-pgsql project: one phpunit process per class file, a fresh
#                          database per Kernel/Functional class (PostgreSQL 16 via `docker run
#                          postgres:16`), one retry on failure (counted as flaky), 900 s per class.
#                          Classes run nproc at a time.
#   checks                 engine-tier assertion + patches.lock.json relock check (cms CI).
#   bats                   converge bats suite (docker/tests/run.sh).
#   chatui                 chat-ui vitest + typecheck.
#   smoke <arch>[+grype]   docker/tests/smoke.sh on this runner's arch; +grype scans the image it
#                          built with vex.openvex.json (unwaived fixable High/Critical block).
#   upgrade                docker/tests/upgrade-from-released.sh: a site installed from the
#                          previous release (the newest v* tag before this candidate, its image in
#                          this repo's registry; LANE_UPGRADE_FROM overrides) upgrades onto an image
#                          built from the candidate. No earlier release = nothing to upgrade from.
#   floor                  tools/lane/floor.sh: the upgrade floor (0566, 0578). Every site that may
#                          reach this candidate (released floor..previous release) can: the floor
#                          never goes down, every extension installed in such a release still has
#                          code in the candidate (listed from a --no-dev install), and every deleted
#                          update ships in the floor release. No earlier release = skipped.
#   contract               the console API contract suite (scripts/contract-suite.sh, Schemathesis)
#                          against a fresh appliance built from the candidate; no model calls.
#   browser                the console in a real browser (tests/e2e, Playwright project `studios`; 0679)
#                          against a fresh appliance built from the candidate; no model calls.
#
# Writes tools/lane/out/result-<job>[-<arg>].json ({job, arg, status, rc, duration_s, ...counts}),
# also when the job fails, and exits with the job's status. verdict.sh sums the results.
set -euo pipefail

LANE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# The tree to test. LANE_ROOT: cms CI runs this file from release/atelier-overlay/.
ROOT="${LANE_ROOT:-$(cd "$LANE/../.." && pwd)}"
OUT="$LANE/out"
SELF="$LANE/run.sh"
WORK="${LANE_WORK:-${RUNNER_TEMP:-/tmp}/lane}"
cd "$ROOT"

say()  { printf '[lane %s] %s\n' "$(date -u +%H:%M:%S)" "$*"; }
slug() { printf '%s' "$1" | tr -c 'A-Za-z0-9._-' '_'; }
# Merge fields into this job's result: extra <jq args...> '<filter>'
extra() { local t; t="$(mktemp)"; jq "$@" "$LANE_EXTRA" >"$t" && mv "$t" "$LANE_EXTRA"; }

# --- shared setup -------------------------------------------------------------------------------

composer_install() {
  if [ -n "${GITHUB_TOKEN:-}" ]; then
    # Packagist dist zipballs come from api.github.com: authenticate to avoid the anonymous limit.
    COMPOSER_AUTH="$(jq -cn --arg t "$GITHUB_TOKEN" '{"github-oauth": {"github.com": $t}}')"
    export COMPOSER_AUTH
  fi
  # Repository metadata (packages.drupal.org, Packagist) is fetched every run, cache or not; a
  # transient bad response there must not turn a release gate red (rehearsal 2026-12-01:
  # "packages.drupal.org/8/packages.json does not contain valid JSON"). A real lock problem
  # fails all three tries the same way.
  local try
  for try in 1 2 3; do
    say "composer install (try $try/3)"
    composer install --no-interaction --no-progress --prefer-dist && return 0
    [ "$try" -lt 3 ] && sleep $((try * 20))
  done
  return 1
}

# ImageStyleDerivativeFormatTest renders real AVIF/WebP derivatives through ImageMagick 6 `convert`
# and FAILS when a delegate is missing (cms ci.yml's apt step). Started in the background so it
# overlaps composer install; imagemagick_wait collects it.
imagemagick_start() {
  say "apt: imagemagick + AVIF/WebP delegates (background)"
  ( sudo apt-get update -qq \
    && sudo DEBIAN_FRONTEND=noninteractive apt-get install -y -qq imagemagick libheif-plugin-aomenc webp ) \
    >"$WORK/apt.log" 2>&1 &
  APT_PID=$!
}
imagemagick_wait() {
  if ! wait "$APT_PID"; then cat "$WORK/apt.log"; echo "::error::ImageMagick install failed"; return 1; fi
  convert -list format | grep -E '^ *(AVIF|WEBP)'
}

# --- phpunit ------------------------------------------------------------------------------------

# The farm's list (projects/cms.toml `list`), byte for byte: every concrete *Test.php class under our
# two module tiers, packages included, FunctionalJavascript excluded.
list_tests() {
  find web/modules/custom web/modules/studio -name '*Test.php' -path '*/tests/*' \
    -not -path '*/node_modules/*' -not -path '*/vendor/*' -not -path '*/FunctionalJavascript/*' -print0 \
    | xargs -0 grep -L '^abstract class' | sort
}

# Heaviest kinds first (Functional, Kernel, the rest), dealt to the shards in snake order so every
# shard gets a fair share of the slow classes; inside a shard the same order feeds the worker pool.
weight() { case "$1" in */Functional/*) echo 0 ;; */Kernel/*) echo 1 ;; *) echo 2 ;; esac; }
shard_of() {   # $1 = i, $2 = n; stdin = list; stdout = this shard's classes, heaviest first
  local i="$1" n="$2" k=0 t s
  while IFS= read -r t; do printf '%s\t%s\n' "$(weight "$t")" "$t"; done | sort -k1,1n -k2,2 | cut -f2 \
    | while IFS= read -r t; do
        s=$(( k % (2 * n) )); [ "$s" -ge "$n" ] && s=$(( 2 * n - 1 - s ))
        [ $(( s + 1 )) -eq "$i" ] && printf '%s\n' "$t"
        k=$(( k + 1 ))
      done
}

pg_start() {
  say "PostgreSQL 16 (docker run postgres:16, data on tmpfs, durability off — the farm's sidecar)"
  docker run -d --name lane-pg -p 127.0.0.1:5432:5432 \
    --tmpfs /var/lib/postgresql/data:rw,size=6g \
    -e POSTGRES_USER=db -e POSTGRES_PASSWORD=db -e POSTGRES_DB=db \
    -e "POSTGRES_INITDB_ARGS=--encoding=UTF8 --locale=C.UTF-8" \
    postgres:16 postgres -c fsync=off -c synchronous_commit=off -c full_page_writes=off \
    -c max_connections=200 -c shared_buffers=256MB >/dev/null
  # initdb restarts the server once, and its first server listens on the socket only: wait for a
  # real TCP query from the host, as the farm does.
  local i=0
  until php -r 'try { new PDO("pgsql:host=127.0.0.1;port=5432;dbname=db", "db", "db"); } catch (Throwable $e) { exit(1); }' 2>/dev/null; do
    i=$((i + 1)); [ "$i" -ge 240 ] && { docker logs lane-pg | tail -40; echo "::error::PostgreSQL not ready after 120 s"; return 1; }
    sleep 0.5
  done
  # Drupal's PostgreSQL driver requires pg_trgm; in template1 every per-class database inherits it.
  docker exec lane-pg psql -q -U db -d template1 -c 'CREATE EXTENSION IF NOT EXISTS pg_trgm'
  say "DB: PostgreSQL $(php -r 'echo (new PDO("pgsql:host=127.0.0.1;port=5432;dbname=db", "db", "db"))->query("SHOW server_version")->fetchColumn();')"
}

# One class, one phpunit process, one fresh database; a failure is retried once (the farm's
# retries = 1). Always exits 0: the verdict line in $WORK/classes/<slug>.tsv is the result.
run_class() {   # $1 = test file
  local t="$1" id log attempt rc=1 secs=0 t0 dbname dbtest=0 tests=0 asserts=0 verdict line
  id="$(slug "$t")"; log="$WORK/logs/$id"
  case "$t" in */Kernel/*|*/Functional/*) dbtest=1 ;; esac
  for attempt in 1 2; do
    dbname="lane_$(printf '%s#%s' "$t" "$attempt" | md5sum | cut -c1-16)"
    local -a env=(SIMPLETEST_BASE_URL=http://127.0.0.1:8888 BROWSERTEST_OUTPUT_DIRECTORY=/tmp
      MAGICK_THREAD_LIMIT=1 OMP_NUM_THREADS=1)
    # Strictness = `ddev phpunit-parallel` (--suppress-deprecations).
    env+=(SIMPLETEST_DB="pgsql://db:db@127.0.0.1:5432/$dbname" SYMFONY_DEPRECATIONS_HELPER=disabled)
    [ "$dbtest" -eq 1 ] && docker exec lane-pg createdb -U db "$dbname"
    t0=$(date +%s); rc=0
    env "${env[@]}" timeout 900 php -d memory_limit=-1 vendor/bin/phpunit -c web/core/phpunit.xml.dist \
      --do-not-cache-result "$t" >"$log.$attempt.log" 2>&1 || rc=$?
    secs=$(( $(date +%s) - t0 ))
    [ "$dbtest" -eq 1 ] && { docker exec lane-pg dropdb -U db --force "$dbname" || true; }
    [ "$rc" -eq 0 ] && break
  done
  line="$(grep -E '^(OK \(|Tests: )' "$log.$attempt.log" | tail -1 || true)"
  case "$line" in
    OK*)    tests="$(sed -E 's/^OK \(([0-9]+) tests?, ([0-9]+) assertions?\).*/\1/' <<<"$line")"
            asserts="$(sed -E 's/^OK \(([0-9]+) tests?, ([0-9]+) assertions?\).*/\2/' <<<"$line")" ;;
    Tests*) tests="$(sed -E 's/^Tests: ([0-9]+), Assertions: ([0-9]+).*/\1/' <<<"$line")"
            asserts="$(sed -E 's/^Tests: ([0-9]+), Assertions: ([0-9]+).*/\2/' <<<"$line")" ;;
  esac
  if [ "$rc" -ne 0 ]; then verdict=failed; elif [ "$attempt" -eq 1 ]; then verdict=passed; else verdict=flaky; fi
  printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$t" "$verdict" "${tests:-0}" "${asserts:-0}" "$secs" "$attempt" >"$WORK/classes/$id.tsv"
  printf '[lane] %-6s %4ss %s\n' "$verdict" "$secs" "$t"
}

job_phpunit() {
  local db=pgsql spec="$1" i n workers listed
  i="${spec%/*}"; n="${spec#*/}"
  [[ "$i" =~ ^[0-9]+$ && "$n" =~ ^[0-9]+$ && "$i" -ge 1 && "$i" -le "$n" ]] || { echo "phpunit: bad shard '$spec'"; return 2; }
  rm -rf "$WORK"; mkdir -p "$WORK/logs" "$WORK/classes"

  imagemagick_start
  composer_install
  imagemagick_wait

  local -a all mine
  mapfile -t all < <(list_tests)
  mapfile -t mine < <(printf '%s\n' "${all[@]}" | shard_of "$i" "$n")
  listed=${#all[@]}
  extra --arg db "$db" --argjson shard "$i" --argjson shards "$n" --argjson listed "$listed" \
    --argjson assigned "${#mine[@]}" \
    '. + {db: $db, shard: $shard, shards: $shards, listed_classes: $listed, assigned_classes: $assigned}'
  say "$db shard $i/$n: ${#mine[@]} of $listed classes"
  [ "${#mine[@]}" -gt 0 ] || { echo "::error::shard $i/$n got no classes"; return 1; }

  pg_start
  # Functional (BrowserTestBase) tests need the docroot served; one server, enough workers for the
  # pool (a request can call back into the same server, so never one worker).
  workers="$(nproc)"
  ( cd web && PHP_CLI_SERVER_WORKERS=$(( workers * 2 )) exec php -d memory_limit=-1 -S 127.0.0.1:8888 .ht.router.php ) \
    >"$WORK/php-server.log" 2>&1 &
  local srv=$!
  sleep 1

  say "running ${#mine[@]} classes, $workers at a time"
  printf '%s\0' "${mine[@]}" | xargs -0 -n 1 -P "$workers" bash "$SELF" __class
  kill "$srv" 2>/dev/null || true

  # --- sum up ---
  local tsv="$OUT/classes-$db-$i-of-$n.tsv" ran passed flaky failed tests asserts missing
  cat "$WORK"/classes/*.tsv 2>/dev/null | sort >"$tsv" || true
  ran=$(wc -l <"$tsv" | tr -d ' ')
  passed=$(awk -F'\t' '$2=="passed"' "$tsv" | wc -l | tr -d ' ')
  flaky=$(awk -F'\t' '$2=="flaky"' "$tsv" | wc -l | tr -d ' ')
  failed=$(awk -F'\t' '$2=="failed"' "$tsv" | wc -l | tr -d ' ')
  tests=$(awk -F'\t' '{s+=$3} END {print s+0}' "$tsv")
  asserts=$(awk -F'\t' '{s+=$4} END {print s+0}' "$tsv")
  missing=$(( ${#mine[@]} - ran ))
  extra --argjson ran "$ran" --argjson passed "$passed" --argjson flaky "$flaky" --argjson failed "$failed" \
    --argjson tests "$tests" --argjson asserts "$asserts" --argjson missing "$missing" \
    --arg failed_list "$(awk -F'\t' '$2=="failed" {print $1}' "$tsv")" \
    --arg flaky_list "$(awk -F'\t' '$2=="flaky" {print $1}' "$tsv")" \
    '. + {classes: $ran, passed: $passed, flaky: $flaky, failed: $failed, tests: $tests, assertions: $asserts,
          missing: $missing, failed_classes: ($failed_list | split("\n") | map(select(. != ""))),
          flaky_classes: ($flaky_list | split("\n") | map(select(. != "")))}'
  say "$db $i/$n: $ran classes ($passed passed, $flaky flaky, $failed failed, $missing not run), $tests tests, $asserts assertions"

  if [ "$failed" -gt 0 ] || [ "$flaky" -gt 0 ]; then
    mkdir -p "$OUT/logs"
    local t id f
    while IFS= read -r t; do
      id="$(slug "$t")"; cp "$WORK/logs/$id".*.log "$OUT/logs/" 2>/dev/null || true
    done < <(awk -F'\t' '$2!="passed" {print $1}' "$tsv")
    while IFS= read -r t; do
      id="$(slug "$t")"
      echo "::group::FAILED $t (last attempt, tail)"
      f="$WORK/logs/$id.2.log"; [ -f "$f" ] || f="$WORK/logs/$id.1.log"
      tail -n 80 "$f"
      echo "::endgroup::"
      echo "::error title=PHPUnit $db::$t failed"
    done < <(awk -F'\t' '$2=="failed" {print $1}' "$tsv")
    [ -s "$WORK/php-server.log" ] && cp "$WORK/php-server.log" "$OUT/logs/php-server-$db-$i.log"
  fi
  [ "$failed" -eq 0 ] && [ "$missing" -eq 0 ] && [ "$tests" -gt 0 ]
}

# --- the cheap jobs -----------------------------------------------------------------------------

job_checks() {
  composer_install
  say "engine-tier assertion"
  bash docker/tests/assert-engine-tier.sh
  # composer-patches 2.x applies patches.lock.json, not composer.json's extra.patches: a stale lock
  # silently drops a patch.
  say "patches.lock.json relock check"
  composer patches-relock --no-interaction
  git diff --exit-code -- patches.lock.json \
    || { echo "::error::patches.lock.json is stale — run 'composer patches-relock' and commit it."; return 1; }
  extra '. + {checks: ["engine tier", "patches.lock.json"]}'
}

job_bats() {
  mkdir -p "$WORK"; local rc=0 ok notok
  bash docker/tests/run.sh >"$WORK/bats.log" 2>&1 || rc=$?
  cat "$WORK/bats.log"
  ok=$(grep -c '^ok ' "$WORK/bats.log" || true); notok=$(grep -c '^not ok ' "$WORK/bats.log" || true)
  extra --argjson ok "$ok" --argjson notok "$notok" '. + {tests: ($ok + $notok), failed: $notok}'
  [ "$rc" -eq 0 ] && [ "$ok" -gt 0 ]
}

# vite 8 / TypeScript 7 want a current Node: use the newest one in the runner's tool cache when it
# is 22 or later, else whatever node is on PATH.
pick_node() {
  local d v
  d="$(printf '%s\n' /opt/hostedtoolcache/node/*/*/bin | sort -V | tail -1)"
  if [ -x "$d/node" ]; then
    v="$("$d/node" --version 2>/dev/null || true)"; v="${v#v}"
    [ "${v%%.*}" -ge 22 ] 2>/dev/null && export PATH="$d:$PATH"
  fi
  say "node $(node --version), npm $(npm --version)"
}

job_chatui() {
  mkdir -p "$WORK"; pick_node
  cd web/modules/custom/aincient_chat/chat-ui
  npm ci --no-audit --no-fund
  local rc=0 tline passed failed
  npm test >"$WORK/vitest.log" 2>&1 || rc=$?
  sed 's/\x1b\[[0-9;]*m//g' "$WORK/vitest.log" >"$WORK/vitest.txt"; cat "$WORK/vitest.txt"
  # vitest's summary: "Tests  1234 passed (1234)" or "Tests  2 failed | 1232 passed (1234)".
  tline="$(grep -E '^ *Tests +[0-9]' "$WORK/vitest.txt" | tail -1 || true)"
  passed="$(grep -oE '[0-9]+ passed' <<<"$tline" | grep -oE '[0-9]+' || true)"
  failed="$(grep -oE '[0-9]+ failed' <<<"$tline" | grep -oE '[0-9]+' || true)"
  extra --argjson passed "${passed:-0}" --argjson failed "${failed:-0}" '. + {tests: ($passed + $failed), failed: $failed}'
  [ "$rc" -eq 0 ] || return "$rc"
  say "typecheck"
  npm run typecheck
  extra '. + {typecheck: "pass"}'
}

# Vulnerability gate, as bin/release-appliance runs it (0503/0504/0505): grype pinned by digest
# reads the smoke image as a `docker save` archive (the scanner never gets the docker socket), with
# the appliance's OpenVEX file. Fixable High/Critical matches the VEX does not cover block.
SMOKE_IMAGE="aincient/cms:smoke"
GRYPE_IMAGE="anchore/grype:v0.121.1@sha256:6b06708b036f74b2cd70e94b706b4586af96d1932e6ac46255940b2e39dd44a9"
grype_gate() {
  local dir="$WORK/scan" res="$OUT/grype-result.json" blocking nall nign nunfix t0
  t0=$(date +%s)
  rm -rf "$dir"; mkdir -p "$dir/img" "$dir/vex"
  docker image save "$SMOKE_IMAGE" -o "$dir/img/image.tar"
  cp vex.openvex.json "$dir/vex/"
  say "grype $SMOKE_IMAGE with vex.openvex.json"
  docker run --rm -e GRYPE_DB_CACHE_DIR=/cache -v lane-grype-db:/cache \
    -v "$dir/img:/img:ro" -v "$dir/vex:/vex:ro" \
    "$GRYPE_IMAGE" docker-archive:/img/image.tar --vex /vex/vex.openvex.json -o json -q >"$res"
  rm -rf "$dir/img"
  jq -e '.matches | type == "array"' "$res" >/dev/null
  # Only matches with a fixed version block (0505): a Debian wont-fix has nothing to upgrade to.
  blocking="$(jq -r '[.matches[] | select(.vulnerability.severity == "Critical" or .vulnerability.severity == "High")
      | select(.vulnerability.fix.state == "fixed")
      | [.vulnerability.id, .artifact.name, .artifact.version, .vulnerability.severity,
         ((.vulnerability.fix.versions // []) | join(", "))]]
    | unique | sort_by(.[3], .[0]) | .[] | @tsv' "$res")"
  nall="$(jq '.matches | length' "$res")"
  nign="$(jq '.ignoredMatches // [] | length' "$res")"
  nunfix="$(jq '[.matches[] | select(.vulnerability.severity == "Critical" or .vulnerability.severity == "High") | .vulnerability.id] | unique | length' "$res")"
  extra --argjson b "$( [ -n "$blocking" ] && grep -c . <<<"$blocking" || echo 0)" --argjson a "$nall" \
    --argjson ig "$nign" --argjson hc "$nunfix" --argjson s "$(( $(date +%s) - t0 ))" \
    '. + {grype: {blocking: $b, high_critical_ids: $hc, matches: $a, ignored: $ig, duration_s: $s}}'
  if [ -n "$blocking" ]; then
    echo "---- fixable High/Critical findings not covered by vex.openvex.json ----"
    printf 'ID\tPACKAGE\tVERSION\tSEVERITY\tFIXED IN\n%s\n' "$blocking" | column -t -s $'\t'
    echo "::error title=grype::$(grep -c . <<<"$blocking") fixable High/Critical finding(s) not covered by VEX"
    return 1
  fi
  say "grype: 0 fixable High/Critical; $nunfix High/Critical id(s) in all, unfixed ones visible but not blocking (0505); $nall matches; $nign ignored"
}

job_smoke() {
  local arch="${1%%+*}" want rc=0 res
  case "$arch" in amd64) want=x86_64 ;; arm64) want=aarch64 ;; *) echo "smoke: unknown arch '$arch'"; return 2 ;; esac
  [ "$(uname -m)" = "$want" ] || { echo "::error::smoke $arch on a $(uname -m) runner"; return 2; }
  mkdir -p "$WORK"
  bash docker/tests/smoke.sh 2>&1 | tee "$WORK/smoke.log" || rc=$?
  res="$(sed -nE 's/^== result: ([0-9]+) passed, ([0-9]+) failed ==.*/\1 \2/p' "$WORK/smoke.log" | tail -1)"
  extra --arg arch "$arch" --argjson p "${res%% *}" --argjson f "${res##* }" --argjson rc "$rc" \
    '. + {arch: $arch, smoke: {passed: $p, failed: $f, rc: $rc}}' 2>/dev/null \
    || extra --arg arch "$arch" --argjson rc "$rc" '. + {arch: $arch, smoke: {passed: 0, failed: 0, rc: $rc}}'
  if [[ "$1" == *+grype ]]; then
    if docker image inspect "$SMOKE_IMAGE" >/dev/null 2>&1 && [ "$rc" -eq 0 ]; then
      grype_gate || rc=1
    else
      extra '. + {grype: {skipped: "no smoke image from this run"}}'
      echo "::error::grype skipped: the smoke build did not produce $SMOKE_IMAGE"; rc=1
    fi
  fi
  return "$rc"
}

# Existing installs must still upgrade (plan m5-e4): the previous release's image, installed fresh,
# then the candidate's image on the same database volume.
UPGRADE_IMAGE="aincient/cms:upgrade"
job_upgrade() {
  local from repo old tok
  from="${LANE_UPGRADE_FROM:-$(git describe --tags --abbrev=0 --match 'v[0-9]*' HEAD^ 2>/dev/null || true)}"
  if [ -z "$from" ]; then
    extra '. + {upgrade: {skipped: "no earlier release"}}'
    say "upgrade: no earlier v* tag before this candidate, nothing to upgrade from"
    return 0
  fi
  repo="${GITHUB_REPOSITORY:-aincient-labs/atelier-cms}"
  old="ghcr.io/${repo,,}:$from"
  say "upgrade: $old → this candidate"
  docker pull -q "$old" >/dev/null || { echo "::error::upgrade: cannot pull the previous release $old"; return 1; }
  tok="${GITHUB_TOKEN:-}"
  local secret=()
  [ -z "$tok" ] || secret=(--secret "id=composer_github_token,env=GITHUB_TOKEN")
  DOCKER_BUILDKIT=1 docker build "${secret[@]}" -f docker/Dockerfile -t "$UPGRADE_IMAGE" . >/dev/null
  extra --arg from "$from" --arg old "$old" '. + {upgrade: {from: $from, image: $old}}'
  OLD_IMAGE="$old" NEW_IMAGE="$UPGRADE_IMAGE" bash docker/tests/upgrade-from-released.sh
}

# The upgrade floor (0566, 0578). Needs the history and tags, which the shared checkout has
# (lane-gate.yml fetch-depth: 0); floor.sh refuses a shallow clone rather than skip. Rule 2 needs
# the extensions the candidate IMAGE carries: the image is a `composer install --no-dev` with every
# tests/ dir deleted (docker/Dockerfile), so the same install, read without tests/, is that list.
# LANE_FLOOR_INVENTORY (a file, one extension per line) skips the install (tests).
floor_inventory() {   # $1 = output file
  if [ -n "${GITHUB_TOKEN:-}" ]; then
    COMPOSER_AUTH="$(jq -cn --arg t "$GITHUB_TOKEN" '{"github-oauth": {"github.com": $t}}')"
    export COMPOSER_AUTH
  fi
  local try ok=0
  for try in 1 2 3; do
    say "composer install --no-dev (try $try/3)"
    if composer install --no-dev --no-interaction --no-progress --prefer-dist --ignore-platform-reqs; then ok=1; break; fi
    [ "$try" -lt 3 ] && sleep $((try * 20))
  done
  [ "$ok" = 1 ] || return 1
  find web/core web/modules web/themes web/profiles -name '*.info.yml' \
      -not -path '*/tests/*' -not -path '*/node_modules/*' 2>/dev/null \
    | sed -E 's#.*/([^/]+)\.info\.yml$#\1#' | sort -u >"$1"
  say "extension inventory: $(wc -l <"$1") extensions"
  [ -s "$1" ]
}
job_floor() {
  local f inv rc=0
  f="$(mktemp)"; echo '{}' >"$f"
  inv="${LANE_FLOOR_INVENTORY:-}"
  if [ -z "$inv" ]; then
    inv="$WORK/floor-inventory.txt"; mkdir -p "$WORK"
    floor_inventory "$inv" || { jq '. + {error: "could not install the candidate to list its extensions"}' "$f" >"$f.t" && mv "$f.t" "$f"; rc=1; }
  fi
  [ "$rc" -ne 0 ] || LANE_FLOOR_INVENTORY="$inv" bash "$LANE/floor.sh" --json "$f" || rc=$?
  extra --slurpfile f "$f" '. + {floor: $f[0]}'
  rm -f "$f"
  return "$rc"
}

# The console API contract (lean m1-3): Schemathesis against a fresh appliance built from the
# candidate, the same steps as cms .github/workflows/contract.yml. The model-calling operations are
# excluded inside scripts/contract-suite.sh, so no provider key is needed or spent. The report
# (JUnit + sanitized cassettes) lands in out/contract/ and rides along in the gate artifact.
CONTRACT_IMAGE="aincient/cms:contract"
CONTRACT_PROJECT="atelier_contract"
# Reads `compose` of the job that calls it. The log is read whole: `logs | grep -q` under pipefail can
# miss a line that is there.
converged() { local log; log="$("${compose[@]}" logs app 2>&1)" && [[ "$log" == *"converge OK"* ]]; }
contract_down() { docker compose -p "$CONTRACT_PROJECT" -f docker/compose.yaml down -v >/dev/null 2>&1 || true; }
job_contract() {
  local tok uli rc=0 i
  local compose=(docker compose -p "$CONTRACT_PROJECT" -f docker/compose.yaml)
  tok="${GITHUB_TOKEN:-}"
  local secret=()
  [ -z "$tok" ] || secret=(--secret "id=composer_github_token,env=GITHUB_TOKEN")
  say "contract: build the candidate image"
  DOCKER_BUILDKIT=1 docker build ${secret[@]+"${secret[@]}"} -f docker/Dockerfile -t "$CONTRACT_IMAGE" . >/dev/null
  # compose.yaml requires HASH_SALT on every invocation (down too).
  HASH_SALT="contract-$(openssl rand -hex 16)"; export HASH_SALT
  export AINCIENT_IMAGE="$CONTRACT_IMAGE" HTTP_PORT=8098
  trap contract_down EXIT
  "${compose[@]}" up -d db app
  for i in $(seq 1 100); do
    converged && break
    sleep 3
  done
  if ! converged; then
    "${compose[@]}" logs app | tail -100
    echo "::error::contract: converge did not finish"; return 1
  fi
  # A one-time login link (single use; the script masks the session it yields).
  uli="$("${compose[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web \
    uli --uri=http://app --no-browser | tail -1)"
  case "$uli" in http://app/user/reset/*) ;; *) echo "::error::contract: no login link: $uli"; return 1 ;; esac
  [ -z "${GITHUB_ACTIONS:-}" ] || echo "::add-mask::$uli"
  CONTRACT_ORIGIN=http://app CONTRACT_NETWORK="${CONTRACT_PROJECT}_default" CONTRACT_LOGIN_URL="$uli" \
    CONTRACT_OUT="$OUT/contract" bash scripts/contract-suite.sh || rc=$?
  extra --argjson rc "$rc" --argjson junits "$(find "$OUT/contract" -name '*.junit.xml' 2>/dev/null | wc -l | tr -d ' ')" \
    '. + {contract: {rc: $rc, reports: $junits}}'
  return "$rc"
}

# The console in a real browser (0679): the deterministic Playwright project against a fresh
# appliance built from the candidate, through `edge` as a person reaches it. No provider key: the
# `live` project (real model turns) is not part of the gate. A failed run's screenshots and report
# land in out/browser/.
BROWSER_IMAGE="aincient/cms:browser"
BROWSER_PROJECT="atelier_browser"
browser_down() { docker compose -p "$BROWSER_PROJECT" -f docker/compose.yaml down -v >/dev/null 2>&1 || true; }
job_browser() {
  local tok rc=0 i counts
  local compose=(docker compose -p "$BROWSER_PROJECT" -f "$ROOT/docker/compose.yaml")
  tok="${GITHUB_TOKEN:-}"
  local secret=()
  [ -z "$tok" ] || secret=(--secret "id=composer_github_token,env=GITHUB_TOKEN")
  say "browser: build the candidate image"
  DOCKER_BUILDKIT=1 docker build ${secret[@]+"${secret[@]}"} -f docker/Dockerfile -t "$BROWSER_IMAGE" . >/dev/null
  HASH_SALT="browser-$(openssl rand -hex 16)"; export HASH_SALT
  export AINCIENT_IMAGE="$BROWSER_IMAGE" HTTP_PORT="${LANE_BROWSER_PORT:-8099}" ADMIN_PASS=atelier
  trap browser_down EXIT
  "${compose[@]}" up -d db app edge
  for i in $(seq 1 100); do
    converged && break
    sleep 3
  done
  if ! converged; then
    "${compose[@]}" logs app | tail -100
    echo "::error::browser: converge did not finish"; return 1
  fi
  "${compose[@]}" cp tests/e2e/support app:/tmp/e2e
  "${compose[@]}" exec -T -u root app chmod -R a+rX /tmp/e2e

  mkdir -p "$WORK"; pick_node
  cd tests/e2e
  npm ci --no-audit --no-fund
  npx playwright install --with-deps chromium
  say "browser: Playwright project studios"
  CI=1 ATELIER_E2E_BASE_URL="http://localhost:$HTTP_PORT" ATELIER_E2E_SCRIPTS=/tmp/e2e \
    ATELIER_E2E_DRUSH="${compose[*]} exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web" \
    PLAYWRIGHT_JSON_OUTPUT_NAME="$WORK/browser.json" \
    npx playwright test --project=studios --reporter=list,json,html || rc=$?
  counts="$(jq -c '.stats | {passed: .expected, failed: .unexpected, flaky: .flaky, skipped: .skipped}' "$WORK/browser.json" 2>/dev/null || true)"
  extra --argjson c "${counts:-null}" '. + {browser: $c}'
  if [ "$rc" -ne 0 ]; then
    mkdir -p "$OUT/browser"
    cp -R playwright-report test-results "$OUT/browser/" 2>/dev/null || true
  fi
  # A run that tested nothing is not a pass.
  [ "$rc" -eq 0 ] && [ "$(jq '.passed // 0' <<<"${counts:-null}")" -gt 0 ]
}

# --- dispatch -----------------------------------------------------------------------------------

case "${1:-}" in
  __class) shift; run_class "$@"; exit 0 ;;
  __job)   shift; "job_$1" "${2:-}"; exit ;;
esac

JOB="${1:?usage: tools/lane/run.sh <job> [arg]}"; ARG="${2:-}"
declare -F "job_$JOB" >/dev/null || { echo "unknown job '$JOB'"; exit 2; }
mkdir -p "$OUT"
ID="$JOB${ARG:+-$(slug "$ARG")}"
LANE_EXTRA="$OUT/.extra-$ID.json"; export LANE_EXTRA
echo '{}' >"$LANE_EXTRA"
T0=$(date +%s); RC=0
say "job $JOB ${ARG}"
# A separate process, so errexit stays on inside the job (it would be off under `||` here).
bash "$SELF" __job "$JOB" "$ARG" || RC=$?
jq -n --arg job "$JOB" --arg arg "$ARG" --arg status "$([ "$RC" -eq 0 ] && echo pass || echo fail)" \
  --argjson rc "$RC" --argjson secs "$(( $(date +%s) - T0 ))" --arg runner "$(uname -m)" \
  --slurpfile extra "$LANE_EXTRA" \
  '{job: $job, arg: $arg, status: $status, rc: $rc, duration_s: $secs, machine: $runner} + $extra[0]' \
  >"$OUT/result-$ID.json"
rm -f "$LANE_EXTRA"
say "job $JOB ${ARG}: $([ "$RC" -eq 0 ] && echo pass || echo "FAIL (exit $RC)") in $(( $(date +%s) - T0 ))s"
exit "$RC"
