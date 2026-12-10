#!/usr/bin/env bash
# Find & replace on this site (job type "replace"), site A. Run under the shared flock.
. "$(dirname "$0")/lib.sh"
N=$RANDOM
OLD="sfrold$N"; NEW="sfrnew$N"
# Reads: the four planted values and the SiteCourier probe option, as one line.
state() { wpa eval "\$id=(int)get_option('sfr_post'); \$s=get_option('sfr_ser'); echo implode('|',array(get_post(\$id)->post_content, get_post_meta(\$id,'sfr_meta',true), \$s['a'], json_decode(get_option('sfr_json'),true)['u'], get_option('sitecourier_sfr_probe')));"; }
jobinfo() { wpa eval "\$j=SiteCourier\\Jobs::get($1); echo \$j['status'],'|',\$j['report']['replacements_made']??'','|',\$j['report']['backup_id']??'','|',\$j['report']['rows_changed']??'';"; }
BACKUPS0=$(wpa eval 'echo max(array_column(SiteCourier\Backups::all(),"id")?:array(0));')

wpa eval "\$id=wp_insert_post(array('post_title'=>'sfr test','post_status'=>'draft','post_content'=>'hello $OLD world')); update_option('sfr_post',\$id,false); add_post_meta(\$id,'sfr_meta','val $OLD.'); update_option('sfr_ser',array('a'=>'x $OLD y','n'=>array(1,2)),false); update_option('sfr_json',json_encode(array('u'=>'http://$OLD/p')),false); update_option('sitecourier_sfr_probe','$OLD',false);" >/dev/null
START="hello $OLD world|val $OLD.|x $OLD y|http://$OLD/p|$OLD"
eq "planted" "$(state)" "$START"

echo "== dry run changes nothing"
NB=$(wpa eval 'echo count(SiteCourier\Backups::all());')
out=$(wpa sitecourier replace "$OLD" "$NEW" --dry-run)
has "dry run completes" "$out" "completed."
has "dry run reports 4 matches" "$out" '"replacements_made": 4'
has "dry run shows before/after samples" "$out" "$NEW"
J=$(echo "$out" | grep -o 'Job #[0-9]*' | tail -1 | tr -dc 0-9)
eq "values unchanged" "$(state)" "$START"
eq "no backup for a dry run" "$(wpa eval 'echo count(SiteCourier\Backups::all());')" "$NB"

echo "== refused without the typed host"
c=$(wpa eval "\$r=SiteCourier\\Jobs::create(array('type'=>'replace','pairs'=>array(array('$OLD','$NEW')))); echo is_wp_error(\$r)?\$r->get_error_code():'created';")
eq "no confirmation refused" "$c" "sitecourier_confirm"
c=$(wpa eval "\$r=SiteCourier\\Jobs::create(array('type'=>'replace','confirm'=>'wrong.example','pairs'=>array(array('$OLD','$NEW')))); echo is_wp_error(\$r)?\$r->get_error_code():'created';")
eq "wrong confirmation refused" "$c" "sitecourier_confirm"
c=$(wpa eval "\$r=SiteCourier\\Jobs::create(array('type'=>'replace','dry_run'=>true,'tables'=>array('nope'),'pairs'=>array(array('$OLD','$NEW')))); echo is_wp_error(\$r)?'refused':'created';")
eq "unknown table refused" "$c" "refused"
eq "still unchanged" "$(state)" "$START"

echo "== --tables limits the scope"
out=$(wpa sitecourier replace "$OLD" "$NEW" --tables=postmeta --yes)
has "scoped run completes" "$out" "completed."
J1=$(echo "$out" | grep -o 'Job #[0-9]*' | tail -1 | tr -dc 0-9)
IFS='|' read -r st n b1 rows <<< "$(jobinfo "$J1")"
eq "scoped run changed 1 cell" "$n" "1"
eq "scoped: postmeta replaced, rest untouched" "$(state)" "hello $OLD world|val $NEW.|x $OLD y|http://$OLD/p|$OLD"
[ -n "$b1" ] && ok "scoped run recorded backup #$b1" || bad "scoped backup" "$b1"

