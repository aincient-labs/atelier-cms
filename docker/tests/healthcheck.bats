#!/usr/bin/env bats
#
# Unit tests for healthcheck.sh — the gate every upgrade passes before it is
# kept (converge rolls back on a failure) and the image's Docker HEALTHCHECK.
# Hermetic: runs against the MOCK drush (tests/mock-drush.sh), so these assert
# the script's DECISIONS, not Drupal's behaviour.
#
# The front-page matrix is DECISIONS 0562: a front page that refuses visitors
# because the owner never published it (403) or deleted it (404) is content, not
# a broken site, and passes with a warning, except on a fresh install.

setup() {
  HEALTH="$BATS_TEST_DIRNAME/../healthcheck.sh"
  export DRUSH_LOG="$BATS_TEST_TMPDIR/drush.log"
  export DRUSH="$BATS_TEST_DIRNAME/mock-drush.sh"
  export DRUPAL_ROOT="/test"
  export MOCK_INSTALLED=1
  export AINCIENT_MAINTENANCE_FLAG="$BATS_TEST_TMPDIR/maintenance"
  : > "$DRUSH_LOG"
}

@test "maintenance flag set → fails first, with the reason, before asking Drupal" {
  : > "$AINCIENT_MAINTENANCE_FLAG"
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"maintenance page"* ]]
  [ ! -s "$DRUSH_LOG" ]
}

@test "healthy site → OK, no warning" {
  run bash "$HEALTH"
  [ "$status" -eq 0 ]
  [[ "$output" == *"[health] OK"* ]]
  [[ "$output" != *"WARN: front page"* ]]
}

@test "draft front page (403, unpublished) → passes with a warning naming the page" {
  export MOCK_FRONT_STATUS=403 MOCK_FRONT_CAUSE="unpublished:Home"
  run bash "$HEALTH"
  [ "$status" -eq 0 ]
  [[ "$output" == *'WARN: front page returns HTTP 403 because "Home" (page.front = /node/2) is not published'* ]]
  [[ "$output" == *"[health] OK"* ]]
}

@test "deleted front page (404, gone) → passes with a warning" {
  export MOCK_FRONT_STATUS=404 MOCK_FRONT_CAUSE="gone"
  run bash "$HEALTH"
  [ "$status" -eq 0 ]
  [[ "$output" == *"WARN: front page returns HTTP 404 because the page it points at (page.front = /node/2) no longer exists"* ]]
}

@test "published front page that refuses (403, no owner cause) → FAIL" {
  export MOCK_FRONT_STATUS=403
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"FAIL: front page returns HTTP 403"* ]]
}

@test "front path that doesn't resolve (404, no owner cause) → FAIL" {
  export MOCK_FRONT_STATUS=404 MOCK_FRONT_PATH=/node
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"FAIL: front page returns HTTP 404"* ]]
}

@test "the cause only excuses its own status: unpublished front with a 404 → FAIL" {
  export MOCK_FRONT_STATUS=404 MOCK_FRONT_CAUSE="unpublished:Home"
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
}

@test "5xx front page → FAIL even when the front page is a draft" {
  export MOCK_FRONT_STATUS=500 MOCK_FRONT_CAUSE="unpublished:Home"
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"FAIL: front page returns HTTP 500"* ]]
  ! grep -q "FRONTCAUSE" "$DRUSH_LOG" || return 1   # no cause probe for a server error
}

@test "fresh install (strict) with a draft front page → FAIL, cause never asked" {
  export MOCK_FRONT_STATUS=403 MOCK_FRONT_CAUSE="unpublished:Home"
  export AINCIENT_HEALTH_STRICT_FRONT=1
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"FAIL: front page returns HTTP 403"* ]]
  ! grep -q "FRONTCAUSE" "$DRUSH_LOG" || return 1
}

@test "draft front page does not hide later failures: pending updates still FAIL" {
  export MOCK_PENDING_UPDATES="system_update_11501"
  export MOCK_FRONT_STATUS=403 MOCK_FRONT_CAUSE="unpublished:Home"
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"pending database updates remain"* ]]
}

@test "draft front page does not hide a broken dynamic route: /user/login 500 → FAIL" {
  export MOCK_FRONT_STATUS=403 MOCK_FRONT_CAUSE="unpublished:Home" MOCK_LOGIN_STATUS=500
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"/user/login returns HTTP 500"* ]]
}

@test "no front-page status at all → FAIL" {
  export MOCK_FRONT_STATUS=""
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"front page did not render"* ]]
}

@test "the cause probe itself failing → FAIL with the front-page reason, not a silent exit" {
  export MOCK_FRONT_STATUS=403 MOCK_FRONT_CAUSE_FAIL=1
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"FAIL: front page returns HTTP 403"* ]]
}

@test "maintenance mode the owner switched on → WARN, not a broken site" {
  export MOCK_FRONT_STATUS=503 MOCK_STATE_system_maintenance_mode=1
  run bash "$HEALTH"
  [ "$status" -eq 0 ]
  [[ "$output" == *"WARN: maintenance mode is on"* ]]
}

@test "503 without maintenance mode → FAIL" {
  export MOCK_FRONT_STATUS=503
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
}

@test "Docker's check stays out while converge works; converge's own does not" {
  export AINCIENT_PRIVATE_DIR="$BATS_TEST_TMPDIR"
  ( flock 9; sleep 3 ) 9>>"$AINCIENT_PRIVATE_DIR/converge.lock" &
  sleep 0.5
  : > "$DRUSH_LOG"
  run bash "$HEALTH"
  [ "$status" -ne 0 ]
  [[ "$output" == *"converge is still at work"* ]]
  [ ! -s "$DRUSH_LOG" ]
  AINCIENT_IN_CONVERGE=1 run bash "$HEALTH"
  [ "$status" -eq 0 ]
  wait
}
