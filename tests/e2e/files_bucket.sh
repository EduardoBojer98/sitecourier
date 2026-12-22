#!/usr/bin/env bash
# R-3: the file diff runs bucket by bucket on disk. Memory stays bounded, and a kill in the middle of the diff resumes
# without losing or doubling a file. N identical files on both sites (same size and mtime), CH of them changed on B.
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
N=${N:-200000}
CH=1000
TH=50 # New files in themes on B: the root diffed after the mid-diff save, whose lines are written again on resume.
CLEAN='foreach(array(wp_upload_dir()["basedir"]."/sc-r3", get_theme_root()."/sc-r3") as $d) if(is_dir($d)) exec("rm -rf ".escapeshellarg($d));'
mk() { echo '$d=wp_upload_dir()["basedir"]."/sc-r3"; for($i=0;$i<'$N';$i++){ $s=sprintf("%s/d%03d",$d,$i%200); if($i<200) wp_mkdir_p($s); $f=sprintf("%s/f%06d.txt",$s,$i); file_put_contents($f,"sc-r3-$i".($i<'$CH'?"'"$1"'":"")); touch($f,1700000000); }'; }
job() { wpb eval 'global $wpdb; echo $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}sitecourier_jobs");'; }
peak() { echo "$1" | sed -n 's/^PEAK //p' | tail -1; }
wpa eval "$CLEAN" >/dev/null; wpb eval "$CLEAN" >/dev/null
has "uploads and themes in sync before the test" "$(wpb sitecourier migrate 1 --direction=push --files=uploads,themes --yes)" "completed."
wpa eval "$(mk '')" >/dev/null
wpb eval "$(mk '-changed-on-b')" >/dev/null
wpb eval '$d=get_theme_root()."/sc-r3"; wp_mkdir_p($d); for($i=0;$i<'$TH';$i++) file_put_contents("$d/t$i.txt","theme-$i");' >/dev/null
eq "B has $N files" "$(wpb eval 'echo count(glob(wp_upload_dir()["basedir"]."/sc-r3/*/*.txt"));')" "$N"

out=$(wpb eval-file $P/files_bucket.php kill 65536)
has "a state was saved in the middle of the diff" "$out" "SAVED mid-diff"
has "process died after more lines were written, before the next save" "$out" "DIED mid-diff"
JOB=$(job)
W=$(wpb eval 'echo SiteCourier\Storage::path("work", SiteCourier\Jobs::get('"$JOB"')["job_key"]);')
B=$(wpb eval 'echo count(glob("'"$W"'/bucket-1-*"));')
[ "${B:-0}" -gt 0 ] && ok "the second root is in buckets on disk ($((B / 2)) per side)" || bad "bucket files on disk" "$B"
wpb eval 'global $wpdb; $wpdb->update($wpdb->prefix."sitecourier_jobs", array("locked_until"=>0), array("id"=>'$JOB'));' >/dev/null # The lock of the dead process expires.
out=$(wpb eval-file $P/files_bucket.php resume 65536 "$JOB")
has "resumed job completes" "$out" "completed."
eq "todo.jsonl holds each changed file once" "$(echo "$out" | sed -n 's/^TODO_LINES //p')" "$((CH + TH))"
eq "exactly the changed files were sent (none lost or doubled)" "$(wpb eval 'echo SiteCourier\Jobs::get('"$JOB"')["report"]["files"]["to_transfer"];')" "$((CH + TH))"
eq "new theme files arrived on A" "$(wpa eval 'echo count(glob(get_theme_root()."/sc-r3/*.txt"));')" "$TH"
eq "changed files arrived on A" "$(wpa eval '$h="";for($i=0;$i<'$CH';$i++) $h.=md5_file(sprintf("%s/sc-r3/d%03d/f%06d.txt",wp_upload_dir()["basedir"],$i%200,$i)); echo md5($h);')" "$(wpb eval '$h="";for($i=0;$i<'$CH';$i++) $h.=md5_file(sprintf("%s/sc-r3/d%03d/f%06d.txt",wp_upload_dir()["basedir"],$i%200,$i)); echo md5($h);')"
eq "A still has $N files" "$(wpa eval 'echo count(glob(wp_upload_dir()["basedir"]."/sc-r3/*/*.txt"));')" "$N"
eq "bucket files removed" "$(wpb eval 'echo count(glob("'"$W"'/bucket-*"));')" "0"

out=$(wpb eval-file $P/files_bucket.php dry 65536)
has "bucketed dry run completes" "$out" "completed."
SMALL=$(peak "$out")
eq "nothing left to send after the push" "$(wpb eval 'echo SiteCourier\Jobs::get('"$(job)"')["report"]["files"]["to_transfer"];')" "0"
out=$(wpb eval-file $P/files_bucket.php dry 1073741824) # One bucket: the whole list in memory, as before R-3.
has "whole-list dry run completes" "$out" "completed."
WHOLE=$(peak "$out")
echo "      diff memory: buckets $((SMALL / 1048576)) MB, whole list $((WHOLE / 1048576)) MB"
[ "${SMALL:-999999999}" -lt $((16 * 1048576)) ] && ok "bucketed diff peak under 16 MB" || bad "bucketed diff peak under 16 MB" "$SMALL"
[ "${WHOLE:-0}" -gt $((4 * ${SMALL:-1})) ] && ok "whole-list diff needs over 4x the memory" || bad "whole-list diff needs over 4x the memory" "$WHOLE vs $SMALL"

wpa eval "$CLEAN" >/dev/null; wpb eval "$CLEAN" >/dev/null
summary
