#!/usr/bin/env bash
# Publica o site institucional (Nissitech-Site) servido pelo Caddy da borda.
# Uso: deploy-site.sh <tag-ou-commit>  (repositório em /srv/nissitech-site/repo)
# Cada versão fica em releases/<versão>; "current" aponta para a ativa (troca
# atômica do link). O Caddy monta /srv/nissitech-site inteiro e lê current/,
# então a troca vale na hora, sem reiniciar o proxy.
# Voltar à versão anterior: deploy-site.sh <versão anterior> (o build é refeito)
# ou apontar o link para releases/<versão> que ainda exista.
set -euo pipefail

VERSION="${1:?informe a tag ou o commit}"
BASE="${SITE_BASE:-/srv/nissitech-site}"
RELEASE="$BASE/releases/$VERSION"

git -C "$BASE/repo" fetch --tags --quiet origin
git -C "$BASE/repo" checkout --quiet "$VERSION"

# Build de produção (indexável, URLs públicas) dentro de um contêiner descartável;
# check-dist confirma que o resultado é indexável e sem endereços locais.
# PUBLIC_N1ROTA_SALES_OPEN=true só depois do pagamento real e dos termos publicados no N1Rota.
docker run --rm -e PUBLIC_N1ROTA_SALES_OPEN="${PUBLIC_N1ROTA_SALES_OPEN:-false}" -v "$BASE/repo:/site" -w /site node:24-alpine \
  sh -c "npm ci --no-audit --no-fund && npm run build:production && EXPECT_INDEXABLE=true npm run test:site"

rm -rf "$RELEASE.tmp"
mkdir -p "$RELEASE.tmp"
cp -a "$BASE/repo/dist/." "$RELEASE.tmp/"
rm -rf "$RELEASE"
mv "$RELEASE.tmp" "$RELEASE"
ln -sfn "$RELEASE" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
echo "Site $VERSION publicado em $BASE/current"
