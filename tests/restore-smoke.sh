#!/usr/bin/env bash
# Rehearse a local restore with no network or shared database/WordPress volumes.
set -euo pipefail
cd "$(dirname "$0")/.."
snapshot=${1:?Pass a verified backups/daily/daily-... directory}
[[ "$snapshot" =~ ^backups/daily/daily-[0-9]{8}T[0-9]{6}Z$ && -d "$snapshot" && ! -L "$snapshot" ]]
docker run --rm -i --network none --entrypoint bash \
  --mount "type=bind,source=$PWD/$snapshot,target=/backup,readonly" mysql:8.4 -s <<'DRILL'
set -euo pipefail
cd /backup
sha256sum -c SHA256SUMS
mkdir /restore
tar -xzf wordpress.tar.gz --no-same-owner -C /restore
test -s /restore/wp-config.php
test -s /restore/wp-content/plugins/xdj-business/xdj-business.php
test -s /restore/wp-content/themes/xdj-site/style.css
test -d /restore/wp-content/uploads
mysqld --initialize-insecure --user=mysql --datadir=/var/lib/mysql >/tmp/init.log 2>&1
mysqld --skip-networking --user=mysql --socket=/tmp/rehearsal.sock >/tmp/restore.log 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
db=(mysql -uroot --socket=/tmp/rehearsal.sock -N)
for i in {1..60}; do
  if "${db[@]}" -e 'SELECT 1' >/dev/null 2>&1; then break; fi
  sleep 1
done
"${db[@]}" -e 'CREATE DATABASE verify_restore'
"${db[@]}" verify_restore < database.sql
test "$("${db[@]}" verify_restore -e "SELECT COUNT(*) FROM wp_posts WHERE post_status='publish' AND post_type='product'")" -ge 126
test "$("${db[@]}" verify_restore -e "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key='_xdj_market'")" -ge 42
"${db[@]}" verify_restore -e 'CHECK TABLE wp_posts,wp_options,wp_xdj_inquiries,wp_xdj_inquiries_history,wp_xdj_daily' | grep -c 'status[[:space:]]OK' | grep -qx 5
kill "$server"
wait "$server"
trap - EXIT
echo 'Offline archive restore, catalogue, market and database integrity checks passed.'
DRILL
