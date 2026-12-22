#!/usr/bin/env bash
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
R=$RANDOM
# reset fixtures so the scenario is repeatable
for S in a b; do "$DEV/wp" $S eval 'foreach(array("Sync new on B","Seed post 5") as $n){ foreach(get_posts(array("title"=>$n,"post_type"=>"post","post_status"=>array("publish","trash","draft"),"numberposts"=>-1)) as $p) wp_delete_post($p->ID,true);} wp_insert_post(array("post_title"=>"Seed post 5","post_name"=>"seed-post-5","post_status"=>"publish")); delete_option("sitecourier_sync2_1_push");' >/dev/null 2>&1; done
OUT=$(wpb eval-file $P/sync.php)
wpb eval 'foreach(array(2,4) as $n){$p=get_page_by_path("seed-post-$n",OBJECT,"post"); wp_update_post(array("ID"=>$p->ID,"post_content"=>"B edit $n '$R' ".home_url("/z")));} wp_insert_post(array("post_title"=>"Sync new on B","post_name"=>"sync-new-on-b","post_status"=>"publish","post_content"=>home_url("/new"))); wp_delete_post(get_page_by_path("seed-post-5",OBJECT,"post")->ID,true);' >/dev/null
wpa eval 'foreach(array(3,4) as $n){$p=get_page_by_path("seed-post-$n",OBJECT,"post"); wp_update_post(array("ID"=>$p->ID,"post_content"=>"A edit $n '$R'"));}' >/dev/null
OUT="$OUT
$(wpb eval-file $P/sync2.php)"
echo "$OUT"
PASS=$(echo "$OUT" | grep -c '^PASS'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
eq "updated post has A's URL" "$(wpa eval 'echo get_page_by_path("seed-post-2",OBJECT,"post")->post_content;')" "B edit 2 $R http://sitea.localtest.me:8081/z"
eq "A's own edit kept" "$(wpa eval 'echo get_page_by_path("seed-post-3",OBJECT,"post")->post_content;')" "A edit 3 $R"
eq "deleted post went to Trash on A" "$(wpa eval 'echo count(get_posts(array("post_status"=>"trash","post_type"=>"post","title"=>"Seed post 5","numberposts"=>-1)));')" "1"
summary
