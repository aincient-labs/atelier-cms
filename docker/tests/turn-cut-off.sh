#!/usr/bin/env bash
#
# The assistant works while the site around it fails: real Docker, real PostgreSQL, real Apache
# processes, and a stand-in for the model that answers when it is told to (model_stub.py).
#
#   1. an ordinary turn, and the same number again: its state, no second piece of work
#   2. ten turns at once: the eleventh hears "busy", and the site still answers and saves
#   3. the container is killed in the middle of a turn: after the start it reads "broke off", nothing
#      runs again, and the conversation goes on
#   4. the database goes away in the middle of a turn: the same
#
# TurnFaultsTest kills single processes at every step of a turn; this is the whole appliance.
#
#   NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
export AINCIENT_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
export HASH_SALT="turncut-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8296}"
PROJECT="atelier-turncut"
BASE="http://localhost:${HTTP_PORT}"
WORK="$(mktemp -d)"
cat > "$WORK/override.yaml" <<YAML
services:
  model:
    image: python:3.13-alpine
    command: python -u /model_stub.py
    volumes: ["$DOCKER_DIR/tests/model_stub.py:/model_stub.py:ro"]
YAML
C=(docker compose -p "$PROJECT" -f "$DOCKER_DIR/compose.yaml" -f "$WORK/override.yaml")

cleanup() { "${C[@]}" down -v >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT
ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; echo "--- log"; "${C[@]}" logs --no-log-prefix --tail 60 app 2>&1; exit 1; }
is()  { [ "$2" = "$3" ] && ok "$1" || bad "$1: expected '$3', got '$2'"; }

drush() { "${C[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
sql()   { "${C[@]}" exec -T db psql -At -U aincient -d aincient -c "$1"; }
model() { "${C[@]}" exec -T model python -c "import urllib.request as u; print(u.urlopen(u.Request('http://localhost:8000$1', method='$2')).read().decode())"; }
calls()   { model /asked GET | sed 's/.*"calls": \([0-9]*\).*/\1/'; }
waiting() { model /asked GET | sed 's/.*"waiting": \([0-9]*\).*/\1/'; }
until_ok() { local n; for n in $(seq 1 "$1"); do "${@:2}" && return 0; sleep 1; done; return 1; }
uuid()  { python3 -c 'import uuid; print(uuid.uuid4())'; }

ready() { [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/user/login")" = 200 ] && [ -n "$("${C[@]}" exec -T app cat /run/atelier/converge.result 2>/dev/null)" ]; }
sign_in() {
  local link; link="$(drush user:login --uri="$BASE" | tail -1)"
  curl -s -L -o /dev/null -c "$WORK/jar" -b "$WORK/jar" "$link"
  # The link of an account that is signed in once: its form is the last step.
  TOKEN="$(curl -s -b "$WORK/jar" "$BASE/session/token")"
}
api()  { curl -s -m "${LIMIT:-30}" -b "$WORK/jar" -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' "$@"; }
# say <number> <conversation> <words>: the whole stream, as the browser reads it.
say()  { LIMIT=280 api -N -X POST "$BASE/atelier/chat" -d "{\"message\": \"$3\", \"thread_id\": \"$2\", \"number\": \"$1\"}"; }
state() { api "$BASE/atelier/chat/turn/$1" | sed -n 's/.*"state":"\([a-z_]*\)".*/\1/p'; }
rows() { sql "select count(*) from aincient_chat_turns where number = '$1'"; }
settled() { case "$(state "$1")" in done|broke_off|failed|stopped) return 0 ;; *) return 1 ;; esac; }
waits() { [ "$(waiting)" -ge "$1" ]; }

echo "== start"
"${C[@]}" up -d db app edge model >/dev/null 2>&1
until_ok 300 ready || bad "the site did not start"
drush state:set aincient.openai_compatible_endpoint http://model:8000 >/dev/null
drush state:set aincient.openai_compatible_api_key stub >/dev/null
for role in reasoning task fast; do
  drush config:set aincient_core.model_roles "roles.$role.provider_id" openai_compatible -y >/dev/null
  drush config:set aincient_core.model_roles "roles.$role.model_id" stub-1 -y >/dev/null
done
drush state:set aincient_onboarding.completed 1 >/dev/null
sign_in
[ "$(api -o /dev/null -w '%{http_code}' "$BASE/atelier/chat/threads")" = 200 ] || bad "could not sign in"

echo "== 1. an ordinary turn"
one="$(uuid)"
say "$one" thr_one "Hello" > "$WORK/one"
is "it ends" "$(state "$one")" done
grep -q "The stand-in model answers" "$WORK/one" || bad "no answer in the stream: $(head -c 600 "$WORK/one")"
before="$(calls)"
say "$one" thr_one "Hello" > "$WORK/again"
is "the same number again asks no model" "$(calls)" "$before"

