#!/usr/bin/env bash
# Clean-install activation test: fresh WP + WooCommerce, WP_DEBUG on, SiteCourier activate/use/deactivate/uninstall.
# Env: PHP_TAG (php8.1-apache) WP_VERSION (latest) WC_VERSION (latest) PLUGIN_SRC (dir copied in as the plugin) WPCLI_PHAR.
set -u
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
export PHP_TAG="${PHP_TAG:-php8.1-apache}"
WP_VERSION="${WP_VERSION:-latest}"
WC_VERSION="${WC_VERSION:-latest}"
PHAR="${WPCLI_PHAR:-/tmp/claude-1000/s/629614297872/scratchpad/wp-cli.phar}"
TAG="$(printf '%s' "$PHP_TAG-$WP_VERSION" | tr -c 'a-z0-9\n' '-')"
P="sc-clean-$TAG"
DC=(docker compose -p "$P" -f "$ROOT/dev/clean/docker-compose.yml")
ADMIN_PW="Adm-$RANDOM-clean-$RANDOM"
PASS=0; FAIL=0
ok()  { echo "PASS $1"; PASS=$((PASS+1)); }
bad() { echo "FAIL $1${2:+ -- $2}"; FAIL=$((FAIL+1)); }
check() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1" "got '$2', want '$3'"; fi; }
wp()   { "${DC[@]}" exec -T -u www-data wp php -d memory_limit=512M /tmp/wp-cli.phar --path=/var/www/html "$@"; }
sh_w() { "${DC[@]}" exec -T -u www-data wp bash -c "$1"; }
cleanup() { "${DC[@]}" down -v >/dev/null 2>&1; rm -rf "${SRC_TMP:-/nonexistent}"; }
[ -n "${KEEP:-}" ] || trap cleanup EXIT

"${DC[@]}" down -v >/dev/null 2>&1
echo "== $P (PHP_TAG=$PHP_TAG WP_VERSION=$WP_VERSION WC_VERSION=$WC_VERSION)"
"${DC[@]}" up -d >/dev/null 2>&1 || { echo "FAIL compose up"; exit 1; }
for i in $(seq 1 60); do "${DC[@]}" exec -T wp test -f /var/www/html/wp-config.php 2>/dev/null && break; sleep 1; done
"${DC[@]}" cp "$PHAR" wp:/tmp/wp-cli.phar >/dev/null 2>&1
PORT="$("${DC[@]}" port wp 80 | sed 's/.*://')"
URL="http://127.0.0.1:$PORT"
VERARG=(); [ "$WP_VERSION" != latest ] && VERARG=(--version="$WP_VERSION")
wp core download "${VERARG[@]}" --force --skip-content >/dev/null 2>&1 || echo "WARN core download failed"  # the image ships an older WP than "latest"
for i in $(seq 1 60); do wp db check >/dev/null 2>&1 && break; sleep 2; done
for c in WP_DEBUG WP_DEBUG_LOG WP_DEBUG_DISPLAY SCRIPT_DEBUG; do wp config set "$c" true --raw --type=constant >/dev/null; done
wp core install --url="$URL" --title=Clean --admin_user=admin --admin_password="$ADMIN_PW" --admin_email=a@example.com --skip-email >/dev/null 2>&1 \
  && ok "wp install" || bad "wp install"
echo "   WP $(wp core version) PHP $(wp eval 'echo PHP_VERSION;')"
WCARGS=(); [ "$WC_VERSION" != latest ] && WCARGS=(--version="$WC_VERSION")
wp plugin install woocommerce "${WCARGS[@]}" --activate >/dev/null 2>&1 && ok "woocommerce active ($(wp eval 'echo WC()->version;'))" || bad "woocommerce install"
wp transient delete _wc_activation_redirect >/dev/null 2>&1  # WooCommerce's first admin_init redirects and exits, which would end the next admin-context wp-cli command.

# Plugin files: copied, not mounted.
if [ -n "${PLUGIN_SRC:-}" ]; then SRC="$PLUGIN_SRC"; else
  SRC_TMP="$(mktemp -d)"; SRC="$SRC_TMP/sitecourier"; mkdir -p "$SRC"
  for f in sitecourier.php uninstall.php readme.txt LICENSE includes assets languages; do [ -e "$ROOT/$f" ] && cp -a "$ROOT/$f" "$SRC/"; done
fi
"${DC[@]}" cp "$SRC" wp:/var/www/html/wp-content/plugins/sitecourier >/dev/null 2>&1
"${DC[@]}" exec -T -u root wp chown -R www-data:www-data /var/www/html/wp-content/plugins/sitecourier

