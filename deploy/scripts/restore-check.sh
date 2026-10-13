#!/usr/bin/env bash
# Verifica que o backup mais recente restaura: carrega o dump em um banco
# temporário, confere tabelas essenciais e o descarta. Não toca no banco ativo.
# Agende semanalmente; falha = backup não confiável.
set -euo pipefail

BASE=/srv/n1rota
DIR="${N1ROTA_BACKUP_DIR:-/var/backups/n1rota}"
CHECK_DB=n1rota_restore_check
COMPOSE=(docker compose --project-directory "$BASE" -f "$BASE/repo/deploy/n1rota/compose.yml" --env-file "$BASE/.env.compose")
PSQL=("${COMPOSE[@]}" exec -T postgres psql -U postgres -v ON_ERROR_STOP=1 -At)

LATEST="$(ls -1t "$DIR"/n1rota-*.dump | head -1)"
sha256sum --check --status "$LATEST.sha256"
NAME="$(basename "$LATEST")"

"${PSQL[@]}" -d postgres -c "drop database if exists $CHECK_DB"
"${PSQL[@]}" -d postgres -c "create database $CHECK_DB"
trap '"${PSQL[@]}" -d postgres -c "drop database if exists $CHECK_DB" >/dev/null' EXIT

"${COMPOSE[@]}" exec -T postgres pg_restore -U postgres -d "$CHECK_DB" --no-owner --exit-on-error "/backups/$NAME"

for table in public.migrations core.users core.tenants finance.earnings billing.subscriptions; do
  "${PSQL[@]}" -d "$CHECK_DB" -c "select count(*) from $table" >/dev/null
done

echo "Restauração verificada: $NAME ($("${PSQL[@]}" -d "$CHECK_DB" -c 'select count(*) from public.migrations') migrations)."
