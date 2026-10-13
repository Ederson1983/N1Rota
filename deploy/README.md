# Implantação Nissitech (VPS Linux única)

Nada aqui foi executado em servidor. Domínio `nissitec.com.br` registrado (sem H, grafia intencional; a marca segue
NISSITECH); VPS e SMTP ainda não foram contratados e o DNS não foi alterado.

```
Internet ─► Caddy (deploy/vps, 80/443, TLS automático)
              ├─ nissitec.com.br ........ site estático (Nissitech-Site, /srv/nissitech-site/current)
              ├─ www.nissitec.com.br .... 301 → nissitec.com.br
              └─ n1rota.nissitec.com.br ─► stack n1rota (rede nissitech_edge)
                   web (nginx: SPA + /api, /sanctum, /up) ─► app (PHP-FPM)
                   worker (queue:work) · scheduler (schedule:work)
                   postgres (rede interna, sem porta publicada)
```

Cada produto tem stack, banco, segredos, logs (`label product=...`) e rotina de deploy próprios.
O pool PHP de `scripts/api-pool.mjs` é só para desenvolvimento.

## 1. Domínio e DNS (Registro.br)

1. Domínio `nissitec.com.br` já registrado no Registro.br (canônico do site: sem `www`).
2. Registros no DNS, apontando para o IP da VPS:
   `A @`, `A www`, `A n1rota` (e `AAAA` se houver IPv6).
3. Novos produtos: um `A <subdomínio>` e um bloco no `deploy/vps/Caddyfile`.

## 2. Primeira configuração da VPS

```bash
# Docker Engine + plugin compose; usuário de operação no grupo docker; firewall liberando 22, 80 e 443.
docker network create nissitech_edge
sudo mkdir -p /srv/edge /srv/n1rota /srv/nissitech-site/releases /var/backups/n1rota /var/log/nissitech

git clone <repo N1Rota> /srv/n1rota/repo
cp /srv/n1rota/repo/deploy/vps/{compose.yml,Caddyfile} /srv/edge/
cp /srv/n1rota/repo/deploy/n1rota/.env.compose.example /srv/n1rota/.env.compose    # preencher
cp /srv/n1rota/repo/backend/.env.production.example /srv/n1rota/.env.production    # preencher
chmod 600 /srv/n1rota/.env.*
# APP_KEY: docker run --rm n1rota-app php artisan key:generate --show (após o primeiro build)

cd /srv/edge && ACME_EMAIL=<e-mail> docker compose up -d
/srv/n1rota/repo/deploy/scripts/deploy-n1rota.sh <tag>
/srv/n1rota/repo/deploy/scripts/deploy-site.sh <tag-do-site>   # repo do site em /srv/nissitech-site/repo
crontab /srv/n1rota/repo/deploy/scripts/crontab.example         # ajuste caminhos e variáveis
```

Na primeira subida, `postgres/init/01-owner-role.sh` cria `n1rota_owner`
(NOSUPERUSER, BYPASSRLS, CREATEROLE). As migrations criam a role de runtime, e
`n1rota:db:provision-runtime-role` define login e senha dela.

## 3. Deploy do N1Rota

`deploy-n1rota.sh <tag>` executa, nesta ordem:

1. backup;
2. build das imagens;
3. migrations com a identidade de migrations;
4. provisionamento da role de runtime;
5. `verify-rls` e `env:check`;
6. `up` e `optimize`;
7. health check em `/up`.

Qualquer falha interrompe o script, e a versão anterior continua no ar.

## 4. Backups e restauração

- `backup-postgres.sh` faz o dump diário (`pg_dump -Fc`) com SHA-256 e retenção local de `BACKUP_KEEP_DAYS` (padrão 14 dias).
- Se `BACKUP_REMOTE` estiver definido, ele também copia para um destino externo via `rclone` (qualquer armazenamento compatível).
- `restore-check.sh` restaura o dump mais recente em um banco temporário, confere as tabelas essenciais e o apaga. Ele roda toda semana; falha nele significa que o backup não é confiável.
- Para restaurar de fato:
  1. pare `app`, `worker` e `scheduler`;
  2. execute `pg_restore -U postgres -d n1rota --clean --if-exists /backups/<arquivo>`;
  3. rode `n1rota:db:provision-runtime-role` e `n1rota:db:verify-rls`;
  4. suba a stack.

## 5. Monitoramento e limites

- **Health checks**: `/up` (nginx → PHP-FPM) e `pg_isready`. O Caddy só encaminha para upstream saudável.
- **`healthcheck.sh`** (cron a cada 5 minutos): verifica os endpoints públicos e o uso de disco. Se `ALERT_WEBHOOK_URL` estiver definido, envia alertas.
- **Recursos**: `mem_limit` e `cpus` estão definidos por serviço no `compose.yml`. O pool do PHP-FPM fica em `php/www.conf`.
- **Logs**: driver `json-file` com rotação (10 MB × 5). Use `docker compose logs -f app`.
- **Reinício controlado**:
  - os serviços usam `restart: unless-stopped`;
  - `docker compose restart worker` aplica mudanças em jobs;
  - o `deploy-n1rota.sh` reinicia somente o que mudou.

## 6. E-mail transacional

- Escolher um provedor de SMTP. Nenhum é obrigatório nem pré-contratado. Preencher `MAIL_*` no `.env.production`.
- DNS do remetente (`n1rota.nissitec.com.br` ou `nissitec.com.br`):
  - **SPF**: TXT `v=spf1 include:<provedor> -all`;
  - **DKIM**: chaves fornecidas pelo provedor;
  - **DMARC**: TXT `_dmarc` com `v=DMARC1; p=quarantine; rua=mailto:<caixa>`.
- O Mailpit existe só no ambiente local (`infra/docker-compose.yml`).

## 7. Indexação

- O site institucional é indexável só no build de produção (`npm run build:production`).
- O N1Rota responde `noindex` (cabeçalho, meta e `robots.txt`). A apresentação pública do produto fica em
  `nissitec.com.br/produtos/n1rota/`.
- Homologação deve usar `npm run build:staging` e subdomínios próprios, que ficam fora do índice.
