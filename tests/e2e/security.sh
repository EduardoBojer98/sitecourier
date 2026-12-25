#!/usr/bin/env bash
# Authorization + remote API attack tests. Requires paired dev sites (B -> A, env 1).
. "$(dirname "$0")/lib.sh"
P=/var/www/html/wp-content/plugins/sitecourier/tests/e2e
OUT=$( { wpa eval-file $P/authz.php; wpb eval-file $P/attacks.php; } )
# ADR-016: each dry-run check needs its own scope. A narrows B's connection for a moment, then restores it.
scopes() { wpa eval '$e=array_values(array_filter(SiteCourier\Connections::all(), function($e){ return "incoming"===$e["direction"] && "active"===$e["status"]; }))[0]; echo implode(",", (array) $e["scopes"]); if ("'"$1"'") SiteCourier\Connections::update($e["id"], array("scopes"=>explode(",", "'"$1"'")));'; }
WAS=$(scopes "")
trap 'scopes "$WAS" >/dev/null' EXIT
for c in orders_last:db:read:db:write,files:read,files:write orders_newer:db:write:db:read,files:read,files:write files_check:files:write:db:read,db:write,files:read; do
	OP=${c%%:*}; REST=${c#*:}; NEED=$(echo "$REST" | cut -d: -f1,2); HAVE=$(echo "$REST" | cut -d: -f3-)
	scopes "$HAVE" >/dev/null
	R=$(wpb eval 'try { SiteCourier\RemoteClient::call(SiteCourier\Connections::get(1), "'"$OP"'", array("roots"=>array("plugins"))); echo "allowed"; } catch (Exception $e) { echo $e->getMessage(); }')
	case "$R" in *"missing permission: $NEED"*) OUT+=$'\n'"PASS  $OP refused without $NEED";; *) OUT+=$'\n'"FAIL  $OP without $NEED -> $R";; esac
done
scopes "$WAS" >/dev/null
R=$(wpb eval 'foreach (array("orders_last","orders_newer","files_check") as $o) { SiteCourier\RemoteClient::call(SiteCourier\Connections::get(1), $o, array("roots"=>array("plugins"))); } echo "allowed";')
[ "$R" = allowed ] && OUT+=$'\nPASS  all three checks answer with full scopes' || OUT+=$'\n'"FAIL  checks with full scopes -> $R"
echo "$OUT"
PASS=$(echo "$OUT" | grep -c '^PASS'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
summary
