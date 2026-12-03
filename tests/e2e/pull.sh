#!/usr/bin/env bash
# Scenario: hosting -> local. B (behind "NAT") pulls A; A never connects to B.
. "$(dirname "$0")/lib.sh"
wpa eval "update_option('pull_marker', array('u'=>home_url('/x'))); wp_insert_post(array('post_title'=>'Pulled from A','post_status'=>'publish','post_content'=>home_url('/p')));" >/dev/null
eq "A cannot resolve B (one-way network)" "$(docker compose -f "$DEV/docker-compose.yml" exec -T site-a sh -c 'getent hosts siteb.localtest.me site-b >/dev/null && echo reachable || echo unreachable')" "unreachable"
out=$(wpb siteferry migrate 1 --direction=pull --db --files=uploads --yes)
has "pull completes" "$out" "completed."
eq "B home kept" "$(wpb option get home)" "http://siteb.localtest.me:8082"
eq "serialized option rewritten to B" "$(wpb option get pull_marker --format=json)" '{"u":"http:\/\/siteb.localtest.me:8082\/x"}'
eq "post content rewritten" "$(wpb post list --title='Pulled from A' --field=post_content)" "http://siteb.localtest.me:8082/p"
eq "prefix keys rewritten wp_ -> bx_" "$(wpb eval 'echo (int) user_can(1,"manage_options");')" "1"
eq "SiteFerry still active on B" "$(wpb plugin is-active siteferry && echo yes)" "yes"
has "connection survives pull (secret decrypts)" "$(wpb siteferry ping 1)" "Status: active"
eq "local backup made on B" "$(wpb siteferry backups --format=json | grep -c pre-migration)" "1"
summary
