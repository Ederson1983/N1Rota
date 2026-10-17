#!/usr/bin/env bash
# Ensaio de restauração de ponta a ponta no ambiente LOCAL de desenvolvimento,
# com PostgreSQL real e a mesma rotina de criptografia (backup-remote.sh):
#  1. gera o backup de um banco de TESTE (padrão n1rota_e2e);
#  2. valida (pg_restore --list) e gera o checksum;
#  3. criptografa e envia a um destino local (no lugar do Google Drive);
#  4. recupera e descriptografa com a chave correta (e prova que a errada falha);
#  5. restaura num banco isolado (n1rota_restore_drill) e compara com a origem;
#  6. descarta o banco isolado e os arquivos.
# Nunca usa o banco de desenvolvimento (n1rota) nem o de produção.
# Uso: deploy/tests/restore-drill.local.sh [banco-de-teste]
set -euo pipefail

SOURCE_DB="${1:-n1rota_e2e}"
DRILL_DB=n1rota_restore_drill
PG=n1rota_postgres
[[ "$SOURCE_DB" =~ ^n1rota_(e2e|test)$ ]] || { echo "Use um banco de teste (n1rota_e2e ou n1rota_test)."; exit 2; }

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="$(mktemp -d)"
trap 'docker exec "$PG" psql -U n1rota -d postgres -qc "drop database if exists $DRILL_DB" >/dev/null 2>&1 || true; rm -rf "$WORK"' EXIT
win() { if [[ "$(uname -s)" == MINGW* || "$(uname -s)" == MSYS* ]]; then (cd "$1" && pwd -W); else echo "$1"; fi; }
psql_at() { docker exec "$PG" psql -U n1rota -v ON_ERROR_STOP=1 -At -d "$1" -c "$2"; }

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
NAME="n1rota-$STAMP.dump"
mkdir -p "$WORK/backups"

echo "1. Backup de teste ($SOURCE_DB)"
docker exec "$PG" pg_dump -U n1rota -d "$SOURCE_DB" -Fc >"$WORK/backups/$NAME"
echo "2. Integridade"
docker exec -i "$PG" pg_restore --list <"$WORK/backups/$NAME" >/dev/null
(cd "$WORK/backups" && sha256sum "$NAME" >"$NAME.sha256")

echo "3-4. Criptografia, envio local, recuperação e descriptografia"
MSYS_NO_PATHCONV=1 docker run --rm -v "$(win "$ROOT")/deploy:/deploy:ro" -v "$(win "$WORK"):/work" \
  --entrypoint sh rclone/rclone:1.68.2 -c '
set -e
apk add --no-cache bash coreutils >/dev/null
mkdir -p /conf && chmod 700 /conf
export RCLONE_CONFIG=/conf/rclone.conf BACKUP_REMOTE_ALLOWED_BASE=local BACKUP_REMOTE=cofre:n1rota
s() { rclone obscure "$(head -c 32 /dev/urandom | base64)"; }
printf "[destino]\ntype = local\n\n[cofre]\ntype = crypt\nremote = destino:/work/destino\npassword = %s\npassword2 = %s\n\n[errado]\ntype = crypt\nremote = destino:/work/destino\npassword = %s\n" "$(s)" "$(s)" "$(s)" >/conf/rclone.conf
chmod 600 /conf/rclone.conf
bash /deploy/scripts/backup-remote.sh upload "/work/backups/'"$NAME"'"
! grep -rqa "PGDMP" /work/destino || { echo "FALHA: cabeçalho do dump legível no destino"; exit 1; }
echo "Destino contém só dados criptografados."
if BACKUP_REMOTE=errado:n1rota bash /deploy/scripts/backup-remote.sh fetch "'"$NAME"'" /work/errado >/dev/null 2>&1; then echo "FALHA: chave errada recuperou"; exit 1; fi
echo "Chave errada recusada."
bash /deploy/scripts/backup-remote.sh fetch "'"$NAME"'" /work/recuperado
'
cmp -s "$WORK/backups/$NAME" "$WORK/recuperado/$NAME" && echo "Cópia recuperada idêntica ao backup."

echo "5. Restauração no banco isolado $DRILL_DB"
psql_at postgres "drop database if exists $DRILL_DB" >/dev/null
psql_at postgres "create database $DRILL_DB" >/dev/null
docker exec -i "$PG" pg_restore -U n1rota -d "$DRILL_DB" --no-owner --exit-on-error <"$WORK/recuperado/$NAME"

COUNTS="select (select count(*) from public.migrations), (select count(*) from core.users), (select count(*) from core.tenants), (select count(*) from finance.earnings), (select count(*) from billing.subscriptions), (select count(*) from legal.documents)"
src="$(psql_at "$SOURCE_DB" "$COUNTS")"
dst="$(psql_at "$DRILL_DB" "$COUNTS")"
tables_src="$(psql_at "$SOURCE_DB" "select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')")"
tables_dst="$(psql_at "$DRILL_DB" "select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')")"
echo "   origem  (migrations|usuários|tenants|ganhos|assinaturas|documentos): $src; tabelas: $tables_src"
echo "   restaurado                                                       : $dst; tabelas: $tables_dst"
[[ "$src" == "$dst" && "$tables_src" == "$tables_dst" ]] || { echo "FALHA: restauração diverge da origem"; exit 1; }
echo "6. Ensaio concluído: restauração idêntica à origem; banco isolado descartado."
