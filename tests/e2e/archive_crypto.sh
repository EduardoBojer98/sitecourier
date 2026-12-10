#!/usr/bin/env bash
# Optional AES-256 password for portable backup zips (site A). Run under the shared flock.
. "$(dirname "$0")/lib.sh"
PW='s3cret pass/word'
# $run runs a job to its end; echoes status|error|report json. Uses only the plugin's own API.
RUN='$run=function($j){ for($i=0;$i<400&&!in_array($j["status"],array("completed","failed","cancelled"),true);$i++){ $j=SiteCourier\Jobs::step($j["id"]); } return $j; };'
exp() { wpa eval "$RUN \$j=\$run(SiteCourier\Jobs::create(array('type'=>'export','backup_id'=>$1))); echo \$j['status'],'|',\$j['error']??'','|',\$j['id'];"; }
# zip stat of every entry: prints the set of encryption methods
enc() { wpa eval "\$j=SiteCourier\Jobs::get($1); \$z=new ZipArchive; \$z->open(SiteCourier\Archive::zip_path(\$j)); \$m=array(); for(\$i=0;\$i<\$z->numFiles;\$i++){ \$m[\$z->statIndex(\$i)['encryption_method']]=1; } ksort(\$m); echo implode(',',array_keys(\$m)),'|',\$z->numFiles;"; }
imp() { # $1 = export job id, $2 = typed password ('' none) -> status|error|backup_id|params
	wpa eval "$RUN \$z=SiteCourier\Archive::zip_path(SiteCourier\Jobs::get($1)); \$k=strtolower(wp_generate_password(6,false)); copy(\$z, SiteCourier\Storage::path('work',\$k).'/import.zip'); \$j=SiteCourier\Jobs::create(array('type'=>'import','upload'=>\$k)); if('$2'!=='') SiteCourier\Archive::set_password(\$k, '$2'); \$raw=SiteCourier\Jobs::get(\$j['id']); \$j=\$run(\$j); echo \$j['status'],'|',\$j['error']??'','|',\$j['report']['backup_id']??'','|',wp_json_encode(\$raw['params']);"
}

wpa eval 'SiteCourier\Settings::save(array("backup_password_clear"=>1)); update_option("a_crypto","before");' >/dev/null
wpa sitecourier backup --tables=options --roots=themes --label=crypto-test >/dev/null
BID=$(wpa eval 'echo max(array_column(SiteCourier\Backups::all(),"id"));')

echo "== no password: plain zip, imports"
R=$(exp "$BID"); has "export completes" "$R" "completed|"; J1=${R##*|}
eq "entries unencrypted" "$(enc "$J1" | cut -d'|' -f1)" "0"
R=$(imp "$J1" ""); has "plain zip imports without a password" "$R" "completed|"

echo "== password set"
S=$(wpa eval 'echo wp_json_encode(SiteCourier\Settings::save(array("backup_password"=>"'"$PW"'")));')
has "save reports set" "$S" '"backup_password_set":true'
case "$S" in *"$PW"*) bad "save response leaks password";; *) ok "save response has no password";; esac
G=$(wpa eval 'echo wp_json_encode(SiteCourier\Settings::public_all());')
case "$G" in *'"backup_password"'*|*"$PW"*) bad "settings GET leaks password" "$G";; *) ok "settings GET only has backup_password_set";; esac
has "GET says set" "$G" '"backup_password_set":true'
eq "stored value is not plaintext" "$(wpa eval 'echo false===strpos(wp_json_encode(get_option("sitecourier_settings")), "s3cret") ? "enc" : "plain";')" "enc"
eq "blank save keeps password" "$(wpa eval 'SiteCourier\Settings::save(array("backup_password"=>"")); echo SiteCourier\Settings::backup_password() === "'"$PW"'" ? "kept" : "lost";')" "kept"

R=$(exp "$BID"); has "encrypted export completes" "$R" "completed|"; J2=${R##*|}
E=$(enc "$J2"); eq "every entry is AES-256 (method 259)" "${E%%|*}" "259"
eq "zip is unreadable without password" "$(wpa eval "\$j=SiteCourier\Jobs::get($J2); \$z=new ZipArchive; \$z->open(SiteCourier\Archive::zip_path(\$j)); var_dump(\$z->getFromName('manifest.json'));" | head -1)" "bool(false)"

echo "== import encrypted zip"
wpa eval 'SiteCourier\Settings::save(array("backup_password_clear"=>1));' >/dev/null
NB=$(wpa eval 'echo count(SiteCourier\Backups::all());')
R=$(imp "$J2" ""); has "no password: clear message" "$R" "This backup is encrypted. Enter its password."
R=$(imp "$J2" "wrong"); has "wrong password: clear message" "$R" "This backup is encrypted. Enter its password."
eq "no backup recorded by failed imports" "$(wpa eval 'echo count(SiteCourier\Backups::all());')" "$NB"
R=$(imp "$J2" "$PW"); has "correct typed password imports" "$R" "completed|"
has "password not in job params" "$R" '"upload"'
case "$R" in *"$PW"*|*s3cret*) bad "plaintext password in job params";; *) ok "no plaintext password in job params";; esac
eq "no plaintext password anywhere in jobs table" "$(wpa eval 'global $wpdb; echo (int) $wpdb->get_var("select count(*) from {$wpdb->prefix}sitecourier_jobs where params like \"%s3cret%\" or state like \"%s3cret%\"");')" "0"
eq "pw file dropped after extraction" "$(wpa eval 'echo count(glob(SiteCourier\Storage::dir()."/work/*/pw"));')" "0"
IB=$(echo "$R" | cut -d'|' -f3)

echo "== site password is the fallback"
wpa eval 'SiteCourier\Settings::save(array("backup_password"=>"'"$PW"'"));' >/dev/null
R=$(imp "$J2" ""); has "own saved password decrypts" "$R" "completed|"

echo "== restore the imported backup"
wpa eval 'update_option("a_crypto","after");' >/dev/null
has "restore imported" "$(wpa sitecourier restore "$IB" --yes)" "completed."
eq "data restored" "$(wpa option get a_crypto)" "before"

echo "== cleanup"
wpa eval 'SiteCourier\Settings::save(array("backup_password_clear"=>1)); delete_option("a_crypto");' >/dev/null
eq "password cleared" "$(wpa eval 'echo SiteCourier\Settings::public_all()["backup_password_set"] ? "set" : "unset";')" "unset"
R=$(exp "$BID"); E=$(enc "${R##*|}"); eq "after clear exports are plain again" "${E%%|*}" "0"
curl -s -o /dev/null http://localhost:8081/ # the restore cleared rewrite_rules; one page view rebuilds them (WordPress core), so later DB snapshots stay stable
summary
