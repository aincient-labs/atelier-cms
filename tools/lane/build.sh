#!/usr/bin/env bash
# tools/lane/build.sh — build the release image for ONE arch, smoke-test it, push it by digest
# (decisions 0544, 0545 E-01; plan m3-2). Run by lane-release.yml's `build` matrix on a native
# runner of that arch, after the gate, with buildx set up and GHCR logged in.
#
#   tools/lane/build.sh <amd64|arm64>
#
#   1. build the image with the release stamps (ATELIER_VERSION = the candidate's vX.Y.Z, revision
#      = this commit, the upgrade floor from docker/upgrade-floor) and reproducible layer
#      timestamps, loaded as aincient/cms:smoke
#   2. smoke-test THAT image: tools/lane/run.sh smoke <arch> with SMOKE_SKIP_BUILD=1
#   3. read the shipped extension list out of it (release.yml's dev.atelier.extensions stamp)
#   4. build again with the same inputs plus that list — every file layer is a cache hit, the list
#      is a label — and push by digest only, no tag, with BuildKit's SBOM + provenance attestations
#   5. check the pushed image's layers (diff ids) equal the smoked image's: the bytes that ship are
#      the bytes that were tested
#   6. write out/digest-<arch>.json {arch, digest, smoke: "passed", …} for publish.sh
#
# A failure at any step exits non-zero before anything later runs; nothing is tagged here, ever.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
LANE="$ROOT/tools/lane"
OUT="${LANE_OUT:-$LANE/out}"
# shellcheck source=SCRIPTDIR/lib.sh
. "$LANE/lib.sh"

SMOKE_IMAGE="aincient/cms:smoke"
# Reproducible layer digests (release.yml): constant on purpose, never the build time.
export SOURCE_DATE_EPOCH=1704067200

machine() { uname -m; }
image_name() { printf 'ghcr.io/%s\n' "$(printf '%s' "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is not set}" | tr '[:upper:]' '[:lower:]')"; }

# release_version → X.Y.Z: the changelog top, which must be the candidate branch's version.
release_version() {
  local v b
  v="$(changelog_top_version "$ROOT/CHANGELOG.md")" || return 1
  b="$(candidate_version "${GITHUB_REF_NAME:-}")" || { echo "build: not on a candidate branch (ref '${GITHUB_REF_NAME:-}')" >&2; return 1; }
  [ "$v" = "$b" ] || { echo "build: CHANGELOG.md tops with $v but the branch is for $b" >&2; return 1; }
  printf '%s\n' "$v"
}

