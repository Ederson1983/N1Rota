#!/usr/bin/env bash
# Cópia externa dos backups (Nissitech Backups) via rclone, SEMPRE criptografada.
#
# BACKUP_REMOTE precisa apontar para um remoto do tipo "crypt" do rclone (ex.:
# "nissitech-crypt:n1rota"), que criptografa conteúdo e nomes no próprio servidor
# antes de enviar ao remoto de destino (Google Drive). Um remoto que não seja
# crypt é recusado: dump em texto puro nunca sai da VPS.
#
# Uso (também é carregado por backup-postgres.sh e restore-from-remote.sh):
#   backup-remote.sh preflight            confere configuração, tipo e permissões
#   backup-remote.sh upload <arquivo>     envia <arquivo> e <arquivo>.sha256 e confere
#   backup-remote.sh prune                retenção remota (só se autorizada, ver abaixo)
#   backup-remote.sh fetch <nome> <dir>   baixa e descriptografa para <dir>
#
# Retenção remota: desligada por padrão. Só apaga com BACKUP_REMOTE_PRUNE=true E
# BACKUP_REMOTE_KEEP_DAYS definido (prazo aprovado pela empresa); mantém sempre os
# BACKUP_REMOTE_KEEP_MIN (padrão 7) mais recentes.
#
# Nada aqui imprime tokens, senhas ou o conteúdo do rclone.conf: só são lidos os
# campos "type", "remote" e "scope" das seções usadas.
set -euo pipefail

: "${BACKUP_REMOTE_ALLOWED_BASE:=drive}"   # tipo exigido do remoto de destino
: "${BACKUP_REMOTE_KEEP_MIN:=7}"

die() { echo "FALHA (backup remoto): $*" >&2; exit 1; }

rclone_config_file() {
  # Saída: "Configuration file is stored at:\n<caminho>"
  rclone config file 2>/dev/null | tail -1
}

