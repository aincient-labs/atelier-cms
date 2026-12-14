#!/usr/bin/env bash
# tools/lane/publish.sh — release the approved candidate (decisions 0544, 0545; plan m3-4, m3-5).
#
# Run by lane-release.yml's `publish` job, in environment release-approval: it starts only after
# a maintainer approved the run. The build jobs' artifacts are in tools/lane/in/ (digest-<arch>/
# and the gate's results), GHCR is logged in. Env: GITHUB_TOKEN, RELEASE_APP_ID, RELEASE_APP_KEY
# (the release App, the only actor the rulesets let move main and v* tags), COSIGN_PRIVATE_KEY,
# COSIGN_PASSWORD. lane-auto.yml (24 h fallback) also sets LANE_SHA + LANE_REF_NAME (the candidate it
# publishes from a run on main) and LANE_AUTO_NOTE (a line for the card: who approved).
#
# Steps, in order; the first that fails stops the script (exit 1, "::error::publish stopped at
# step …") and nothing after it runs. The card gets a comment saying where it stopped.
#   inputs      both arches reported a digest of THIS commit with smoke passed; the gate verdict passes
#   version     vX.Y.Z = CHANGELOG.md's top = the candidate branch's version
#   tokens      release App tokens for this repo and for cms
#   card        the cms release card for this candidate (target, cms commit, website files)
#   preflight   no tag vX.Y.Z yet, no release yet, main is an ancestor of the candidate
#   cosign      pinned cosign, SHA-256 checked (release.yml)
#   manifest    :vX.Y.Z + :latest = one multi-arch index of the two pushed digests (no rebuild)
#   sign        cosign sign that index with the env key; cosign verify with ./cosign.pub
#   sbom        CycloneDX SBOMs (docker/sbom-appliance), attached to the release
#   git         annotated tag vX.Y.Z on the candidate + main fast-forwarded to it, one atomic push
#   release     GitHub Release from the changelog entry (release/gh-release-from-changelog's notes)
#   verify      the checks of `release-appliance verify`, plus: shipped per-arch manifests = smoked
#   cms-tag     tag the card's cms commit (vX.Y.Z; rehearsal: rehearsal/vX.Y.Z-<sha7>)
#   carryback   a patch from cms security/X.Y or embargo/X.Y: open the PR carrying it back to cms
#               main (atelier-cms only; an open one is reused) (m4-6). No branch is cut here: the
#               security lane makes security/X.Y from the release, a person makes embargo/X.Y (0549)
#   ledger      append "deployed_at, cms commit, title" to cms main's release/atelier-deploys.tsv
#               (atelier-cms only; skipped when the cms commit already has a line) (0546)
#   website     commit exactly the card's website files (D-05): main for atelier-cms, branch
#               rehearsal/X.Y.Z for a rehearsal — never website main from a rehearsal
#   report      fill the card's results section and comment on it
# SC2015: `check && ok … || bad …` — ok never fails.
# shellcheck disable=SC2015
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
LANE="$ROOT/tools/lane"
IN="${LANE_IN:-$LANE/in}"
# shellcheck source=SCRIPTDIR/lib.sh
. "$LANE/lib.sh"

CMS_REPO="${LANE_CMS_REPO:-aincient-labs/cms}"
WEBSITE_REPO="${LANE_WEBSITE_REPO:-aincient-labs/website}"
PRODUCTION_REPO="aincient-labs/atelier-cms"
COSIGN_VERSION="v2.5.2"   # release.yml's pin; bump both values together
COSIGN_SHA256="bcfeae05557a9f313ee4392d2f335d0ff69ebbfd232019e3736fb04999fe1734"
COSIGN="${LANE_COSIGN:-/usr/local/bin/cosign}"
SBOM_FILES="appliance atelier-cms db edge updater"
GIT_NAME="Moana Lucy"
GIT_EMAIL="269940154+aincient-labs@users.noreply.github.com"

STEP="start"; DONE=0
REPO="" IMAGE="" VERSION="" TAG="" TARGET="" CARD="" CARD_NO="" CARD_BODY=""
TOK_PUB="" TOK_CMS="" TOK_WEB="" MANIFEST_DIGEST="" RELEASE_URL="" CMS_TAG="" WEB_NOTE="" LEDGER_NOTE="" CARRY_NOTE=""
D_amd64="" D_arm64="" WORK="" REPORT="" GATE=""

