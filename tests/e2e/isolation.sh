#!/usr/bin/env bash
# Table-prefix isolation: other installs in the same database (wp_2_, wp_site_2_) are never touched.
. "$(dirname "$0")/lib.sh"
OUT=$(wpa eval-file /var/www/html/wp-content/plugins/sitecourier/tests/e2e/isolation.php)
echo "$OUT"
PASS=$(echo "$OUT" | grep -c '^PASS'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
summary
