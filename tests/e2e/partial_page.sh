#!/usr/bin/env bash
# R-11 (0.4.0): a page that only partly landed in a staged table is repaired (that table is copied again), not fatal.
. "$(dirname "$0")/lib.sh"
wpb option update sitecourier_settings '{"rows_per_batch":10,"time_budget":5}' --format=json >/dev/null
( "$DEV/wp" b sitecourier migrate 1 --direction=push --db --tables=seed_parent,seed_child --yes >/tmp/sf-partial.log 2>&1 & echo $! >/tmp/sf-partial.pid )
sleep 8
docker ps -q --filter name=${COMPOSE_PROJECT_NAME:-dev}-cli-b-run | xargs -r docker kill >/dev/null
JOB=$(grep -o 'Running job #[0-9]*' /tmp/sf-partial.log | tr -dc 0-9)
# Current staged table and how many rows B believes it sent; release the dead runner's lock.
INFO=$(wpb eval '$j = SiteCourier\Jobs::get('"$JOB"'); $st = $j["state"]["db"]; $s = $j["state"]["plan"]["tables"][$st["i"]]["suffix"] ?? ""; echo $j["stage"], " ", $j["job_key"], " ", $s, " ", (int) ($st["sent"][$s] ?? 0); global $wpdb; $wpdb->update(SiteCourier\Schema::table("jobs"), array("locked_until" => 0, "lock_token" => null), array("id" => '"$JOB"'));')
read -r STAGE KEY SUF SENT <<<"$INFO"
eq "job stopped while copying tables" "$STAGE" "exporting"
[ "${SENT:-0}" -gt 3 ] && ok "rows staged before the kill ($SUF: $SENT)" || bad "rows staged before the kill" "$INFO"
# Make the staged table disagree with B's count, as after a page that only partly landed.
wpa eval 'global $wpdb; $t = SiteCourier\Db::key_table("t", "'"$KEY"'", "'"$SUF"'"); $wpdb->query($wpdb->prepare("DELETE FROM %i LIMIT 3", $t));' >/dev/null
wpb eval 'global $wpdb; $t = SiteCourier\Schema::table("jobs"); $j = SiteCourier\Jobs::get('"$JOB"'); $j["state"]["db"]["pending"] = array("next" => $j["state"]["db"]["cursor"], "n" => 10, "done" => false); $wpdb->update($t, array("state" => wp_json_encode($j["state"])), array("id" => '"$JOB"'));' >/dev/null
out=$(wpb sitecourier run "$JOB")
has "job completes after the repair" "$out" "completed."
has "table was copied again (logged)" "$(wpb eval 'global $wpdb; echo $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE job_id = %d AND event = %s", SiteCourier\Schema::table("log"), '"$JOB"', "job_table_restaged"));')" "1"
eq "parent rows exact on A" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_parent");')" "$(wpb eval 'global $wpdb; echo $wpdb->get_var("select count(*) from bx_seed_parent");')"
eq "child rows exact on A" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_child");')" "$(wpb eval 'global $wpdb; echo $wpdb->get_var("select count(*) from bx_seed_child");')"
wpb option delete sitecourier_settings >/dev/null
summary
