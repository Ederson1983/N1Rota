#!/usr/bin/env bash
# Teste automatizado de restauração: confere o checksum do dump mais recente,
# restaura em um banco temporário do mesmo PostgreSQL, compara a quantidade de
# migrations e confere tabelas essenciais; depois descarta o banco temporário.
# Não toca no banco ativo. Agendado semanalmente; falha = backup não confiável.
# Isto NÃO substitui a recuperação completa (ver deploy/README.md, "Recuperação").
# Uso: restore-check.sh [arquivo.dump]  (padrão: o dump local mais recente; o
# restore-from-remote.sh passa a cópia recuperada do armazenamento externo).
set -euo pipefail

BASE="${N1ROTA_BASE:-/srv/n1rota}"
ENV_COMPOSE="$BASE/.env.compose"
DIR="$(sed -n 's/^N1ROTA_BACKUP_DIR=//p' "$ENV_COMPOSE" 2>/dev/null)"
DIR="${DIR:-/var/backups/n1rota}"
CHECK_DB=n1rota_restore_check
COMPOSE=(docker compose --project-directory "$BASE" -f "$BASE/repo/deploy/n1rota/compose.yml" --env-file "$ENV_COMPOSE")
PSQL=("${COMPOSE[@]}" exec -T postgres psql -U postgres -v ON_ERROR_STOP=1 -At)

LATEST="${1:-$(ls -1t "$DIR"/n1rota-*.dump 2>/dev/null | head -1 || true)}"
[[ -n "$LATEST" && -f "$LATEST" ]] || { echo "FALHA: nenhum backup em $DIR"; exit 1; }
(cd "$(dirname "$LATEST")" && sha256sum --check --status "$(basename "$LATEST").sha256") || { echo "FALHA: checksum de $LATEST"; exit 1; }

"${PSQL[@]}" -d postgres -c "drop database if exists $CHECK_DB" >/dev/null
"${PSQL[@]}" -d postgres -c "create database $CHECK_DB" >/dev/null
trap '"${PSQL[@]}" -d postgres -c "drop database if exists $CHECK_DB" >/dev/null' EXIT

# O dump vai pela entrada padrão: não depende do diretório montado no contêiner.
"${COMPOSE[@]}" exec -T postgres pg_restore -U postgres -d "$CHECK_DB" --no-owner --exit-on-error < "$LATEST"

for table in public.migrations core.users core.tenants finance.earnings billing.subscriptions billing.subscription_events legal.documents; do
  "${PSQL[@]}" -d "$CHECK_DB" -c "select count(*) from $table" >/dev/null
done

restored="$("${PSQL[@]}" -d "$CHECK_DB" -c 'select count(*) from public.migrations')"
live="$("${PSQL[@]}" -d n1rota -c 'select count(*) from public.migrations')"
echo "Restauração verificada: $(basename "$LATEST") — $restored migrations (banco ativo: $live)."
if (( restored < live )); then
  echo "AVISO: o backup é anterior às últimas migrations; rode um backup novo."
fi
