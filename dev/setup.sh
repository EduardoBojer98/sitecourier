#!/usr/bin/env bash
# Fresh install of both sites with synthetic data. Dev passwords are throwaway and local-only.
set -euo pipefail
cd "$(dirname "$0")"
docker compose up -d --wait 2>/dev/null || docker compose up -d
for i in $(seq 1 60); do docker compose exec -T db-a mariadb-admin ping -uroot -pdevroot >/dev/null 2>&1 && docker compose exec -T db-b mariadb-admin ping -uroot -pdevroot >/dev/null 2>&1 && ./wp a core version >/dev/null 2>&1 && break; sleep 2; done
inst() { ./wp "$1" core install --url="http://site$1.localtest.me:$2" --title="Site ${1^^}" --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email; }
./wp a core is-installed 2>/dev/null || inst a 8081
./wp b core is-installed 2>/dev/null || inst b 8082
for s in a b; do
  ./wp $s user get editor >/dev/null 2>&1 || ./wp $s user create editor editor@example.test --role=editor --user_pass=editor
  ./wp $s user get sub >/dev/null 2>&1 || ./wp $s user create sub sub@example.test --role=subscriber --user_pass=sub
  ./wp $s plugin activate sitecourier
  ./wp $s rewrite structure '/%postname%/' --hard >/dev/null
done
echo ready
