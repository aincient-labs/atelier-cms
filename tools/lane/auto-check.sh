#!/usr/bin/env bash
# tools/lane/auto-check.sh — may the 24 h fallback release this candidate without a person?
# (decisions 0545 D-01, 0546; plan m3-3)
#
#   tools/lane/auto-check.sh --candidate SHA [--base REF] [--now EPOCH]
#
# Run by lane-auto.yml from main's checkout — never the candidate's code — in a job without
# secrets. The candidate commit must be fetched. Prints one JSON verdict on stdout:
#   {verdict: "release"|"wait"|"refuse", version, base_tag, reasons: [...], packages: [...],
#    wait_until}
# and exits 0 (release), 4 (wait: an upstream version is not old enough yet) or 1 (refuse: a
# person must approve). 2 on a usage error. What it checks:
#   1. base = a vX.Y.Z tag (default: main); the candidate's CHANGELOG.md tops with X.Y.(Z+1)
#   2. the candidate changes only composer.json, composer.lock and CHANGELOG.md, and the new
#      changelog entry has no section but "### Security"
#   3. every package that moved is fixed by an official advisory (composer audit: an advisory on
#      the base lock that the candidate lock no longer has), or required by such a package
#   4. every moved package's lock entry matches its registry (Packagist, or packages.drupal.org
#      for drupal/*): same version, same dist and source reference
#   5. minimum upstream age, from the registry's release time: none for coordinated security
#      teams (drupal/*, symfony/*), 24 h for everything else (e.g. npm-style self-releases)
# The gate and build results and the 24 h without an approval are checked by lane-auto.yml.
# Offline/tests: AUTOCHECK_FIXTURES=DIR answers composer audit (audit-base.json,
# audit-candidate.json) and the registries (meta/<vendor>/<name>.json, p2 format).
set -euo pipefail

LANE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$LANE/../.." && pwd)"
# shellcheck source=SCRIPTDIR/lib.sh
. "$LANE/lib.sh"

usage() { sed -n '2,27p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
say() { printf 'auto-check: %s\n' "$*" >&2; }

CAND="" BASE="main" NOW=""
while [ $# -gt 0 ]; do
  case "$1" in
    --candidate) CAND="$2"; shift 2 ;;
    --base) BASE="$2"; shift 2 ;;
    --now) NOW="$2"; shift 2 ;;
    -h | --help) usage ;;
    *) say "unknown argument $1"; usage ;;
  esac
done
[ -n "$CAND" ] || usage
NOW="${NOW:-$(date +%s)}"
MIN_AGE=$((24 * 3600))
NO_WAIT='^(drupal|symfony)/'
FIX="${AUTOCHECK_FIXTURES:-}"
UA="Mozilla/5.0 (compatible; atelier-lane-auto)"

W="$(mktemp -d)"; trap 'rm -rf "$W"' EXIT
REASONS=() VERSION="" BASE_TAG="" WAIT_UNTIL=0
refuse() { REASONS+=("$*"); }

out() {   # <verdict> → the JSON verdict, exit code by verdict
  local pk='[]'; [ -s "$W/moved.json" ] && pk="$(cat "$W/moved.json")"
  jq -n --arg v "$1" --arg ver "$VERSION" --arg base "$BASE_TAG" --argjson pk "$pk" --argjson wu "$WAIT_UNTIL" \
    '{verdict: $v, version: $ver, base_tag: $base, reasons: $ARGS.positional, packages: $pk,
      wait_until: (if $wu > 0 then ($wu | todate) else null end)}' --args ${REASONS[@]+"${REASONS[@]}"}
  case "$1" in release) exit 0 ;; wait) exit 4 ;; *) exit 1 ;; esac
}

git -C "$ROOT" rev-parse -q --verify "$CAND^{commit}" >/dev/null || { say "candidate $CAND not fetched"; exit 2; }

# --- 1. versions -----------------------------------------------------------------------------------
BASE_TAG="$(git -C "$ROOT" describe --tags --exact-match --match 'v[0-9]*' "$BASE" 2>/dev/null || true)"
git -C "$ROOT" show "$CAND:CHANGELOG.md" >"$W/CHANGELOG.md"
VERSION="$(changelog_top_version "$W/CHANGELOG.md" 2>/dev/null || true)"
if [[ ! "$BASE_TAG" =~ ^v([0-9]+)\.([0-9]+)\.([0-9]+)$ ]]; then
  refuse "base $BASE is not a release tag vX.Y.Z"; out refuse
