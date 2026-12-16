#!/usr/bin/env bash
# Wire compatibility: a backup zip exported by an older release (default: git tag/commit of 0.3.1) imports with the
# working tree's code, verified, with identical table structure. Clean throwaway site, no harness state.
# Env: OLD_REF (git ref of the old release, default HEAD of main) PHP_TAG WPCLI_PHAR.
set -u
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OLD_REF="${OLD_REF:-main}"
export PHP_TAG="${PHP_TAG:-php8.1-apache}"
PHAR="${WPCLI_PHAR:-/tmp/claude-1000/s/629614297872/scratchpad/wp-cli.phar}"
P="sc-compat"
DC=(docker compose -p "$P" -f "$ROOT/dev/clean/docker-compose.yml")
PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then echo "PASS $1"; PASS=$((PASS+1)); else echo "FAIL $1 -- got '$2', want '$3'"; FAIL=$((FAIL+1)); fi; }
wp() { "${DC[@]}" exec -T -u www-data wp php -d memory_limit=512M /tmp/wp-cli.phar --path=/var/www/html "$@"; }
TMP="$(mktemp -d)"
cleanup() { "${DC[@]}" down -v >/dev/null 2>&1; rm -rf "$TMP"; }
trap cleanup EXIT
put_plugin() { # $1 = dir with the plugin
  "${DC[@]}" exec -T -u root wp rm -rf /var/www/html/wp-content/plugins/sitecourier
  "${DC[@]}" cp "$1" wp:/var/www/html/wp-content/plugins/sitecourier >/dev/null
  "${DC[@]}" exec -T -u root wp chown -R www-data:www-data /var/www/html/wp-content/plugins/sitecourier
}
RUN='$run=function($j){ for($i=0;$i<400&&!in_array($j["status"],array("completed","failed","cancelled"),true);$i++){ $j=SiteCourier\Jobs::step($j["id"]); } return $j; };'

mkdir -p "$TMP/old/sitecourier" "$TMP/new/sitecourier"
git -C "$ROOT" archive "$OLD_REF" sitecourier.php uninstall.php includes assets | tar -x -C "$TMP/old/sitecourier"
for f in sitecourier.php uninstall.php includes assets; do cp -a "$ROOT/$f" "$TMP/new/sitecourier/"; done
echo "== old: $(grep -m1 "SITECOURIER_VERSION'" "$TMP/old/sitecourier/sitecourier.php" | grep -o "'[0-9.]*'" | tail -1)  new: working tree"

"${DC[@]}" down -v >/dev/null 2>&1
"${DC[@]}" up -d >/dev/null 2>&1 || { echo "FAIL compose up"; exit 1; }
for i in $(seq 1 60); do "${DC[@]}" exec -T wp test -f /var/www/html/wp-config.php 2>/dev/null && break; sleep 1; done
"${DC[@]}" cp "$PHAR" wp:/tmp/wp-cli.phar >/dev/null
for i in $(seq 1 60); do wp db check >/dev/null 2>&1 && break; sleep 2; done
wp core install --url=http://127.0.0.1 --title=Compat --admin_user=admin --admin_password="Cp-$RANDOM-$RANDOM" --admin_email=a@example.com --skip-email >/dev/null 2>&1
wp post generate --count=40 >/dev/null 2>&1
wp option update sc_compat_opt "it's a \"quoted\" \\ value ✓" >/dev/null

put_plugin "$TMP/old/sitecourier"
wp plugin activate sitecourier >/dev/null 2>&1
# Make a manual backup and export it with the old code.
OUT="$(wp eval "$RUN"' $j=$run(SiteCourier\Jobs::create(array("type"=>"backup","roots"=>array()))); $bid=$j["report"]["backup_id"]??0; $e=$run(SiteCourier\Jobs::create(array("type"=>"export","backup_id"=>$bid))); echo $e["status"],"|",SiteCourier\Archive::zip_path($e);' 2>&1 | tail -1)"
check "old release exports a zip" "${OUT%%|*}" completed
ZIP="${OUT#*|}"
"${DC[@]}" exec -T -u root wp cp "$ZIP" /tmp/old.zip
"${DC[@]}" exec -T -u root wp chmod 644 /tmp/old.zip

put_plugin "$TMP/new/sitecourier"
R="$(wp eval "$RUN"' $k=strtolower(wp_generate_password(6,false)); copy("/tmp/old.zip", SiteCourier\Storage::path("work",$k)."/import.zip"); $j=$run(SiteCourier\Jobs::create(array("type"=>"import","upload"=>$k))); echo $j["status"],"|",(int)!empty($j["report"]["verified"]),"|",$j["report"]["backup_id"]??0,"|",$j["error"]??"";' 2>&1 | tail -1)"
IFS='|' read -r ST VER BID ERR <<<"$R"
check "new release imports the old zip" "$ST" completed
check "import verified (row counts match)" "$VER" 1
# Structure of every imported table equals the live table it was made from.
DIFF="$(wp eval '
global $wpdb; $b = SiteCourier\Backups::get( '"${BID:-0}"' ); $bad = array();
foreach ( (array) ( $b["tables"] ?? array() ) as $s => $t ) {
	$q = "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION";
	$i = "SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME, SEQ_IN_INDEX";
	if ( $wpdb->get_results( $wpdb->prepare( $q, $t["live"] ), ARRAY_A ) !== $wpdb->get_results( $wpdb->prepare( $q, $t["backup"] ), ARRAY_A ) || $wpdb->get_results( $wpdb->prepare( $i, $t["live"] ), ARRAY_A ) !== $wpdb->get_results( $wpdb->prepare( $i, $t["backup"] ), ARRAY_A ) ) { $bad[] = $s; }
}
echo count( (array) ( $b["tables"] ?? array() ) ), "|", implode( ",", $bad );' 2>&1 | tail -1)"
check "tables imported" "$([ "${DIFF%%|*}" -ge 10 ] 2>/dev/null && echo yes)" yes
check "imported structure identical to live" "${DIFF#*|}" ""
VAL="$(wp eval 'global $wpdb; $b = SiteCourier\Backups::get( '"${BID:-0}"' ); echo $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM %i WHERE option_name = %s", $b["tables"]["options"]["backup"], "sc_compat_opt" ) );' 2>&1 | tail -1)"
check "quoted/backslash/unicode value survives" "$VAL" "it's a \"quoted\" \\ value ✓"
[ -n "$ERR" ] && echo "   import error: $ERR"
echo; echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
