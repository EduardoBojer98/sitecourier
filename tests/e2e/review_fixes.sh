#!/usr/bin/env bash
# 0.4.0 review fixes: a db_swap the destination refuses leaves the job cancellable (no stale "swapping" flag);
# resuming a job whose plan is still in its state JSON (created before the plan column) keeps the plan.
. "$(dirname "$0")/lib.sh"
wpb option update sitecourier_settings '{"rows_per_batch":10,"time_budget":5}' --format=json >/dev/null
( "$DEV/wp" b sitecourier migrate 1 --direction=push --db --tables=seed_parent,seed_child --yes >/tmp/sf-review.log 2>&1 & echo $! >/tmp/sf-review.pid )
sleep 8
docker ps -q --filter name=${COMPOSE_PROJECT_NAME:-dev}-cli-b-run | xargs -r docker kill >/dev/null
JOB=$(grep -o 'Running job #[0-9]*' /tmp/sf-review.log | tr -dc 0-9)
[ -n "$JOB" ] && ok "job #$JOB started" || bad "job started" "$(cat /tmp/sf-review.log)"
# Jump to the import stage with seed_child not (fully) staged: A must refuse the swap and change nothing.
wpb eval 'global $wpdb; $t = SiteCourier\Schema::table("jobs"); $j = SiteCourier\Jobs::get('"$JOB"'); $j["state"]["db"]["sent"]["seed_child"] = 2500; $j["state"]["import"] = array("line" => 0, "del" => 0, "db" => false); $wpdb->update($t, array("stage" => "importing", "state" => wp_json_encode($j["state"]), "locked_until" => 0, "lock_token" => null), array("id" => '"$JOB"'));' >/dev/null
BEFORE=$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_child");')
out=$(wpb sitecourier run "$JOB" 2>&1)
has "refused swap fails the job" "$out" "rror"
eq "A's live table untouched" "$(wpa eval 'global $wpdb; echo $wpdb->get_var("select count(*) from wp_seed_child");')" "$BEFORE"
eq "no stale swapping flag" "$(wpb eval '$j = SiteCourier\Jobs::get('"$JOB"'); echo empty($j["state"]["import"]["swapping"]) ? "clear" : "set", " ", $j["status"];')" "clear failed"
# Simulate a job created before the plan column: plan only in the state JSON, column empty.
wpb eval 'global $wpdb; $t = SiteCourier\Schema::table("jobs"); $j = SiteCourier\Jobs::get('"$JOB"'); $wpdb->update($t, array("state" => wp_json_encode($j["state"]), "plan" => null), array("id" => '"$JOB"'));' >/dev/null
eq "plan only in state before resume" "$(wpb eval 'global $wpdb; $r = $wpdb->get_row($wpdb->prepare("SELECT plan, state FROM %i WHERE id = %d", SiteCourier\Schema::table("jobs"), '"$JOB"'), ARRAY_A); echo null === $r["plan"] ? "nocol" : "col", " ", isset(json_decode($r["state"], true)["plan"]) ? "instate" : "lost";')" "nocol instate"
r=$(wpb eval '$r = SiteCourier\Jobs::action('"$JOB"', "resume", 1); echo is_wp_error($r) ? $r->get_error_message() : "ok";')
eq "failed job resumes" "$r" "ok"
eq "resume keeps the plan" "$(wpb eval '$j = SiteCourier\Jobs::get('"$JOB"'); echo empty($j["state"]["plan"]["tables"]) ? "lost" : "kept";')" "kept"
r=$(wpb eval '$r = SiteCourier\Jobs::action('"$JOB"', "cancel", 1); echo is_wp_error($r) ? $r->get_error_message() : "ok";')
eq "job that wrote nothing can be cancelled" "$r" "ok"
# Never leave a runnable job behind (it would block the next suite).
wpb eval 'global $wpdb; $t = SiteCourier\Schema::table("jobs"); $j = SiteCourier\Jobs::get('"$JOB"'); if ($j && !in_array($j["status"], array("cancelled","completed"), true)) { unset($j["state"]["import"]["swapping"]); $wpdb->update($t, array("state" => wp_json_encode($j["state"]), "status" => "paused"), array("id" => '"$JOB"')); SiteCourier\Jobs::action('"$JOB"', "cancel", 1); }' >/dev/null 2>&1
wpb option delete sitecourier_settings >/dev/null
summary
