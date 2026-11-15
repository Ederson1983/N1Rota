# Implantação Nissitech (VPS Hostinger)

## Situação atual (15/10/2026)

| Item | Situação |
| --- | --- |
| VPS Hostinger KVM 2 (Ubuntu 24.04.5, 2 vCPU, ~8 GB, ~96 GB, IPv4 187.127.19.38) | contratada e configurada inicialmente |
| Docker Engine 29.9.1 + Compose 5.6.0, Git | instalados |
| UFW | ativo: 22, 80 e 443/TCP |
| Rede Docker `nissitech_edge` | criada (a `nissitech_proxy` também existe, mas **não é usada**) |
| Repositório N1Rota | clonado em `/opt/nissitech/n1rota` (fora do padrão `/srv`, ver §2) |
| Caddy, PostgreSQL, stack N1Rota, site | **não iniciados** |
| DNS de `nissitec.com.br` | **ainda não aponta para a VPS** |
| Aplicação publicada | **não** |
| Operação | como `root` (usuário dedicado adiado por decisão da empresa, ver §8) |

Nada desta pasta foi executado na VPS. A stack foi construída e implantada com
`deploy-n1rota.sh` em Docker local (Windows) para validação — ver "Validação local".

```
Internet ─► Caddy (/srv/edge, 80/443, TLS automático)
              ├─ nissitec.com.br ........ site estático (/srv/nissitech-site/current)
              ├─ www.nissitec.com.br .... 301 → nissitec.com.br
              ├─ n1rota.nissitec.com.br ─► stack n1rota (rede nissitech_edge)
              │    web (nginx sem root: SPA + /api, /sanctum, /up) ─► app (PHP-FPM, www-data)
              │    worker (queue:work) · scheduler (schedule:work)
              │    postgres (rede interna, sem porta publicada, volume n1rota_pgdata_prod)
              └─ n1rota-homologacao.nissitec.com.br (opcional, com senha) ─► stack n1rota-homolog
```

## 1. Convenção de caminhos (única)

Todos os scripts, o `compose.yml` da borda e o `crontab.example` usam `/srv`:

| Caminho | Conteúdo |
| --- | --- |
| `/srv/edge/` | `compose.yml`, `Caddyfile` e `.env` (ACME_EMAIL) da borda |
| `/srv/n1rota/repo/` | clone do N1Rota (tag implantada) |
| `/srv/n1rota/.env.compose`, `.env.production` | segredos da produção (chmod 600) |
| `/srv/n1rota-homolog/` | mesma estrutura para homologação (opcional) |
| `/srv/nissitech-site/repo/`, `releases/`, `current` | site: clone, versões e link da ativa |
| `/var/backups/n1rota/` | dumps do banco (700/600) |
| `/var/log/nissitech/` | logs dos scripts agendados |

Os diretórios criados antes em `/opt/nissitech/*` **não são usados** pelos scripts.
Não apague nada em `/opt`; depois de validar `/srv`, decida se arquiva.

## 2. Preparação na VPS (uma vez)

```bash
# 2.1 Diretórios
mkdir -p /srv/edge /srv/n1rota /srv/nissitech-site/releases /var/backups/n1rota /var/log/nissitech
chmod 700 /var/backups/n1rota

# 2.2 Repositórios em /srv (o clone em /opt/nissitech/n1rota fica intacto)
git clone https://github.com/Ederson1983/N1Rota.git /srv/n1rota/repo
git clone https://github.com/Ederson1983/Nissitech-Site.git /srv/nissitech-site/repo
#   repositórios privados: use uma deploy key somente leitura (ssh) ou um token
#   com permissão só de leitura; não grave tokens em scripts.

# 2.3 Borda
cp /srv/n1rota/repo/deploy/vps/{compose.yml,Caddyfile} /srv/edge/
echo "ACME_EMAIL=<e-mail para avisos do Let's Encrypt>" > /srv/edge/.env && chmod 600 /srv/edge/.env

# 2.4 Segredos da stack
cp /srv/n1rota/repo/deploy/n1rota/.env.compose.example /srv/n1rota/.env.compose
cp /srv/n1rota/repo/backend/.env.production.example /srv/n1rota/.env.production
chmod 600 /srv/n1rota/.env.*
#   Gere senhas longas e aleatórias (ex.: openssl rand -base64 32) para:
#   N1ROTA_PG_SUPERUSER_PASSWORD, N1ROTA_DB_OWNER_PASSWORD (= DB_MIGRATION_PASSWORD), DB_PASSWORD.
#   APP_KEY: echo "base64:$(openssl rand -base64 32)"
#   MAIL_*: provedor SMTP transacional (ver §6). Sem ele, cadastro e recuperação de senha não funcionam.

# 2.5 Agendamentos e rotação dos logs dos scripts
crontab /srv/n1rota/repo/deploy/scripts/crontab.example      # revise BACKUP_REMOTE/ALERT_WEBHOOK_URL
cp /srv/n1rota/repo/deploy/scripts/logrotate.example /etc/logrotate.d/nissitech
```

