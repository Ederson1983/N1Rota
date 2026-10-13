#!/usr/bin/env bash
# Publica o site institucional (Nissitech-Site) servido pelo Caddy da borda.
# Uso: deploy-site.sh <tag-ou-commit>  (repositório em /srv/nissitech-site/repo)
# Cada versão fica em releases/<versão>; "current" aponta para a ativa (troca atômica).
set -euo pipefail

VERSION="${1:?informe a tag ou o commit}"
BASE=/srv/nissitech-site
RELEASE="$BASE/releases/$VERSION"

git -C "$BASE/repo" fetch --tags --quiet origin
git -C "$BASE/repo" checkout --quiet "$VERSION"

docker run --rm -v "$BASE/repo:/site" -w /site node:24-alpine \
  sh -c "npm ci --no-audit --no-fund && npm run build:production && EXPECT_INDEXABLE=true npm run test:site"

mkdir -p "$RELEASE"
cp -a "$BASE/repo/dist/." "$RELEASE/"
ln -sfn "$RELEASE" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
echo "Site $VERSION publicado em $BASE/current"
