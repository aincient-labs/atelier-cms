#!/usr/bin/env bats
#
# Unit tests for entrypoint.sh's one decision: after a failed converge, serve the
# maintenance page (DECISIONS 0562) only when converge said the database belongs
# to another version or is half-restored. converge.sh is replaced by a stub that
# writes a given result and exits with a given status.

setup() {
  WORK="$BATS_TEST_TMPDIR/bin"
  mkdir -p "$WORK"
  cp "$BATS_TEST_DIRNAME/../entrypoint.sh" "$WORK/entrypoint.sh"
  export AINCIENT_LOCAL_RESULT="$BATS_TEST_TMPDIR/run/converge.result"
  export AINCIENT_MAINTENANCE_FLAG="$BATS_TEST_TMPDIR/run/maintenance"
  export DRUPAL_ROOT="$BATS_TEST_TMPDIR/web"   # fix_state_ownership's chown: a no-op here
}

# stub_converge <exit status> [result]
stub_converge() {
  {
    echo '#!/usr/bin/env bash'
    [ -n "${2:-}" ] && echo "mkdir -p \"\$(dirname \"\$AINCIENT_LOCAL_RESULT\")\"; printf '%s' '$2' > \"\$AINCIENT_LOCAL_RESULT\""
    echo "exit $1"
  } > "$WORK/converge.sh"
  chmod +x "$WORK/converge.sh"
}

@test "converge succeeded → no maintenance, the server command runs" {
  stub_converge 0 ok
  run bash "$WORK/entrypoint.sh" echo served
  [ "$status" -eq 0 ]
  [[ "$output" == *"converge succeeded"* ]]
  [[ "$output" == *"served"* ]]
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
}

@test "data put back or left to another version → maintenance flag, server still starts" {
  for r in rolledback restoring too-old missing-code unbootable; do
    rm -f "$AINCIENT_MAINTENANCE_FLAG"
    stub_converge 1 "$r"
    run bash "$WORK/entrypoint.sh" echo served
    [ "$status" -eq 0 ]
    [ -e "$AINCIENT_MAINTENANCE_FLAG" ] || { echo "no flag for $r"; return 1; }
    [[ "$output" == *"converge FAILED ($r)"* ]]
    [[ "$output" == *"served"* ]]
  done
}

@test "rolled back to data this same version converged → served, no maintenance" {
  stub_converge 1 rolledback
  echo ': > "$(dirname "$AINCIENT_LOCAL_RESULT")/same-version"' > "$WORK/note"
  sed -i "2r $WORK/note" "$WORK/converge.sh"
  run bash "$WORK/entrypoint.sh" echo served
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
  [[ "$output" == *"for inspection"* ]]
}

@test "the same-version note never excuses a restore that did not finish" {
  stub_converge 1 restoring
  echo ': > "$(dirname "$AINCIENT_LOCAL_RESULT")/same-version"' > "$WORK/note"
  sed -i "2r $WORK/note" "$WORK/converge.sh"
  run bash "$WORK/entrypoint.sh" echo served
  [ -e "$AINCIENT_MAINTENANCE_FLAG" ]
}

@test "failure with no result (database never answered) → no maintenance, as before" {
  stub_converge 1
  run bash "$WORK/entrypoint.sh" echo served
  [ "$status" -eq 0 ]
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
  [[ "$output" == *"converge FAILED — starting server"* ]]
}

@test "a failed fresh install → no maintenance (no other version's data to protect)" {
  stub_converge 1 install-failed
  run bash "$WORK/entrypoint.sh" echo served
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
}

@test "a flag and result left from an earlier start are cleared before converge" {
  mkdir -p "$(dirname "$AINCIENT_MAINTENANCE_FLAG")"
  : > "$AINCIENT_MAINTENANCE_FLAG"
  printf rolledback > "$AINCIENT_LOCAL_RESULT"
  stub_converge 1
  run bash "$WORK/entrypoint.sh" echo served
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
}
