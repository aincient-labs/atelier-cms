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

@test "no room for a backup of data this same version converged → served" {
  stub_converge 1 no-snapshot
  echo ': > "$(dirname "$AINCIENT_LOCAL_RESULT")/same-version"' > "$WORK/note"
  sed -i "2r $WORK/note" "$WORK/converge.sh"
  run bash "$WORK/entrypoint.sh" echo served
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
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

@test "failure with no result, or one we do not know → maintenance page, never the site" {
  for r in "" no-snapshot backups-exist something-new; do
    rm -f "$AINCIENT_MAINTENANCE_FLAG"
    stub_converge 1 "$r"
    run bash "$WORK/entrypoint.sh" echo served
    [ "$status" -eq 0 ]
    [ -e "$AINCIENT_MAINTENANCE_FLAG" ] || { echo "no flag for '$r'"; return 1; }
    [[ "$output" == *"converge FAILED"* ]]
  done
}

@test "a database that does not answer yet → tried again until it does, nothing served before" {
  export AINCIENT_DB_RETRY_PAUSE=0
  {
    echo '#!/usr/bin/env bash'
    echo "mkdir -p \"\$(dirname \"\$AINCIENT_LOCAL_RESULT\")\"; echo try >> '$WORK/tries'"
    echo "if [ \"\$(wc -l < '$WORK/tries')\" -lt 3 ]; then printf no-database > \"\$AINCIENT_LOCAL_RESULT\"; exit 1; fi"
    echo "printf ok > \"\$AINCIENT_LOCAL_RESULT\""
  } > "$WORK/converge.sh"; chmod +x "$WORK/converge.sh"
  run bash "$WORK/entrypoint.sh" echo served
  [ "$status" -eq 0 ]
  [ "$(wc -l < "$WORK/tries")" -eq 3 ]
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
  [[ "$output" == *"converge succeeded"*"served"* ]]
}

@test "Docker's check stays out from the first try to the last, also in between" {
  cat > "$WORK/converge.sh" <<EOF
#!/usr/bin/env bash
[ -e "\$(dirname "\$AINCIENT_LOCAL_RESULT")/converging" ] && echo yes >> "$WORK/working"
printf ok > "\$AINCIENT_LOCAL_RESULT"
EOF
  chmod +x "$WORK/converge.sh"
  run bash "$WORK/entrypoint.sh" true
  [ "$(cat "$WORK/working")" = yes ]
  [ ! -e "$(dirname "$AINCIENT_LOCAL_RESULT")/converging" ]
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
  stub_converge 0 ok
  run bash "$WORK/entrypoint.sh" echo served
  [ ! -e "$AINCIENT_MAINTENANCE_FLAG" ]
}
