#!/usr/bin/env bash
# Backup lógico do banco do N1Rota (pg_dump custom), com retenção local e
# cópia externa opcional via rclone (BACKUP_REMOTE, ex.: "b2:nissitech-backups/n1rota").
# Agende no cron do host (ex.: diariamente às 03:00).
set -euo pipefail

BASE=/srv/n1rota
DIR="${N1ROTA_BACKUP_DIR:-/var/backups/n1rota}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
FILE="n1rota-$STAMP.dump"
COMPOSE=(docker compose --project-directory "$BASE" -f "$BASE/repo/deploy/n1rota/compose.yml" --env-file "$BASE/.env.compose")

mkdir -p "$DIR"
"${COMPOSE[@]}" exec -T postgres pg_dump -U postgres -d n1rota -Fc -f "/backups/$FILE"
"${COMPOSE[@]}" exec -T postgres pg_restore --list "/backups/$FILE" >/dev/null
sha256sum "$DIR/$FILE" > "$DIR/$FILE.sha256"

if [[ -n "${BACKUP_REMOTE:-}" ]]; then
  rclone copy "$DIR/$FILE" "$BACKUP_REMOTE" && rclone copy "$DIR/$FILE.sha256" "$BACKUP_REMOTE"
fi

find "$DIR" -name 'n1rota-*.dump*' -mtime +"$KEEP_DAYS" -delete
echo "Backup: $DIR/$FILE"
