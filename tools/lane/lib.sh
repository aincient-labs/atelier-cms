# shellcheck shell=bash
# tools/lane/lib.sh — helpers shared by the release lane's scripts (decisions 0544, 0545; plan M3).
# Sourced, never run. Lives in the overlay so it ships with tools/lane/ to the public repo, where
# build.sh and publish.sh run; cms's release/ci/prepare.sh sources the same file from
# release/atelier-overlay/tools/lane/lib.sh (one copy, two users).
#
# Needs bash, jq, openssl, curl, git. Every network call goes through lane_curl or git, so tests
# stub `curl` on PATH and point repo URLs at local bare repos (LANE_GIT_BASE).

LANE_API="${GITHUB_API_URL:-https://api.github.com}"
LANE_GIT_BASE="${LANE_GIT_BASE:-https://github.com}"

lane_say()  { printf '[lane %s] %s\n' "$(date -u +%H:%M:%S)" "$*" >&2; }
lane_die()  { printf '::error::%s\n' "$*" >&2; exit 1; }
# Mask a secret in the Actions log (workflow commands are read from stdout).
lane_mask() { if [ "${GITHUB_ACTIONS:-}" = true ]; then printf '::add-mask::%s\n' "$1"; fi; return 0; }

# --- GitHub App tokens -------------------------------------------------------------------------
# A GitHub App authenticates as itself with a JWT (RS256, signed by the App's private key), trades
# it for an installation token for one repository, and acts with that token. Plain openssl; no
# action, no extra tool. https://docs.github.com/apps/creating-github-apps/authenticating-with-a-github-app

lane_b64url() { openssl base64 -A | tr '+/' '-_' | tr -d '='; }

# app_jwt <app id> <PEM private key> [now] → the JWT. iat is backdated 60 s against clock drift,
# exp is 9 minutes out (GitHub's limit is 10).
app_jwt() {
  local id="$1" pem="$2" now="${3:-}" h p kf sig
  [[ "$id" =~ ^[0-9]+$ ]] || { echo "app_jwt: the App id must be numeric, got '$id'" >&2; return 1; }
  [ -n "$pem" ] || { echo "app_jwt: no private key" >&2; return 1; }
  [ -n "$now" ] || now="$(date +%s)"
  kf="$(umask 077 && mktemp)"
  printf '%s\n' "$pem" >"$kf"
  h="$(printf '{"alg":"RS256","typ":"JWT"}' | lane_b64url)"
  p="$(printf '{"iat":%d,"exp":%d,"iss":%d}' $((now - 60)) $((now + 540)) "$id" | lane_b64url)"
  if ! sig="$(printf '%s.%s' "$h" "$p" | openssl dgst -sha256 -sign "$kf" -binary 2>/dev/null | lane_b64url)" || [ -z "$sig" ]; then
    rm -f "$kf"; echo "app_jwt: could not sign with the given key" >&2; return 1
  fi
  rm -f "$kf"
  printf '%s.%s.%s\n' "$h" "$p" "$sig"
}

# lane_curl <METHOD> <path> <token> [json body] → response body on stdout.
# Exit 0 on 2xx, 44 on 404, 1 otherwise (status and body on stderr). The token goes in through a
# curl config on a file descriptor, so it never shows in the process list.
lane_curl() {
  local m="$1" path="$2" tok="$3" body="${4:-}" out code
  local -a data=()
  [ -z "$body" ] || data=(-H 'Content-Type: application/json' --data-binary "$body")
  out="$(mktemp)"
  code="$(curl -sS -o "$out" -w '%{http_code}' -X "$m" \
    -K <(printf 'header = "Authorization: Bearer %s"\n' "$tok") \
    -H 'Accept: application/vnd.github+json' -H 'X-GitHub-Api-Version: 2022-11-28' \
    ${data[@]+"${data[@]}"} "$LANE_API$path")" || { rm -f "$out"; echo "lane_curl: $m $path: curl failed" >&2; return 1; }
  case "$code" in
    2??) cat "$out"; rm -f "$out"; return 0 ;;
    404) rm -f "$out"; return 44 ;;
    *) echo "lane_curl: $m $path → HTTP $code: $(head -c 400 "$out")" >&2; rm -f "$out"; return 1 ;;
  esac
}

# app_installation_id <jwt> <owner/repo> → the App's installation id for that repository.
app_installation_id() {
  local rc=0 out
  out="$(lane_curl GET "/repos/$2/installation" "$1")" || rc=$?
  [ "$rc" -eq 0 ] || return "$rc"
  jq -er '.id' <<<"$out"
}

# app_installation_token <jwt> <installation id> <repo name> → a token scoped to that one repo.
app_installation_token() {
  local out
  out="$(lane_curl POST "/app/installations/$2/access_tokens" "$1" "$(jq -cn --arg r "$3" '{repositories: [$r]}')")" || return 1
  jq -er '.token' <<<"$out"
}

