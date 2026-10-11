#!/bin/sh
# Cria o banco isolado usado pela suíte de testes automatizados.
set -eu
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
CREATE DATABASE "${N1ROTA_TEST_DATABASE}" OWNER "${POSTGRES_USER}";
SQL
