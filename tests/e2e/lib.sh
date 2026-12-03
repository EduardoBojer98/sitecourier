# Shared helpers for end-to-end scenarios against the dev/ Docker harness.
set -uo pipefail
DEV="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../dev" && pwd)"
wpa() { "$DEV/wp" a "$@" 2>&1; }
wpb() { "$DEV/wp" b "$@" 2>&1; }
PASS=0; FAIL=0
ok()   { echo "PASS  $1"; PASS=$((PASS+1)); }
bad()  { echo "FAIL  $1  (got: ${2:-})"; FAIL=$((FAIL+1)); }
eq()   { [ "$2" = "$3" ] && ok "$1" || bad "$1" "$2 != $3"; }
has()  { case "$2" in *"$3"*) ok "$1";; *) bad "$1" "$(echo "$2" | tail -3)";; esac; }
summary() { echo "---- $PASS passed, $FAIL failed"; [ "$FAIL" -eq 0 ]; }