fi
want="${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.$((BASH_REMATCH[3] + 1))"
[ "$VERSION" = "$want" ] || { refuse "candidate version '${VERSION:-none}' is not the patch $want of $BASE_TAG"; out refuse; }
git -C "$ROOT" merge-base --is-ancestor "$BASE" "$CAND" || { refuse "candidate is not on top of $BASE_TAG"; out refuse; }

# --- 2. what changed ---------------------------------------------------------------------------------
others="$(git -C "$ROOT" diff --name-only "$BASE" "$CAND" | grep -vxE 'composer\.json|composer\.lock|CHANGELOG\.md' || true)"
[ -z "$others" ] || refuse "changes outside composer.json, composer.lock, CHANGELOG.md: $(paste -sd ' ' <<<"$others")"
sections="$(changelog_section "$W/CHANGELOG.md" "$VERSION" | sed -n 's/^### *//p' | sort -u | paste -sd ',' -)"
[ "$sections" = "Security" ] || refuse "the $VERSION changelog entry has sections '${sections:-none}', not only Security"
[ ${#REASONS[@]} -eq 0 ] || out refuse

# --- 3. advisories ---------------------------------------------------------------------------------
for side in base candidate; do
  ref="$BASE"; [ "$side" = candidate ] && ref="$CAND"
  mkdir -p "$W/$side"
  git -C "$ROOT" show "$ref:composer.json" >"$W/$side/composer.json"
  git -C "$ROOT" show "$ref:composer.lock" >"$W/$side/composer.lock"
  if [ -n "$FIX" ]; then cp "$FIX/audit-$side.json" "$W/audit-$side.json"
  else
    (cd "$W/$side" && composer audit --locked --no-dev --format=json --no-interaction 2>/dev/null) >"$W/audit-$side.json" || true
  fi
  jq -e '.advisories | type == "object" or type == "array"' "$W/audit-$side.json" >/dev/null \
    || { refuse "composer audit on the $side lock gave no advisory list"; out refuse; }
done
jq -rn --slurpfile a "$W/base/composer.lock" --slurpfile b "$W/candidate/composer.lock" '
  def m($l): [($l.packages // [])[]] | map({(.name): .version}) | add // {};
  (m($a[0])) as $o | (m($b[0])) as $n
  | ([$o, $n] | map(keys[]) | unique[]) as $k
  | select($o[$k] != $n[$k]) | [$k, ($o[$k] // "-"), ($n[$k] // "-")] | @tsv' >"$W/moved.tsv"
[ -s "$W/moved.tsv" ] || { refuse "composer.lock moves no package: nothing for an upstream-only patch"; out refuse; }
dev_moved="$(jq -rn --slurpfile a "$W/base/composer.lock" --slurpfile b "$W/candidate/composer.lock" \
  '[$a[0]["packages-dev"] // [] | .[] | "\(.name)@\(.version)"] - [$b[0]["packages-dev"] // [] | .[] | "\(.name)@\(.version)"] | length')"
# The fixed packages: an advisory id on the base lock that is gone from the candidate lock.
jq -rn --slurpfile o "$W/audit-base.json" --slurpfile n "$W/audit-candidate.json" '
  def ids($x): ($x.advisories // {}) | if type == "array" then {} else . end
    | with_entries(.value |= ([(if type == "object" then [.[]] else . end)[] | .advisoryId] ));
  (ids($o[0])) as $a | (ids($n[0])) as $b
  | $a | to_entries[] | select((.value - ($b[.key] // [])) | length > 0) | .key' | sort -u >"$W/fixed.txt"
[ -s "$W/fixed.txt" ] || refuse "no advisory on $BASE_TAG's lock is fixed by the candidate"
# Allowed to move: the fixed packages and what they require (drupal/core: its drupal/core-* too).
jq -rn --slurpfile l "$W/candidate/composer.lock" --args '
  ([($l[0].packages // [])[]] | map({(.name): ((.require // {}) | keys)}) | add // {}) as $req
  | ([$ARGS.positional[] | ascii_downcase]
     + (if any($ARGS.positional[]; ascii_downcase == "drupal/core") then ($req | keys | map(select(startswith("drupal/core-")))) else [] end)) as $seed
  | def cl: . as $s | ($s + ($s | map($req[.] // [] | .[])) | unique) as $n | if $n == $s then $s else ($n | cl) end;
  ($seed | unique | cl)[]' $(cat "$W/fixed.txt") >"$W/allowed.txt"
while IFS=$'\t' read -r name old new; do
  grep -qxF "$name" "$W/fixed.txt" && continue
  grep -qxF "$name" "$W/allowed.txt" || refuse "$name $old → $new: no advisory fixes it and no fixed package requires it"
done <"$W/moved.tsv"
[ "$dev_moved" = 0 ] || refuse "dev packages moved"
[ ${#REASONS[@]} -eq 0 ] || out refuse

# --- 4 + 5. registry: hashes and age -----------------------------------------------------------------
meta() {   # <name> → the registry's p2 metadata, expanded (composer/metadata-minifier)
  local n="$1" f="$W/meta-${1//\//__}.json"
  if [ -n "$FIX" ]; then cp "$FIX/meta/$n.json" "$f" 2>/dev/null || return 1
  else
    curl -fsSL -A "$UA" "https://repo.packagist.org/p2/$n.json" -o "$f" 2>/dev/null \
      || { [[ "$n" == drupal/* ]] && curl -fsSL -A "$UA" "https://packages.drupal.org/files/packages/8/p2/$n.json" -o "$f" 2>/dev/null; } \
      || return 1
  fi
  jq --arg n "$n" '.packages[$n] // [] | reduce .[] as $v ({out: [], prev: {}};
      (.prev + $v | with_entries(select(.value != "__unset"))) as $e | {out: (.out + [$e]), prev: $e}) | .out' "$f"
}
moved_json=()
while IFS=$'\t' read -r name old new; do
  [ "$new" != "-" ] || { moved_json+=("$(jq -cn --arg n "$name" --arg o "$old" '{name: $n, from: $o, to: null}')"); continue; }
  lockent="$(jq -c --arg n "$name" '.packages[] | select(.name == $n)' "$W/candidate/composer.lock")"
  if ! m="$(meta "$name")"; then refuse "$name: no registry metadata"; continue; fi
  ent="$(jq -c --arg v "$new" '[.[] | select(.version == $v)] | first // empty' <<<"$m")"
  [ -n "$ent" ] || { refuse "$name $new is not in its registry"; continue; }
  for k in dist.reference source.reference; do
    a="$(jq -r ".$k // empty" <<<"$lockent")"; b="$(jq -r ".$k // empty" <<<"$ent")"
    [ "$a" = "$b" ] || refuse "$name $new: lock $k '${a:-none}' is not the registry's '${b:-none}'"
  done
  t="$(jq -r '.time // empty' <<<"$ent")"
  age_ok=1 wait=0
  if [[ ! "$name" =~ $NO_WAIT ]]; then
    ts="$(jq -rn --arg t "$t" '$t | sub("\\+00:00$"; "Z") | sub("\\.[0-9]+"; "") | fromdateiso8601? // empty')"
    if [ -z "$ts" ]; then refuse "$name $new: the registry has no release time"; continue; fi
    if [ $((NOW - ts)) -lt "$MIN_AGE" ]; then age_ok=0; wait=$((ts + MIN_AGE)); fi
    [ "$wait" -le "$WAIT_UNTIL" ] || WAIT_UNTIL="$wait"
  fi
  moved_json+=("$(jq -cn --arg n "$name" --arg o "$old" --arg v "$new" --arg t "$t" --argjson ok "$age_ok" \
    --argjson fixed "$(grep -qxF "$name" "$W/fixed.txt" && echo true || echo false)" \
    --argjson nowait "$([[ "$name" =~ $NO_WAIT ]] && echo true || echo false)" \
    '{name: $n, from: $o, to: $v, released: $t, fixes_advisory: $fixed, coordinated_team: $nowait, old_enough: ($ok == 1)}')")
done <"$W/moved.tsv"
printf '%s\n' ${moved_json[@]+"${moved_json[@]}"} | jq -s . >"$W/moved.json"
[ ${#REASONS[@]} -eq 0 ] || out refuse
if [ "$WAIT_UNTIL" -gt 0 ]; then
  REASONS+=("an upstream version from outside the coordinated teams is younger than 24 h")
  out wait
fi
out release
