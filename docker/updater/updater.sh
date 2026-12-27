#!/usr/bin/env sh
#
# AIncient updater sidecar — the one-click upgrade actuator.
#
# Drupal cannot pull its own code (new PHP only arrives as a new image), so the
# console can't restart itself. A request flag on the shared volume asks this
# sidecar — which has Docker access — to do the image pull + container recreate.
# The recreated app then converges itself. Nothing in the console writes the flag
# today (owner, 2026-12-13: no console Upgrade button; the Manager owns updates,
# 0562); only the upgrade e2e tests do.
#
# Protocol (shared volume, mounted at /shared in both app and updater):
#   /shared/upgrade.request   asks for an upgrade (written by the e2e tests only)
#   /shared/upgrade.status    written here: pending | running | done | failed
#   /shared/converge.result   written by the app's converge.sh: ok | rolledback |
#                             restoring | install-failed | too-old | missing-code | unbootable
#
# Why we can't trust `docker compose up` exit alone: the app entrypoint starts
# the webserver EVEN WHEN converge rolls back (so the operator can inspect the
# rolled-back site). So container-start always "succeeds". To tell a healthy
# upgrade from a rolled-back one we read converge.result, and on rollback we
# re-pin the app to the image digest it was running before the pull — DB and
# code both return to the last-known-good state.
#
set -eu

PROJECT_DIR="${COMPOSE_PROJECT_DIR:-/project}"
APP_SERVICE="${APP_SERVICE:-app}"
REQUEST=/shared/upgrade.request
STATUS=/shared/upgrade.status
RESULT=/shared/converge.result
UPDATING=/shared/converge.updating
# How long to wait for the recreated app to finish converging (seconds).
CONVERGE_TIMEOUT="${AINCIENT_CONVERGE_TIMEOUT:-300}"

COMPOSE="docker compose --project-directory $PROJECT_DIR -f $PROJECT_DIR/docker/compose.yaml"

log() { printf '[updater] %s\n' "$*"; }
set_status() { printf '%s' "$1" > "$STATUS"; }

# The image digest (content-addressable ID) the app service is running right now.
# Runnable as-is without a registry, so it's our rollback target.
current_image_id() {
  cid="$($COMPOSE ps -q "$APP_SERVICE" 2>/dev/null || true)"
  [ -n "$cid" ] && docker inspect --format '{{.Image}}' "$cid" 2>/dev/null || true
}

# The same image as a registry reference, `<repo>@sha256:…`, to pull it back if
# it is gone from this machine by the time we re-pin (a clean-up or prune can
# remove an unused image; OSS Kerala lost both of its older ones). The repo is
# the one the app service is configured with (AINCIENT_IMAGE minus its tag), not
# RepoDigests' own name: Docker's containerd store can drop a registry's port
# there.
image_digest_ref() {
  id="$1"
  [ -n "$id" ] || return 0
  digest="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$id" 2>/dev/null \
    | sed -n 's/.*@\(sha256:[0-9a-f]\{64\}\)$/\1/p' | head -n 1)"
  # No recorded registry digest (the image's name has moved on): on Docker's
  # containerd store the image ID is the registry manifest digest, so try that.
  # On the classic store it is not, and that pull fails with a WARN.
  [ -n "$digest" ] || digest="$id"
  case "$digest" in sha256:*) ;; *) return 0 ;; esac
  repo="${AINCIENT_IMAGE%@*}"
  case "${repo##*/}" in *:*) repo="${repo%:*}" ;; esac
  printf '%s@%s' "$repo" "$digest"
}

# A local name that keeps the previous image on this machine until the update is
# known good. Docker's containerd store deletes an image as soon as its tag has
# moved (the pull) and its last container is gone (the recreate), so the image
# ID alone is no way back there (seen on Docker 29.10). Per compose project, so
# two sites on one Docker never share it. Atelier Manager does the same
# (`atelier-keep/…`).
keep_tag() {
  cid="$($COMPOSE ps -q "$APP_SERVICE" 2>/dev/null || true)"
  project=""
  [ -n "$cid" ] && project="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$cid" 2>/dev/null || true)"
  printf 'atelier-keep/%s:previous' "$(printf '%s' "${project:-site}" | tr -c 'a-z0-9_.\n-' '-')"
}

