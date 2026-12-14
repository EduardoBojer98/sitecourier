#!/usr/bin/env bash
# Storage: 0.3.0 backups get non-executable names and still restore; URL mapping; SiteFerry folder rename.
. "$(dirname "$0")/lib.sh"
OUT=$(wpa eval-file /var/www/html/wp-content/plugins/sitecourier/tests/e2e/storage.php)
echo "$OUT"
PASS=$(echo "$OUT" | grep -c '^PASS'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
summary