# Valor de <chave> na seção [<seção>] do rclone.conf (sem imprimir outros campos).
conf_value() {
  local file="$1" section="$2" key="$3"
  awk -v s="[$section]" -v k="$key" '
    /^\[/ { inside = ($0 == s); next }
    inside {
      line = $0; sub(/^[ \t]+/, "", line)
      split(line, kv, /[ \t]*=[ \t]*/)
      if (kv[1] == k) { sub(/^[^=]*=[ \t]*/, "", line); print line; exit }
    }' "$file"
}

mode_of() { stat -c '%a' "$1"; }

remote_preflight() {
  [[ -n "${BACKUP_REMOTE:-}" ]] || die "BACKUP_REMOTE não definido."
  command -v rclone >/dev/null || die "rclone não instalado."

  local conf name base_ref base_name crypt_type base_type scope
  conf="$(rclone_config_file)"
  [[ -f "$conf" ]] || die "rclone.conf não encontrado."
  grep -q '^RCLONE_ENCRYPT_V0:' "$conf" && die "rclone.conf criptografado não é suportado pela rotina agendada."

  # Credenciais (token OAuth, senhas do crypt) só para o dono.
  [[ "$(mode_of "$conf")" == "600" ]] || die "permissão de $conf deve ser 600 (atual: $(mode_of "$conf"))."
  local dir_mode; dir_mode="$(mode_of "$(dirname "$conf")")"
  [[ "$dir_mode" == "700" ]] || die "permissão de $(dirname "$conf") deve ser 700 (atual: $dir_mode)."

  name="${BACKUP_REMOTE%%:*}"
  crypt_type="$(conf_value "$conf" "$name" type)"
  [[ "$crypt_type" == "crypt" ]] || die "o remoto \"$name\" é do tipo \"${crypt_type:-desconhecido}\"; exige-se \"crypt\" (dump em texto puro não sai da VPS)."
  [[ "$(conf_value "$conf" "$name" filename_encryption)" != "off" ]] || die "o remoto \"$name\" está com filename_encryption=off."

  base_ref="$(conf_value "$conf" "$name" remote)"
  [[ -n "$base_ref" ]] || die "o remoto \"$name\" não indica o destino (campo remote)."
  base_name="${base_ref%%:*}"
  base_type="$(conf_value "$conf" "$base_name" type)"
  [[ "$base_type" == "$BACKUP_REMOTE_ALLOWED_BASE" ]] || die "o destino \"$base_name\" é do tipo \"${base_type:-desconhecido}\"; esperado \"$BACKUP_REMOTE_ALLOWED_BASE\"."

  if [[ "$base_type" == "drive" ]]; then
    # Escopo SOLICITADO pelo rclone. O concedido precisa ser conferido na conta
    # Google (Acesso de terceiros) — ver deploy/README.md.
    scope="$(conf_value "$conf" "$base_name" scope)"
    [[ "$scope" == "drive.file" ]] || die "o destino \"$base_name\" deve usar scope = drive.file (atual: \"${scope:-padrão do rclone, acesso total}\")."
  fi
  echo "Backup remoto: configuração conferida ($name → $base_name, $base_type)."
}

remote_upload() {
  local file="$1"
  [[ -f "$file" && -f "$file.sha256" ]] || die "arquivo ou checksum ausente: $file"
  remote_preflight
  local dir; dir="$(dirname "$file")"
  rclone copy "$file" "$BACKUP_REMOTE" || die "envio de $(basename "$file")."
  rclone copy "$file.sha256" "$BACKUP_REMOTE" || die "envio de $(basename "$file").sha256."
  # Confere o que foi gravado criptografando de novo o local e comparando hashes.
  rclone cryptcheck "$dir" "$BACKUP_REMOTE" --one-way \
    --include "$(basename "$file")" --include "$(basename "$file").sha256" >/dev/null 2>&1 \
    || die "conferência pós-envio (cryptcheck) de $(basename "$file")."
  echo "Cópia externa criptografada conferida: $(basename "$file")"
}

remote_prune() {
  remote_preflight
  if [[ "${BACKUP_REMOTE_PRUNE:-false}" != "true" || -z "${BACKUP_REMOTE_KEEP_DAYS:-}" ]]; then
    echo "Retenção remota desligada (prazo não aprovado: defina BACKUP_REMOTE_KEEP_DAYS e BACKUP_REMOTE_PRUNE=true). Nada apagado."
    return 0
  fi
  [[ "$BACKUP_REMOTE_KEEP_DAYS" =~ ^[0-9]+$ ]] || die "BACKUP_REMOTE_KEEP_DAYS inválido."

  local cutoff now names name stamp removed=0
  now="${BACKUP_NOW_EPOCH:-$(date -u +%s)}"
  cutoff="$(date -u -d "@$(( now - BACKUP_REMOTE_KEEP_DAYS * 86400 ))" +%Y%m%dT%H%M%SZ)"
  # Nomes com carimbo UTC ordenam cronologicamente; os mais recentes ficam no topo.
  mapfile -t names < <(rclone lsf --files-only --include 'n1rota-*.dump' "$BACKUP_REMOTE" | sort -r) \
    || die "listagem do remoto."
  for name in "${names[@]:$BACKUP_REMOTE_KEEP_MIN}"; do
    stamp="${name#n1rota-}"; stamp="${stamp%.dump}"
    if [[ "$stamp" < "$cutoff" ]]; then
      rclone deletefile "$BACKUP_REMOTE/$name" || die "exclusão de $name."
      rclone deletefile "$BACKUP_REMOTE/$name.sha256" 2>/dev/null || true
      removed=$((removed + 1))
    fi
  done
  echo "Retenção remota: $removed cópia(s) com mais de $BACKUP_REMOTE_KEEP_DAYS dias removida(s)."
}

remote_fetch() {
  local name="$1" dest="$2"
  remote_preflight
  mkdir -p "$dest"; chmod 700 "$dest"
  rclone copy "$BACKUP_REMOTE/$name" "$dest" || die "download/descriptografia de $name (chave errada ou arquivo ausente?)."
  rclone copy "$BACKUP_REMOTE/$name.sha256" "$dest" || die "download do checksum de $name."
  (cd "$dest" && sha256sum --check --status "$name.sha256") || die "checksum de $name após descriptografar."
  echo "Cópia recuperada e conferida: $dest/$name"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  umask 077
  case "${1:-}" in
    preflight) remote_preflight ;;
    upload) remote_upload "${2:?informe o arquivo}" ;;
    prune) remote_prune ;;
    fetch) remote_fetch "${2:?informe o nome}" "${3:?informe o diretório}" ;;
    *) echo "uso: $0 preflight | upload <arquivo> | prune | fetch <nome> <dir>" >&2; exit 2 ;;
  esac
fi
