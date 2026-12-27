# Sourced by the real-Docker tests: `… | found PATTERN` instead of `… | grep -q PATTERN`.
# `grep -q` leaves at the first match. Under `pipefail` whoever is still writing then fails the whole
# line, so a line that IS there can read as missing. This reads everything first.
found() { local all; all="$(cat)"; grep -q "$@" <<<"$all"; }
