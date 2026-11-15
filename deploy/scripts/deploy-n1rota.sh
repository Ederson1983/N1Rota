#!/usr/bin/env bash
# Implanta uma versão do N1Rota na VPS.
# Uso: deploy-n1rota.sh <tag-ou-commit>
#   N1ROTA_BASE=/srv/n1rota (padrão) ou /srv/n1rota-homolog (homologação).
#
# Ordem: checkout → build → banco no ar → backup → migrations → role de runtime →
# verificação de RLS e de ambiente → troca dos contêineres → health check.
# Até a troca, a versão anterior continua atendendo. As migrations, porém, já
# terão sido aplicadas ao banco: este script NÃO desfaz migrations. Reverter =
# restaurar o backup feito no passo 4 e implantar a versão anterior
# (procedimento em deploy/README.md, "Recuperação").
set -euo pipefail

VERSION="${1:?informe a tag ou o commit a implantar}"
BASE="${N1ROTA_BASE:-/srv/n1rota}"
ENV_COMPOSE="$BASE/.env.compose"
COMPOSE=(docker compose --project-directory "$BASE" -f "$BASE/repo/deploy/n1rota/compose.yml" --env-file "$ENV_COMPOSE")
export N1ROTA_VERSION="$VERSION"
# O web acompanha a mesma versão: com N1ROTA_WEB_VERSION fixado no .env.compose, o build gravava a
# imagem nova com a etiqueta antiga (e apagava a imagem de reversão dessa etiqueta).
export N1ROTA_WEB_VERSION="$VERSION"
ARTISAN=("${COMPOSE[@]}" run --rm --no-deps app php artisan)

log() { printf '[deploy %s] %s\n' "$(date -u +%FT%TZ)" "$*"; }

for file in "$ENV_COMPOSE" "$BASE/.env.production"; do
  [[ -f "$file" ]] || { log "FALTA $file (copie dos exemplos e preencha)"; exit 1; }
done

# Um deploy por vez (também evita concorrer com o backup agendado).
exec 9>"$BASE/.deploy.lock"
flock -n 9 || { log "Outro deploy ou backup em andamento."; exit 1; }

PREVIOUS="$(sed -n 's/^N1ROTA_VERSION=//p' "$ENV_COMPOSE")"
log "Versão $VERSION (anterior: ${PREVIOUS:-nenhuma})"
git -C "$BASE/repo" fetch --tags --quiet origin
git -C "$BASE/repo" checkout --quiet "$VERSION"

log "Build das imagens"
"${COMPOSE[@]}" build app web

log "Banco no ar"
"${COMPOSE[@]}" up -d --wait postgres

log "Backup antes das migrations"
N1ROTA_BACKUP_LOCKED=1 "$BASE/repo/deploy/scripts/backup-postgres.sh"

log "Migrations (identidade de migrations), role de runtime e verificações"
"${ARTISAN[@]}" migrate --force --database=pgsql_migrations
"${ARTISAN[@]}" n1rota:db:provision-runtime-role
"${ARTISAN[@]}" n1rota:db:verify-rls
"${ARTISAN[@]}" n1rota:env:check

log "Subindo a nova versão"
"${COMPOSE[@]}" up -d --remove-orphans --wait
# Registra a versão ativa: comandos manuais de compose passam a usar a mesma imagem.
if grep -q '^N1ROTA_VERSION=' "$ENV_COMPOSE"; then
  sed -i "s/^N1ROTA_VERSION=.*/N1ROTA_VERSION=$VERSION/" "$ENV_COMPOSE"
else
  echo "N1ROTA_VERSION=$VERSION" >> "$ENV_COMPOSE"
fi
if grep -q '^N1ROTA_WEB_VERSION=' "$ENV_COMPOSE"; then
  sed -i "s/^N1ROTA_WEB_VERSION=.*/N1ROTA_WEB_VERSION=$VERSION/" "$ENV_COMPOSE"
fi
for service in app worker scheduler; do
  "${COMPOSE[@]}" exec -T "$service" php artisan optimize >/dev/null
done

log "Health check"
for _ in $(seq 1 30); do
  if "${COMPOSE[@]}" exec -T web wget -qO- http://127.0.0.1:8080/up >/dev/null 2>&1; then
    log "Versão $VERSION no ar."
    exit 0
  fi
  sleep 2
done

log "FALHA: /up não respondeu com a versão $VERSION. Veja: docker compose logs app web."
log "Recuperação: deploy/README.md, seção Recuperação (backup do passo 4 + versão ${PREVIOUS:-anterior})."
exit 1
