#!/usr/bin/env bash
# R-6 (0.4.0): a crash right after a restore's RENAME is recognised on retry; the pre-restore state stays restorable.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
has "process died right after RENAME" "$(wpa eval-file $P/restore_crash.php kill)" "DIED after RENAME"
OUT=$(wpa eval-file $P/restore_crash.php check)
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))
OUT=$(wpa eval-file $P/restore_crash.php dropped)
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))
summary
