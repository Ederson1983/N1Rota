#!/usr/bin/env bash
# Monitoramento básico (cron a cada 5 min): verifica os endpoints públicos e,
# se ALERT_WEBHOOK_URL estiver definido, envia um aviso em JSON.
set -uo pipefail

CHECKS=(
  "https://nissitech.com.br/"
  "https://n1rota.nissitech.com.br/up"
)

failed=()
for url in "${CHECKS[@]}"; do
  code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$url")"
  [[ "$code" == "200" ]] || failed+=("$url → $code")
done

disk="$(df --output=pcent / | tail -1 | tr -dc '0-9')"
(( disk < 85 )) || failed+=("disco em ${disk}%")

if (( ${#failed[@]} > 0 )); then
  message="Nissitech: ${failed[*]}"
  echo "$(date -u +%FT%TZ) $message"
  if [[ -n "${ALERT_WEBHOOK_URL:-}" ]]; then
    curl -s -X POST -H 'Content-Type: application/json' --max-time 10 \
      -d "{\"text\": \"$message\"}" "$ALERT_WEBHOOK_URL" >/dev/null
  fi
  exit 1
fi
