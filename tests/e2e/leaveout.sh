#!/usr/bin/env bash
# Leave-out options: skip spam comments, skip revisions, copy tables empty (push, pull, dry run, CLI, validation).
# Run under flock (it migrates both sites).
. "$(dirname "$0")/lib.sh"
M=LOTEST
seed() { # $1 = wpa|wpb; creates a post+revision+meta and a comment+spam comment+meta, and the lo_log table with rows.
	"$1" eval "global \$wpdb; \$id = wp_insert_post(array('post_title'=>'$M normal','post_status'=>'publish')); add_post_meta(\$id,'lo_keep','1');
	\$r = wp_insert_post(array('post_title'=>'$M revision','post_type'=>'revision','post_status'=>'inherit','post_parent'=>\$id,'post_name'=>\$id.'-revision-v1')); \$wpdb->insert(\$wpdb->postmeta, array('post_id'=>\$r,'meta_key'=>'lo_rev','meta_value'=>'1'));
	\$c = wp_insert_comment(array('comment_post_ID'=>\$id,'comment_content'=>'$M ham','comment_approved'=>'1')); add_comment_meta(\$c,'lo_keep','1');
	\$s = wp_insert_comment(array('comment_post_ID'=>\$id,'comment_content'=>'$M spam','comment_approved'=>'spam')); add_comment_meta(\$s,'lo_spam','1');
	\$wpdb->query('DROP TABLE IF EXISTS '.\$wpdb->prefix.'lo_log'); \$wpdb->query('CREATE TABLE '.\$wpdb->prefix.'lo_log (id INT AUTO_INCREMENT PRIMARY KEY, msg VARCHAR(20))'); \$wpdb->query('INSERT INTO '.\$wpdb->prefix.'lo_log (msg) VALUES (\'a\'),(\'b\'),(\'c\')');" >/dev/null
}
clean() {
	"$1" eval "global \$wpdb; \$wpdb->query(\"DELETE FROM {\$wpdb->posts} WHERE post_title LIKE '$M%'\"); \$wpdb->query(\"DELETE FROM {\$wpdb->postmeta} WHERE meta_key IN ('lo_keep','lo_rev')\"); \$wpdb->query(\"DELETE FROM {\$wpdb->comments} WHERE comment_content LIKE '$M%'\"); \$wpdb->query(\"DELETE FROM {\$wpdb->commentmeta} WHERE meta_key IN ('lo_keep','lo_spam')\"); \$wpdb->query('DROP TABLE IF EXISTS '.\$wpdb->prefix.'lo_log');" >/dev/null
}
# counts: normal posts, revisions, revision meta, ham, spam, spam meta, kept comment meta, post meta kept, lo_log rows (-1 = table missing)
counts() {
	"$1" eval "global \$wpdb; \$q = function(\$s){ global \$wpdb; return (int) \$wpdb->get_var(\$s); }; \$t = \$wpdb->prefix.'lo_log';
	echo implode(',', array(\$q(\"SELECT COUNT(*) FROM {\$wpdb->posts} WHERE post_title='$M normal'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->posts} WHERE post_title='$M revision'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->postmeta} WHERE meta_key='lo_rev'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->comments} WHERE comment_content='$M ham'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->comments} WHERE comment_content='$M spam'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->commentmeta} WHERE meta_key='lo_spam'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->commentmeta} WHERE meta_key='lo_keep'\"), \$q(\"SELECT COUNT(*) FROM {\$wpdb->postmeta} WHERE meta_key='lo_keep'\"), \$wpdb->get_var(\"SHOW TABLES LIKE '\$t'\") ? \$q(\"SELECT COUNT(*) FROM \$t\") : -1));" | tail -1
}
last_report() { wpb eval 'echo wp_json_encode(SiteCourier\Jobs::get(SiteCourier\Jobs::all(array("limit"=>1))[0]["id"])["report"]["left_out"] ?? null);' | tail -1; }
trap 'clean wpa; clean wpb; wpb core update-db >/dev/null' EXIT
clean wpa; clean wpb

echo "== push from B to A, nothing left out (control)"
seed wpb
out=$(wpb sitecourier migrate 1 --direction=push --db --yes)
has "control push completes" "$out" "completed."
eq "everything copied: post,rev,revmeta,ham,spam,spammeta,hammeta,postmeta,log" "$(counts wpa)" "1,1,1,1,1,1,1,1,3"

echo "== push --skip-spam"
out=$(wpb sitecourier migrate 1 --direction=push --db --skip-spam --yes)
has "skip-spam push completes" "$out" "completed."
eq "spam and its meta absent; rest intact" "$(counts wpa)" "1,1,1,1,0,0,1,1,3"

echo "== push --skip-revisions"
out=$(wpb sitecourier migrate 1 --direction=push --db --skip-revisions --yes)
has "skip-revisions push completes" "$out" "completed."
eq "revision and its meta absent; rest intact" "$(counts wpa)" "1,0,0,1,1,1,1,1,3"

echo "== push --empty-tables"
out=$(wpb sitecourier migrate 1 --direction=push --db --empty-tables=lo_log --yes)
has "empty-tables push completes" "$out" "completed."
eq "lo_log exists but empty; rest intact" "$(counts wpa)" "1,1,1,1,1,1,1,1,0"
eq "source rows untouched" "$(counts wpb)" "1,1,1,1,1,1,1,1,3"

echo "== push with all three options"
out=$(wpb sitecourier migrate 1 --direction=push --db --skip-spam --skip-revisions --empty-tables=lo_log --yes)
has "combined push completes" "$out" "completed."
eq "all three applied" "$(counts wpa)" "1,0,0,1,0,0,1,1,0"

echo "== dry run reports what is left out"
out=$(wpb sitecourier migrate 1 --direction=push --db --skip-spam --skip-revisions --empty-tables=lo_log --dry-run)
has "dry run completes" "$out" "completed."
has "dry run report lists the options" "$(last_report)" '"skip_spam":true,"skip_revisions":true,"empty":["lo_log"]'
eq "dry run changed nothing" "$(counts wpa)" "1,0,0,1,0,0,1,1,0"

echo "== validation"
out=$(wpb sitecourier migrate 1 --direction=push --db --empty-tables=no_such_table --yes)
has "unknown table refused" "$out" "Unknown table to copy empty: no_such_table"
out=$(wpb sitecourier migrate 1 --direction=push --db --empty-tables='bad;name' --yes)
has "invalid table name refused" "$out" "Invalid table name"

echo "== pull from A to B"
clean wpa; clean wpb; seed wpa
out=$(wpb sitecourier migrate 1 --direction=pull --db --skip-revisions --yes)
has "skip-revisions pull completes" "$out" "completed."
wpb core update-db >/dev/null
eq "revision absent on B, rest intact" "$(counts wpb)" "1,0,0,1,1,1,1,1,3"
out=$(wpb sitecourier migrate 1 --direction=pull --db --skip-spam --empty-tables=lo_log --yes)
has "skip-spam + empty pull completes" "$out" "completed."
wpb core update-db >/dev/null
eq "spam absent and lo_log empty on B" "$(counts wpb)" "1,1,1,1,0,0,1,1,0"
summary
