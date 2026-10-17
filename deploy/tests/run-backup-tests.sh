#!/usr/bin/env bash
# Roda deploy/tests/backup-remote.test.sh num contêiner descartável com rclone,
# sem montar credenciais nem acessar a rede além da instalação do bash.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
[[ "$(uname -s)" == MINGW* || "$(uname -s)" == MSYS* ]] && ROOT="$(cd "$ROOT" && pwd -W)"
MSYS_NO_PATHCONV=1 docker run --rm -v "$ROOT/deploy:/deploy:ro" --entrypoint sh rclone/rclone:1.68.2 \
  -c 'apk add --no-cache bash coreutils >/dev/null && bash /deploy/tests/backup-remote.test.sh'
