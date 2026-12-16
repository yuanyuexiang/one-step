#!/usr/bin/env bash
# Single-purpose backup container. No Docker socket, public ports or write access to WordPress.
set -euo pipefail
umask 077
cd /snapshots
snapshot() {
  local stamp stage
  stamp=$(date -u +%Y%m%dT%H%M%SZ)
  stage=$(mktemp -d ".partial-$stamp-XXXXXXXX")
  MYSQL_PWD=$(cat /run/secrets/db_password) mysqldump --host=db --user="$MYSQL_USER" \
    --single-transaction --no-tablespaces --skip-lock-tables --set-gtid-purged=OFF \
    --default-character-set=utf8mb4 "$MYSQL_DATABASE" > "$stage/database.sql" || return 1
  test -s "$stage/database.sql" || return 1
  tar -czf "$stage/wordpress.tar.gz" -C /source . || return 1
  tar -tzf "$stage/wordpress.tar.gz" >/dev/null || return 1
  (cd "$stage" && sha256sum database.sql wordpress.tar.gz > SHA256SUMS && sha256sum -c SHA256SUMS) || return 1
  mv "$stage" "daily-$stamp" || return 1
  touch /snapshots/.last-success
  echo "Verified snapshot daily-$stamp"
  # Only prune this job's completed daily snapshots, never release or manual backups.
  for old in daily-????????T??????Z; do
    [[ -d "$old" && ! -L "$old" && -f "$old/SHA256SUMS" ]] || continue
    if [[ -n $(find "$old" -maxdepth 0 -mtime +6 -print) ]]; then
      rm -f -- "$old/database.sql" "$old/wordpress.tar.gz" "$old/SHA256SUMS"
      rmdir "$old" || true
    fi
  done
}
while true; do
  if [[ ${1:-} == once || ! -f .last-success || -z $(find .last-success -mmin -1440 -print) ]]; then
    if ! snapshot; then
      echo 'Snapshot failed. Retrying in one hour.' >&2
      [[ ${1:-} != once ]] || exit 1
    fi
  fi
  [[ ${1:-} != once ]] || exit 0
  sleep 3600
done