sh_w ': > /var/www/html/wp-content/debug.log'
OUT="$(wp eval 'ob_start(); $r = activate_plugin( "sitecourier/sitecourier.php" ); $o = ob_get_clean(); echo is_wp_error( $r ) ? "ERR:" . $r->get_error_message() : "OUT:[" . $o . "]";' 2>&1)"
check "activation prints nothing" "$OUT" "OUT:[]"
sched() { wp eval 'echo wp_next_scheduled( "'"$1"'" ) ? 1 : 0;'; }
check "tick scheduled" "$(sched sitecourier_tick)" 1
check "daily scheduled" "$(sched sitecourier_daily)" 1
ntab() { wp eval 'global $wpdb; echo count( $wpdb->get_col( $wpdb->prepare( "SHOW TABLES LIKE %s", "%" . $wpdb->esc_like( "sitecourier" ) . "%" ) ) );'; }
check "6 tables exist" "$(ntab)" 6
DEA="$(wp plugin deactivate sitecourier 2>&1; echo "exit=$?")"
[ "$(sched sitecourier_tick)" = 0 ] || { echo "   deactivate output: [$DEA]"; wp plugin list --fields=name,status; wp eval "var_dump(wp_next_scheduled(\"sitecourier_tick\"));"; }
check "deactivate clears tick" "$(sched sitecourier_tick)" 0
check "deactivate clears daily" "$(sched sitecourier_daily)" 0
sleep 5  # Background requests started before deactivation (e.g. WooCommerce loopbacks) must not re-add the events.
check "still cleared after 5s" "$(sched sitecourier_tick)$(sched sitecourier_daily)" 00
wp plugin activate sitecourier >/dev/null 2>&1 && ok "reactivate" || bad "reactivate"
check "reactivate schedules tick" "$(sched sitecourier_tick)" 1

# HTTP as the admin.
J="$(mktemp)"
curl -s -o /dev/null -c "$J" -b "$J" -b 'wordpress_test_cookie=WP%20Cookie%20check' --data-urlencode 'log=admin' --data-urlencode "pwd=$ADMIN_PW" --data-urlencode 'testcookie=1' "$URL/wp-login.php"
BAD_RE='(Notice|Warning|Deprecated|Fatal error)(</b>)?: .* on line '  # PHP's own message format; not WordPress's "PHP Update Required" box.
page() { # name path
  local body code; body="$(mktemp)"
  code="$(curl -s -o "$body" -w '%{http_code}' -b "$J" -c "$J" "$URL/$2")"
  if [ "$code" != 200 ]; then bad "GET $1" "HTTP $code"
  elif grep -Eq "$BAD_RE" "$body"; then bad "GET $1" "PHP message in body"; grep -E -m3 "$BAD_RE" "$body"
  else ok "GET $1"; fi
  LAST="$body"
}
page front ""
page wp-admin wp-admin/
page plugins.php wp-admin/plugins.php
page sitecourier "wp-admin/admin.php?page=sitecourier"
NONCE="$(grep -o 'window.SiteCourier = {[^;]*' "$LAST" | grep -o '"nonce":"[^"]*"' | head -1 | cut -d'"' -f4)"
page wp-cron wp-cron.php
code="$(curl -s -o "$LAST" -w '%{http_code}' -b "$J" -H "X-WP-Nonce: $NONCE" "$URL/?rest_route=/sitecourier/v1/admin/status")"
if [ "$code" = 200 ] && ! grep -Eq "$BAD_RE" "$LAST"; then ok "REST admin/status"; else bad "REST admin/status" "HTTP $code"; fi
rm -f "$J"

# Uninstall without deleting files.
wp plugin deactivate sitecourier >/dev/null 2>&1
wp eval 'uninstall_plugin( "sitecourier/sitecourier.php" );' >/dev/null 2>&1
check "uninstall: no tables" "$(ntab)" 0
LEFT="$(wp eval 'global $wpdb; echo implode( ",", $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->options, "%" . $wpdb->esc_like( "sitecourier" ) . "%", "%" . $wpdb->esc_like( "siteferry" ) . "%" ) ) );')"
check "uninstall: no options or transients" "$LEFT" ""
check "uninstall: no cron events" "$(sched sitecourier_tick)$(sched sitecourier_daily)" 00
check "uninstall: no storage dir" "$(sh_w 'ls /var/www/html/wp-content/uploads | grep -c sitecourier-storage-')" 0

LOG="$(sh_w 'cat /var/www/html/wp-content/debug.log 2>/dev/null')"
OURS="$(printf '%s\n' "$LOG" | grep -i 'sitecourier' || true)"
check "debug.log: no line from SiteCourier" "$OURS" ""
if [ -n "${ALLOW_CORE_NOTICES:-}" ]; then  # WP 6.2 predates PHP 8.3/8.4: core's own deprecations are expected there.
  echo "   debug.log: $(printf '%s' "$LOG" | grep -c . ) lines, none from SiteCourier (core/WooCommerce on an unsupported PHP)"
elif [ -z "$LOG" ]; then ok "debug.log empty"; else bad "debug.log empty"; echo "$LOG" | head -20; fi
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
