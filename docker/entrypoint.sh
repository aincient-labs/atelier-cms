#!/usr/bin/env bash
#
# AIncient container entrypoint: converge first, then hand off to the web
# server. Because converge runs on every start, simply restarting the
# container on a new image performs the upgrade — there is no separate
# "migrate" step for the operator to remember.
#
set -euo pipefail

HERE="$(dirname "$0")"

# Correct ownership of the mounted state volumes so Apache/PHP (www-data) can
# write uploads and image-style derivatives. The Dockerfile's build-time chown
# never sees these paths — the `files`/`private` volumes mount OVER them at
# runtime, so a volume left root-owned leaves them unwritable by www-data;
# Apache/PHP then can't save uploads or generate image-style derivatives →
# images silently fail to save/render.
fix_state_ownership() {
  chown -R www-data:www-data \
    "${DRUPAL_ROOT:-/opt/drupal/web}/sites/default/files" \
    /opt/drupal/private 2>/dev/null || true
}

# Pass 1 (pre-converge): repair a volume created by an earlier image so converge
# and its health check see a writable tree from the start.
fix_state_ownership

# converge.sh's outcome (container-local, written on every path that knows it)
# and the flag that makes Apache serve the maintenance page instead of Drupal
# (Dockerfile vhost, healthcheck.sh). Both are decided afresh on every start.
RESULT_FILE="${AINCIENT_LOCAL_RESULT:-/run/atelier/converge.result}"
MAINTENANCE_FLAG="${AINCIENT_MAINTENANCE_FLAG:-/run/atelier/maintenance}"
SAME_VERSION="$(dirname "$RESULT_FILE")/same-version"   # converge.sh note_same_version
rm -f "$RESULT_FILE" "$MAINTENANCE_FLAG" "$SAME_VERSION"

# True unless this image may serve the database as it is. Serving Drupal on data
# of another version runs new code on an old schema and lets people write through
# it (DECISIONS 0562), so whatever converge did not say counts as "may not": an
# update that stopped before its first word (a full disk) once served the site.
#
# Two failures may be served: a first install that did not finish (nobody's data,
# open for inspection), and data this same version converged, put back or never
# touched (a restart whose full converge failed, e.g. with fast restarts off).
data_belongs_elsewhere() {
  case "$(cat "$RESULT_FILE" 2>/dev/null)" in
    install-failed) return 1 ;;
    rolledback|no-snapshot) [ ! -e "$SAME_VERSION" ] ;;
    *) return 0 ;;
  esac
}

# Converge state to the code in this image. The server starts either way: on
# the maintenance page when the data is not this version's, otherwise on the
# site as converge left it, for inspection. Only a database that does not answer
# is waited for: it may just be slower to start than we are.
#
# Between two tries nobody holds converge's lock, and Docker's health check must
# still not boot this code on data that may be another version's (healthcheck.sh).
WORKING="$(dirname "$RESULT_FILE")/converging"
mkdir -p "$(dirname "$WORKING")"
: > "$WORKING"
converged=1
try=1
while ! AINCIENT_CONVERGE_TRY="$try" "${HERE}/converge.sh"; do
  try=$((try + 1))
  [ "$(cat "$RESULT_FILE" 2>/dev/null)" = "no-database" ] || { converged=0; break; }
  echo "[entrypoint] the database does not answer. Trying again." >&2
  sleep "${AINCIENT_DB_RETRY_PAUSE:-5}"
  rm -f "$RESULT_FILE"   # what the next try does not say is not known
done
if [ "$converged" = "1" ]; then
  echo "[entrypoint] converge succeeded"
elif data_belongs_elsewhere; then
  mkdir -p "$(dirname "$MAINTENANCE_FLAG")"
  : > "$MAINTENANCE_FLAG"
  result="$(cat "$RESULT_FILE" 2>/dev/null || true)"
  {
    echo "[entrypoint] converge FAILED (${result:-no result}) — serving the maintenance page"
    case "$result" in
      restoring|backups-exist|'')
        echo "[entrypoint]   What to do is in the [converge] lines above." ;;
      no-snapshot)
        echo "[entrypoint]   Nothing was changed. What to do is in the [converge] lines above,"
        echo "[entrypoint]   or start the version the site ran before, e.g.:"
        echo "[entrypoint]       AINCIENT_IMAGE=<the previous image> docker compose up -d" ;;
      *)
        echo "[entrypoint]   Your content and settings are as the previous version left them."
        echo "[entrypoint]   This version's code does not match them, so the site is not served."
        echo "[entrypoint]   Start the version the site ran before, e.g.:"
        echo "[entrypoint]       AINCIENT_IMAGE=<the previous image> docker compose up -d"
        echo "[entrypoint]   Atelier Manager does this by itself after a failed update." ;;
    esac
  } >&2
else
  echo "[entrypoint] converge FAILED — starting server on the rolled-back state for inspection" >&2
fi
rm -f "$WORKING"

# Pass 2 (post-converge): converge runs drush AS ROOT, so a fresh install (or an
# upgrade) creates root-owned subdirs inside sites/default/files — the demo seed
# copies branded images in, and site:install/cache:rebuild create styles/, css/,
# js/ and php/. Pass 1 ran before any of that existed, so re-assert ownership
# now, before Apache serves the first request, or the first upload's derivative
# can't be written into the root-owned styles/ tree and renders broken.
fix_state_ownership

# Hand off to whatever the image's CMD is (php-fpm, apache2-foreground, …).
exec "$@"
