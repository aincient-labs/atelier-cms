#!/usr/bin/env bash
# tools/lane/plan.sh — the release gate's job list (decisions 0544, 0545; plan M2).
#
# Prints ONE line, `matrix=<json array>`, for lane-gate.yml's `plan` job. Each entry is
# {name, job, arg, runner, php}: lane-gate.yml runs `tools/lane/run.sh <job> <arg>` on <runner>,
# with PHP 8.4 set up first when php is true. verdict.sh reads the same list to know which
# results must exist.
#
# The PHPUnit split mirrors the test farm's cms-pgsql + cms projects: the same class list, one
# class per phpunit process, a fresh database per Kernel/Functional class. Shard counts are the
# knob for the 30-minute budget (C-03); override with LANE_PG_SHARDS / LANE_SQLITE_SHARDS.
# LANE_NO_ARM=1 drops the arm64 smoke: the private security gate in cms (a private repo has no free
# arm64 runners); the public lane always runs it before a release.
set -euo pipefail

PG_SHARDS="${LANE_PG_SHARDS:-4}"
SQLITE_SHARDS="${LANE_SQLITE_SHARDS:-4}"
AMD=ubuntu-latest
ARM=ubuntu-24.04-arm

entries=()
add() {   # name job arg runner php
  entries+=("$(printf '{"name":"%s","job":"%s","arg":"%s","runner":"%s","php":%s}' "$1" "$2" "$3" "$4" "$5")")
}

for i in $(seq 1 "$PG_SHARDS"); do
  add "PHPUnit pgsql ${i}/${PG_SHARDS}" phpunit "pgsql:${i}/${PG_SHARDS}" "$AMD" true
done
for i in $(seq 1 "$SQLITE_SHARDS"); do
  add "PHPUnit sqlite ${i}/${SQLITE_SHARDS}" phpunit "sqlite:${i}/${SQLITE_SHARDS}" "$AMD" true
done
add "Engine tier + patches lock" checks "" "$AMD" true
add "Upgrade floor" floor "" "$AMD" true
add "Converge bats" bats "" "$AMD" false
add "chat-ui vitest + typecheck" chatui "" "$AMD" false
add "Smoke + grype (amd64)" smoke "amd64+grype" "$AMD" false
add "Upgrade from the previous release" upgrade "" "$AMD" false
add "Console API contract" contract "" "$AMD" false
[ "${LANE_NO_ARM:-}" = 1 ] || add "Smoke (arm64)" smoke "arm64" "$ARM" false

json="$(IFS=,; printf '[%s]' "${entries[*]}")"
printf 'matrix=%s\n' "$json"