`.env.production` é lido por todos os contêineres PHP; `.env.compose` só pelo Compose.
Nenhum dos dois vai para o Git (`.gitignore` e `.dockerignore` os excluem).

## 3. Implantação (ordem recomendada)

```bash
# 3.1 N1Rota — build, backup, migrations, role de runtime, verificações, troca, /up
/srv/n1rota/repo/deploy/scripts/deploy-n1rota.sh <tag>
docker compose --project-directory /srv/n1rota -f /srv/n1rota/repo/deploy/n1rota/compose.yml \
  --env-file /srv/n1rota/.env.compose ps                         # todos healthy/running

# 3.2 Conta do painel (interativo; senha digitada sem eco, nunca em arquivo)
docker compose --project-directory /srv/n1rota -f /srv/n1rota/repo/deploy/n1rota/compose.yml \
  --env-file /srv/n1rota/.env.compose exec app \
  php artisan n1rota:admin:provision --email=nissilab.tech@gmail.com --production

# 3.3 Site (build de produção num contêiner descartável + troca atômica do link)
/srv/n1rota/repo/deploy/scripts/deploy-site.sh <tag-do-site>

# 3.4 Borda (só depois do DNS — sem ele o Let's Encrypt falha e repete tentativas)
cd /srv/edge && docker compose up -d && docker compose logs -f caddy   # aguarde "certificate obtained"
```

`deploy-n1rota.sh` para em qualquer falha. Até a troca dos contêineres, a versão
anterior continua atendendo, **mas as migrations já foram aplicadas**: o script não
desfaz migrations. Por isso cada deploy faz um backup antes delas.

## 4. Verificação depois de publicar

```bash
curl -sI https://nissitec.com.br/ | head -1                 # 200
curl -sI https://www.nissitec.com.br/ | grep -i location    # → https://nissitec.com.br/
curl -s  https://n1rota.nissitec.com.br/up                  # 200
curl -sI https://n1rota.nissitec.com.br/ | grep -i x-robots # noindex, nofollow
ss -tlnp | grep -E ':(5432|8080|9000)\b'                    # nada publicado além de 80/443 (e 22)
docker compose --project-directory /srv/n1rota -f /srv/n1rota/repo/deploy/n1rota/compose.yml \
  --env-file /srv/n1rota/.env.compose run --rm app php artisan n1rota:env:check
/srv/n1rota/repo/deploy/scripts/backup-postgres.sh && /srv/n1rota/repo/deploy/scripts/restore-check.sh
```

## 5. Backups e recuperação

| Camada | O que existe | Situação |
| --- | --- | --- |
| Backup local | `backup-postgres.sh`: `pg_dump -Fc` diário, gravado pelo host (600), validado com `pg_restore --list`, SHA-256, retenção 14 dias mantendo sempre os 7 mais recentes | pronto |
| Backup externo (Nissitech Backups) | `backup-remote.sh` (chamado pelo backup): só aceita remoto rclone **crypt** sobre Google Drive com `scope = drive.file`; criptografa conteúdo e nomes antes do envio e confere com `rclone cryptcheck` | código e testes prontos (`deploy/tests`); **pendente na VPS: instalar rclone, criar os remotos, autorizar o OAuth e guardar a chave fora da VPS** |
| Retenção remota | `backup-remote.sh prune`: apaga cópias com mais de `BACKUP_REMOTE_KEEP_DAYS`, preservando `BACKUP_REMOTE_KEEP_MIN` | **desligada** até a empresa aprovar o prazo (exige também `BACKUP_REMOTE_PRUNE=true`) |
| Teste de restauração | `restore-check.sh` (semanal): checksum, restauração num banco temporário, tabelas essenciais e nº de migrations | pronto |
| Restauração da cópia externa | `restore-from-remote.sh`: baixa, descriptografa, confere o checksum e roda o `restore-check.sh` na cópia | código e testes prontos; ensaio real com o Drive pendente |
| Recuperação completa | procedimento abaixo | manual; ensaiar antes de vender |

Sem cópia externa, perder a VPS significa perder os dados. O volume `pgdata` sobrevive
a `docker compose down` e a atualizações de imagem; só `down -v` ou `docker volume rm` o apagam.

**Recuperação (versão nova com defeito):**

