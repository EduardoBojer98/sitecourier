#!/usr/bin/env bash
# Sync v2 (0.4.0, ADR-014): path keys, ID remapping, unmapped references, object meta, ambiguity, snapshot backup
# and restore, kses under DISALLOW_UNFILTERED_HTML, refusal of 0.3.x-style calls. Push B -> A, env 1.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
MU=/var/www/html/wp-content/mu-plugins/sc-e2e-sync-v2.php
CLEAN='global $wpdb; foreach($wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_name LIKE \"sc2-%\"") as $id) wp_delete_post($id,true); delete_option("sc_test_disallow");'
cleanup() {
  wpa eval "$CLEAN @unlink('$MU');" >/dev/null
  wpb eval "$CLEAN"' $b=(array)get_option("sitecourier_sync2_1_push",array()); foreach(array_keys($b) as $k){ if(0===strpos($k,"sc2-")) unset($b[$k]); } update_option("sitecourier_sync2_1_push",$b,false);' >/dev/null
}
cleanup
# Destination-side spec: two allow-listed ID fields; the kses switch is read from an option.
wpa eval "wp_mkdir_p(dirname('$MU')); file_put_contents('$MU', '<?php // SiteCourier e2e sync_v2, removed by the test.
add_filter(\"sitecourier_sync_id_meta\", function (\$l) { return array_merge(\$l, array(\"sc_related\", \"sc_list\")); });
if (get_option(\"sc_test_disallow\") && ! defined(\"DISALLOW_UNFILTERED_HTML\")) { define(\"DISALLOW_UNFILTERED_HTML\", true); }
// Stand-in ACF API (A only): one relationship field and one text field, defined by the destination.
if (! function_exists(\"acf_get_field_groups\")) { function acf_get_field_groups() { return array(array(\"key\" => \"group_sc2\")); } }
if (! function_exists(\"acf_get_fields\")) { function acf_get_fields(\$g) { return array(array(\"key\" => \"field_sc2rel\", \"type\" => \"relationship\"), array(\"key\" => \"field_sc2text\", \"type\" => \"text\")); } }
');" >/dev/null
# Two posts holding one key on A: inserted, then given the same slug directly.
wpa eval 'global $wpdb; $a=wp_insert_post(array("post_title"=>"dup1","post_name"=>"sc2-dup","post_status"=>"publish")); $b=wp_insert_post(array("post_title"=>"dup2","post_name"=>"sc2-dup-x","post_status"=>"publish")); $wpdb->update($wpdb->posts,array("post_name"=>"sc2-dup"),array("ID"=>$b)); clean_post_cache($b);' >/dev/null
wpb eval-file $P/sync_v2.php setup >/dev/null

OUT=$(wpb eval-file $P/sync_v2.php first)
echo "$OUT" | grep -v '^RESULT'
B1=$(echo "$OUT" | sed -n 's/^BACKUP //p')
eq "child pages keep their own content on A" "$(wpa eval 'echo get_page_by_path("sc2-about/sc2-team",OBJECT,"page")->post_content, "|", get_page_by_path("sc2-careers/sc2-team",OBJECT,"page")->post_content;')" "about team|careers team"
eq "related ID remapped to A's post" "$(wpa eval '$r=get_page_by_path("sc2-rel",OBJECT,"post"); $t=get_page_by_path("sc2-target",OBJECT,"post"); echo get_post_meta($r->ID,"sc_related",true)===(string)$t->ID ? "ok" : get_post_meta($r->ID,"sc_related",true)." vs ".$t->ID;')" "ok"
eq "serialized ID list remapped (second pass)" "$(wpa eval '$r=get_page_by_path("sc2-rel",OBJECT,"post"); $a=get_page_by_path("sc2-target",OBJECT,"post")->ID; $b=get_page_by_path("sc2-target-two",OBJECT,"post")->ID; echo array_map("intval",(array)get_post_meta($r->ID,"sc_list",true))===array($a,$b) ? "ok" : "bad";')" "ok"
SRCT2=$(echo "$OUT" | sed -n 's/^SRCT2 //p')
eq "ACF relationship (A's definition) remapped, ACF text field left as is" "$(wpa eval '$p=get_page_by_path("sc2-acf",OBJECT,"post"); $t=get_page_by_path("sc2-target-two",OBJECT,"post")->ID; echo array_map("intval",(array)get_post_meta($p->ID,"sc2_rel",true))===array($t) ? "rel-ok" : "rel-bad", "|", get_post_meta($p->ID,"sc2_text",true);')" "rel-ok|$SRCT2"
eq "object meta not stored on A, plain meta is" "$(wpa eval '$o=get_page_by_path("sc2-obj",OBJECT,"post"); echo metadata_exists("post",$o->ID,"sc_obj")?"obj":"none", "|", get_post_meta($o->ID,"sc_plain",true);')" "none|ok"
eq "acknowledged unmapped field is empty on A" "$(wpa eval '$u=get_page_by_path("sc2-unmapped",OBJECT,"post"); echo "[".get_post_meta($u->ID,"sc_related",true)."]";')" "[]"
eq "sync backup recorded on A" "$(wpa eval "echo SiteCourier\\Backups::get($B1)['kind'] ?? 'none';")" "sync"

OUT2=$(wpb eval-file $P/sync_v2.php update)
echo "$OUT2" | grep -E '^(PASS|FAIL)'
B2=$(echo "$OUT2" | sed -n 's/^BACKUP //p')
eq "update reached A" "$(wpa eval 'echo get_page_by_path("sc2-target",OBJECT,"post")->post_content;')" "v2"
wpa eval "\$r=SiteCourier\\Backups::restore($B2, microtime(true)+30); echo empty(\$r['done'])?'notdone':'done';" >/dev/null
eq "restore put the old content back" "$(wpa eval 'echo get_page_by_path("sc2-target",OBJECT,"post")->post_content;')" "v1"
eq "restore moved the post the sync created to Trash" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("SELECT post_status FROM {$wpdb->posts} WHERE post_name LIKE \"sc2-late%\" LIMIT 1");')" "trash"
eq "restore left a pre-restore backup" "$(wpa eval "echo SiteCourier\\Backups::get($B2)['status'];")" "restored"

# IDs inside post content (ADR-014 addendum). A gets the same files and reusable block first, after two filler
# posts, so its IDs differ from B's.
AIDS=$(wpa eval 'wp_insert_post(array("post_title"=>"f","post_name"=>"sc2-fill1")); wp_insert_post(array("post_title"=>"f","post_name"=>"sc2-fill2"));
$m=function($n,$f,$t){ return wp_insert_attachment(array("post_title"=>$n,"post_name"=>$n,"post_mime_type"=>$t,"post_status"=>"inherit"),$f); };
$ids=array($m("sc2-pic","2026/12/sc2-pic.jpg","image/jpeg"), $m("sc2-pic2","2026/12/sc2-pic2.jpg","image/jpeg"), $m("sc2-doc","2026/12/sc2-doc.pdf","application/pdf"), wp_insert_post(array("post_title"=>"SC2 Pattern","post_name"=>"sc2-pattern","post_type"=>"wp_block","post_status"=>"publish")));
echo implode(",",$ids);')
OUT5=$(wpb eval-file $P/sync_v2.php content)
echo "$OUT5" | grep -E '^(PASS|FAIL)'
BIDS=$(echo "$OUT5" | sed -n 's/^B \[\(.*\)\]/\1/p')
[ "$AIDS" != "$BIDS" ] && ok "A and B hold the files under different IDs ($AIDS vs $BIDS)" || bad "IDs differ" "$AIDS = $BIDS"
IFS=, read -r PIC PIC2 DOC PAT <<<"$AIDS"
IFS=, read -r BPIC _ _ _ <<<"$BIDS"
C=$(wpa eval 'echo get_page_by_path("sc2-blocks",OBJECT,"post")->post_content;')
has "image block id remapped" "$C" "<!-- wp:image {\"id\":$PIC,\"sizeSlug\":\"large\"} -->"
has "wp-image class remapped" "$C" "class=\"wp-image-$PIC\""
has "gallery ids remapped" "$C" "<!-- wp:gallery {\"ids\":[$PIC,$PIC2]} -->"
has "file block id remapped" "$C" "<!-- wp:file {\"id\":$DOC,"
has "cover block id remapped" "$C" "<!-- wp:cover {\"id\":$PIC2,"
has "media-text mediaId remapped" "$C" "<!-- wp:media-text {\"mediaId\":$PIC,"
has "reusable block ref remapped" "$C" "<!-- wp:block {\"ref\":$PAT} /-->"
has "IDs in plain text untouched" "$C" "<p>id $BPIC in text stays</p>"
eq "parse_blocks on A reads the remapped IDs" "$(wpa eval '$b=parse_blocks(get_page_by_path("sc2-blocks",OBJECT,"post")->post_content); echo $b[0]["attrs"]["id"], ",", $b[5]["attrs"]["ref"];')" "$PIC,$PAT"
eq "acknowledged unmapped block ID and class removed" "$(wpa eval 'echo get_page_by_path("sc2-blocks-un",OBJECT,"post")->post_content;')" '<!-- wp:image {"align":"wide"} --><figure><img class="size-full"/></figure><!-- /wp:image -->'

wpa eval 'update_option("sc_test_disallow", 1);' >/dev/null
OUT3=$(wpb eval-file $P/sync_v2.php kses)
echo "$OUT3" | grep -E '^(PASS|FAIL)'
eq "DISALLOW_UNFILTERED_HTML: script removed on A" "$(wpa eval 'echo false===strpos(get_page_by_path("sc2-kses",OBJECT,"post")->post_content,"<script")?"clean":"script";')" "clean"
OUT4="$(wpb eval-file $P/sync_v2.php old)
$(wpb eval-file $P/sync_v2.php defer)
$(wpb eval-file $P/sync_v2.php trash)"
echo "$OUT4" | grep -E '^(PASS|FAIL)'
eq "post pointing at the skipped target has an empty field on A" "$(wpa eval 'echo "[".get_post_meta(get_page_by_path("sc2-rel-two",OBJECT,"post")->ID,"sc_related",true)."]";')" "[]"
eq "trashed child and parent are in Trash on A" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=\"page\" AND post_status=\"trash\" AND (post_name LIKE \"sc2-about%\" OR (post_name LIKE \"sc2-team%\" AND post_content=\"about team\"))");')" "2"

ALL="$OUT
$OUT2
$OUT3
$OUT4
$OUT5"
PASS=$((PASS + $(echo "$ALL" | grep -c '^PASS'))); FAIL=$((FAIL + $(echo "$ALL" | grep -c '^FAIL')))
for id in $B1 $B2; do wpa eval "SiteCourier\\Backups::delete($id);" >/dev/null; done
cleanup
summary
