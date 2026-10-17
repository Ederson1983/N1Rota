#!/usr/bin/env bash
# Teste de restauração a partir da cópia externa criptografada (Nissitech Backups):
# baixa a cópia (o remoto crypt descriptografa com a chave do rclone.conf), confere
# o checksum e a restaura em um banco TEMPORÁRIO via restore-check.sh, que é
# descartado no fim. Nunca restaura sobre o banco ativo.
# Uso: restore-from-remote.sh [n1rota-AAAAMMDDTHHMMSSZ.dump]  (padrão: a mais recente)
set -euo pipefail
umask 077
HERE="$(dirname "${BASH_SOURCE[0]}")"
# shellcheck source=deploy/scripts/backup-remote.sh
source "$HERE/backup-remote.sh"

remote_preflight
NAME="${1:-$(rclone lsf --files-only --include 'n1rota-*.dump' "$BACKUP_REMOTE" | sort -r | head -1)}"
[[ -n "$NAME" ]] || die "nenhuma cópia em $BACKUP_REMOTE."

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
remote_fetch "$NAME" "$WORK"
"$HERE/restore-check.sh" "$WORK/$NAME"
echo "Restauração da cópia externa verificada: $NAME"
