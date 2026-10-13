#!/bin/sh
# Primeira inicialização do banco de produção (ADR-0007):
# n1rota_owner é a identidade de migrations — dona do schema, NOSUPERUSER,
# com BYPASSRLS (backfills) e CREATEROLE (cria a role de runtime).
# A role de runtime (n1rota_app) é criada pelas migrations e ajustada por
# "php artisan n1rota:db:provision-runtime-role".
set -eu

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
  -v owner_password="$N1ROTA_DB_OWNER_PASSWORD" <<'SQL'
create role n1rota_owner login nosuperuser bypassrls createrole nocreatedb password :'owner_password';
alter database n1rota owner to n1rota_owner;
alter schema public owner to n1rota_owner;
revoke create on schema public from public;
SQL
