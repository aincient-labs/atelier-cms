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

# True when the database belongs to another version than this image's code, or
# is half-restored: rolled back to the pre-upgrade snapshot, a restore that did
# not finish, or a refusal that left an older site's data untouched. Serving
# Drupal there runs new code on an old schema and lets people write through it
# (DECISIONS 0562). Any other failure (a database that never answered, a fresh
# install that failed) keeps the old behaviour: we cannot tell, so we don't guess.
#
# A rollback to data this same version converged (a restart whose full converge
# failed, e.g. with fast restarts off) is this version's own data: served.
data_belongs_elsewhere() {
  case "$(cat "$RESULT_FILE" 2>/dev/null)" in
    rolledback) [ ! -e "$SAME_VERSION" ] ;;
    restoring|too-old|missing-code|unbootable) return 0 ;;
    *) return 1 ;;
  esac
}

# Converge state to the code in this image. The server starts either way: on
# the maintenance page when the data is not this version's, otherwise on the
# site as converge left it, for inspection.
if "${HERE}/converge.sh"; then
  echo "[entrypoint] converge succeeded"
elif data_belongs_elsewhere; then
  mkdir -p "$(dirname "$MAINTENANCE_FLAG")"
  : > "$MAINTENANCE_FLAG"
  {
    echo "[entrypoint] converge FAILED ($(cat "$RESULT_FILE")) — serving the maintenance page"
    echo "[entrypoint]   Your content and settings are as the previous version left them."
    echo "[entrypoint]   This version's code does not match them, so the site is not served."
    echo "[entrypoint]   Start the version the site ran before, e.g.:"
    echo "[entrypoint]       AINCIENT_IMAGE=<the previous image> docker compose up -d"
    echo "[entrypoint]   Atelier Manager does this by itself after a failed update."
  } >&2
else
  echo "[entrypoint] converge FAILED — starting server on the rolled-back state for inspection" >&2
fi

# Pass 2 (post-converge): converge runs drush AS ROOT, so a fresh install (or an
# upgrade) creates root-owned subdirs inside sites/default/files — the demo seed
# copies branded images in, and site:install/cache:rebuild create styles/, css/,
# js/ and php/. Pass 1 ran before any of that existed, so re-assert ownership
# now, before Apache serves the first request, or the first upload's derivative
# can't be written into the root-owned styles/ tree and renders broken.
fix_state_ownership

# Hand off to whatever the image's CMD is (php-fpm, apache2-foreground, …).
exec "$@"
