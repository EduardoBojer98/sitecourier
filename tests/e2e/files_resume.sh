#!/usr/bin/env bash
# R-2 (0.3.4): a crash after files were sent but before the cursor was saved must not lose files on resume.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
N=20000
wpa eval '$d=wp_upload_dir()["basedir"]."/sc-r2"; if(is_dir($d)){ foreach(glob("$d/*") as $f) unlink($f); rmdir($d);}' >/dev/null
wpb eval '$d=wp_upload_dir()["basedir"]."/sc-r2"; wp_mkdir_p($d); for($i=0;$i<'$N';$i++) file_put_contents(sprintf("%s/f%05d.txt",$d,$i), str_repeat(md5("sc-r2-$i"),6));' >/dev/null
wpb option update sitecourier_settings '{"time_budget":5}' --format=json >/dev/null
has "process died after sending some files" "$(wpb eval-file $P/files_resume.php)" "DIED after sending files"
SENT=$(wpb eval 'echo (int) @file_get_contents(WP_CONTENT_DIR."/sc-r2-lines");')
[ "${SENT:-0}" -gt 0 ] && [ "$SENT" -lt "$N" ] && ok "crash came mid-transfer ($SENT of $N listed as sent)" || bad "crash came mid-transfer" "$SENT"
JOB=$(wpb eval 'global $wpdb; echo $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}sitecourier_jobs");')
wpb eval 'global $wpdb; $wpdb->update($wpdb->prefix."sitecourier_jobs", array("locked_until"=>0), array("id"=>'$JOB'));' >/dev/null # The lock of the dead process expires.
has "resumed job completes" "$(wpb sitecourier run "$JOB")" "completed."
eq "every file arrived on A" "$(wpa eval 'echo count(glob(wp_upload_dir()["basedir"]."/sc-r2/*.txt"));')" "$N"
eq "contents identical" "$(wpa eval '$h="";foreach(glob(wp_upload_dir()["basedir"]."/sc-r2/*.txt") as $f)$h.=md5_file($f); echo md5($h);')" "$(wpb eval '$h="";foreach(glob(wp_upload_dir()["basedir"]."/sc-r2/*.txt") as $f)$h.=md5_file($f); echo md5($h);')"
for S in a b; do "$DEV/wp" $S eval '$d=wp_upload_dir()["basedir"]."/sc-r2"; if(is_dir($d)){ foreach(glob("$d/*") as $f) unlink($f); rmdir($d);} @unlink(WP_CONTENT_DIR."/sc-r2-lines");' >/dev/null 2>&1; done
wpb option delete sitecourier_settings >/dev/null
summary
