#!/usr/bin/env bash
# Backup lógico do banco do N1Rota (pg_dump formato custom), gravado pelo host:
# - arquivo e checksum com permissão 600 (diretório 700), escrita atômica (.partial → final);
# - dump validado com pg_restore --list antes de ser aceito;
# - retenção local: apaga os mais antigos que BACKUP_KEEP_DAYS, mas mantém sempre
#   os BACKUP_KEEP_MIN mais recentes (backup parado não zera o histórico);
# - cópia externa opcional (Nissitech Backups, backup-remote.sh): BACKUP_REMOTE deve
#   ser um remoto rclone do tipo crypt (ex.: "nissitech-crypt:n1rota"); o arquivo é
#   criptografado antes de sair da VPS e conferido depois do envio. Sem BACKUP_REMOTE,
#   o backup fica SÓ nesta VPS — não protege contra perda do servidor.
# Qualquer falha (dump, validação, criptografia, autenticação, envio, conferência)
# encerra com código diferente de zero e sem a linha final "Backup concluído".
# Agendado pelo cron do host (deploy/scripts/crontab.example).
set -euo pipefail
umask 077
# shellcheck source=deploy/scripts/backup-remote.sh
source "$(dirname "${BASH_SOURCE[0]}")/backup-remote.sh"

BASE="${N1ROTA_BASE:-/srv/n1rota}"
ENV_COMPOSE="$BASE/.env.compose"
DIR="$(sed -n 's/^N1ROTA_BACKUP_DIR=//p' "$ENV_COMPOSE" 2>/dev/null)"
DIR="${DIR:-/var/backups/n1rota}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
KEEP_MIN="${BACKUP_KEEP_MIN:-7}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
FILE="n1rota-$STAMP.dump"
COMPOSE=(docker compose --project-directory "$BASE" -f "$BASE/repo/deploy/n1rota/compose.yml" --env-file "$ENV_COMPOSE")

# Fora de um deploy (que já detém a trava), não roda junto com outro deploy/backup.
if [[ -z "${N1ROTA_BACKUP_LOCKED:-}" ]]; then
  exec 9>"$BASE/.deploy.lock"
  flock -n 9 || { echo "Deploy ou backup em andamento; nada feito."; exit 1; }
fi

mkdir -p "$DIR"
chmod 700 "$DIR"

"${COMPOSE[@]}" exec -T postgres pg_dump -U postgres -d n1rota -Fc > "$DIR/$FILE.partial"
"${COMPOSE[@]}" exec -T postgres pg_restore --list < "$DIR/$FILE.partial" > /dev/null
mv "$DIR/$FILE.partial" "$DIR/$FILE"
(cd "$DIR" && sha256sum "$FILE" > "$FILE.sha256")

if [[ -n "${BACKUP_REMOTE:-}" ]]; then
  remote_upload "$DIR/$FILE"
  remote_prune
else
  echo "AVISO: BACKUP_REMOTE não definido — sem cópia fora da VPS."
fi

# Retenção: só arquivos além dos KEEP_MIN mais recentes e mais velhos que KEEP_DAYS.
mapfile -t dumps < <(ls -1t "$DIR"/n1rota-*.dump 2>/dev/null || true)
for old in "${dumps[@]:$KEEP_MIN}"; do
  if [[ -n "$(find "$old" -mtime +"$KEEP_DAYS")" ]]; then
    rm -f "$old" "$old.sha256"
  fi
done
rm -f "$DIR"/*.partial 2>/dev/null || true

echo "Backup concluído: $DIR/$FILE ($(du -h "$DIR/$FILE" | cut -f1))"
