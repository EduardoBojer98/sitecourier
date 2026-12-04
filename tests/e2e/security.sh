#!/usr/bin/env bash
# Authorization + remote API attack tests. Requires paired dev sites (B -> A, env 1).
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
OUT=$( { wpa eval-file $P/authz.php; wpb eval-file $P/attacks.php; } )
echo "$OUT"
PASS=$(echo "$OUT" | grep -c '^PASS'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
summary
