#!/usr/bin/env bats
# What the updater makes of converge's words (updater/updater.sh), with a stand-in for docker.

setup() {
  UPDATER="$BATS_TEST_DIRNAME/../updater/updater.sh"
  eval "$(sed -n '/^await_converge() {/,/^}/p' "$UPDATER")"
  RESULT="$BATS_TEST_TMPDIR/converge.result" UPDATING="$BATS_TEST_TMPDIR/converge.updating" CONVERGE_TIMEOUT=6
  sleep() { :; }
}

@test "the final word counts" {
  printf rolledback > "$RESULT"
  [ "$(await_converge)" = rolledback ]
}

@test "nothing said and nothing changed → timeout" {
  [ "$(await_converge)" = timeout ]
}

@test "in the middle of changing the data → waits longer, and never says timeout" {
  : > "$UPDATING"
  sleep() { echo x >> "$BATS_TEST_TMPDIR/slept"; }
  [ "$(await_converge)" = updating ]
  [ "$(wc -l < "$BATS_TEST_TMPDIR/slept")" -eq 20 ]
}

# The whole updater, once, with a docker that only writes down what it is asked.
# $1: what converge says; $2: whether it was changing the data.
one_request() {
  local bin="$BATS_TEST_TMPDIR/bin" shared="$BATS_TEST_TMPDIR/shared"
  mkdir -p "$bin" "$shared"
  cat > "$bin/docker" <<EOF
#!/bin/sh
echo "\$*" >> "$BATS_TEST_TMPDIR/docker.log"
case "\$*" in
  *"up -d --pull always"*) [ -z "$1" ] || printf '%s' "$1" > "$shared/converge.result"; [ -z "$2" ] || : > "$shared/converge.updating" ;;
  *"ps -q"*) echo cid ;;
  *"{{.Image}}"*) echo sha256:old ;;
esac
EOF
  printf '#!/bin/sh\n[ -f "%s/upgrade.request" ] || [ "$1" != 5 ] || exec kill "$PPID"\n' "$shared" > "$bin/sleep"
  chmod +x "$bin/docker" "$bin/sleep"
  sed "s#/shared/#$shared/#g" "$UPDATER" > "$BATS_TEST_TMPDIR/updater.sh"
  : > "$shared/upgrade.request"
  AINCIENT_IMAGE=reg/app:1 AINCIENT_CONVERGE_TIMEOUT=6 PATH="$bin:$PATH" timeout 20 sh "$BATS_TEST_TMPDIR/updater.sh" || true
  STATUS_VAL="$(cat "$shared/upgrade.status")"
}

@test "the old image is not put on data that is neither version's, and the updater says failed" {
  for r in restoring backups-exist no-database; do
    rm -f "$BATS_TEST_TMPDIR/docker.log"
    one_request "$r" ""
    [ "$STATUS_VAL" = failed ] || { echo "$r: $STATUS_VAL"; return 1; }
    ! grep -q -- "--force-recreate" "$BATS_TEST_TMPDIR/docker.log" || { echo "$r: re-pinned"; return 1; }
  done
  one_request "" updating
  [ "$STATUS_VAL" = failed ]
  ! grep -q -- "--force-recreate" "$BATS_TEST_TMPDIR/docker.log"
}

@test "after a rollback or a refusal the old image comes back" {
  for r in rolledback no-snapshot too-old; do
    rm -f "$BATS_TEST_TMPDIR/docker.log"
    one_request "$r" ""
    [ "$STATUS_VAL" = failed ]
    grep -q -- "--force-recreate" "$BATS_TEST_TMPDIR/docker.log" || { echo "$r: not re-pinned"; return 1; }
  done
}

@test "healthy → done" {
  one_request ok ""
  [ "$STATUS_VAL" = done ]
}
