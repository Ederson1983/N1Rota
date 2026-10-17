#!/usr/bin/env bash
# Testes da cópia externa criptografada (backup-remote.sh, backup-postgres.sh e
# restore-from-remote.sh). Sem credenciais reais, sem Google Drive e sem dados de
# produção: o destino é um remoto "local" do rclone e as chaves do crypt são
# geradas aleatoriamente a cada execução (nunca impressas).
# Uso (contêiner descartável): deploy/tests/run-backup-tests.sh
set -uo pipefail

SCRIPTS="$(cd "$(dirname "${BASH_SOURCE[0]}")/../scripts" && pwd)"
T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
PASS=0
FAIL=0

ok() { PASS=$((PASS + 1)); echo "  ok   $1"; }
ko() { FAIL=$((FAIL + 1)); echo "  FALHOU $1"; }
check() { local name="$1"; shift; if "$@"; then ok "$name"; else ko "$name"; fi; }
fails() { local name="$1"; shift; if "$@" >"$T/out" 2>&1; then ko "$name (deveria falhar)"; else ok "$name"; fi; }

secret() { rclone obscure "$(head -c 32 /dev/urandom | base64)"; }

mkdir -p "$T/conf" "$T/drive" "$T/backups"
chmod 700 "$T/conf"
export RCLONE_CONFIG="$T/conf/rclone.conf"
P1="$(secret)"; P2="$(secret)"
cat >"$RCLONE_CONFIG" <<EOF
[destino]
type = local

[cofre]
type = crypt
remote = destino:$T/drive
password = $P1
password2 = $P2
filename_encryption = standard

[cofre-errado]
type = crypt
remote = destino:$T/drive
password = $(secret)
password2 = $(secret)
filename_encryption = standard

[sem-nomes]
type = crypt
remote = destino:$T/drive2
password = $P1
filename_encryption = off

[gd-amplo]
type = drive
scope = drive

[gd-restrito]
type = drive
scope = drive.file

[cofre-gd-amplo]
type = crypt
remote = gd-amplo:n1rota
password = $P1

[cofre-gd-restrito]
type = crypt
remote = gd-restrito:n1rota
password = $P1
EOF
chmod 600 "$RCLONE_CONFIG"

export BACKUP_REMOTE_ALLOWED_BASE=local
export BACKUP_REMOTE=cofre:n1rota
MARK="TEXTO-PURO-DO-DUMP-$(head -c 8 /dev/urandom | od -An -tx1 | tr -d ' \n')"
DUMP="$T/backups/n1rota-20261001T030000Z.dump"
printf 'PGDMP falso\n%s\n' "$MARK" >"$DUMP"
(cd "$T/backups" && sha256sum "$(basename "$DUMP")" >"$(basename "$DUMP").sha256")

echo "Configuração e permissões"
check "preflight aceita crypt sobre o destino permitido" "$SCRIPTS/backup-remote.sh" preflight
fails "recusa remoto que não é crypt" env BACKUP_REMOTE=destino:$T/claro "$SCRIPTS/backup-remote.sh" upload "$DUMP"
check "nada foi gravado em texto puro" test ! -e "$T/claro"
fails "recusa crypt sem criptografia de nomes" env BACKUP_REMOTE=sem-nomes:x "$SCRIPTS/backup-remote.sh" preflight
fails "recusa BACKUP_REMOTE vazio" env BACKUP_REMOTE= "$SCRIPTS/backup-remote.sh" preflight
chmod 644 "$RCLONE_CONFIG"
fails "recusa rclone.conf legível por outros (644)" "$SCRIPTS/backup-remote.sh" preflight
chmod 600 "$RCLONE_CONFIG"; chmod 755 "$T/conf"
fails "recusa diretório do rclone.conf aberto (755)" "$SCRIPTS/backup-remote.sh" preflight
chmod 700 "$T/conf"
fails "Drive com escopo amplo é recusado" env BACKUP_REMOTE_ALLOWED_BASE=drive BACKUP_REMOTE=cofre-gd-amplo:x "$SCRIPTS/backup-remote.sh" preflight
check "mensagem cita drive.file" grep -q "drive.file" "$T/out"
check "Drive com drive.file é aceito (só configuração; sem rede)" env BACKUP_REMOTE_ALLOWED_BASE=drive BACKUP_REMOTE=cofre-gd-restrito:x "$SCRIPTS/backup-remote.sh" preflight
check "saída não expõe senhas do crypt" bash -c "! grep -rqF -- '$P1' '$T/out'"