echo "== 1b. withdrawn, and stopped"
never="$(uuid)"
ends() { api -X POST "$BASE/atelier/chat/turn/$1/$2" -d "{\"thread_id\": \"$3\"}" | sed -n 's/.*"state":"\([a-z_]*\)".*/\1/p'; }
is "one that never arrived is withdrawn" "$(ends "$never" withdraw thr_one)" withdrawn
say "$never" thr_one "Too late" > "$WORK/late"
grep -q '"state":"withdrawn"' "$WORK/late" || bad "the late one: $(head -c 400 "$WORK/late")"
is "and never starts when it arrives after all" "$(calls)" "$before"
model /hold POST >/dev/null
halt="$(uuid)"
say "$halt" thr_one "Stop me" > /dev/null &
until_ok 60 waits 1 || bad "the turn did not start"
is "Stop is taken while it works" "$(ends "$halt" stop thr_one)" stopping
model /go POST >/dev/null; wait || true
is "and ends it" "$(state "$halt")" stopped

echo "== 2. ten at once"
model /hold POST >/dev/null
for i in $(seq 1 10); do numbers[$i]="$(uuid)"; say "${numbers[$i]}" "thr_ten_$i" "Number $i" > "$WORK/ten$i" & done
until_ok 60 waits 10 || bad "ten turns did not all start: $(waiting)"
eleventh="$(uuid)"
say "$eleventh" thr_eleven "Eleven" > "$WORK/eleven"
grep -q '"state":"busy"' "$WORK/eleven" && ok "the eleventh hears that it is busy" || bad "the eleventh: $(head -c 400 "$WORK/eleven")"
is "and left nothing behind" "$(rows "$eleventh")" 0
LIMIT=10
is "the page of a visitor answers meanwhile" "$(curl -s -m 10 -o /dev/null -w '%{http_code}' "$BASE/user/login")" 200
is "the console answers"  "$(api -o /dev/null -w '%{http_code}' "$BASE/atelier")" 200
is "a turn's state is told" "$(state "${numbers[3]}")" working
saved="$(api -X POST "$BASE/atelier/page/save" -H "X-Atelier-Once: $(uuid)" -d '{"schema": {"type": "landing", "title": "Made meanwhile", "sections": []}}' -w '%{http_code}')"
is "a new page is made" "${saved: -3}" 200
unset LIMIT
model /go POST >/dev/null
wait
for i in $(seq 1 10); do until_ok 30 settled "${numbers[$i]}" || true; [ "$(state "${numbers[$i]}")" = done ] || bad "turn $i ended as $(state "${numbers[$i]}")"; done
ok "all ten are done"
say "$eleventh" thr_eleven "Eleven" > "$WORK/eleven"
is "the eleventh goes out again under its number" "$(state "$eleventh")" done

# broke_off_and_goes_on <name> <number> <conversation> <model calls before the cut>
broke_off_and_goes_on() {
  model /go POST >/dev/null
  until_ok 60 settled "$2" || bad "$1: still $(state "$2") a minute later"
  is "$1: it reads as broke off" "$(state "$2")" broke_off
  # FlowDrop's cron starts again what has been stuck for five minutes.
  sql "UPDATE flowdrop_session_message SET timestamp = timestamp - 3600" >/dev/null || bad "$1: could not turn the clock back"
  drush cron >/dev/null 2>&1 || bad "$1: cron did not run"
  say "$2" "$3" "Long work" > /dev/null
  sleep 3
  is "$1: nothing starts again, not by cron and not by its number" "$(calls)" "$4"
  local next; next="$(uuid)"
  say "$next" "$3" "And now?" > "$WORK/next"
  is "$1: the conversation goes on" "$(state "$next")" done
  is "$1: its first words are there once" "$(api "$BASE/atelier/chat/thread/$3/events" | grep -o 'Long work' | wc -l | tr -d ' ')" 1
}

echo "== 3. the container is killed"
model /hold POST >/dev/null
cut="$(uuid)"
say "$cut" thr_cut "Long work" > "$WORK/cut" & 
until_ok 60 waits 1 || bad "the turn did not start"
held="$(calls)"
docker kill "$("${C[@]}" ps -q app)" >/dev/null; wait || true
docker start "$("${C[@]}" ps -aq app)" >/dev/null
until_ok 300 ready || bad "the site did not come back"
broke_off_and_goes_on "killed" "$cut" thr_cut "$held"

echo "== 4. the database goes away"
model /hold POST >/dev/null
lost="$(uuid)"
say "$lost" thr_lost "Long work" > "$WORK/lost" &
until_ok 60 waits 1 || bad "the turn did not start"
held="$(calls)"
"${C[@]}" kill db >/dev/null 2>&1
model /go POST >/dev/null; wait || true
"${C[@]}" up -d db >/dev/null 2>&1
until_ok 120 ready || bad "the site did not come back"
broke_off_and_goes_on "database" "$lost" thr_lost "$held"

echo "all good"
