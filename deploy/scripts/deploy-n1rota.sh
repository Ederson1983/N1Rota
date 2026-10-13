#!/usr/bin/env bash
# Implanta uma versão do N1Rota na VPS (em /srv/n1rota, com o repositório em ./repo).
# Uso: deploy-n1rota.sh <tag-ou-commit>
# Para em qualquer falha; a versão anterior continua no ar até o "up" final.
set -euo pipefail

VERSION="${1:?informe a tag ou o commit a implantar}"
BASE=/srv/n1rota
COMPOSE=(docker compose --project-directory "$BASE" -f "$BASE/repo/deploy/n1rota/compose.yml" --env-file "$BASE/.env.compose")
ARTISAN=("${COMPOSE[@]}" run --rm --no-deps app php artisan)

log() { printf '[deploy %s] %s\n' "$(date -u +%FT%TZ)" "$*"; }

log "Versão $VERSION"
git -C "$BASE/repo" fetch --tags --quiet origin
git -C "$BASE/repo" checkout --quiet "$VERSION"

log "Backup antes da migração"
"$BASE/repo/deploy/scripts/backup-postgres.sh"

log "Build das imagens"
N1ROTA_VERSION="$VERSION" "${COMPOSE[@]}" build app web

log "Banco: migrations (identidade de migrations), role de runtime e RLS"
"${COMPOSE[@]}" up -d postgres
N1ROTA_VERSION="$VERSION" "${ARTISAN[@]}" migrate --force --database=pgsql_migrations
N1ROTA_VERSION="$VERSION" "${ARTISAN[@]}" n1rota:db:provision-runtime-role
N1ROTA_VERSION="$VERSION" "${ARTISAN[@]}" n1rota:db:verify-rls
N1ROTA_VERSION="$VERSION" "${ARTISAN[@]}" n1rota:env:check

log "Subindo a nova versão"
N1ROTA_VERSION="$VERSION" "${COMPOSE[@]}" up -d --remove-orphans
N1ROTA_VERSION="$VERSION" "${COMPOSE[@]}" exec -T app php artisan optimize

log "Health check"
for _ in $(seq 1 30); do
  if "${COMPOSE[@]}" exec -T web wget -qO- http://127.0.0.1:8080/up >/dev/null 2>&1; then
    log "Versão $VERSION no ar."
    exit 0
  fi
  sleep 2
done

log "FALHA: /up não respondeu. Reverta com: deploy-n1rota.sh <versão anterior>"
exit 1
