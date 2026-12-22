#!/usr/bin/env bash
# 0.4.0 (ADR-015): tables with generated columns migrate, back up, export and import; mismatches are refused up front.
# DB_KIND=mysql when the A/B databases are MySQL 8 (throwaway stack); MariaDB otherwise.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
DDL='(id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, first varchar(50) NOT NULL, last varchar(50) NOT NULL, kind enum("a","b") NOT NULL DEFAULT "a", full varchar(101) GENERATED ALWAYS AS (CONCAT(first, " ", last)) VIRTUAL, slug varchar(101) GENERATED ALWAYS AS (LOWER(CONCAT(first, "-", last))) STORED, KEY slug (slug))'
BAD=${DDL/'enum("a","b")'/'enum("a","b","c")'}
mk() { # mk <a|b> <ddl>
	"$DEV/wp" "$1" eval 'global $wpdb; $t=$wpdb->prefix."sc_gen"; $wpdb->query("DROP TABLE IF EXISTS $t"); $wpdb->query("CREATE TABLE $t " . base64_decode("'"$(printf %s "$2" | base64 -w0)"'")); echo $wpdb->last_error;' 2>&1
}
eq "B table created" "$(mk b "$DDL")" ""
wpb eval 'global $wpdb; $t=$wpdb->prefix."sc_gen"; foreach (array(array("Ada","Lovelace","a"),array("Alan","Turing","b"),array("Grace","Hopper","a")) as $r) $wpdb->insert($t, array("first"=>$r[0],"last"=>$r[1],"kind"=>$r[2]));' >/dev/null
gen_a() { wpa eval 'global $wpdb; echo implode("|", $wpdb->get_col("SELECT CONCAT(full,\"/\",slug) FROM {$wpdb->prefix}sc_gen ORDER BY id"));'; }

echo "== destination table missing: refused before any data moves"
wpa eval 'global $wpdb; $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sc_gen");' >/dev/null
has "missing table refused" "$(wpb sitecourier migrate 1 --direction=push --db --tables=sc_gen --yes 2>&1)" "does not exist on this site"

echo "== different columns on the destination: refused"
[ "$BAD" != "$DDL" ] && ok "mismatching DDL built" || bad "mismatching DDL built" "$BAD"
eq "A table (ENUM with one more member) created" "$(mk a "$BAD")" ""
OUT=$(wpb sitecourier migrate 1 --direction=push --db --tables=sc_gen --yes 2>&1)
has "ENUM difference refused" "$OUT" "exactly the same columns"
has "reason names the column" "$OUT" "column 4"
eq "destination untouched" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sc_gen");')" "0"

echo "== matching table: push copies data, destination computes generated values"
eq "A table (same columns) created" "$(mk a "$DDL")" ""
wpa eval 'global $wpdb; $wpdb->insert($wpdb->prefix."sc_gen", array("first"=>"Old","last"=>"Row"));' >/dev/null
has "push completes" "$(wpb sitecourier migrate 1 --direction=push --db --tables=sc_gen --yes 2>&1)" "completed"
eq "rows and generated values on A" "$(gen_a)" "Ada Lovelace/ada-lovelace|Alan Turing/alan-turing|Grace Hopper/grace-hopper"
BK=$(wpa eval 'foreach (SiteCourier\Backups::all() as $b) if (isset($b["tables"]["sc_gen"])) { echo $b["id"]; break; }')
[ -n "$BK" ] && ok "pre-migration backup holds the table" || bad "pre-migration backup" "$BK"

echo "== manual backup (copy_page), restore, zip export and import on A"
has "manual backup of the table" "$(wpa sitecourier backup --tables=sc_gen --roots= --label=gencols 2>&1)" "completed."
MB=$(wpa eval 'echo max(array_column(SiteCourier\Backups::all(),"id"));')
eq "manual backup has every row" "$(wpa eval '$b=SiteCourier\Backups::get('"$MB"'); global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM ".$b["tables"]["sc_gen"]["backup"]);')" "3"
wpa eval 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}sc_gen WHERE first = \"Alan\"");' >/dev/null
OUT=$(wpa eval-file $P/gencols.php "$MB")
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))

echo "== the live table changes between staging and the swap: swap refused"
OUT=$(wpa eval-file $P/gencols.php swap)
echo "$OUT"
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))

for s in a b; do "$DEV/wp" "$s" eval 'global $wpdb; $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sc_gen");' >/dev/null; done
summary