```bash
C=(docker compose --project-directory /srv/n1rota -f /srv/n1rota/repo/deploy/n1rota/compose.yml --env-file /srv/n1rota/.env.compose)
"${C[@]}" stop app worker scheduler web
"${C[@]}" exec -T postgres pg_restore -U postgres -d n1rota --clean --if-exists < /var/backups/n1rota/<dump do deploy>
/srv/n1rota/repo/deploy/scripts/deploy-n1rota.sh <versão anterior>
#   o deploy roda as migrations da versão anterior (já aplicadas → nada muda),
#   recria a role de runtime e verifica o RLS.
```

Dados gravados entre o backup e a recuperação são perdidos; avalie antes.

**Reversão da integração com a Nissitech Central (preservando dados):** para a versão com a
integração (ADR-0012), **não** use a restauração acima como primeira opção. Em ordem:

1. Interromper o envio, sem trocar a versão: `N1ROTA_CENTRAL_SCHEDULED_DISPATCH=false` no
   `.env.production` e `docker compose … up -d app worker scheduler` (recria com o ambiente novo).
   Os eventos continuam gravados na outbox; o produto segue operando.
2. Revogar a credencial, se necessário: esvaziar `N1ROTA_CENTRAL_SECRET` (e/ou desativar a
   integração na Central). Entregas param; nada se perde.
3. Só se a própria versão tiver defeito: `deploy-n1rota.sh <versão anterior>` **sem** `pg_restore`.
   As migrations da integração são aditivas (esquemas `integration` e `support`, tabelas
   `core.staff_*`); a versão anterior as ignora — a auditoria de RLS dela só confere os esquemas
   que conhece — e assinaturas, cobranças e pagamentos continuam no esquema `billing`. Os eventos já
   gravados ficam na outbox. Enquanto a versão anterior roda, novos fatos não entram na outbox:
   ao voltar à versão com integração, cubra a janela com
   `n1rota:central:backfill --dry-run --since=<data da reversão>` e depois `--confirm`.
4. Restaurar o backup do deploy só em caso de dado corrompido — aí vale o aviso acima.

Na implantação da integração (15/11/2026) o código chegou à VPS por `git bundle` (a VPS não tem
chave de leitura do GitHub): `git -C /srv/n1rota/repo remote set-url origin /srv/n1rota/release-<sha>.bundle`,
`deploy-n1rota.sh <sha>` e, ao final, `remote set-url origin git@github.com:Ederson1983/N1Rota.git`.

Antes de implantar, anote a versão em produção (`grep N1ROTA_VERSION /srv/n1rota/.env.compose`;
o `deploy-n1rota.sh` também registra "anterior" no log).

### 5.1 Nissitech Backups (rclone crypt + Google Drive)

