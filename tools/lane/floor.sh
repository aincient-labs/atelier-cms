#!/usr/bin/env bash
# SC2016: jq programs are single-quoted on purpose. SC2001: sed indents multi-line lists.
# shellcheck disable=SC2016,SC2001
# tools/lane/floor.sh — the upgrade-floor gate of the release lane (decisions 0544, 0545, 0566, 0578).
#
#   LANE_FLOOR_INVENTORY=FILE tools/lane/floor.sh [--json FILE]
#                       judge this checkout's HEAD. FILE lists, one per line, every extension
#                       (module, theme, profile) the candidate image carries — run.sh's floor job
#                       builds it from a --no-dev composer install. The previous release is the
#                       newest vX.Y.Z tag that is an ANCESTOR of HEAD^ (on security/X.Y that is the
#                       previous patch). No earlier tag = skipped, exit 0.
#   tools/lane/floor.sh --trees RELDIR PREV HEAD INVENTORY
#                       judge directory trees (tests): RELDIR/<vX.Y.Z>/ holds one tree per released
#                       version, PREV names the previous release among them, HEAD is the candidate.
#   tools/lane/floor.sh --self-test      prove every rule both ways on fixtures
#
# Each image declares in docker/upgrade-floor the oldest version it can migrate from; the Manager
# routes an older site through that release first (docker/README.md § The upgrade floor). So a site
# that reaches this candidate runs a released version F..PREV, where F is the floor. The gate fails
# unless every such site can upgrade:
#   1. The floor never goes down (lower than the previous release's floor). A lowered floor would
#      let a site skip a waypoint whose work this release already relies on.
#   2. Every extension listed in core.extension of any release F..PREV (and of the candidate) still
#      has code in the candidate. A site on such a release has it installed; converge's config
#      import uninstalls it, and uninstalling needs the code. Covers our modules, contrib packages,
#      a submodule a contrib bump dropped, a core module a core major dropped, and themes. An
#      extension that was never installed in a release from F on (Tome) may go freely.
#   3. Every hook_update_N / hook_post_update_NAME of our modules deleted since PREV is shipped by
#      the floor release itself: every site at F or later has run it (or was installed past it).
# It also fails when the floor is not one bare X.Y.Z or names a version that was never released
# (the Manager pulls that tag as the waypoint), and whenever it cannot read what it must judge:
# never a silent pass. Exit 0 = pass (or skipped), 1 = fail (the reason on stderr). --json FILE
# writes {prev, floor, prev_floor, releases, removed_updates, missing, skipped?, error?} for
# run.sh's result. Needs bash, git, jq, sort -V.
set -euo pipefail

ROOT="${LANE_FLOOR_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
JSON=""

# Record a field for --json (no-op without it): jfield <jq args...> '<filter>'
jfield() { [ -n "$JSON" ] || return 0; local t; t="$(mktemp)"; jq "$@" "$JSON" >"$t" && mv "$t" "$JSON"; }
die() { jfield --arg e "$*" '. + {error: $e}'; echo "floor: $*" >&2; exit 1; }

# ver_le A B: A <= B as versions (X.Y.Z). Plain awk arithmetic, no sort -V (busybox lacks parts of it).
ver_le() {
  awk -v a="$1" -v b="$2" 'BEGIN { n = split(a, x, "."); m = split(b, y, ".")
    if (n != 3 || m != 3) exit 2
    for (i = 1; i <= 3; i++) { if (x[i] + 0 < y[i] + 0) exit 0; if (x[i] + 0 > y[i] + 0) exit 1 }
    exit 0 }'
}

# Update functions of our modules in a tree, one per line, sorted.
updates() {   # $1 = tree root
  find "$1/web/modules/custom" "$1/web/modules/studio" \
    \( -name '*.install' -o -name '*.post_update.php' \) -not -path '*/tests/*' -type f -print0 2>/dev/null \
    | xargs -0 grep -hoE '^function [a-z0-9_]+_(update_[0-9]+|post_update_[a-z0-9_]+)\(' 2>/dev/null \
    | sed -E 's/^function ([a-z0-9_]+)\(/\1/' | sort -u || true
}