echo "== full run"
out=$(wpa sitecourier replace "$OLD" "$NEW" --yes)
has "full run completes" "$out" "completed."
J2=$(echo "$out" | grep -o 'Job #[0-9]*' | tail -1 | tr -dc 0-9)
IFS='|' read -r st n b2 rows <<< "$(jobinfo "$J2")"
eq "full run: remaining 3 cells" "$n" "3"
eq "replaced everywhere, sitecourier_* option untouched" "$(state)" "hello $NEW world|val $NEW.|x $NEW y|http://$NEW/p|$OLD"
eq "serialized option still valid" "$(wpa eval "\$r=@unserialize(serialize(get_option('sfr_ser'))); \$raw=\$GLOBALS['wpdb']->get_var(\"select option_value from wp_options where option_name='sfr_ser'\"); var_dump(false!==unserialize(\$raw)); echo unserialize(\$raw)['n'][1];" | tr -d '\n')" "bool(true)2"
[ -n "$b2" ] && [ "$b2" != "$b1" ] && ok "full run recorded its own backup #$b2" || bad "full backup" "$b2"
eq "backup verified" "$(wpa eval "echo (int)SiteCourier\\Backups::get($b2)['verified'];")" "1"

echo "== roll back"
has "rollback completes" "$(wpa sitecourier rollback "$J2" --yes)" "completed."
eq "full run undone, scoped change kept" "$(state)" "hello $OLD world|val $NEW.|x $OLD y|http://$OLD/p|$OLD"
has "restore of the first backup completes" "$(wpa sitecourier restore "$b1" --yes)" "completed."
eq "everything back to the start" "$(state)" "$START"
eq "SiteCourier still active" "$(wpa plugin is-active sitecourier && echo yes)" "yes"

echo "== interrupted page is applied exactly once (find is a substring of its replacement)"
F="sfx$N.test"
wpa eval "foreach(array(1,2,3) as \$i){ \$id=wp_insert_post(array('post_title'=>'sfr int '.\$i,'post_status'=>'draft','post_content'=>'see $F here')); }" >/dev/null
r=$(wpa eval "
add_action('sitecourier_replace_row', function(){ static \$n=0; if(++\$n===2){ throw new RuntimeException('simulated kill'); } });
\$j=SiteCourier\\Jobs::create(array('type'=>'replace','confirm'=>wp_parse_url(home_url(),PHP_URL_HOST),'tables'=>array('posts'),'pairs'=>array(array('$F','sub.$F'))));
for(\$i=0;\$i<50&&in_array(\$j['status'],array('pending','running'),true);\$i++) \$j=SiteCourier\\Jobs::step(\$j['id']);
echo \$j['status'],'|';
SiteCourier\\Jobs::action(\$j['id'],'resume');
for(\$i=0;\$i<50;\$i++){ \$j=SiteCourier\\Jobs::step(\$j['id']); if(!in_array(\$j['status'],array('pending','running'),true)) break; }
echo \$j['status'];")
eq "first pass fails, resume completes" "$r" "failed|completed"
eq "each value replaced exactly once" "$(wpa eval "global \$wpdb; echo \$wpdb->get_var(\"select group_concat(distinct post_content) from wp_posts where post_title like 'sfr int %'\");")" "see sub.$F here"
wpa eval "foreach(get_posts(array('post_status'=>'any','s'=>'sfr int','numberposts'=>-1)) as \$p) wp_delete_post(\$p->ID,true);" >/dev/null

echo "== cleanup"
wpa eval "wp_delete_post((int)get_option('sfr_post'),true); foreach(array('sfr_post','sfr_ser','sfr_json','sitecourier_sfr_probe') as \$o) delete_option(\$o); foreach(SiteCourier\\Backups::all() as \$b) if(\$b['id']>$BACKUPS0) SiteCourier\\Backups::delete(\$b['id']);" >/dev/null
eq "test data removed" "$(wpa eval "echo (int)get_option('sfr_post');")" "0"
summary
