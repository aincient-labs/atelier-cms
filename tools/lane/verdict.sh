#!/usr/bin/env bash
# tools/lane/verdict.sh — the release gate's verdict (decisions 0544, 0545; plan M2).
#
#   tools/lane/verdict.sh <needs.run.result>
#
# Reads every result-*.json that run.sh wrote (lane-gate.yml downloads the jobs' artifacts into
# tools/lane/in/<artifact>/), checks that every job tools/lane/plan.sh lists reported, prints the
# table (per database: classes, tests, assertions, shard times; per job: status, duration) to
# stdout and to $GITHUB_STEP_SUMMARY when set, and exits non-zero on any failure, any missing
# result, a shard split that lost classes, or a run result other than `success`.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
LANE="$ROOT/tools/lane"
IN="${LANE_IN:-$LANE/in}"
RUN_RESULT="${1:-unknown}"

slug() { printf '%s' "$1" | tr -c 'A-Za-z0-9._-' '_'; }

ALL="$(mktemp)"; REPORT="$(mktemp)"; trap 'rm -f "$ALL" "$REPORT"' EXIT
find "$IN" -name 'result-*.json' -type f -print0 2>/dev/null | xargs -0 -r cat | jq -s . >"$ALL"

problems=()
[ "$RUN_RESULT" = success ] || problems+=("the run jobs ended '$RUN_RESULT', not success")

# Every planned job must have reported.
matrix="$(bash "$LANE/plan.sh" | sed -n 's/^matrix=//p')"
while IFS=$'\t' read -r name job arg; do
  id="$job${arg:+-$(slug "$arg")}"
  jq -e --arg job "$job" --arg arg "$arg" 'any(.[]; .job == $job and .arg == $arg)' "$ALL" >/dev/null \
    || problems+=("no result from '$name' (result-$id.json)")
done < <(jq -r '.[] | [.name, .job, .arg] | @tsv' <<<"$matrix")

while IFS= read -r line; do problems+=("$line"); done < <(jq -r '.[] | select(.status != "pass")
  | "\(.job) \(.arg): \(.status) (exit \(.rc))"' "$ALL")

# Each database's shards together must cover the whole class list exactly once.
while IFS=$'\t' read -r db listed assigned; do
  [ "$listed" = "$assigned" ] || problems+=("$db shards were assigned $assigned classes, the list has $listed")
done < <(jq -r 'map(select(.job == "phpunit" and .db != null)) | group_by(.db)[]
  | [.[0].db, (.[0].listed_classes), (map(.assigned_classes) | add)] | @tsv' "$ALL")

{
  echo "## Release gate: $([ ${#problems[@]} -eq 0 ] && echo PASS || echo FAIL)"
  echo
  echo "| PHPUnit | shards | classes | passed | flaky | failed | tests | assertions | slowest shard | shard time sum |"
  echo "|---|---|---|---|---|---|---|---|---|---|"
  jq -r 'map(select(.job == "phpunit" and .db != null)) | group_by(.db)[]
    | "| \(.[0].db) | \(length)/\(.[0].shards) | \(map(.classes // 0) | add) of \(.[0].listed_classes)"
      + " | \(map(.passed // 0) | add) | \(map(.flaky // 0) | add) | \(map(.failed // 0) | add)"
      + " | \(map(.tests // 0) | add) | \(map(.assertions // 0) | add)"
      + " | \(map(.duration_s) | max)s | \(map(.duration_s) | add)s |"' "$ALL"
  echo
  echo "| job | arg | status | duration | detail |"
  echo "|---|---|---|---|---|"
  jq -r 'sort_by(.job, .arg)[] | "| \(.job) | \(.arg) | \(.status) | \(.duration_s)s | " + (
      if .job == "phpunit" then "\(.classes // 0) classes, \(.tests // 0) tests, \(.assertions // 0) assertions"
        + (if (.failed // 0) > 0 then ", FAILED: \(.failed_classes | join(" "))" else "" end)
        + (if (.flaky // 0) > 0 then ", flaky: \(.flaky_classes | join(" "))" else "" end)
      elif .job == "smoke" then "\(.arch // "?"): \(.smoke.passed // 0) passed, \(.smoke.failed // 0) failed"
        + (if .grype == null then ""
           elif .grype.skipped then "; grype skipped (\(.grype.skipped))"
           else "; grype: \(.grype.blocking) blocking, \(.grype.high_critical_ids) High/Critical ids (fixable or not), \(.grype.matches) matches, \(.grype.ignored) ignored (\(.grype.duration_s)s)" end)
      elif .job == "contract" then "Schemathesis exit \(.contract.rc // "?"), \(.contract.reports // 0) report(s)"
      elif .job == "browser" then "\(.browser.passed // 0) passed, \(.browser.failed // 0) failed, \(.browser.flaky // 0) flaky, \(.browser.skipped // 0) skipped"
      elif .job == "floor" then (if .floor.skipped then "skipped (\(.floor.skipped))"
        elif .floor.error then "FAILED: \(.floor.error)"
        elif .status != "pass" then "FAILED (no reason recorded)"
        else "floor \(.floor.floor // "?")"
          + (if (.floor.prev_floor // .floor.floor) != .floor.floor then " (raised from \(.floor.prev_floor))" else "" end)
          + ", \((.floor.releases // []) | length) release(s) \((.floor.releases // [])[0] // "?")..\(.floor.prev // "?") checked"
          + (if ((.floor.removed_updates // []) | length) > 0 then ", \(.floor.removed_updates | length) deleted update(s) shipped by v\(.floor.floor)" else "" end) end)
      elif .job == "upgrade" then (if .upgrade.skipped then "skipped (\(.upgrade.skipped))" else "from \(.upgrade.from // "?")" end)
      elif .job == "bats" or .job == "chatui" then "\(.tests // 0) tests, \(.failed // 0) failed"
        + (if .typecheck then ", typecheck \(.typecheck)" else "" end)
      elif .job == "checks" then (.checks // [] | join(", "))
      else "" end) + " |"' "$ALL"
  if [ ${#problems[@]} -gt 0 ]; then
    echo
    echo "**Blocking:**"
    printf -- '- %s\n' "${problems[@]}"
  fi
} >"$REPORT"

cat "$REPORT"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then cat "$REPORT" >>"$GITHUB_STEP_SUMMARY"; fi
[ ${#problems[@]} -eq 0 ]