echo "Envio criptografado"
check "envio e conferência (cryptcheck)" "$SCRIPTS/backup-remote.sh" upload "$DUMP"
check "destino recebeu 2 arquivos" test "$(find "$T/drive" -type f | wc -l)" -eq 2
check "nomes criptografados no destino" bash -c "! find '$T/drive' -type f | grep -q n1rota"
check "conteúdo criptografado no destino" bash -c "! grep -rqF '$MARK' '$T/drive'"
check "reenvio idempotente" "$SCRIPTS/backup-remote.sh" upload "$DUMP"

echo "Recuperação e chave"
check "recupera e confere com a chave correta" "$SCRIPTS/backup-remote.sh" fetch "$(basename "$DUMP")" "$T/rec"
check "conteúdo recuperado idêntico" cmp -s "$DUMP" "$T/rec/$(basename "$DUMP")"
fails "chave errada não recupera" env BACKUP_REMOTE=cofre-errado:n1rota "$SCRIPTS/backup-remote.sh" fetch "$(basename "$DUMP")" "$T/rec-errada"
check "nenhum dado legível com a chave errada" bash -c "! grep -rqF '$MARK' '$T/rec-errada' 2>/dev/null"

echo "Falha de envio não vira sucesso"
: >"$T/arquivo-no-caminho"
cat >>"$RCLONE_CONFIG" <<EOF

[cofre-quebrado]
type = crypt
remote = destino:$T/arquivo-no-caminho/sub
password = $P1
EOF
fails "destino inacessível falha" env BACKUP_REMOTE=cofre-quebrado:x "$SCRIPTS/backup-remote.sh" upload "$DUMP"
check "mensagem de falha explícita" grep -q "FALHA" "$T/out"

echo "Retenção remota"
for d in 01 02 03 04 05 06 07 08 09 10; do
  f="$T/ret/n1rota-202610${d}T030000Z.dump"; mkdir -p "$T/ret"
  printf 'dump %s\n' "$d" >"$f"; (cd "$T/ret" && sha256sum "$(basename "$f")" >"$(basename "$f").sha256")
done
export BACKUP_REMOTE=cofre:ret
rclone copy "$T/ret" "$BACKUP_REMOTE" >/dev/null 2>&1
count() { rclone lsf --files-only --include 'n1rota-*.dump' "$BACKUP_REMOTE" | wc -l; }
check "sem prazo aprovado nada é apagado" "$SCRIPTS/backup-remote.sh" prune
check "10 cópias continuam" test "$(count)" -eq 10
check "prazo sem autorização (PRUNE) não apaga" env BACKUP_REMOTE_KEEP_DAYS=3 "$SCRIPTS/backup-remote.sh" prune
check "10 cópias continuam (2)" test "$(count)" -eq 10
NOW="$(date -u -d '2026-10-10T02:00:00Z' +%s)"
check "com prazo e autorização apaga as vencidas" env BACKUP_REMOTE_PRUNE=true BACKUP_REMOTE_KEEP_DAYS=3 BACKUP_REMOTE_KEEP_MIN=3 BACKUP_NOW_EPOCH="$NOW" "$SCRIPTS/backup-remote.sh" prune
# Corte em 2026-10-07T02:00Z: ficam 07..10 (4 cópias; o mínimo de 3 já está garantido).
check "restam as 4 mais recentes" test "$(count)" -eq 4
check "checksums das apagadas também saem" test "$(rclone lsf --files-only --include '*.sha256' "$BACKUP_REMOTE" | wc -l)" -eq 4
check "mínimo preservado mesmo com tudo vencido" env BACKUP_REMOTE_PRUNE=true BACKUP_REMOTE_KEEP_DAYS=0 BACKUP_REMOTE_KEEP_MIN=3 BACKUP_NOW_EPOCH="$((NOW + 999999))" "$SCRIPTS/backup-remote.sh" prune
check "restam 3" test "$(count)" -eq 3

