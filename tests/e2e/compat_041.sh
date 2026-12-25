#!/usr/bin/env bash
# 0.5.0 (working tree) against an older release, both ways round: the working tree drives an old peer, and an old
# driver talks to the working tree. Dry run, push, pull and rollback. Two throwaway stacks, run at the same time;
# nothing is shared with the dev/ sites. Env: OLD_REF (default origin/main = 0.4.1 until 0.5.0 is merged).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OLD_REF="${OLD_REF:-origin/main}"
TMP="$(mktemp -d)"
mkdir -p "$TMP/old"
git -C "$ROOT" archive "$OLD_REF" sitecourier.php uninstall.php includes assets | tar -x -C "$TMP/old"
OLD_V=$(sed -n 's/^ \* Version: *//p' "$TMP/old/sitecourier.php")
echo "== old: $OLD_V ($OLD_REF)  new: working tree"

scenario() { # scenario <old side: a|b>
	local old=$1
	export COMPOSE_PROJECT_NAME="sc-compat41$old" COMPOSE_FILE="$ROOT/dev/docker-compose.yml:$TMP/$old.yml"
	{
		echo 'services:'
		echo '  site-a: { ports: !reset [] }'
		echo '  site-b: { ports: !reset [] }'
	} > "$TMP/$old.yml"
	for s in site cli; do
		sed -i "/^  $s-$old:/d" "$TMP/$old.yml"
		if [ $s = site ]; then P='ports: !reset [], '; else P=; fi
		echo "  $s-$old: { ${P}volumes: !override [\"wp-$old:/var/www/html\", \"$TMP/old:/var/www/html/wp-content/plugins/sitecourier:ro\"] }" >> "$TMP/$old.yml"
	done
	. "$ROOT/tests/e2e/lib.sh"
	trap 'docker compose down -v >/dev/null 2>&1' EXIT
	"$ROOT/dev/setup.sh" 2>&1 | tail -1
	wpa eval 'wp_insert_post(array("post_title"=>"From A","post_status"=>"publish")); file_put_contents(get_theme_root()."/sc-a.txt","a");' >/dev/null &
	wpb eval 'global $wpdb; wp_insert_post(array("post_title"=>"From B","post_status"=>"publish")); file_put_contents(get_theme_root()."/sc-b.txt","b");' >/dev/null
	wait
	wpa eval 'wp_insert_post(array("post_title"=>"An order","post_type"=>"shop_order","post_status"=>"wc-processing"));' >/dev/null
	wpb sitecourier connect "$(wpa sitecourier key --scopes=db:read,db:write,files:read,files:write,backup)" --name=A >/dev/null
	wpa sitecourier approve 1 >/dev/null
	has "$old old: connected" "$(wpb sitecourier ping 1)" "Status: active"
	local va vb out
	va=$(wpa eval 'echo SITECOURIER_VERSION;'); vb=$(wpb eval 'echo SITECOURIER_VERSION;')
	eq "$old old: that side runs $OLD_V" "$([ $old = a ] && echo "$va" || echo "$vb")" "$OLD_V"
	out=$(wpb sitecourier migrate 1 --direction=push --db --files=themes --dry-run)
	has "$old old: push dry run completes" "$out" "completed."
	has "$old old: push dry run shows the total" "$out" "contains 1 WooCommerce order"
	if [ $old = a ]; then
		has "push dry run names the skipped order check" "$out" "Could not check for newer orders"
		has "push dry run names the skipped folder check" "$out" "Could not check whether the destination folders are writable"
	fi
	out=$(wpb sitecourier migrate 1 --direction=push --db --files=themes --yes)
	has "$old old: push completes" "$out" "completed."
	eq "$old old: A has B's post and file" "$(wpa eval 'echo count(get_posts(array("title"=>"From B"))), (int) is_file(get_theme_root()."/sc-b.txt");')" "11"
	has "$old old: rollback completes" "$(wpb sitecourier rollback "$(wpb eval 'echo SiteCourier\Jobs::all(array("limit"=>1))[0]["id"];')" --yes)" "completed."
	eq "$old old: A is back" "$(wpa eval 'echo count(get_posts(array("title"=>"From A"))), count(get_posts(array("title"=>"From B"))), (int) is_file(get_theme_root()."/sc-b.txt");')" "100"
	wpb eval 'wp_insert_post(array("post_title"=>"B order","post_type"=>"shop_order","post_status"=>"wc-processing"));' >/dev/null
	out=$(wpb sitecourier migrate 1 --direction=pull --db --files=themes --dry-run)
	has "$old old: pull dry run completes" "$out" "completed."
	if [ $old = a ]; then
		has "pull dry run names the skipped order check" "$out" "Could not check for newer orders"
		case "$out" in *"Could not check whether"*) bad "pull: folder check runs on this site" "$out";; *) ok "pull: folder check runs on this site";; esac
	fi
	has "$old old: pull completes" "$(wpb sitecourier migrate 1 --direction=pull --db --files=themes --yes)" "completed."
	eq "$old old: B has A's post and file" "$(wpb eval 'echo count(get_posts(array("title"=>"From A"))), (int) is_file(get_theme_root()."/sc-a.txt");')" "11"
	eq "$old old: no PHP errors from SiteCourier" "$(for s in a b; do "wp$s" eval 'echo is_file(WP_CONTENT_DIR."/debug.log") ? file_get_contents(WP_CONTENT_DIR."/debug.log") : "";'; done | grep -i sitecourier | head -3)" ""
	summary
}
( scenario a ) > "$TMP/a.txt" 2>&1 & PA=$!
( scenario b ) > "$TMP/b.txt" 2>&1 & PB=$!
wait $PA; RA=$?
wait $PB; RB=$?
cat "$TMP/a.txt" "$TMP/b.txt"
rm -rf "$TMP"
[ $RA = 0 ] && [ $RB = 0 ]
