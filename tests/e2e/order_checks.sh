#!/usr/bin/env bash
# 0.5.0 dry-run checks (ADR-016): newer orders in both WooCommerce storages, unwritable folders, broken serialized
# values, and that a dry run changes nothing on either site. Only dry runs; fixtures are removed at the end.
# With WooCommerce active on both sites (throwaway stack, option sc_order_fixture=1) the orders are real ones.
. "$(dirname "$0")/lib.sh"
F=/var/www/html/wp-content/plugins/sitecourier/tests/e2e/order_fixture.php
fx() { "wp$1" eval-file $F "${@:2}"; }
both() { fx a "$@" & fx b "$@"; wait; }
orders() { fx a orders "$1" >/dev/null & fx b orders "$2" >/dev/null; wait; } # orders <A> <B>
dry() { wpb sitecourier migrate 1 --direction="$1" "${@:2}" --dry-run 2>&1; }
hasnt() { case "$2" in *"$3"*) bad "$1" "$(echo "$2" | grep -F "$3" | head -2)";; *) has "$1" "$2" "completed.";; esac; } # Absent, and the job did complete.
MODE=
MU=
cleanup() {
	[ -n "$MODE" ] && wpa eval 'chmod(get_theme_root(), octdec("'"$MODE"'"));' >/dev/null
	both off >/dev/null
	[ -n "$MU" ] && both mu >/dev/null
}
R=$(both snap); case "$R" in *REFUSED*) echo "$R"; exit 1;; esac
trap cleanup EXIT
T="Warning: Destination contains"

echo "== no orders anywhere"
hasnt "no WooCommerce data: no order warning" "$(dry push --db)" "WooCommerce order"

for S in posts wc_orders; do
	echo "== orders stored in $S"
	OTHER=$([ $S = posts ] && echo wc_orders || echo posts)
	both mode "$([ $S = posts ] && echo posts || echo hpos)" >/dev/null
	orders 2026-02-01,2026-02-03 2026-02-01,2026-02-02
	OUT=$(dry push --db)
	has "$S: total (refund, trash and draft not counted)" "$OUT" "$T 2 WooCommerce orders"
	has "$S: equal totals, newer order found" "$OUT" "1 destination order is newer than the latest order on the source (2026-02-02 10:00:00 UTC)"
	has "$S: files-only push suggested" "$OUT" "use a files-only push"
	hasnt "$S: only $OTHER selected, no warning" "$(dry push --db --tables=$OTHER,options)" "WooCommerce order"
	OUT=$(dry pull --db --tables=$S)
	has "$S: pull warns about this site's orders" "$OUT" "$T 2 WooCommerce orders"
	hasnt "$S: pull, none newer" "$OUT" "newer than the latest order"
	orders 2026-02-01,2026-02-02,2026-02-03 2026-02-01
	OUT=$(dry push --db --tables=$S,options)
	has "$S: more orders on the destination" "$OUT" "2 destination orders are newer"
	orders 2026-02-01,2026-02-02,2026-02-03 ""
	has "$S: source without orders" "$(dry push --db --tables=$S)" "3 orders exist only on the destination"
	orders "" 2026-02-01
	hasnt "$S: destination without orders" "$(dry push --db --tables=$S)" "WooCommerce order"
done

echo "== folders and replacement preview; a dry run changes nothing"
eq "broken serialized value added on B" "$(fx b broken)" "ok"
MU=1
eq "mu-plugins missing on both sites" "$(both nomu | tr -d '\n' | sed 's/removed/absent/g')" "absentabsent"
MODE=$(wpa eval 'echo substr(sprintf("%o", fileperms(get_theme_root())), -4); chmod(get_theme_root(), 0555);')
SA=$(fx a snap); SB=$(fx b snap)
OUT=$(dry push --db --files=uploads,themes,plugins,mu-plugins,languages)
has "unwritable themes folder reported" "$OUT" 'folder "themes" does not look writable'
eq "no other folder reported" "$(echo "$OUT" | grep -c '^Warning: .*does not look writable')" "1"
hasnt "unselected folder not reported" "$(dry push --files=plugins)" "does not look writable"
has "unparseable value counted in the sample" "$OUT" '"unparsed": 1'
has "serialized example labelled" "$OUT" '"serialized": true'
eq "A unchanged ($SA)" "$(fx a snap)" "$SA"
eq "B unchanged" "$(fx b snap)" "$SB"
summary