# Installed extensions in a tree's config/sync/core.extension.yml (modules, themes, the profile).
extensions() {   # $1 = tree root
  local f="$1/config/sync/core.extension.yml"
  awk '
    /^[A-Za-z_]+:/ { sec = $1; sub(/:.*/, "", sec)
      if (sec == "profile") { v = $0; sub(/^profile:[ \t]*/, "", v); gsub(/[\047" \t]/, "", v); if (v != "") print v }
      next }
    /^  [A-Za-z0-9_]+:/ && (sec == "module" || sec == "theme") { n = $1; sub(/:.*/, "", n); print n }
  ' "$f" | sort -u
}

floor_of() {   # $1 = tree root (the caller has checked the file exists: need_file)
  grep -vE '^\s*(#|$)' "$1/docker/upgrade-floor" | head -1 | tr -d '[:space:]'
}

# need_file PATH WHAT: fail in THIS shell (a die inside $(...) would only end the subshell).
need_file() { [ -f "$1" ] || die "cannot read $2"; }

# check RELDIR PREV HEAD INVENTORY: the three rules. RELDIR/<vX.Y.Z>/ = released trees (the
# directory names are the released versions), PREV one of them, HEAD the candidate tree.
check() {
  local rel="$1" prev="$2" head="$3" inv="$4" hf pf v r e last
  [ -d "$rel/$prev" ] || die "no tree for the previous release $prev"
  [ -s "$inv" ] || die "the extension inventory is empty or missing ($inv)"
  need_file "$head/docker/upgrade-floor" "docker/upgrade-floor of the candidate"
  need_file "$rel/$prev/docker/upgrade-floor" "docker/upgrade-floor of $prev"
  need_file "$head/config/sync/core.extension.yml" "config/sync/core.extension.yml of the candidate"
  hf="$(floor_of "$head")"; pf="$(floor_of "$rel/$prev")"
  jfield --arg p "$prev" --arg f "$hf" --arg pf "$pf" '. + {prev: $p, floor: $f, prev_floor: $pf}'
  [[ "$hf" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "docker/upgrade-floor must be one bare X.Y.Z, got '$hf'"
  [ -d "$rel/v$hf" ] \
    || die "the floor $hf was never released (no tag v$hf) — the Manager pulls that tag as the waypoint; name a released version"

  # 1. Never down.
  ver_le "$pf" "$hf" \
    || die "docker/upgrade-floor went down from $pf ($prev) to $hf: the floor never decreases — older sites would skip a waypoint that what $prev removed already relies on"

  # The releases a site reaching this candidate can be on: F..PREV.
  local releases=()
  while IFS= read -r v; do
    [ -n "$v" ] || continue
    ver_le "$hf" "${v#v}" && ver_le "${v#v}" "${prev#v}" && releases+=("$v")
  done < <(find "$rel" -mindepth 1 -maxdepth 1 -type d -name 'v*' -exec basename {} \; | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' \
             | sed 's/^v//' | sort -t. -k1,1n -k2,2n -k3,3n | sed 's/^/v/')
  # The previous release is always in range when the floor is not newer than it: guard against an
  # empty or short list (a listing failure must not shrink what rule 2 checks).
  if ver_le "$hf" "${prev#v}"; then
    printf '%s\n' "${releases[@]+"${releases[@]}"}" | grep -qx "$prev" || die "could not list the releases v$hf..$prev"
  fi
  jfield --argjson r "$(printf '%s\n' "${releases[@]}" | jq -R . | jq -sc .)" '. + {releases: $r}'
  for r in "${releases[@]}"; do need_file "$rel/$r/config/sync/core.extension.yml" "config/sync/core.extension.yml of $r"; done

  # 3. Deleted updates must ship in the floor release.
  local removed_updates bad_updates=()
  removed_updates="$(comm -23 <(updates "$rel/$prev") <(updates "$head"))"
  jfield --arg r "$removed_updates" '. + {removed_updates: ($r | split("\n") | map(select(. != "")))}'
  if [ -n "$removed_updates" ]; then
    local at_floor; at_floor="$(updates "$rel/v$hf")"
    while IFS= read -r e; do
      grep -qx "$e" <<<"$at_floor" || bad_updates+=("$e")
    done <<<"$removed_updates"
  fi

  # 2. Every extension installed in F..PREV or in the candidate has code in the candidate.
  # Built in THIS shell, release by release in version order (releases[] is sorted), the candidate
  # last: "extension<TAB>where" lines, so the last line per extension names the newest place that
  # installs it. Each core.extension must parse to something: an empty parse is a failure, never an
  # empty (passing) list.
  local have need="" one missing=() lines="" seen=""
  have="$(grep -vE '^\s*$' "$inv" | sort -u)"
  for r in "${releases[@]}" "this candidate"; do
    if [ "$r" = "this candidate" ]; then one="$(extensions "$head")"; else one="$(extensions "$rel/$r")"; fi
    [ -n "$one" ] || die "core.extension of $r lists no extension (unreadable or unparsable)"
    while IFS= read -r e; do need+="$e"$'\t'"$r"$'\n'; done <<<"$one"
  done
  local last_of
  last_of="$(printf '%s' "$need" | awk -F'\t' 'NF == 2 { if (!($1 in last)) order[++n] = $1; last[$1] = $2 }
                                              END { for (i = 1; i <= n; i++) print order[i] "\t" last[order[i]] }')"
  [ -n "$last_of" ] || die "no installed extension found to check (parse failure)"
  while IFS=$'\t' read -r e last; do
    grep -qx "$e" <<<"$have" && continue
    missing+=("$e")
    lines+="  - $e: installed in $last, no code in this candidate"$'\n'
  done <<<"$last_of"
  jfield --arg m "$(printf '%s\n' "${missing[@]+"${missing[@]}"}")" '. + {missing: ($m | split("\n") | map(select(. != "")))}'

  local why=""
  if [ ${#missing[@]} -gt 0 ]; then
    why="installed in a release a site may still run but gone from this candidate: ${missing[*]}"
    echo "floor: extensions a site on v$hf..$prev has installed, with no code in this candidate:" >&2
    printf '%s' "$lines" >&2
    cat >&2 <<EOF
Converge's config import uninstalls them on such a site, and uninstalling needs the code. Either
keep the code, or raise docker/upgrade-floor to a released version newer than the last release
listed above (one that already uninstalled it), so older sites pass through that release first.
EOF
  fi
  if [ ${#bad_updates[@]} -gt 0 ]; then
    why="${why:+$why; }deleted update(s) the floor release v$hf does not ship: ${bad_updates[*]}"
    echo "floor: update functions deleted since $prev that the floor release v$hf does not ship:" >&2
    printf '  - %s\n' "${bad_updates[@]}" >&2
    echo "A site older than the release that first shipped them has not run them. Raise docker/upgrade-floor to a released version that ships them." >&2
  fi
  [ -z "$why" ] || die "$why"

  echo "OK: floor $hf (was $pf at $prev); ${#releases[@]} release(s) v$hf..$prev and this candidate checked: every installed extension has code$( [ -n "$removed_updates" ] && printf '; %s deleted update(s), all shipped by v%s' "$(grep -c . <<<"$removed_updates")" "$hf")"
}

self_test() {
  local t; t="$(mktemp -d)"; trap 'rm -rf "$t"' RETURN
  # tree DIR FLOOR EXTENSIONS UPDATES: a minimal tree — floor file, core.extension (modules; "theme:x"
  # puts x under theme:), and foo.install holding the given update functions.
  tree() {
    local d="$1" e u; mkdir -p "$d/docker" "$d/config/sync" "$d/web/modules/custom/foo"
    echo "$2" >"$d/docker/upgrade-floor"
    { echo "module:"; for e in $3; do [[ "$e" == theme:* ]] || echo "  $e: 0"; done
      echo "theme:"; for e in $3; do [[ "$e" == theme:* ]] && echo "  ${e#theme:}: 0"; done
      echo "profile: minimal"; } >"$d/config/sync/core.extension.yml"
    echo 'name: Foo' >"$d/web/modules/custom/foo/foo.info.yml"
    { echo '<?php'; for u in $4; do echo "function $u() {}"; done; } >"$d/web/modules/custom/foo/foo.install"
  }
  local pass=0 n=0
  expect() {   # $1 = want (0|1), $2 = name, $3 = case dir (rel/, head/, inv)
    local want="$1" name="$2" c="$t/$3" rc=0; n=$((n + 1))
    local said; said="$( (check "$c/rel" "$(cat "$c/prev")" "$c/head" "$c/inv") 2>&1 )" || rc=$?
    if [ "$rc" -eq "$want" ]; then pass=$((pass + 1)); echo "  ok   $name"; else echo "  FAIL $name (exit $rc, wanted $want)"; fi
    # FLOOR_SELFTEST_VERBOSE=1: show what the gate said, to prove a failure fails for its own reason.
    [ -z "${FLOOR_SELFTEST_VERBOSE:-}" ] || sed -n '1,2s/^/         | /p' <<<"$said"
  }
  # A world of three releases: v0.1.0 installs tome (it was on then), v0.2.0 uninstalls it, v0.3.0 is
  # the previous release. foo_update_1 shipped in v0.1.0, foo_update_2 first in v0.3.0.
  world() {   # $1 = case, $2 = head floor, $3 = head extensions, $4 = head updates, $5 = inventory
    local c="$t/$1"; mkdir -p "$c/rel"
    tree "$c/rel/v0.1.0" 0.1.0 "system foo tome theme:olivero" "foo_update_1"
    tree "$c/rel/v0.2.0" 0.1.0 "system foo theme:olivero" "foo_update_1"
    tree "$c/rel/v0.3.0" 0.1.0 "system foo theme:olivero" "foo_update_1 foo_update_2"
    echo v0.3.0 >"$c/prev"
    tree "$c/head" "$2" "$3" "$4"
    printf '%s\n' $5 >"$c/inv"
  }
  local all="system foo tome olivero minimal" notome="system foo olivero minimal"
  world same       0.1.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "$all"
  world tome_drop_0 0.1.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "$notome"
  world tome_drop_2 0.2.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "$notome"
  world never_on   0.2.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "system foo olivero minimal"
  world theme_gone 0.2.0 "system foo" "foo_update_1 foo_update_2" "system foo tome minimal"
  world head_lists 0.1.0 "system foo bar theme:olivero" "foo_update_1 foo_update_2" "$all"
  world upd1_gone  0.1.0 "system foo theme:olivero" "foo_update_2" "$all"
  world upd2_gone  0.2.0 "system foo theme:olivero" "foo_update_1" "$all"
  world upd2_ok    0.3.0 "system foo theme:olivero" "foo_update_1" "$all"
  world lowered    0.1.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "$all"
  echo 0.2.0 >"$t/lowered/rel/v0.3.0/docker/upgrade-floor"
  world unreleased 0.4.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "$all"
  world badformat  "v0.2" "system foo theme:olivero" "foo_update_1 foo_update_2" "$all"
  world unreadable 0.1.0 "system foo theme:olivero" "foo_update_1 foo_update_2" "$all"
  rm "$t/unreadable/rel/v0.2.0/config/sync/core.extension.yml"
  world noinv      0.1.0 "system foo theme:olivero" "foo_update_1 foo_update_2" ""
  : >"$t/noinv/inv"
  expect 0 "nothing removed passes"                                    same
  expect 1 "code gone for an extension installed in a release >= floor" tome_drop_0
  expect 0 "code gone, floor raised past its last installed release"    tome_drop_2
  expect 0 "an extension never installed from the floor on may go"      never_on
  expect 1 "a theme installed in a release >= floor with no code fails" theme_gone
  expect 1 "the candidate's own core.extension needs code too"          head_lists
  expect 1 "a deleted update the floor release does not ship fails"     upd2_gone
  expect 0 "a deleted update the floor release ships passes"            upd1_gone
  expect 0 "a deleted update passes once the floor ships it"            upd2_ok
  expect 1 "a lowered floor fails"                                      lowered
  expect 1 "an unreleased floor fails"                                  unreleased
  expect 1 "a malformed floor fails"                                    badformat
  expect 1 "an unreadable release core.extension fails, never passes"   unreadable
  expect 1 "an empty inventory fails, never passes"                     noinv
  echo "self-test: $pass/$n passed"
  [ "$pass" -eq "$n" ]
}

# export_tree <ref> <dir> [paths...]: only what the rules read (an older release may lack some).
export_tree() {
  local ref="$1" dir="$2" p paths=(); shift 2
  [ $# -gt 0 ] || set -- web/modules/custom web/modules/studio docker/upgrade-floor config/sync/core.extension.yml
  for p in "$@"; do
    [ -n "$(git -C "$ROOT" ls-tree --name-only "$ref" -- "$p")" ] && paths+=("$p")
  done
  mkdir -p "$dir"
  [ ${#paths[@]} -eq 0 ] || git -C "$ROOT" archive "$ref" -- "${paths[@]}" | tar -x -C "$dir"
}

lane() {
  command -v jq >/dev/null || die "jq is required"
  # A shallow clone would hide the tags and make every run "skipped": refuse instead.
  [ "$(git -C "$ROOT" rev-parse --is-shallow-repository)" = false ] \
    || die "the checkout is shallow — the gate needs the history and tags (checkout fetch-depth: 0)"
  local prev inv="${LANE_FLOOR_INVENTORY:-}"
  # The previous release on HEAD's own line: the newest X.Y.Z tag reachable from HEAD^ (HEAD^, as
  # run.sh's upgrade job: a re-run on a tagged release commit still compares with the one before).
  prev="$(git -C "$ROOT" describe --tags --abbrev=0 --match 'v[0-9]*.[0-9]*.[0-9]*' --exclude 'v*-*' HEAD^ 2>/dev/null || true)"
  if [ -z "$prev" ]; then
    jfield '. + {skipped: "no earlier release"}'
    echo "floor: no earlier vX.Y.Z tag before this candidate, nothing to compare with (skipped)"
    return 0
  fi
  [ -n "$inv" ] && [ -s "$inv" ] || die "no extension inventory (LANE_FLOOR_INVENTORY): the gate cannot tell what the candidate carries"

  # "Released" means the Manager can pull it from the real release repo. The rehearsal sandbox
  # carries only a few releases of its own (v0.32.3+): outside aincient-labs/atelier-cms, fetch the
  # real repo's release tags (their trees too: rule 2 reads old releases). Unreadable = fail.
  local canon="${LANE_FLOOR_RELEASE_REPO:-https://github.com/aincient-labs/atelier-cms.git}"
  if [ -n "${GITHUB_REPOSITORY:-}" ] && [ "$GITHUB_REPOSITORY" != aincient-labs/atelier-cms ]; then
    git -C "$ROOT" fetch -q --no-tags "$canon" '+refs/tags/v*:refs/floor-canon/v*' \
      || die "could not read the released tags of $canon"
  fi
  # Every released version as "<tag> <ref>", one per tag: a local tag (the real repo) wins over a
  # fetched one. (No associative array: this runs on bash 3.2 too.)
  local tag ref list
  list="$(git -C "$ROOT" for-each-ref --format='%(refname)' refs/tags refs/floor-canon \
    | awk -F/ '$NF ~ /^v[0-9]+\.[0-9]+\.[0-9]+$/ && !seen[$NF]++ { print $NF " " $0 }')"
  grep -q "^$prev " <<<"$list" || die "cannot resolve the previous release $prev"

  FLOOR_WORK="$(mktemp -d)"; trap 'rm -rf "$FLOOR_WORK"' EXIT
  local hf; export_tree HEAD "$FLOOR_WORK/head"
  need_file "$FLOOR_WORK/head/docker/upgrade-floor" "docker/upgrade-floor of the candidate"
  hf="$(floor_of "$FLOOR_WORK/head")"
  # Released trees: the previous release and the floor release in full, every release between the
  # floor and the previous release by its core.extension only, the rest as bare markers (a tag
  # exists = released).
  while read -r tag ref; do
    mkdir -p "$FLOOR_WORK/rel/$tag"
    if [ "$tag" = "$prev" ] || [ "$tag" = "v$hf" ]; then
      export_tree "$ref" "$FLOOR_WORK/rel/$tag"
    elif [[ "$hf" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && ver_le "$hf" "${tag#v}" && ver_le "${tag#v}" "${prev#v}"; then
      export_tree "$ref" "$FLOOR_WORK/rel/$tag" config/sync/core.extension.yml
    fi
  done <<<"$list"
  check "$FLOOR_WORK/rel" "$prev" "$FLOOR_WORK/head" "$inv"
}

case "${1:-}" in
  --self-test) self_test ;;
  --trees) [ $# -ge 5 ] || die "usage: --trees RELDIR PREV HEAD INVENTORY"
    check "$2" "$3" "$4" "$5" ;;
  --json) [ $# -ge 2 ] || die "usage: --json FILE"
    JSON="$2"; [ -s "$JSON" ] || echo '{}' >"$JSON"; lane ;;
  "") lane ;;
  *) die "unknown argument: $1 (see the header)" ;;
esac