echo "backup-postgres.sh de ponta a ponta (PostgreSQL simulado)"
export BACKUP_REMOTE=cofre:fim
mkdir -p "$T/base" "$T/bin" "$T/bkdir"
echo "N1ROTA_BACKUP_DIR=$T/bkdir" >"$T/base/.env.compose"
cat >"$T/bin/docker" <<'EOF'
#!/usr/bin/env bash
# docker simulado: pg_dump devolve um dump falso; pg_restore --list valida ou falha.
args="$*"
if [[ "$args" == *pg_dump* ]]; then printf 'PGDMP simulado %s\n' "$MARK"; exit 0; fi
if [[ "$args" == *"pg_restore --list"* ]]; then cat >/dev/null; [[ "${SIMULA_DUMP_INVALIDO:-}" == 1 ]] && exit 1; exit 0; fi
exit 0
EOF
chmod +x "$T/bin/docker"
export MARK
run_backup() { PATH="$T/bin:$PATH" N1ROTA_BASE="$T/base" "$SCRIPTS/backup-postgres.sh"; }
check "backup completo conclui" bash -c "$(declare -f run_backup); T='$T'; SCRIPTS='$SCRIPTS'; run_backup >'$T/out' 2>&1"
check "linha de conclusão presente" grep -q "Backup concluído" "$T/out"
check "cópia externa conferida" grep -q "Cópia externa criptografada conferida" "$T/out"
check "nenhum texto puro no destino" bash -c "! grep -rqF '$MARK' '$T/drive'"
fails "dump inválido falha" env SIMULA_DUMP_INVALIDO=1 bash -c "$(declare -f run_backup); T='$T'; SCRIPTS='$SCRIPTS'; run_backup"
check "sem linha de conclusão após falha" bash -c "! grep -q 'Backup concluído' '$T/out'"
fails "remoto sem criptografia interrompe o backup" env BACKUP_REMOTE=destino:$T/claro2 bash -c "$(declare -f run_backup); T='$T'; SCRIPTS='$SCRIPTS'; run_backup"
check "sem linha de conclusão" bash -c "! grep -q 'Backup concluído' '$T/out'"
check "nada em texto puro enviado" test ! -e "$T/claro2"

echo "restore-from-remote.sh (restauração simulada)"
LAST="$(rclone lsf --files-only --include 'n1rota-*.dump' "$BACKUP_REMOTE" | sort -r | head -1)"
cat >"$T/restore-check.sh" <<'EOF'
#!/usr/bin/env bash
# restore-check simulado: registra o arquivo recebido e confere o checksum.
set -euo pipefail
cd "$(dirname "$1")" && sha256sum --check --status "$(basename "$1").sha256"
grep -q "PGDMP simulado" "$1"
echo "restaurado: $(basename "$1")"
EOF
chmod +x "$T/restore-check.sh"
cp "$SCRIPTS/restore-from-remote.sh" "$SCRIPTS/backup-remote.sh" "$T/"
check "recupera, descriptografa, confere e restaura" bash -c "'$T/restore-from-remote.sh' >'$T/out' 2>&1"
check "restaurou a cópia mais recente" grep -q "restaurado: $LAST" "$T/out"
fails "chave errada interrompe a restauração" env BACKUP_REMOTE=cofre-errado:fim "$T/restore-from-remote.sh"
check "restore-check não foi chamado" bash -c "! grep -q restaurado '$T/out'"

echo
echo "Resultado: $PASS ok, $FAIL falha(s)."
[[ $FAIL -eq 0 ]]
