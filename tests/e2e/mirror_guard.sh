#!/usr/bin/env bash
# M-3 (0.3.4): a mirror push never deletes destination files when the source could not list everything.
. "$(dirname "$0")/lib.sh"
U='wp_upload_dir()["basedir"]'
mk() { "$DEV/wp" "$1" eval '$d='"$U"'."/sc-m3/'"$2"'"; wp_mkdir_p($d); file_put_contents("$d/'"$3"'", "'"$3"'");' >/dev/null; }
rmall() { "$DEV/wp" "$1" eval '$b='"$U"'."/sc-m3"; if(is_dir($b)){ @chmod("$b/locked",0755); $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($b,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $f){ $f->isDir()?rmdir($f):unlink($f);} rmdir($b);}' >/dev/null 2>&1; }
push() { wpb sitecourier migrate 1 --direction=push --files=uploads --mirror --yes; }
rmall a; rmall b
for S in a b; do mk $S locked keep.txt; mk $S open same.txt; done
mk a open extra.txt
# Source cannot read one folder: its list is incomplete, so nothing may be deleted on A.
wpb eval 'chmod('"$U"'."/sc-m3/locked", 0);' >/dev/null
OUT=$(push)
has "push completes" "$OUT" "completed."
eq "file in the unreadable folder kept on A" "$(wpa eval 'echo (int) is_file('"$U"'."/sc-m3/locked/keep.txt");')" "1"
eq "no deletions at all in that root" "$(wpa eval 'echo (int) is_file('"$U"'."/sc-m3/open/extra.txt");')" "1"
JOB=$(echo "$OUT" | grep -o 'job #[0-9]*' | head -1 | tr -dc 0-9)
has "job report explains why" "$(wpb sitecourier job "$JOB")" "No files were deleted in uploads"
# Control: with a complete list, mirror still deletes the destination-only file (kept in the backup).
wpb eval 'chmod('"$U"'."/sc-m3/locked", 0755);' >/dev/null
has "control push completes" "$(push)" "completed."
eq "control: destination-only file deleted" "$(wpa eval 'echo (int) is_file('"$U"'."/sc-m3/open/extra.txt");')" "0"
eq "control: shared file kept" "$(wpa eval 'echo (int) is_file('"$U"'."/sc-m3/locked/keep.txt");')" "1"
rmall a; rmall b
summary
