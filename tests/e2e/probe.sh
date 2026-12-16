#!/usr/bin/env bash
# Storage::public_check() on site A (Apache) against real responses: 403 from the deny rules, the folder served,
# a 302 to the login page and a 503. The Apache override is temporary and always removed.
. "$(dirname "$0")/lib.sh"
SA() { docker compose -f "$DEV/docker-compose.yml" exec -T site-a "$@"; }
CONF=/etc/apache2/conf-enabled/zz-sitecourier-probe-test.conf
UP=/var/www/html/wp-content/uploads
cleanup() { SA rm -f "$CONF" >/dev/null 2>&1; SA apache2ctl graceful >/dev/null 2>&1; sleep 1; }
trap cleanup EXIT
check() { wpa eval 'echo SiteCourier\Storage::public_check(true), "|", SiteCourier\Storage::public_check_reason();'; }
rule() { # $1 = status, $2 = target (3xx only): answers every storage probe file with that response
  echo "RedirectMatch $1 ^/wp-content/uploads/sitecourier-storage-[^/]+/probe-[^/]+\\.txt\$ ${2:-}" | SA tee "$CONF" >/dev/null
  SA apache2ctl graceful >/dev/null 2>&1; sleep 2
}

cleanup
R=$(check); has "Apache deny rules -> denied" "$R" "denied|HTTP 403"
[ "$(wpa eval 'echo SiteCourier\Storage::public_check_reason();')" = "HTTP 403" ] && ok "reason says HTTP 403" || bad "reason"

# The folder is served: Apache ignores the .htaccess that denies it.
printf '<DirectoryMatch "^%s/sitecourier-storage-">\n  AllowOverride None\n  Require all granted\n</DirectoryMatch>\n' "$UP" | SA tee "$CONF" >/dev/null
SA apache2ctl graceful >/dev/null 2>&1; sleep 2
R=$(check); has "folder served -> public" "$R" "public|HTTP 200"
wpa eval 'echo json_encode( SiteCourier\AdminApi::checks() );' | grep -o '"id":"storage_public","ok":false,"level":"error"' >/dev/null && ok "AdminApi check level error when public" || bad "AdminApi check level (public)"

rule 302 /wp-login.php
R=$(check); has "302 to the login page -> unknown" "$R" "unknown|HTTP 302 (redirected to another page)"
wpa eval 'echo json_encode( SiteCourier\AdminApi::checks() );' | grep -o '"id":"storage_public","ok":false,"level":"warning"' >/dev/null && ok "AdminApi check level warning when unknown" || bad "AdminApi check level (unknown)"

rule 503
R=$(check); has "503 -> unknown" "$R" "unknown|HTTP 503"

cleanup
R=$(check); has "restored: denied again" "$R" "denied|HTTP 403"
LEFT=$(SA sh -c "ls $UP/sitecourier-storage-*/probe-*.txt 2>/dev/null | wc -l" | tr -d '[:space:]')
eq "no probe files left behind" "$LEFT" "0"
summary