ok()  { printf -- '- ✓ %s\n' "$*" >>"$REPORT"; printf '  ✓ %s\n' "$*" >&2; }
bad() { printf -- '- ✗ %s\n' "$*" >>"$REPORT"; printf '  ✗ %s\n' "$*" >&2; VERIFY_FAILS=$((VERIFY_FAILS + 1)); }
VERIFY_FAILS=0

# --- inputs ------------------------------------------------------------------------------------

digest_file() { find "$IN" -name "digest-$1.json" -type f 2>/dev/null | head -1; }

check_digest() {   # <arch> <file> → the digest, after checking it belongs to this run's commit
  local a="$1" f="$2"
  jq -e --arg a "$a" --arg img "$IMAGE" --arg rev "$GITHUB_SHA" '
    .arch == $a and .smoke == "passed" and .image == $img and .revision == $rev
    and (.digest | test("^sha256:[0-9a-f]{64}$"))' "$f" >/dev/null \
    || { echo "digest-$a.json is not a passed smoke of $IMAGE at ${GITHUB_SHA:0:7}: $(jq -c . "$f")" >&2; return 1; }
  jq -r .digest "$f"
}

gate_verdict() { LANE_IN="$IN" bash "$LANE/verdict.sh" success; }

step_inputs() {
  local a f d
  for a in amd64 arm64; do
    f="$(digest_file "$a")"
    [ -n "$f" ] || lane_die "no digest-$a.json in $IN — the $a build did not finish; nothing is tagged"
    d="$(check_digest "$a" "$f")" || lane_die "digest-$a.json does not belong to this run"
    printf -v "D_$a" '%s' "$d"
  done
  GATE="$WORK/gate.md"
  gate_verdict >"$GATE" || { cat "$GATE" >&2; lane_die "the gate verdict over $IN is not PASS"; }
  lane_say "inputs: amd64 $D_amd64, arm64 $D_arm64, gate PASS"
}

step_version() {
  VERSION="$(changelog_top_version "$ROOT/CHANGELOG.md")" || exit 1
  local b; b="$(candidate_version "${GITHUB_REF_NAME:-}")" || exit 1
  [ "$b" = "$VERSION" ] || lane_die "CHANGELOG.md tops with $VERSION, the branch is for $b"
  [ "$(git -C "$ROOT" rev-parse HEAD)" = "$GITHUB_SHA" ] || lane_die "the checkout is not GITHUB_SHA"
  TAG="v$VERSION"
}

step_tokens() {
  [ -n "${RELEASE_APP_ID:-}" ] && [ -n "${RELEASE_APP_KEY:-}" ] || lane_die "RELEASE_APP_ID / RELEASE_APP_KEY are not set"
  TOK_PUB="$(app_token "$RELEASE_APP_ID" "$RELEASE_APP_KEY" "$REPO")" || lane_die "no release App token for $REPO"
  lane_mask "$TOK_PUB"
  TOK_CMS="$(app_token "$RELEASE_APP_ID" "$RELEASE_APP_KEY" "$CMS_REPO")" || lane_die "no release App token for $CMS_REPO"
  lane_mask "$TOK_CMS"
}

# --- card --------------------------------------------------------------------------------------

# find_card <issues JSON> → {number, body, card} of the open release card for this candidate.
find_card() {
  jq -c --arg b "$GITHUB_REF_NAME" --arg c "$GITHUB_SHA" '
    [.[] | select(.pull_request == null) | . as $i
     | ((.body // "") | try (capture("```json\\n(?<j>[\\s\\S]*?)\\n```").j | fromjson) catch null) as $card
     | select($card != null and $card.candidate_branch == $b)
     | {number: $i.number, body: $i.body, card: $card}]
    | (map(select(.card.candidate_commit == $c)) + .)[0] // empty' <<<"$1"
}

# check_card <card JSON> → refuses a card that does not describe exactly this run.
check_card() {
  local c="$1" t
  t="$(jq -r .target <<<"$c")"
  case "$t" in rehearsal|atelier-cms) ;; *) echo "card: unknown target '$t'" >&2; return 1 ;; esac
  [ "$(jq -r .target_repo <<<"$c")" = "$REPO" ] || { echo "card: target repo $(jq -r .target_repo <<<"$c") is not this repo $REPO" >&2; return 1; }
  { [ "$t" = atelier-cms ] && [ "$REPO" = "$PRODUCTION_REPO" ]; } || { [ "$t" = rehearsal ] && [ "$REPO" != "$PRODUCTION_REPO" ]; } \
    || { echo "card: target '$t' does not match repo $REPO" >&2; return 1; }
  [ "$(jq -r .candidate_commit <<<"$c")" = "$GITHUB_SHA" ] || { echo "card: candidate commit $(jq -r .candidate_commit <<<"$c") is not this run's ${GITHUB_SHA}" >&2; return 1; }
  [ "$(jq -r .version <<<"$c")" = "$VERSION" ] || { echo "card: version $(jq -r .version <<<"$c") is not $VERSION" >&2; return 1; }
  [[ "$(jq -r .cms_commit <<<"$c")" =~ ^[0-9a-f]{40}$ ]] || { echo "card: no cms commit" >&2; return 1; }
}

