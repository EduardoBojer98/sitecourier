#!/usr/bin/env bash
# WebDAV upload streams through the WordPress HTTP API: a 1 GB file goes up under memory_limit=128M, arrives
# byte-identical, and peak memory stays far below the file size. Needs the dev harness (site A) and docker.
set -u
cd "$(dirname "$0")/../../dev" || exit 1
SIZE_MB="${SIZE_MB:-1024}"
PW="dav-$RANDOM-$RANDOM"
PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then echo "PASS $1"; PASS=$((PASS+1)); else echo "FAIL $1 -- got '$2', want '$3'"; FAIL=$((FAIL+1)); fi; }
cleanup() { docker rm -f sc-webdav >/dev/null 2>&1; docker compose --progress quiet run --rm -T cli-a bash -c 'rm -f /tmp/sc-dav.bin' >/dev/null 2>&1; }
trap cleanup EXIT
docker rm -f sc-webdav >/dev/null 2>&1
docker run -d --name sc-webdav --network dev_net-a rclone/rclone serve webdav /data --addr :8080 --user u --pass "$PW" >/dev/null || { echo "FAIL webdav container"; exit 1; }
sleep 2

OUT="$(docker compose --progress quiet run --rm -T -e PW="$PW" -e SIZE_MB="$SIZE_MB" cli-a bash -c '
set -e
head -c $((SIZE_MB*1024*1024)) /dev/urandom > /tmp/sc-dav.bin
echo "SHA $(sha256sum /tmp/sc-dav.bin | cut -c1-64)"
php -d memory_limit=128M /usr/local/bin/wp --path=/var/www/html eval "
ini_set( \"memory_limit\", \"128M\" ); // WP-CLI lifts the limit; put it back for the upload.
\$t = array( \"cfg\" => array( \"url\" => \"http://sc-webdav:8080/\", \"username\" => \"u\", \"password\" => getenv( \"PW\" ) ) );
\$m = new ReflectionMethod( \"SiteCourier\\\\Offsite\", \"webdav_put\" );
\$m->setAccessible( true );
\$base = memory_get_peak_usage( true );
try { \$m->invoke( null, \$t, \"/tmp/sc-dav.bin\", \"sc-dav.bin\" ); echo \"UPLOAD ok\n\"; } catch ( Throwable \$e ) { echo \"UPLOAD \" . \$e->getMessage() . \"\n\"; }
echo \"PEAK \" . (int) ( ( memory_get_peak_usage( true ) - \$base ) / 1048576 ) . \"\n\";
echo \"LIMIT \" . ini_get( \"memory_limit\" ) . \"\n\";
"
' 2>&1)"
echo "$OUT" | sed 's/^/   /'
LOCAL_SHA="$(echo "$OUT" | sed -n 's/^SHA //p')"
REMOTE_SHA="$(docker exec sc-webdav sha256sum /data/sc-dav.bin 2>/dev/null | cut -c1-64)"
REMOTE_SIZE="$(docker exec sc-webdav stat -c %s /data/sc-dav.bin 2>/dev/null)"
PEAK="$(echo "$OUT" | sed -n 's/^PEAK //p')"
check "upload succeeded" "$(echo "$OUT" | sed -n 's/^UPLOAD //p')" ok
check "ran under memory_limit=128M" "$(echo "$OUT" | sed -n 's/^LIMIT //p')" 128M
check "remote size is ${SIZE_MB} MB" "$REMOTE_SIZE" "$((SIZE_MB*1024*1024))"
check "remote sha256 matches" "$REMOTE_SHA" "$LOCAL_SHA"
check "extra peak memory under 16 MB (got ${PEAK:-?} MB)" "$([ -n "$PEAK" ] && [ "$PEAK" -lt 16 ] && echo yes)" yes
echo; echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
