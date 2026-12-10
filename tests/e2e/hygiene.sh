#!/usr/bin/env bash
# Destination hygiene: keeps blog_public, skips transients, no stray .maintenance, backup/restore round-trip.
. "$(dirname "$0")/lib.sh"
mnt() { echo "$1: $("$DEV/wp" "$1" eval 'echo file_exists(ABSPATH.".maintenance")?"yes":"no";' 2>&1)"; }

A0=$(wpa option get blog_public); B0=$(wpb option get blog_public)
wpb option update blog_public 0 >/dev/null; wpa option update blog_public 1 >/dev/null
wpb eval 'set_transient("hyg_t","x",3600);' >/dev/null
eq "A lacks the transient" "$(wpa eval 'echo false===get_transient("hyg_t")?"no":"yes";')" "no"

echo "== push DB B -> A"
has "push completes" "$(wpb sitecourier migrate 1 --direction=push --db --yes)" "completed."
eq "A keeps blog_public" "$(wpa option get blog_public)" "1"
eq "transient not migrated" "$(wpa eval 'echo false===get_transient("hyg_t")?"no":"yes";')" "no"
eq "no .maintenance on A" "$(mnt a)" "a: no"
eq "no .maintenance on B" "$(mnt b)" "b: no"

echo "== pull DB A -> B"
wpb option update blog_public 0 >/dev/null
has "pull completes" "$(wpb sitecourier migrate 1 --direction=pull --db --yes)" "completed."
eq "B keeps blog_public" "$(wpb option get blog_public)" "0"
eq "no .maintenance on B after pull" "$(mnt b)" "b: no"
wpb core update-db >/dev/null

echo "== manual backup and restore (site B)"
wpb option update hyg_marker before >/dev/null
has "backup" "$(wpb sitecourier backup --tables=options --label=hygiene)" "completed."
BID=$(wpb sitecourier backups --format=json | grep -B1 -A3 '"kind": "manual"' | grep -o '"id": [0-9]*' | head -1 | tr -dc 0-9)
wpb option update hyg_marker after >/dev/null
has "restore" "$(wpb sitecourier restore "$BID" --yes)" "completed."
eq "marker restored" "$(wpb option get hyg_marker)" "before"
eq "SiteCourier active on B" "$(wpb plugin is-active sitecourier && echo yes)" "yes"

wpb option delete hyg_marker >/dev/null; wpb eval 'delete_transient("hyg_t");' >/dev/null
wpa option update blog_public "$A0" >/dev/null; wpb option update blog_public "$B0" >/dev/null
summary