step_card() {
  local issues found
  issues="$(lane_curl GET "/repos/$CMS_REPO/issues?labels=release-card&state=open&per_page=100" "$TOK_CMS")" \
    || lane_die "could not list the release cards in $CMS_REPO"
  found="$(find_card "$issues")"
  [ -n "$found" ] || lane_die "no open release card in $CMS_REPO for $GITHUB_REF_NAME"
  CARD="$(jq -c .card <<<"$found")"; CARD_NO="$(jq -r .number <<<"$found")"; CARD_BODY="$(jq -r .body <<<"$found")"
  check_card "$CARD" || lane_die "release card #$CARD_NO does not match this run"
  TARGET="$(jq -r .target <<<"$CARD")"
  lane_say "card #$CARD_NO: $TARGET, cms ${CARD:+$(jq -r '.cms_commit[0:7]' <<<"$CARD")}, $(jq -r '.website.files | length' <<<"$CARD") website file(s)"
}

# --- tag math ----------------------------------------------------------------------------------

cms_tag_name() {   # <target> <tag> <candidate sha>
  if [ "$1" = atelier-cms ]; then printf '%s\n' "$2"; else printf 'rehearsal/%s-%s\n' "$2" "${3:0:7}"; fi
}
# The website ref a release may write: main for atelier-cms, rehearsal/X.Y.Z otherwise.
website_dest_ref() {   # <target> <X.Y.Z>
  if [ "$1" = atelier-cms ]; then echo refs/heads/main; else printf 'refs/heads/rehearsal/%s\n' "$2"; fi
}

# --- registry + signing ------------------------------------------------------------------------

step_preflight() {
  local main_sha head rc=0
  [ -z "$(lane_git "$TOK_PUB" -C "$ROOT" ls-remote --tags origin "refs/tags/$TAG")" ] || lane_die "$REPO already has tag $TAG"
  # What was approved is this run's commit: the candidate branch must still name it (0549). A
  # branch moved or replaced after its builds is refused before anything is tagged or signed.
  head="$(lane_git "$TOK_PUB" -C "$ROOT" ls-remote origin "refs/heads/$GITHUB_REF_NAME" | cut -f1)"
  [ "$head" = "$GITHUB_SHA" ] \
    || lane_die "$GITHUB_REF_NAME is at ${head:-nothing}, not this run's ${GITHUB_SHA:0:7}: the approved commit is not the branch's — nothing is published"
  lane_git "$TOK_PUB" -C "$ROOT" fetch -q origin "+refs/heads/main:refs/remotes/origin/main" || lane_die "could not fetch $REPO main"
  main_sha="$(git -C "$ROOT" rev-parse refs/remotes/origin/main)"
  git -C "$ROOT" merge-base --is-ancestor "$main_sha" "$GITHUB_SHA" \
    || lane_die "main (${main_sha:0:7}) is not an ancestor of the candidate — main moved since prepare; prepare again"
  lane_curl GET "/repos/$REPO/releases/tags/$TAG" "$TOK_PUB" >/dev/null || rc=$?
  [ "$rc" -eq 44 ] || lane_die "a GitHub release $TAG exists already (or the lookup failed, rc $rc)"
}

