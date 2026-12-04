#!/usr/bin/env bash
# Scenario: push overwrites destination content and files; rollback restores both exactly.
. "$(dirname "$0")/lib.sh"
UP=/var/www/html/wp-content/uploads
# Idempotent: earlier pulls may have copied A's marker to B, and earlier pushes may have left B's file on A.
wpb eval "foreach (get_posts(array('title'=>'Only on A','post_type'=>'post','post_status'=>'any','numberposts'=>-1)) as \$p) wp_delete_post(\$p->ID, true);" >/dev/null
wpa eval "foreach (get_posts(array('title'=>'Only on A','post_type'=>'post','post_status'=>'any','numberposts'=>-1)) as \$p) wp_delete_post(\$p->ID, true); @unlink('$UP/new-from-b.txt');" >/dev/null
wpa eval "wp_insert_post(array('post_title'=>'Only on A','post_status'=>'publish')); file_put_contents('$UP/2026/12/file-1.bin','A-version'); file_put_contents('$UP/only-a.txt','keep');" >/dev/null
wpb eval "file_put_contents('$UP/new-from-b.txt','new');" >/dev/null
BEFORE=$(wpa eval "echo md5_file('$UP/2026/12/file-1.bin');")
out=$(wpb sitecourier migrate 1 --direction=push --db --files=uploads --yes)
has "push completes" "$out" "completed."
JOB=$(echo "$out" | grep -o 'Job #[0-9]*' | tail -1 | tr -dc 0-9)
eq "A marker post gone after push" "$(wpa post list --title='Only on A' --format=count)" "0"
eq "new file arrived" "$(wpa eval "echo file_get_contents('$UP/new-from-b.txt');")" "new"
eq "A-only file kept without --mirror" "$(wpa eval "echo file_get_contents('$UP/only-a.txt');")" "keep"
out=$(wpb sitecourier rollback "$JOB" --yes)
has "rollback completes" "$out" "completed."
eq "A marker post restored" "$(wpa post list --title='Only on A' --format=count)" "1"
eq "replaced file restored" "$(wpa eval "echo md5_file('$UP/2026/12/file-1.bin');")" "$BEFORE"
eq "file created by push removed" "$(wpa eval "echo (int) file_exists('$UP/new-from-b.txt');")" "0"
eq "home URL still A" "$(wpa option get home)" "http://sitea.localtest.me:8081"
has "pre-restore backup recorded" "$(wpa sitecourier backups)" "pre-restore"
summary
