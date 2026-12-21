#!/usr/bin/env bash
# Sync safety (0.3.4): backslashes survive a sync; a list cut at Sync::INDEX_CAP never proposes deletes.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
OUT=$(wpb eval-file $P/sync_safety.php slash)
echo "$OUT"
WANT=$(echo "$OUT" | sed -n 's/^MD5 //p')
eq "content on A is byte-identical" "$(wpa eval 'echo md5(get_page_by_path("sc-slash",OBJECT,"post")->post_content);')" "$WANT"
# The ghost post exists on the destination (A) only, and the baseline says it was synced before.
wpa eval 'get_page_by_path("sc-ghost",OBJECT,"post") || wp_insert_post(array("post_title"=>"SC ghost","post_name"=>"sc-ghost","post_status"=>"publish"));' >/dev/null
OUT="$OUT
$(wpb eval-file $P/sync_safety.php nocap)
$(wpb eval-file $P/sync_safety.php cap)"
wpa eval 'foreach(array("sc-ghost","sc-slash") as $n){ $p=get_page_by_path($n,OBJECT,"post"); $p && wp_delete_post($p->ID,true);}' >/dev/null
wpb eval '$p=get_page_by_path("sc-slash",OBJECT,"post"); $p && wp_delete_post($p->ID,true);' >/dev/null
echo "$OUT" | grep -E '^(PASS|FAIL)' | tail -n +3
PASS=$((PASS + $(echo "$OUT" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$OUT" | grep -c '^FAIL')))
summary