install_cosign() {
  local t; t="$(mktemp)"
  curl -fsSL -o "$t" "https://github.com/sigstore/cosign/releases/download/${COSIGN_VERSION}/cosign-linux-amd64"
  echo "${COSIGN_SHA256}  $t" | sha256sum -c - >/dev/null || { rm -f "$t"; lane_die "cosign download does not match its pinned SHA-256"; }
  sudo install -m 0755 "$t" "$COSIGN"; rm -f "$t"
  "$COSIGN" version >/dev/null
}
# The key must be the one behind this repo's cosign.pub BEFORE any tag moves: a wrong key would
# otherwise leave :vX.Y.Z and :latest moved with no valid signature (atelier-cms 0.33.0, 2026-12-03:
# the sandbox key, then the retired July key, were in the secret).
cosign_pubkey() { "$COSIGN" public-key --key env://COSIGN_PRIVATE_KEY </dev/null; }
step_cosign() {
  install_cosign
  [ -n "${COSIGN_PRIVATE_KEY:-}" ] || lane_die "COSIGN_PRIVATE_KEY is not set"
  [ -f "$ROOT/cosign.pub" ] || lane_die "no cosign.pub in the candidate"
  local pub
  pub="$(cosign_pubkey 2>/dev/null)" || lane_die "COSIGN_PRIVATE_KEY does not open with COSIGN_PASSWORD: nothing tagged, nothing signed"
  [ "$(tr -d '[:space:]' <<<"$pub")" = "$(tr -d '[:space:]' <"$ROOT/cosign.pub")" ] \
    || lane_die "COSIGN_PRIVATE_KEY is not the key of this repo's cosign.pub (another repo's or a retired key?): nothing tagged, nothing signed"
  lane_say "signing key matches cosign.pub"
}

manifest_digest() { docker buildx imagetools inspect "$1" --format '{{.Manifest.Digest}}'; }
# platform_manifest <ref> <arch> → the linux/<arch> image manifest digest inside an index.
platform_manifest() {
  docker buildx imagetools inspect "$1" --raw \
    | jq -r --arg a "$2" '[.manifests[]? | select(.platform.os == "linux" and .platform.architecture == $a)][0].digest // empty'
}

step_manifest() {
  docker buildx imagetools create -t "$IMAGE:$TAG" -t "$IMAGE:latest" "$IMAGE@$D_amd64" "$IMAGE@$D_arm64"
  MANIFEST_DIGEST="$(manifest_digest "$IMAGE:$TAG")"
  [[ "$MANIFEST_DIGEST" =~ ^sha256:[0-9a-f]{64}$ ]] || lane_die "no manifest digest for $IMAGE:$TAG"
  lane_say "$IMAGE:$TAG = :latest = $MANIFEST_DIGEST"
}

cosign_sign()   { "$COSIGN" sign --yes --key env://COSIGN_PRIVATE_KEY "$1"; }
cosign_verify() { "$COSIGN" verify --key "$ROOT/cosign.pub" "$1" >/dev/null; }
step_sign() {
  [ -n "${COSIGN_PRIVATE_KEY:-}" ] || lane_die "COSIGN_PRIVATE_KEY is not set"
  [ -f "$ROOT/cosign.pub" ] || lane_die "no cosign.pub in the candidate"
  cosign_sign "$IMAGE@$MANIFEST_DIGEST"
  cosign_verify "$IMAGE@$MANIFEST_DIGEST" || lane_die "the signature does not verify with this repo's cosign.pub"
}

make_sboms() {   # <dir>
  SBOM_REPO="$REPO" bash "$ROOT/docker/sbom-appliance" "$VERSION" --src "$ROOT" --out "$1" >&2
}
step_sbom() {
  local f
  make_sboms "$WORK/sbom" || lane_die "SBOM generation failed"
  for f in $SBOM_FILES; do
    jq -e '.bomFormat == "CycloneDX"' "$WORK/sbom/$f.cdx.json" >/dev/null 2>&1 || lane_die "SBOM $f.cdx.json missing or not CycloneDX"
  done
}

# --- git + release -----------------------------------------------------------------------------

push_release_refs() {   # annotated tag + main fast-forward, all or nothing
  local title; title="$(jq -r .title <<<"$CARD")"
  GIT_COMMITTER_NAME="$GIT_NAME" GIT_COMMITTER_EMAIL="$GIT_EMAIL" \
    git -C "$ROOT" -c tag.gpgsign=false tag -a "$TAG" -m "Atelier $VERSION — $title" "$GITHUB_SHA"
  lane_git "$TOK_PUB" -C "$ROOT" push -q --atomic origin "refs/tags/$TAG" "$GITHUB_SHA:refs/heads/main"
}
step_git() { push_release_refs || lane_die "pushing $TAG + main to $REPO failed (atomic: neither moved)"; }

release_notes() {   # <file>
  changelog_section "$ROOT/CHANGELOG.md" "$VERSION" >"$1"
  # shellcheck disable=SC2016  # literal backticks: Markdown code span
  printf '\n---\nContainer image: `%s:%s` · [Install](https://aincient-labs.com/docs/install) · [Full changelog](https://github.com/%s/blob/main/CHANGELOG.md)\n' \
    "$IMAGE" "$TAG" "$REPO" >>"$1"
}
gh_release_create() {   # <notes file>
  GH_TOKEN="$TOK_PUB" gh release create "$TAG" -R "$REPO" --verify-tag --title "$TAG" --notes-file "$1" --latest \
    "$WORK"/sbom/*.cdx.json >/dev/null
}
step_release() {
  release_notes "$WORK/notes.md"
  [ -s "$WORK/notes.md" ] || lane_die "empty release notes"
  gh_release_create "$WORK/notes.md" || lane_die "creating the GitHub release $TAG failed (tag and image are live)"
  RELEASE_URL="https://github.com/$REPO/releases/tag/$TAG"
}

# --- verify ------------------------------------------------------------------------------------

remote_ref() { lane_git "$TOK_PUB" -C "$ROOT" ls-remote origin "$1" | awk '{print $1}' | head -1; }
image_labels() {   # <ref> → linux/amd64 config labels JSON
  docker buildx imagetools inspect "$1" --format '{{json .Image}}' \
    | jq -c 'if has("config") then .config.Labels else (.["linux/amd64"] // ([.[]? | objects | select(has("config"))][0])).config.Labels end // {}'
}

step_verify() {
  local a d want got rel latest names att lbl
  VERIFY_FAILS=0
  { echo; echo "**Verify $TAG**"; } >>"$REPORT"
  got="$(remote_ref "refs/tags/$TAG^{}")"
  [ "$got" = "$GITHUB_SHA" ] && ok "tag $TAG → ${GITHUB_SHA:0:7}" || bad "tag $TAG → '${got:-none}', expected ${GITHUB_SHA:0:7}"
  got="$(remote_ref refs/heads/main)"
  [ "$got" = "$GITHUB_SHA" ] && ok "main = ${GITHUB_SHA:0:7}" || bad "main is '${got:0:7}', expected ${GITHUB_SHA:0:7}"
  for a in "$TAG" latest; do
    d="$(manifest_digest "$IMAGE:$a" || true)"
    [ "$d" = "$MANIFEST_DIGEST" ] && ok ":$a = $MANIFEST_DIGEST" || bad ":$a is '${d:-missing}', expected $MANIFEST_DIGEST"
  done
  for a in amd64 arm64; do   # E-01: the shipped per-arch image is the one the smoke test ran on
    d="D_$a"; want="$(platform_manifest "$IMAGE@${!d}" "$a" || true)"; got="$(platform_manifest "$IMAGE:$TAG" "$a" || true)"
    [ -n "$want" ] && [ "$want" = "$got" ] && ok "linux/$a in $TAG = the smoke-tested $want" \
      || bad "linux/$a in $TAG is '${got:-none}', smoke-tested '${want:-none}'"
  done
  lbl="$(image_labels "$IMAGE:$TAG" || echo '{}')"
  got="$(jq -r '."org.opencontainers.image.version" // empty' <<<"$lbl")"
  [ "$got" = "$TAG" ] && ok "version label $got" || bad "version label '${got:-none}', expected $TAG"
  got="$(jq -r '."org.opencontainers.image.revision" // empty' <<<"$lbl")"
  [ "$got" = "$GITHUB_SHA" ] && ok "revision label = ${GITHUB_SHA:0:7}" || bad "revision label '${got:-none}'"
  cosign_verify "$IMAGE@$MANIFEST_DIGEST" && ok "cosign verify with cosign.pub" || bad "cosign verify failed"
  att="$(docker buildx imagetools inspect "$IMAGE:$TAG" --raw \
    | jq '[.manifests[]? | select(.annotations["vnd.docker.reference.type"] == "attestation-manifest")] | length' || echo 0)"
  [ "${att:-0}" -ge 2 ] && ok "$att attestation manifests (SBOM + provenance per arch)" || bad "attestation manifests: ${att:-0}"
  if rel="$(lane_curl GET "/repos/$REPO/releases/tags/$TAG" "$TOK_PUB")"; then
    [ "$(jq -r .draft <<<"$rel")" = false ] && ok "release $TAG published: $(jq -r .html_url <<<"$rel")" || bad "release $TAG is a draft"
    names="$(jq -r '[.assets[].name | select(endswith(".cdx.json"))] | sort | join(" ")' <<<"$rel")"
    [ "$names" = "appliance.cdx.json atelier-cms.cdx.json db.cdx.json edge.cdx.json updater.cdx.json" ] \
      && ok "SBOM assets: $names" || bad "SBOM assets: '${names:-none}'"
  else bad "no GitHub release $TAG"; fi
  latest="$(lane_curl GET "/repos/$REPO/releases/latest" "$TOK_PUB" | jq -r .tag_name || true)"
  [ "$latest" = "$TAG" ] && ok "marked Latest" || bad "Latest is '${latest:-none}'"
  [ "$VERIFY_FAILS" -eq 0 ] || lane_die "verify: $VERIFY_FAILS check(s) failed"
}

# --- cms + website -----------------------------------------------------------------------------

# ensure_ref <token> <repo> <ref without refs/> <sha> → created | exists | conflict
ensure_ref() {
  local out rc=0 have
  out="$(lane_curl GET "/repos/$2/git/ref/$3" "$1")" || rc=$?
  if [ "$rc" -eq 44 ]; then
    # Explicit: callers run this under `||` / `if`, where set -e does not stop a failed POST.
    lane_curl POST "/repos/$2/git/refs" "$1" "$(jq -cn --arg r "refs/$3" --arg s "$4" '{ref: $r, sha: $s}')" >/dev/null || return 1
    echo created; return 0
  fi
  [ "$rc" -eq 0 ] || return 1
  have="$(jq -r '.object.sha' <<<"$out")"
  if [ "$have" = "$4" ]; then echo exists; else echo conflict; fi
}

step_cms_tag() {
  local sha r
  sha="$(jq -r .cms_commit <<<"$CARD")"
  CMS_TAG="$(cms_tag_name "$TARGET" "$TAG" "$GITHUB_SHA")"
  r="$(ensure_ref "$TOK_CMS" "$CMS_REPO" "tags/$CMS_TAG" "$sha")" || lane_die "could not tag $CMS_REPO $CMS_TAG"
  [ "$r" != conflict ] || lane_die "$CMS_REPO tag $CMS_TAG exists on another commit"
  lane_say "cms tag $CMS_TAG → ${sha:0:7} ($r)"
}

# ledger_append <token> → appended | present. The deploy ledger on cms main gets one line per
# release: deployed_at<TAB>cms commit<TAB>title. Through the contents API, pinned to the file's
# blob sha, so a concurrent edit makes the PUT fail (409) instead of losing a line; one retry.
ledger_append() {
  local tok="$1" path=release/atelier-deploys.tsv cms_sha title now try cur blob text body
  cms_sha="$(jq -r .cms_commit <<<"$CARD")"; title="$(jq -r .title <<<"$CARD")"
  now="${LANE_NOW:-$(date -u +%Y-%m-%dT%H:%MZ)}"
  for try in 1 2; do
    cur="$(lane_curl GET "/repos/$CMS_REPO/contents/$path?ref=main" "$tok")" || return 1
    blob="$(jq -r .sha <<<"$cur")"
    text="$(jq -r .content <<<"$cur" | tr -d '\n' | openssl base64 -d -A)"
    if printf '%s\n' "$text" | cut -f2 | grep -qx "$cms_sha"; then echo present; return 0; fi
    body="$(jq -cn --arg m "Release ledger: $TAG" --arg s "$blob" \
      --arg c "$(printf '%s\n%s\t%s\t%s\n' "${text%$'\n'}" "$now" "$cms_sha" "$title" | openssl base64 -A)" \
      --arg n "$GIT_NAME" --arg e "$GIT_EMAIL" \
      '{message: $m, sha: $s, content: $c, branch: "main", committer: {name: $n, email: $e}}')"
    if lane_curl PUT "/repos/$CMS_REPO/contents/$path" "$tok" "$body" >/dev/null; then echo appended; return 0; fi
    [ "$try" -eq 1 ] && sleep 2
  done
  return 1
}

step_ledger() {
  local r
  if [ "$TARGET" != atelier-cms ]; then LEDGER_NOTE="ledger not written (rehearsal)"; return 0; fi
  r="$(ledger_append "$TOK_CMS")" || lane_die "could not append to $CMS_REPO release/atelier-deploys.tsv"
  LEDGER_NOTE="ledger line $r"
}

# carryback_pr <token> <branch> → the PR url, opening it when none is open (m4-6). A patch released
# from security/X.Y or embargo/X.Y goes back to cms main through a PR the owner merges (m4-8); prepare.sh refuses
# a release from main while a published patch tag is not on it.
carryback_pr() {
  local tok="$1" b="$2" owner open
  owner="${CMS_REPO%%/*}"
  open="$(lane_curl GET "/repos/$CMS_REPO/pulls?state=open&base=main&head=$owner:$b" "$tok")" || return 1
  if [ "$(jq 'length' <<<"$open")" -gt 0 ]; then jq -r '.[0].html_url' <<<"$open"; return 0; fi
  lane_curl POST "/repos/$CMS_REPO/pulls" "$tok" "$(jq -cn --arg b "$b" --arg t "$TAG" --arg title "$(jq -r .title <<<"$CARD")" '
    {head: $b, base: "main", title: "Carry \($t) back to main (\($b))",
     body: "\($t) (\($title)) was released from `\($b)`. Merge this so main has the fix: a release from main is refused until every published patch is on it (plan m4-6)."}')" \
    | jq -r .html_url
}

step_carryback() {
  local ref url
  ref="$(jq -r '.cms_ref // ""' <<<"$CARD")"
  case "$ref" in
    security/[0-9]*.[0-9]* | embargo/[0-9]*.[0-9]* | rehearsal/security/[0-9]*.[0-9]* | rehearsal/embargo/[0-9]*.[0-9]*) ;;
    *) CARRY_NOTE="from ${ref:-main}, nothing to carry back"; return 0 ;;
  esac
  if [ "$TARGET" != atelier-cms ]; then CARRY_NOTE="carry-back PR for $ref not opened (rehearsal)"; return 0; fi
  url="$(carryback_pr "$TOK_CMS" "$ref")" || lane_die "could not open the carry-back PR $ref → main in $CMS_REPO"
  CARRY_NOTE="carry-back PR $url"
}

# website_commit <token> <work dir> <source ref> <files…> → the commit sha, or "" when
# the files already match. Only the listed paths change: anything else staged is a failure.
website_commit() {
  local tok="$1" dir="$2" src="$3"; shift 3
  local f extra
  lane_git "$tok" clone -q --depth 1 --branch main "$(lane_repo_url "$WEBSITE_REPO")" "$dir"
  lane_git "$tok" -C "$dir" fetch -q --depth 1 origin "$src"
  for f in "$@"; do
    if git -C "$dir" cat-file -e "FETCH_HEAD:$f" 2>/dev/null; then git -C "$dir" checkout -q FETCH_HEAD -- "$f"
    else git -C "$dir" rm -q --ignore-unmatch -- "$f"; fi
  done
  extra="$(git -C "$dir" diff --cached --name-only | grep -vxF -f <(printf '%s\n' "$@") || true)"
  [ -z "$extra" ] || { echo "website: staged paths outside the card's list: $extra" >&2; return 1; }
  if git -C "$dir" diff --cached --quiet; then echo ""; return 0; fi
  GIT_AUTHOR_NAME="$GIT_NAME" GIT_AUTHOR_EMAIL="$GIT_EMAIL" GIT_COMMITTER_NAME="$GIT_NAME" GIT_COMMITTER_EMAIL="$GIT_EMAIL" \
    git -C "$dir" -c commit.gpgsign=false commit -q -m "Atelier $VERSION: advisory and docs"
  git -C "$dir" rev-parse HEAD
}

website_push() {   # <token> <dir> <dest ref>
  if [ "$TARGET" != atelier-cms ] && [ "$3" = refs/heads/main ]; then
    echo "website: a $TARGET release never writes website main" >&2; return 1
  fi
  lane_git "$1" -C "$2" push -q origin "HEAD:$3"
}

step_website() {
  local n src dest sha
  local -a files=()
  n="$(jq '.website.files | length' <<<"$CARD")"
  if [ "$n" -eq 0 ]; then WEB_NOTE="no website files on the card"; return 0; fi
  src="$(jq -r '.website.source // empty' <<<"$CARD")"
  [ -n "$src" ] || lane_die "the card lists website files but no source ref"
  while IFS= read -r f; do files+=("$f"); done < <(jq -r '.website.files[]' <<<"$CARD")
  dest="$(website_dest_ref "$TARGET" "$VERSION")"
  TOK_WEB="$(app_token "$RELEASE_APP_ID" "$RELEASE_APP_KEY" "$WEBSITE_REPO")" || lane_die "no release App token for $WEBSITE_REPO"
  lane_mask "$TOK_WEB"
  sha="$(website_commit "$TOK_WEB" "$WORK/website" "$src" "${files[@]}")" || lane_die "website commit failed"
  if [ -z "$sha" ]; then WEB_NOTE="website ${dest#refs/heads/} already has the $n listed file(s)"; return 0; fi
  website_push "$TOK_WEB" "$WORK/website" "$dest" || lane_die "website push to ${dest#refs/heads/} failed"
  WEB_NOTE="website ${dest#refs/heads/} ← ${sha:0:7} ($n file(s): ${files[*]})"
}

# --- card report -------------------------------------------------------------------------------

run_url() { printf '%s/%s/actions/runs/%s\n' "${GITHUB_SERVER_URL:-https://github.com}" "$REPO" "${GITHUB_RUN_ID:-?}"; }

results_md() {
  echo "**Released $TAG** to \`$REPO\` · [run]($(run_url)) · ${RELEASE_URL:-no release}"
  if [ -n "${LANE_AUTO_NOTE:-}" ]; then echo; echo "$LANE_AUTO_NOTE"; fi
  echo
  echo "- image \`$IMAGE:$TAG\` = \`:latest\` = \`$MANIFEST_DIGEST\`"
  echo "- smoked + shipped: amd64 \`$D_amd64\`, arm64 \`$D_arm64\`"
  echo "- cms tag \`$CMS_TAG\` · $CARRY_NOTE · $LEDGER_NOTE"
  echo "- $WEB_NOTE"
  echo
  cat "$REPORT"
  echo
  echo "<details><summary>Gate verdict</summary>"
  echo
  cat "$GATE"
  echo
  echo "</details>"
}

step_report() {
  local md body
  md="$(results_md)"
  body="$(R="$md" awk '
    /<!-- lane:results -->/ {print; print ENVIRON["R"]; skip=1; next}
    /<!-- \/lane:results -->/ {skip=0}
    !skip {print}' <<<"$CARD_BODY")"
  # Released = done: the card closes with its results (report is the last step). Cards stayed open
  # from 0.36.1 on, when nothing but a session closed them by hand (0565).
  lane_curl PATCH "/repos/$CMS_REPO/issues/$CARD_NO" "$TOK_CMS" "$(jq -cn --arg b "$body" '{body: $b, state: "closed", state_reason: "completed"}')" >/dev/null \
    || lane_die "could not update card #$CARD_NO"
  lane_curl POST "/repos/$CMS_REPO/issues/$CARD_NO/comments" "$TOK_CMS" "$(jq -cn --arg b "$md" '{body: $b}')" >/dev/null \
    || lane_die "could not comment on card #$CARD_NO"
  if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then printf '%s\n' "$md" >>"$GITHUB_STEP_SUMMARY"; fi
}

# --- run ---------------------------------------------------------------------------------------

on_exit() {
  local rc=$?
  if [ "$DONE" -ne 1 ]; then
    echo "::error::publish stopped at step '$STEP' (exit $rc); nothing after it ran" >&2
    if [ -n "$TOK_CMS" ] && [ -n "$CARD_NO" ]; then
      lane_curl POST "/repos/$CMS_REPO/issues/$CARD_NO/comments" "$TOK_CMS" \
        "$(jq -cn --arg b "**Publish stopped** at step \`$STEP\` for $TAG ([run]($(run_url))). Nothing after it ran." '{body: $b}')" \
        >/dev/null 2>&1 || true
    fi
    [ "$rc" -ne 0 ] || rc=1
  fi
  [ -z "$WORK" ] || rm -rf "$WORK"
  exit "$rc"
}

STEPS="inputs version tokens card preflight cosign manifest sign sbom git release verify cms_tag carryback ledger website report"

main() {
  # lane-auto.yml (the 24 h fallback, 0546) publishes a candidate from a run on main: it names the
  # candidate here; GITHUB_SHA / GITHUB_REF_NAME of that run are main's.
  if [ -n "${LANE_SHA:-}" ]; then
    GITHUB_SHA="$LANE_SHA"; GITHUB_REF_NAME="${LANE_REF_NAME:?LANE_SHA needs LANE_REF_NAME}"
  fi
  : "${GITHUB_REPOSITORY:?}" "${GITHUB_SHA:?}" "${GITHUB_REF_NAME:?}"
  REPO="$GITHUB_REPOSITORY"
  IMAGE="ghcr.io/$(tr '[:upper:]' '[:lower:]' <<<"$REPO")"
  WORK="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/lane-publish.XXXXXX")"
  REPORT="$WORK/report.md"; : >"$REPORT"
  trap on_exit EXIT
  local s
  for s in $STEPS; do
    STEP="$s"; lane_say "step $s"
    "step_$s"
  done
  DONE=1
  lane_say "released $TAG: $IMAGE@$MANIFEST_DIGEST"
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then main "$@"; fi
