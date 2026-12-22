#!/usr/bin/env bash
# 0.4.0: the SiteFerry -> SiteCourier adoption resumes after a crash between the table and option renames.
. "$(dirname "$0")/lib.sh"
OUT=$(wpa eval-file /var/www/html/wp-content/plugins/sitecourier/tests/e2e/adopt_crash.php)
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))
has "peer connection still works" "$(wpb sitecourier ping 1)" "active"
summary
