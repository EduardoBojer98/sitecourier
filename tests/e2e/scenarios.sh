#!/usr/bin/env bash
# Selective migration, dry run, mirror, manual backup/restore, connection lifecycle, approvals, schedules.
. "$(dirname "$0")/lib.sh"
UP=/var/www/html/wp-content/uploads
C=/var/www/html/wp-content
snap() { wpa eval 'global $wpdb; echo md5(serialize(array($wpdb->get_results("select ID,post_title,post_content from wp_posts order by ID"), $wpdb->get_results("select option_name,option_value from wp_options where option_name not like \"%transient%\" and option_name not like \"siteferry%\" and option_name<>\"cron\" order by option_name"))));'; }
wpa eval "update_option('a_marker','keep');" >/dev/null

echo "== dry run changes nothing"
T1=$(wpa eval 'global $wpdb; echo count($wpdb->get_col("show tables like \"sf%\""));'); S1=$(snap); F1=$(wpa eval "echo count(glob('$UP/2026/12/*'));")
has "dry run completes" "$(wpb siteferry migrate 1 --direction=push --db --files=uploads,themes,plugins --dry-run)" "completed."
eq "destination DB identical after dry run" "$(snap)" "$S1"
eq "destination files identical after dry run" "$(wpa eval "echo count(glob('$UP/2026/12/*'));")" "$F1"
eq "no tables created by dry run" "$(wpa eval 'global $wpdb; echo count($wpdb->get_col("show tables like \"sf%\""));')" "$T1"

echo "== themes only / plugins only"
wpb eval "wp_mkdir_p('$C/themes/sf-test-theme'); file_put_contents('$C/themes/sf-test-theme/style.css', \"/*\nTheme Name: SF Test\n*/\"); file_put_contents('$C/themes/sf-test-theme/index.php', '<?php // t'); wp_mkdir_p('$C/plugins/sf-test-plugin'); file_put_contents('$C/plugins/sf-test-plugin/sf-test-plugin.php', \"<?php\n/* Plugin Name: SF Test Plugin */\");" >/dev/null
has "themes-only push" "$(wpb siteferry migrate 1 --direction=push --files=themes --yes)" "completed."
eq "theme arrived" "$(wpa theme is-installed sf-test-theme && echo yes)" "yes"
eq "database untouched by themes-only" "$(wpa option get a_marker)" "keep"
has "plugins-only push" "$(wpb siteferry migrate 1 --direction=push --files=plugins --yes)" "completed."
eq "plugin arrived" "$(wpa plugin is-installed sf-test-plugin && echo yes)" "yes"
eq "migrated plugin NOT activated" "$(wpa plugin is-active sf-test-plugin && echo active || echo inactive)" "inactive"
eq "SiteFerry's own directory never written" "$(wpa eval "echo (int) file_exists('$C/plugins/siteferry/sf-test-plugin.php');")" "0"

echo "== database only, selected table"
wpb eval 'global $wpdb; $wpdb->query("update bx_seed_nopk set a=\"changed\" where a=\"r1\"");' >/dev/null
has "single-table push" "$(wpb siteferry migrate 1 --direction=push --db --tables=seed_nopk --yes)" "completed."
eq "selected table updated" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_nopk where a=\"changed\"");')" "1"
eq "other tables untouched" "$(wpa option get a_marker)" "keep"

echo "== media only with mirror"
M=mirror-$RANDOM.txt
wpb eval "file_put_contents('$UP/$M','m');" >/dev/null
wpb siteferry migrate 1 --direction=push --files=uploads --yes >/dev/null
eq "mirror fixture arrived" "$(wpa eval "echo (int) file_exists('$UP/$M');")" "1"
wpb eval "unlink('$UP/$M');" >/dev/null
has "mirror push" "$(wpb siteferry migrate 1 --direction=push --files=uploads --mirror --yes)" "completed."
eq "file deleted on source is removed on destination" "$(wpa eval "echo (int) file_exists('$UP/$M');")" "0"
eq "removed file kept in destination backup" "$(wpa eval "echo count(glob(WP_CONTENT_DIR.'/siteferry-storage-*/backup/*/uploads/$M'));")" "1"

echo "== manual backup and restore (site A)"
wpa option update a_marker before >/dev/null
has "manual backup" "$(wpa siteferry backup --tables=options --roots=themes --label=manual-test)" "completed."
BID=$(wpa siteferry backups --format=json | grep -B1 -A3 '"kind": "manual"' | grep -o '"id": [0-9]*' | head -1 | tr -dc 0-9)
wpa option update a_marker after >/dev/null
has "restore manual backup" "$(wpa siteferry restore $BID --yes)" "completed."
eq "option restored" "$(wpa option get a_marker)" "before"
eq "SiteFerry still active after restore" "$(wpa plugin is-active siteferry && echo yes)" "yes"

