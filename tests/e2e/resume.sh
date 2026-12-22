#!/usr/bin/env bash
# Scenario: a job killed mid-transfer resumes from its cursor and finishes with exact counts.
. "$(dirname "$0")/lib.sh"
wpb option update sitecourier_settings '{"rows_per_batch":10,"time_budget":5}' --format=json >/dev/null
( "$DEV/wp" b sitecourier migrate 1 --direction=push --db --tables=seed_parent,seed_child --yes >/tmp/sf-resume.log 2>&1 & echo $! >/tmp/sf-resume.pid )
sleep 6
docker ps -q --filter name=${COMPOSE_PROJECT_NAME:-dev}-cli-b-run | xargs -r docker kill >/dev/null
JOB=$(grep -o 'Running job #[0-9]*' /tmp/sf-resume.log | tr -dc 0-9)
ST=$(wpb sitecourier job "$JOB")
has "job interrupted mid-run" "$ST" '"status": "running"'
ROWS=$(echo "$ST" | grep -o '"rows_done": [0-9]*' | tr -dc 0-9)
[ "${ROWS:-0}" -gt 0 ] && ok "rows were transferred before kill ($ROWS)" || bad "rows before kill" "$ROWS"
sleep 70  # stale lock (budget + 60 s) expires
out=$(wpb sitecourier run "$JOB")
has "resumed job completes" "$out" "completed."
eq "parent rows exact on A" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_parent");')" "$(wpb eval 'global $wpdb; echo $wpdb->get_var("select count(*) from bx_seed_parent");')"
eq "child rows exact on A (no duplicates)" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_child");')" "$(wpb eval 'global $wpdb; echo $wpdb->get_var("select count(*) from bx_seed_child");')"
wpb option delete sitecourier_settings >/dev/null
summary