# app_token <app id> <PEM key> <owner/repo> → an installation token for that repository.
# The caller masks it (lane_mask) once it holds it.
app_token() {
  local jwt id rc=0
  jwt="$(app_jwt "$1" "$2")" || return 1
  id="$(app_installation_id "$jwt" "$3")" || rc=$?
  if [ "$rc" -eq 44 ]; then echo "app_token: App $1 is not installed on $3" >&2; return 1; fi
  [ "$rc" -eq 0 ] || { echo "app_token: could not look up App $1's installation on $3" >&2; return 1; }
  app_installation_token "$jwt" "$id" "${3#*/}" || { echo "app_token: no installation token for $3" >&2; return 1; }
}

# --- git over https with a token ---------------------------------------------------------------
# lane_git <token> <git args…>: git with the token as the https credential for $LANE_GIT_BASE.
# An empty http.<url>.extraheader first clears the header actions/checkout stores in the repo
# config (else that GITHUB_TOKEN wins and the push is the workflow's, not the App's). Passed as
# GIT_CONFIG_* variables so the token is not in git's argv.
lane_git() {
  local tok="$1"; shift
  GIT_TERMINAL_PROMPT=0 GIT_CONFIG_COUNT=3 \
    GIT_CONFIG_KEY_0=credential.helper GIT_CONFIG_VALUE_0='' \
    GIT_CONFIG_KEY_1="http.$LANE_GIT_BASE/.extraheader" GIT_CONFIG_VALUE_1='' \
    GIT_CONFIG_KEY_2="http.$LANE_GIT_BASE/.extraheader" \
    GIT_CONFIG_VALUE_2="AUTHORIZATION: basic $(printf 'x-access-token:%s' "$tok" | openssl base64 -A)" \
    git "$@"
}
lane_repo_url() { printf '%s/%s.git\n' "$LANE_GIT_BASE" "$1"; }

# --- changelog ---------------------------------------------------------------------------------
# The release version is the topmost "## [X.Y.Z]" heading (decisions 0313, 0318): the heading and
# the tag are one decision. A topmost heading that is not X.Y.Z (e.g. [Unreleased]) is refused.
changelog_top_version() {
  local v
  v="$(sed -n 's/^## \[\([^]]*\)\].*/\1/p' "$1" | head -1)"
  [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "changelog: topmost heading in $1 is '[${v:-none}]', not [X.Y.Z]" >&2; return 1; }
  printf '%s\n' "$v"
}

# changelog_section <file> <X.Y.Z> → the entry body without its heading, trailing blank lines cut
# (the same awk as release/gh-release-from-changelog).
changelog_section() {
  awk -v h="## [$2]" 'index($0,h)==1{f=1;next} f&&/^## /{exit} f' "$1" | sed -e :a -e '/^\n*$/{$d;N;ba' -e '}'
}

# changelog_title <file> <X.Y.Z> → the entry's bold lead without the ** and the final period;
# that is the public commit subject ("Current models and their prices").
changelog_title() {
  local t
  t="$(changelog_section "$1" "$2" | sed -n 's/^\*\*\([^*][^*]*\)\*\*.*/\1/p' | head -1)"
  t="${t%.}"
  [ -n "$t" ] || t="Atelier $2"
  printf '%s\n' "$t"
}

# --- the release card (a private cms issue, C-09) ----------------------------------------------
# The card's machine part is its one ```json block; card_json reads it from an issue body.
# shellcheck disable=SC2016  # literal backticks: the Markdown fence
card_json() { sed -n '/^```json$/,/^```$/p' | sed '1d;$d'; }

# candidate_branch <target> <X.Y.Z> <commit> → candidate/X.Y.Z-<sha7>, for every target (0549): one
# name is one commit, never rewritten, so the commit a maintainer approves is the commit that ships,
# and a version prepared again (after a rejection, or a newer card) is a new candidate beside the
# old one instead of a push the old name refuses.
candidate_branch() {
  case "$1" in
    atelier-cms | rehearsal) printf 'candidate/%s-%s\n' "$2" "${3:0:7}" ;;
    *) echo "candidate_branch: unknown target '$1'" >&2; return 1 ;;
  esac
}

# candidate_version <branch> → X.Y.Z from candidate/X.Y.Z-<sha7> (or a candidate/X.Y.Z from before 0549).
candidate_version() {
  local b="${1#refs/heads/}"
  [[ "$b" =~ ^candidate/([0-9]+\.[0-9]+\.[0-9]+)(-[0-9a-f]{7})?$ ]] || { echo "not a candidate branch: '$1'" >&2; return 1; }
  printf '%s\n' "${BASH_REMATCH[1]}"
}
