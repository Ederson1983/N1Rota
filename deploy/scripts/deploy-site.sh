#!/usr/bin/env bash
# Publica o site institucional (Nissitech-Site) servido pelo Caddy da borda.
# Uso: deploy-site.sh <tag-ou-commit>  (repositório em /srv/nissitech-site/repo)
#
# Cada publicação vai para um diretório NOVO, releases/<sha>-<data UTC>: refazer o build do mesmo
# commit nunca apaga nem sobrescreve a versão ativa. "current" aponta para a ativa (troca atômica do
# link); o Caddy monta /srv/nissitech-site inteiro e lê current/, então a troca vale na hora.
#
# O alvo de produção (npm run build:production) define o chat do site (PUBLIC_CENTRAL_URL da
# Central oficial); o build falha se o chat sair desligado ou com outra URL, e o test:site reprova
# o artefato sem o botão de atendimento. Nenhuma variável do host é repassada ao contêiner de build
# (segredos ficam fora do frontend).
#
# Depois da troca, confere a página publicada (SITE_SMOKE_URL); se falhar, volta o link sozinho.
# Reverter à mão: o destino anterior fica em $BASE/previous-release:
#   ln -sfn "$(cat /srv/nissitech-site/previous-release)" /srv/nissitech-site/current.new \
#     && mv -Tf /srv/nissitech-site/current.new /srv/nissitech-site/current
# A leitura do GitHub usa a chave de deploy do site:
#   GIT_SSH_COMMAND="ssh -i /root/.ssh/nissitech_site_github -o IdentitiesOnly=yes" deploy-site.sh <commit>
set -euo pipefail

VERSION="${1:?informe a tag ou o commit}"
BASE="${SITE_BASE:-/srv/nissitech-site}"
SMOKE_URL="${SITE_SMOKE_URL:-https://nissitec.com.br/}"
CENTRAL_URL="https://admin.nissitec.com.br"

git -C "$BASE/repo" fetch --tags --quiet origin
git -C "$BASE/repo" checkout --quiet "$VERSION"
SHA="$(git -C "$BASE/repo" rev-parse HEAD)"
RELEASE="$BASE/releases/$SHA-$(date -u +%Y%m%dT%H%M%SZ)"
PREVIOUS="$(readlink -f "$BASE/current" || true)"
[ "$RELEASE" != "$PREVIOUS" ] && [ ! -e "$RELEASE" ] || { echo "destino já existe: $RELEASE" >&2; exit 1; }

# Build de produção (indexável, URLs públicas, chat na Central oficial) num contêiner descartável;
# test:site confirma que o resultado é indexável, sem endereços locais e com o atendimento.
docker run --rm -v "$BASE/repo:/site" -w /site node:24-alpine \
  sh -c "npm ci --no-audit --no-fund && npm run build:production && EXPECT_INDEXABLE=true npm run test:site"

rm -rf "$RELEASE.tmp"
mkdir -p "$RELEASE.tmp"
cp -a "$BASE/repo/dist/." "$RELEASE.tmp/"
grep -q "data-central-url=\"$CENTRAL_URL\"" "$RELEASE.tmp/index.html" \
  || { echo "artefato sem o botão de atendimento da Central oficial; nada publicado" >&2; rm -rf "$RELEASE.tmp"; exit 1; }
mv "$RELEASE.tmp" "$RELEASE"

switch_to() { ln -sfn "$1" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"; }
[ -z "$PREVIOUS" ] || printf '%s\n' "$PREVIOUS" > "$BASE/previous-release"
switch_to "$RELEASE"

if ! curl -fsS -m 20 "$SMOKE_URL" | grep -q "data-central-url=\"$CENTRAL_URL\""; then
  echo "página publicada sem o atendimento ($SMOKE_URL)" >&2
  if [ -n "$PREVIOUS" ]; then switch_to "$PREVIOUS"; echo "revertido para $PREVIOUS" >&2; fi
  exit 1
fi
echo "Site $SHA publicado: current -> $RELEASE (anterior: ${PREVIOUS:-nenhum})"
