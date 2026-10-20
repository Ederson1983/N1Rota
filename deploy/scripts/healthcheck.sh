#!/usr/bin/env bash
# Monitoramento básico (cron a cada 5 min). Verifica:
# - endpoints públicos (HEALTH_URLS para sobrescrever, separados por espaço);
# - contêineres em estado "unhealthy" ou reiniciando;
# - idade do backup mais recente (BACKUP_MAX_AGE_HOURS, padrão 26 h);
# - uso de disco (DISK_MAX_PERCENT, padrão 85).
# Sem ALERT_WEBHOOK_URL, só escreve no log do cron: ninguém é avisado.
set -uo pipefail

read -r -a CHECKS <<< "${HEALTH_URLS:-https://nissitec.com.br/ https://n1rota.nissitec.com.br/up}"
BACKUP_DIR="${N1ROTA_BACKUP_DIR:-/var/backups/n1rota}"
MAX_AGE_HOURS="${BACKUP_MAX_AGE_HOURS:-26}"
DISK_MAX="${DISK_MAX_PERCENT:-85}"

failed=()
for url in "${CHECKS[@]}"; do
  code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$url")"
  [[ "$code" == "200" ]] || failed+=("$url → $code")
done

while read -r name status; do
  [[ -n "$name" ]] && failed+=("contêiner $name: $status")
done < <(docker ps --format '{{.Names}} {{.Status}}' | grep -E 'unhealthy|Restarting' || true)

latest="$(ls -1t "$BACKUP_DIR"/n1rota-*.dump 2>/dev/null | head -1 || true)"
if [[ -z "$latest" ]]; then
  failed+=("nenhum backup em $BACKUP_DIR")
elif [[ -n "$(find "$latest" -mmin +"$((MAX_AGE_HOURS * 60))")" ]]; then
  failed+=("último backup com mais de ${MAX_AGE_HOURS} h")
fi

disk="$(df --output=pcent / | tail -1 | tr -dc '0-9')"
(( disk < DISK_MAX )) || failed+=("disco em ${disk}%")

# Só habilitado após a instalação específica da guarda legal. A rotina
# existente entrega o aviso pelo mesmo canal, sem incluir registros pessoais.
if systemctl is-enabled --quiet n1rota-legal-access.timer 2>/dev/null; then
  if ! systemctl is-active --quiet n1rota-legal-access.service; then
    python3 "$(dirname "${BASH_SOURCE[0]}")/legal-access.py" health \
      --actor host-healthcheck --authority retention-policy-v1 >/dev/null 2>&1 \
      || failed+=("guarda legal: verificar job, integridade e capacidade")
  fi
fi

if (( ${#failed[@]} > 0 )); then
  message="Nissitech: ${failed[*]}"
  echo "$(date -u +%FT%TZ) $message"
  if [[ -n "${ALERT_WEBHOOK_URL:-}" ]]; then
    payload="$(printf '%s' "$message" | sed 's/\\/\\\\/g; s/"/\\"/g')"
    curl -s -X POST -H 'Content-Type: application/json' --max-time 10 \
      -d "{\"text\": \"$payload\"}" "$ALERT_WEBHOOK_URL" >/dev/null
  fi
  exit 1
fi