O dump nunca sai da VPS em texto puro: `BACKUP_REMOTE` precisa apontar para um remoto
**crypt**, e o `backup-remote.sh` recusa qualquer outro tipo (teste "remoto sem criptografia
interrompe o backup"). Na VPS, como root (nada disso vai para o repositório):

```bash
apt install rclone                       # ou o pacote oficial de rclone.org
install -d -m 700 /root/.config/rclone
rclone config                            # cria os dois remotos abaixo
chmod 600 /root/.config/rclone/rclone.conf
```

- `nissitech-drive` (tipo `drive`): **scope = drive.file** e um *client ID* OAuth próprio da
  Nissitech (Google Cloud). A autorização é feita uma vez com `rclone authorize` num computador
  com navegador; o token fica só no `rclone.conf` da VPS. Nunca copie o token para chats,
  tickets ou repositórios.
- `nissitech-crypt` (tipo `crypt`): `remote = nissitech-drive:nissitech-backups`,
  `filename_encryption = standard`, senha e *salt* (`password2`) longos e aleatórios.
- No crontab: `BACKUP_REMOTE=nissitech-crypt:n1rota`.

**Guarde as duas senhas do crypt fora da VPS** (gerenciador de senhas da empresa). Elas ficam no
`rclone.conf` apenas ofuscadas, não cifradas: quem lê o arquivo lê a chave, por isso o
`backup-remote.sh` exige permissão 600 no arquivo e 700 no diretório. Se a VPS for perdida sem
essa cópia das senhas, os backups do Drive não podem ser lidos.

**Escopo solicitado × concedido.** O `backup-remote.sh` confere o escopo que o rclone
**solicita** (`scope = drive.file` no `rclone.conf`). O escopo **concedido** depende da tela de
consentimento OAuth e do que foi aprovado no login: confira em *Conta Google → Segurança →
Conexões com apps e serviços de terceiros* que o app aparece com acesso apenas "aos arquivos
criados por ele". Se aparecer acesso total ao Drive, revogue e autorize de novo com `drive.file`.
Esse ponto não é verificável pelo repositório.

Verificação, teste e restauração:

```bash
BACKUP_REMOTE=nissitech-crypt:n1rota /srv/n1rota/repo/deploy/scripts/backup-remote.sh preflight
BACKUP_REMOTE=nissitech-crypt:n1rota /srv/n1rota/repo/deploy/scripts/restore-from-remote.sh   # banco temporário
```

Testes sem credenciais nem Drive (remoto local + crypt com chaves aleatórias, contêiner descartável):
`deploy/tests/run-backup-tests.sh`. Ensaio de ponta a ponta com PostgreSQL real no ambiente local
(banco de teste → criptografia → recuperação → restauração isolada): `deploy/tests/restore-drill.local.sh`.

## 6. E-mail e cobrança

- **E-mail transacional**: escolher um provedor SMTP e preencher `MAIL_*`. DNS do remetente:
  SPF (`v=spf1 include:<provedor> -all`), DKIM (chaves do provedor) e DMARC
  (`_dmarc`: `v=DMARC1; p=quarantine; rua=mailto:<caixa>`). `nissilab.tech@gmail.com` é só
  o contato exibido aos clientes (`N1ROTA_SUPPORT_EMAIL`); não usar o Gmail como SMTP de produção.
- **Cobrança**: nenhum provedor real integrado. Em produção `N1ROTA_BILLING_GATEWAY` fica vazio:
  a contratação aparece como indisponível, o provedor simulado é recusado pelo próprio código, o
  painel não publica plano pago e `n1rota:env:check` falha se `N1ROTA_BILLING_ENFORCE=true` sem
  provedor. Preços oficiais ainda não foram definidos.
- **Termos**: os textos são publicados no painel (Contratos e termos). Enquanto Termos de Uso e
  Política de Privacidade não estiverem publicados, o aceite na contratação não fica vinculado a
  uma versão — `n1rota:env:check` lista isso como pendência.

## 7. Homologação (opcional, separada da produção)

Mesma stack em `/srv/n1rota-homolog`, com `N1ROTA_STACK=n1rota-homolog`,
`N1ROTA_PG_VOLUME=n1rota_pgdata_homolog`, `N1ROTA_BACKUP_DIR=/var/backups/n1rota-homolog`
e `.env.production` próprio (`APP_URL=https://n1rota-homologacao.nissitec.com.br`).

```bash
N1ROTA_BASE=/srv/n1rota-homolog /srv/n1rota-homolog/repo/deploy/scripts/deploy-n1rota.sh <tag>
```

No `Caddyfile`, descomente o bloco de homologação (sempre com senha e `noindex`) depois do
registro DNS e de definir `HOMOLOG_USER` e `HOMOLOG_PASSWORD_HASH` (`caddy hash-password`)
em `/srv/edge/.env`. O provedor simulado só funciona com `APP_ENV=local/testing` e não deve
ser usado em servidor exposto. Site de homologação: `npm run build:staging` (sempre `noindex`).

## 8. Segurança e riscos aceitos

- **Operação como root** (decisão da empresa): qualquer erro de comando atinge o sistema inteiro.
  Controles compensatórios antes de expor:
  1. SSH só por chave: `PasswordAuthentication no` e `PermitRootLogin prohibit-password`;
  2. `fail2ban` no SSH;
  3. `unattended-upgrades` ativo;
  4. senha forte no painel da Hostinger, com 2FA;
  5. snapshots da VPS antes de cada mudança grande.
- **Docker × UFW**: portas publicadas pelo Docker não passam pelas regras do UFW. Por isso só o
  Caddy publica portas (80, 443/TCP e 443/UDP para HTTP/3); PostgreSQL, PHP-FPM e nginx ficam em
  redes internas. Nunca adicione `ports:` a esses serviços.
- **Contêineres**: PHP como `www-data`, nginx sem root, `no-new-privileges`, `cap_drop: ALL` nos
  serviços PHP e no nginx, limites de memória/CPU (≈2 GB somados, folga para a KVM 2) e logs
  `json-file` com rotação (10 MB × 5).
- **Banco**: runtime `n1rota_app` sem BYPASSRLS; migrations com `n1rota_owner` (sem superusuário);
  `postgres` só para manutenção e backup.

## 9. Validação local (Windows, Docker Desktop)

`deploy-n1rota.sh` foi executado contra um diretório que imita `/srv/n1rota` (stack
`n1rota-validacao`, volume próprio): build das imagens, banco, backup, migrations com a
identidade sem superusuário, role de runtime, `verify-rls`, `env:check`, troca e `/up`. O Caddyfile
foi validado com `caddy validate` (2.8.4) e os scripts com `shellcheck`. Não validado localmente:
emissão de certificado TLS, DNS e o comportamento real do UFW na VPS.

## 10. Indexação

- Site: indexável só no build de produção (`npm run build:production`).
- N1Rota: sempre `noindex` (cabeçalho, meta e `robots.txt`); a apresentação pública fica em
  `nissitec.com.br/produtos/n1rota/`.