upgrade_floor() {
  local f
  f="$(sed -e 's/#.*//' -e '/^[[:space:]]*$/d' "$ROOT/docker/upgrade-floor" | head -1 | tr -d '[:space:]')"
  [[ "$f" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "build: docker/upgrade-floor must hold one bare X.Y.Z; got '$f'" >&2; return 1; }
  printf '%s\n' "$f"
}

# build_image <load|push> <version tag> <revision> <floor> <extensions> <components> [metadata file]
# release.yml's build invocation; `load` puts the image in the local daemon as $SMOKE_IMAGE,
# `push` sends it to $IMAGE by digest only.
build_image() {
  local mode="$1" ver="$2" rev="$3" floor="$4" ext="$5" comps="$6" meta="${7:-}"
  local -a args=(-f docker/Dockerfile
    --build-arg "ATELIER_VERSION=$ver" --build-arg "ATELIER_REVISION=$rev"
    --build-arg "ATELIER_UPGRADE_FLOOR=$floor" --build-arg "ATELIER_EXTENSIONS=$ext" --build-arg "ATELIER_COMPONENTS=$comps")
  [ -z "${GITHUB_TOKEN:-}" ] || args+=(--secret "id=composer_github_token,env=GITHUB_TOKEN")
  if [ "$mode" = load ]; then
    args+=(--output "type=docker,name=$SMOKE_IMAGE,rewrite-timestamp=true")
  else
    args+=(--attest type=sbom --attest "type=provenance,mode=max"
      --output "type=image,name=$IMAGE,push-by-digest=true,name-canonical=true,push=true,rewrite-timestamp=true"
      --metadata-file "$meta")
  fi
  (cd "$ROOT" && docker buildx build "${args[@]}" .)
}

run_smoke() {   # <arch>
  SMOKE_SKIP_BUILD=1 bash "$LANE/run.sh" smoke "$1"
}

# The built-in component short names the image ships (dev.atelier.components, D-05):
# one per *.component.yml of the atelier module, as release.yml collects them.
shipped_components() {
  docker run --rm --entrypoint sh "$SMOKE_IMAGE" -c \
    "find /opt/drupal/web/modules/custom/atelier/components -name '*.component.yml' \
     | sed -e 's|.*/||' -e 's/\.component\.yml\$//' | sort -u | paste -sd, -"
}

# The non-core extensions the image ships, as release.yml collects them.
shipped_extensions() {
  docker run --rm --entrypoint sh "$SMOKE_IMAGE" -c \
    "find /opt/drupal/web -name '*.info.yml' -not -path '/opt/drupal/web/core/*' \
     | sed -e 's|.*/||' -e 's/\.info\.yml\$//' | sort -u | paste -sd, -"
}

smoked_layers() { docker image inspect "$SMOKE_IMAGE" --format '{{json .RootFS.Layers}}' | jq -c '.'; }
# The pushed image's diff ids for this arch; the digest is an index (image + attestation).
pushed_layers() {   # <digest> <arch>
  docker buildx imagetools inspect "$IMAGE@$1" --format '{{json .Image}}' | jq -c --arg a "$2" '
    if type == "object" and has("rootfs") then .rootfs.diff_ids
    else (.["linux/\($a)"] // ([.[]? | objects | select(has("rootfs"))][0])) | .rootfs.diff_ids end // empty'
}

summary() { if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then printf '%s\n' "$*" >>"$GITHUB_STEP_SUMMARY"; fi; }

main() {
  local arch="${1:-}" want version tag rev floor ext comps meta digest sl pl layers res
  case "$arch" in amd64) want=x86_64 ;; arm64) want=aarch64 ;; *) lane_die "usage: tools/lane/build.sh <amd64|arm64>" ;; esac
  [ "$(machine)" = "$want" ] || lane_die "build $arch on a $(machine) runner — each arch builds natively"
  IMAGE="$(image_name)"
  version="$(release_version)" || lane_die "no release version for this run"
  tag="v$version"; rev="$(git -C "$ROOT" rev-parse HEAD)"
  floor="$(upgrade_floor)" || exit 1
  mkdir -p "$OUT"; rm -f "$OUT/digest-$arch.json"
  lane_say "build $arch: $tag, revision ${rev:0:7}, floor $floor"

  build_image load "$tag" "$rev" "$floor" "" "" || lane_die "image build ($arch) failed"
  lane_say "smoke $arch on the image that will ship"
  run_smoke "$arch" || lane_die "smoke test ($arch) failed — nothing pushed"

  ext="$(shipped_extensions)" || lane_die "could not list the image's extensions"
  [ -n "$ext" ] || lane_die "no extensions found in the built image — refusing to stamp an empty list"
  lane_say "stamping $(tr ',' '\n' <<<"$ext" | wc -l | tr -d ' ') shipped extensions"

  # Unlike the extensions, an empty list is stamped as-is: the label reads
  # "unknown" and the manager stands aside — a warning aid must never block a release.
  comps="$(shipped_components)" || lane_die "could not list the image's built-in components"
  [ -n "$comps" ] || lane_say "warning: no built-in components found in the image — stamping an empty list"

  meta="$(mktemp)"
  build_image push "$tag" "$rev" "$floor" "$ext" "$comps" "$meta" || lane_die "push by digest ($arch) failed"
  digest="$(jq -r '."containerimage.digest" // empty' "$meta")"
  [[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || lane_die "no image digest in the build metadata ($arch)"
  lane_say "pushed $IMAGE@$digest ($arch, no tag)"

  sl="$(smoked_layers)"
  pl="$(pushed_layers "$digest" "$arch" || true)"
  if [ -z "$pl" ] || [ "$pl" = null ]; then
    layers=unknown
    echo "::warning title=Layer check ($arch)::could not read the pushed image's layers; publish.sh still checks the digest chain"
  elif [ "$pl" = "$sl" ]; then
    layers=identical
  else
    lane_die "the pushed image's layers differ from the smoke-tested image's ($arch): smoked $sl, pushed $pl"
  fi

  res="$OUT/result-smoke-$arch.json"
  jq -n --arg arch "$arch" --arg image "$IMAGE" --arg digest "$digest" --arg version "$tag" --arg rev "$rev" \
    --arg layers "$layers" --argjson sl "$sl" --arg n "$(tr ',' '\n' <<<"$ext" | wc -l | tr -d ' ')" \
    --slurpfile r <(if [ -f "$res" ]; then cat "$res"; else echo '{}'; fi) '
    {arch: $arch, platform: "linux/\($arch)", image: $image, digest: $digest, smoke: "passed",
     smoke_counts: ($r[0].smoke // null), version: $version, revision: $rev, layers: $layers,
     layer_count: ($sl | length), extensions: ($n | tonumber)}' >"$OUT/digest-$arch.json"
  summary "- $arch: \`$IMAGE@$digest\` — smoke passed on this image, layers $layers"
  cat "$OUT/digest-$arch.json"
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then main "$@"; fi