echo "== connection lifecycle and scopes"
wpa eval 'global $wpdb; $wpdb->query("delete from wp_options where option_name like \"%siteferry_rl_%\"");' >/dev/null
K=$(wpa siteferry key --scopes=db:read,files:read)
BAD=$(echo "$K" | sed 's/.$/X/')
for i in 1 2 3 4 5; do wpb siteferry connect "$BAD" >/dev/null; done
has "code burned after 5 wrong tries" "$(wpb siteferry connect "$K")" "Pairing failed"
AID=$(wpa siteferry envs --format=json | grep -o '"id": [0-9]*' | head -1 | tr -dc 0-9)
has "re-pairing onto an active connection refused" "$(K2=$(wpa siteferry key --scopes=db:read) && wpb siteferry connect "$K2" --name='Site A')" "Pairing failed"
wpa siteferry revoke $AID >/dev/null  # an active connection must be revoked before the same site can pair again
K=$(wpa siteferry key --scopes=db:read,files:read)
has "read-only pairing accepted" "$(wpb siteferry connect "$K" --name='Site A')" "Requested connection"
has "pending until approved" "$(wpb siteferry ping 1)" "pending"
AID=$(wpa siteferry envs --format=json | grep -o '"id": [0-9]*' | head -1 | tr -dc 0-9)
wpa siteferry approve $AID >/dev/null
has "active after approval" "$(wpb siteferry ping 1)" "active"
has "push refused by scope" "$(wpb siteferry migrate 1 --direction=push --db --yes)" "did not grant"
has "pull allowed by read scope" "$(wpb siteferry migrate 1 --direction=pull --db --tables=seed_nopk --yes)" "completed."
wpa siteferry revoke $AID >/dev/null
has "revoked connection rejected" "$(wpb siteferry ping 1)" "revoked"
wpa eval "update_option('siteferry_pairing', array('hash'=>SiteFerry\Security::hash('x'),'expires'=>time()-1,'scopes'=>array('db:read'),'tries'=>0));" >/dev/null
has "expired code rejected" "$(wpb siteferry connect "$(wpb eval 'echo "sf1.".rtrim(strtr(base64_encode(json_encode(array("u"=>"http://sitea.localtest.me:8081","c"=>"x"))),"+/","-_"),"=");')")" "Pairing failed"
wpa eval 'global $wpdb; $wpdb->query("delete from wp_options where option_name like \"%siteferry_rl_%\"");' >/dev/null  # per-IP pairing limit (10 per 15 min) is exercised above
K=$(wpa siteferry key --scopes=db:read,db:write,files:read,files:write,backup) && wpb siteferry connect "$K" --name='Site A' --type=staging >/dev/null && wpa siteferry approve $AID >/dev/null
has "full access restored" "$(wpb siteferry ping 1)" "active"

echo "== production approval"
wpb eval 'global $wpdb; $wpdb->update($wpdb->prefix."siteferry_environments", array("env_type"=>"production"), array("id"=>1)); SiteFerry\Settings::save(array("production_approval"=>true));' >/dev/null
JID=$(wpb eval '$j = SiteFerry\Jobs::create(array("type"=>"migrate","env_id"=>1,"direction"=>"push","components"=>array("db"=>true),"confirm"=>"sitea.localtest.me"), 1); echo $j["id"], " ", $j["status"];')
has "production push waits for approval" "$JID" "awaiting_approval"
J=${JID%% *}
has "creator cannot self-approve" "$(wpb eval "\$r = SiteFerry\Jobs::action($J, 'approve', 1); echo is_wp_error(\$r) ? \$r->get_error_message() : 'approved';")" "Another administrator"
wpb user create admin2 a2@example.test --role=administrator --user_pass=x >/dev/null 2>&1
has "second admin approves" "$(wpb eval "\$r = SiteFerry\Jobs::action($J, 'approve', get_user_by('login','admin2')->ID); echo is_wp_error(\$r) ? \$r->get_error_message() : \$r['status'];")" "pending"
wpb siteferry job_action cancel $J >/dev/null
has "unconfirmed push refused server-side" "$(wpb eval '$j = SiteFerry\Jobs::create(array("type"=>"migrate","env_id"=>1,"direction"=>"push","components"=>array("db"=>true),"confirm"=>"wrong"), 1); echo is_wp_error($j) ? $j->get_error_message() : "created";')" "type the destination domain"
wpb eval 'global $wpdb; $wpdb->update($wpdb->prefix."siteferry_environments", array("env_type"=>"staging"), array("id"=>1)); SiteFerry\Settings::save(array("production_approval"=>false));' >/dev/null

echo "== scheduled profile"
has "schedule needs typed confirmation" "$(wpb eval '$p = SiteFerry\Profiles::save(array("name"=>"Nightly","schedule"=>"daily","params"=>array("env_id"=>1,"direction"=>"push","components"=>array("db"=>true,"tables"=>array("seed_nopk")))));echo is_wp_error($p) ? $p->get_error_message() : "saved";')" "type the destination domain"
PID=$(wpb eval '$p = SiteFerry\Profiles::save(array("name"=>"Nightly","schedule"=>"daily","confirm"=>"sitea.localtest.me","params"=>array("env_id"=>1,"direction"=>"push","components"=>array("db"=>true,"tables"=>array("seed_nopk"))))); echo $p["id"];')
wpb eval 'SiteFerry\Profiles::run_due();' >/dev/null
SJ=$(wpb siteferry jobs --format=json | grep -o '"id": [0-9]*' | head -1 | tr -dc 0-9)
has "due profile started a job" "$(wpb siteferry job $SJ)" "\"profile_id\": \"$PID\""
has "scheduled job runs to completion" "$(wpb siteferry run $SJ)" "completed."
wpb eval "SiteFerry\Profiles::delete($PID);" >/dev/null
summary