# Wait for the recreated app to write its convergence outcome. Echoes the result
# (ok|rolledback|install-failed|…) or "timeout". `restoring` is converge restoring
# its snapshot: wait for what follows; if nothing does before the timeout, the
# restore never finished and `restoring` is the answer. `updating`: it has begun to
# change the data (converge.updating) and says nothing yet. That may take long on a
# large site, so it gets ten times the time.
await_converge() {
  waited=0
  last=""
  while [ "$waited" -lt "$CONVERGE_TIMEOUT" ] || { [ -e "$UPDATING" ] && [ "$waited" -lt $((CONVERGE_TIMEOUT * 10)) ]; }; do
    last="$(cat "$RESULT" 2>/dev/null || true)"
    case "$last" in
      ''|restoring|no-database) ;;
      *) echo "$last"; return 0 ;;
    esac
    sleep 3; waited=$((waited + 3))
  done
  if [ -e "$UPDATING" ]; then echo "${last:-updating}"; else echo "${last:-timeout}"; fi
}

log "watching ${REQUEST} for upgrade requests"
while true; do
  if [ -f "$REQUEST" ]; then
    log "upgrade requested"
    rm -f "$REQUEST"
    set_status running

    # Remember the good image, and clear the previous run's outcome so we only
    # read the result this recreate produces.
    PREV_IMAGE="$(current_image_id)"
    PREV_REF="$(image_digest_ref "$PREV_IMAGE")"
    KEEP="$(keep_tag)"
    if [ -n "$PREV_IMAGE" ] && docker tag "$PREV_IMAGE" "$KEEP" 2>/dev/null; then
      log "kept the current image as ${KEEP} until the update is known good"
    else
      KEEP=""
      log "WARN: could not keep the current image under a local name; going back relies on its ID or digest"
    fi
    rm -f "$RESULT" "$UPDATING"
    log "current image: ${PREV_IMAGE:-unknown}${PREV_REF:+ ($PREV_REF)}"

    # Pull the newest image for the app service and recreate just that service.
    # `up -d` recreates the container → its entrypoint runs converge.sh, which
    # snapshots + migrates + health-checks (and rolls back the DB on failure).
    if ! $COMPOSE up -d --pull always "$APP_SERVICE"; then
      log "recreate failed before converge — leaving app as-is"
      set_status failed
      continue
    fi

    RESULT_VAL="$(await_converge)"
    log "converge result: ${RESULT_VAL}"

    case "$RESULT_VAL" in
      ok)
        log "app converged healthy on the new image"
        # The way back is no longer needed: let the old image go.
        [ -n "$KEEP" ] && docker rmi "$KEEP" >/dev/null 2>&1 || true
        set_status done
        ;;
      restoring|backups-exist|updating|no-database)
        # The snapshot restore did not finish, the database is empty beside
        # backups, or it is in the middle of an update: it is neither version's.
        # (A database that does not answer would not answer the old image either.)
        # The old code on it is worse than the
        # maintenance page the app now serves (entrypoint.sh): an older release
        # would install a new site there. So nothing is re-pinned.
        log "WARN: the database is not restored (${RESULT_VAL}) — not re-pinning; the app serves its maintenance page, its log says what to do"
        set_status failed
        ;;
      *)
        # rolledback | install-failed | a refusal | timeout → the new image is bad.
        # The DB was rolled back by converge or never touched; now re-pin the app to the
        # previous image so code matches the restored DB. The old image is still
        # present locally, so --pull never avoids re-fetching the bad tag.
        # If a clean-up removed it meanwhile, pull the same image back by digest.
        if [ -n "$KEEP" ] && docker image inspect "$KEEP" >/dev/null 2>&1; then
          log "upgrade unhealthy (${RESULT_VAL}) — re-pinning app to ${KEEP} (${PREV_IMAGE})"
          AINCIENT_IMAGE="$KEEP" $COMPOSE up -d --pull never --force-recreate "$APP_SERVICE" \
            && log "rolled back to previous image" \
            || log "WARN: image rollback failed — app is on the new image (maintenance page); manual recovery needed"
        elif [ -n "$PREV_IMAGE" ] && docker image inspect "$PREV_IMAGE" >/dev/null 2>&1; then
          log "upgrade unhealthy (${RESULT_VAL}) — re-pinning app to ${PREV_IMAGE}"
          AINCIENT_IMAGE="$PREV_IMAGE" $COMPOSE up -d --pull never --force-recreate "$APP_SERVICE" \
            && log "rolled back to previous image" \
            || log "WARN: image rollback failed — app is on the new image (maintenance page); manual recovery needed"
        elif [ -n "$PREV_REF" ]; then
          log "upgrade unhealthy (${RESULT_VAL}) — previous image gone locally, pulling ${PREV_REF}"
          AINCIENT_IMAGE="$PREV_REF" $COMPOSE up -d --pull always --force-recreate "$APP_SERVICE" \
            && log "rolled back to previous image" \
            || log "WARN: could not pull the previous image — app is on the new image (maintenance page); manual recovery needed"
        else
          log "WARN: no previous image recorded — cannot re-pin; app is on the new image"
        fi
        set_status failed
        ;;
    esac
  fi
  sleep 5
done
