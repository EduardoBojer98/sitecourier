#!/usr/bin/env bash
# Chunked (resumable) zip import over the admin REST routes, site A. Run under the shared flock.
# Chunks are sent as the raw request body (what the browser does), so no is_uploaded_file() is involved.
. "$(dirname "$0")/lib.sh"
RUN='$run=function($j){ for($i=0;$i<400&&!in_array($j["status"],array("completed","failed","cancelled"),true);$i++){ $j=SiteCourier\Jobs::step($j["id"]); } return $j; };'
# api <user> <METHOD> <path> <json-params> [rawbody-php-expr] -> "status|json"
PRE='$api=function($m,$p,$q=array(),$body=null){ $r=new WP_REST_Request($m,"/sitecourier/v1/admin/backups/import".$p); foreach($q as $k=>$v)$r->set_param($k,$v); if(null!==$body)$r->set_body($body); $x=rest_do_request($r); return array($x->get_status(),$x->get_data()); };'
php() { wpa eval "$PRE $RUN wp_set_current_user(1); $1"; }

wpa eval 'SiteCourier\Settings::save(array("backup_password_clear"=>1)); update_option("a_chunk","before");' >/dev/null
wpa sitecourier backup --tables=options --roots=themes --label=chunk-test >/dev/null
BID=$(wpa eval 'echo max(array_column(SiteCourier\Backups::all(),"id"));')
ZIP=$(wpa eval "$RUN \$j=\$run(SiteCourier\Jobs::create(array('type'=>'export','backup_id'=>$BID))); echo SiteCourier\Archive::zip_path(\$j);")
NB=$(wpa eval 'echo count(SiteCourier\Backups::all());')
[ -n "$ZIP" ] && ok "export zip made" || bad "export zip" "$ZIP"

echo "== happy path: 4 chunks, resume, finish"
R=$(php "
\$z=file_get_contents('$ZIP'); \$n=strlen(\$z);
[\$s,\$d]=\$api('POST','/start',array('size'=>\$n,'name'=>'t.zip')); \$k=\$d['upload']; \$c=min(\$d['chunk'],(int)ceil(\$n/4)); \$N=(int)ceil(\$n/\$c);
echo \$s,'|',\$k,'|',\$d['received'],'|',(int)(\$d['chunk']>=262144),'|',(int)(\$N>=4),\"\n\";
[\$s,\$d]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>0),substr(\$z,0,\$c)); echo 'c1 ',\$s,' ',\$d['received'],\"\n\";
[\$s,\$d]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>\$c),substr(\$z,\$c,\$c)); echo 'c2 ',\$s,' ',\$d['received'],\"\n\";
// interrupted: client lost the answer, asks where it is, then replays a chunk and gets the truth back
[\$s,\$d]=\$api('GET','/'.\$k); echo 'get ',\$s,' ',\$d['received'],' ',\$d['size'],\"\n\";
[\$s,\$d]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>0),substr(\$z,0,\$c)); echo 'dup ',\$s,' ',\$d['data']['received'],\"\n\";
for(\$i=2;\$i<\$N-1;\$i++){ [\$s,\$d]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>\$i*\$c),substr(\$z,\$i*\$c,\$c)); echo 'mid ',\$s,' ',\$d['received'],\"\n\"; }
[\$s,\$d]=\$api('POST','/finish',array('upload'=>\$k)); echo 'early ',\$s,\"\n\";
[\$s,\$d]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>(\$N-1)*\$c),substr(\$z,(\$N-1)*\$c).'X'); echo 'over ',\$s,\"\n\";
[\$s,\$d]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>(\$N-1)*\$c),substr(\$z,(\$N-1)*\$c)); echo 'last ',\$s,' ',\$d['received'],' ',\$n,\"\n\";
[\$s,\$j]=\$api('POST','/finish',array('upload'=>\$k)); echo 'fin ',\$s,' ',\$j['type']??'',\"\n\";
\$j=\$run(\$j); echo 'job ',\$j['status'],' ',\$j['error']??'',' ',\$j['report']['backup_id']??'',\"\n\";
[\$s,\$d]=\$api('GET','/'.\$k); echo 'after ',\$s,\"\n\";
")
echo "$R" | sed 's/^/   /'
L1=$(echo "$R" | sed -n 1p); has "start 200 with key, received 0, chunk >= 256KB" "$L1" "200|"; has "start received 0, >=4 chunks" "$L1" "|0|1|1"
has "chunk 1 ok" "$R" "c1 200 "; has "get reports received" "$R" "get 200 "
has "wrong offset -> 409 with received" "$R" "dup 409 "
has "chunks continue after resume" "$R" "mid 200 "
has "finish before complete -> 409" "$R" "early 409"
has "chunk past declared size refused" "$R" "over 413"
has "last chunk ok, received == size" "$R" "last 200 "
has "finish creates import job" "$R" "fin 200 import"
has "import job completes" "$R" "job completed  "
has "finished upload no longer resumable" "$R" "after 404"
eq "import added a backup" "$(wpa eval 'echo count(SiteCourier\Backups::all());')" "$((NB+1))"

