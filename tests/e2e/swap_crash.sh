#!/usr/bin/env bash
# R-1 (0.3.4): a crash right after the swap's RENAME keeps the site's own keys, and a retry finishes the swap.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
has "process died right after RENAME" "$(wpa eval-file $P/swap_crash.php kill)" "DIED after RENAME"
OUT=$(wpa eval-file $P/swap_crash.php check)
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))
summary
