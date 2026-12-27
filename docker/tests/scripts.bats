#!/usr/bin/env bats
# Rules for the real-Docker test scripts themselves.

setup() { cd "$BATS_TEST_DIRNAME"; }

@test "found: reads everything, so an early match does not fail the line" {
  run bash -c 'set -euo pipefail; . ./found.sh; { echo needle; seq 1 200000; } | found needle'
  [ "$status" -eq 0 ]
  run bash -c 'set -euo pipefail; . ./found.sh; seq 1 9 | found needle'
  [ "$status" -ne 0 ]
}

@test "no script searches with an early-leaving | grep -q (found.sh)" {
  run bash -c "grep -nE '\| *grep -[a-zA-Z]*q' *.sh | grep -vE '^[^:]+:[0-9]+: *#'"
  [ -z "$output" ]
}