echo "== refused cases"
R=$(php "
foreach(array('abc','','../x12','zzzzzz') as \$k){ [\$s]=\$api('GET','/'.\$k); echo 'get[',\$k,'] ',\$s,\"\n\"; }
\$w=SiteCourier\Storage::path('work','foreig'); // a real work dir that is not an upload
[\$s]=\$api('POST','/chunk',array('upload'=>'foreig','offset'=>0),'abc'); echo 'foreign chunk ',\$s,\"\n\";
[\$s]=\$api('POST','/finish',array('upload'=>'foreig')); echo 'foreign finish ',\$s,\"\n\";
[\$s]=\$api('DELETE','/foreig'); echo 'foreign delete ',\$s,\" \",(int)is_dir(\$w),\"\n\"; SiteCourier\Storage::remove('work','foreig');
foreach(array(0,-5,'x',1.5) as \$v){ [\$s]=\$api('POST','/start',array('size'=>\$v,'name'=>'a')); echo 'size[',\$v,'] ',\$s,\"\n\"; }
[\$s]=\$api('POST','/start',array('size'=>PHP_INT_MAX/4,'name'=>'a')); echo 'huge ',\$s,\"\n\";
[\$s,\$d]=\$api('POST','/start',array('size'=>10,'name'=>'a')); \$k=\$d['upload']; \$dir=SiteCourier\Storage::dir().'/work/'.\$k;
[\$s]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>0),str_repeat('a',11)); echo 'oversize ',\$s,\"\n\";
[\$s]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>0),''); echo 'empty ',\$s,\"\n\";
[\$s]=\$api('POST','/chunk',array('upload'=>\$k,'offset'=>0),'abc'); [\$s]=\$api('DELETE','/'.\$k); echo 'delete ',\$s,' dir=',(int)is_dir(\$dir),\"\n\";
// stale purge
[\$s,\$d]=\$api('POST','/start',array('size'=>10,'name'=>'a')); \$k=\$d['upload']; \$dir=SiteCourier\Storage::dir().'/work/'.\$k;
SiteCourier\Storage::purge_uploads(); echo 'fresh kept ',(int)is_dir(\$dir),\"\n\";
touch(\$dir.'/upload.json',time()-2*DAY_IN_SECONDS); SiteCourier\Storage::purge_uploads(); echo 'stale purged ',(int)!is_dir(\$dir),\"\n\";
")
echo "$R" | sed 's/^/   /'
for t in "get[abc] 404" "get[] 404" "get[zzzzzz] 404" "foreign chunk 404" "foreign finish 404" "foreign delete 404 1" "size[0] 400" "size[-5] 400" "size[x] 400" "size[1.5] 400" "huge 507" "oversize 413" "empty 413" "delete 200 dir=0" "fresh kept 1" "stale purged 1"; do has "$t" "$R" "$t"; done

echo "== non-admin users"
R=$(wpa eval "$PRE foreach(array(0,get_user_by('login','sub')->ID,get_user_by('login','editor')->ID) as \$u){ wp_set_current_user(\$u); echo \$api('POST','/start',array('size'=>5))[0],' '; }")
eq "start refused for anon/subscriber/editor" "$R" "401 403 403 "
wpa eval 'update_option("a_chunk","x"); delete_option("a_chunk"); SiteCourier\Storage::purge_uploads(0);' >/dev/null
summary
