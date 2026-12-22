#!/usr/bin/env bash
# R-7 (0.4.0): zip export and import resume after a crash without writing rows twice.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
wpa eval 'SiteCourier\Settings::save(array("backup_password_clear"=>1));' >/dev/null
wpa sitecourier backup --tables=seed_child --label=archive-resume >/dev/null
BID=$(wpa eval 'echo max(array_column(SiteCourier\Backups::all(),"id"));')
OUT=$(wpa eval-file $P/archive_resume.php "$BID")
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))
wpa eval "SiteCourier\\Backups::delete($BID);" >/dev/null
summary
