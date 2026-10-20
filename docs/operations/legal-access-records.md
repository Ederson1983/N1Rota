# Registros de acesso do N1Rota

Configuração e procedimento de implantação da guarda legal. Aplicada e verificada
em produção em 20/10/2026 às 02:57 UTC (19/10 às 23:57 em São Paulo), mediante
autorização do proprietário. Evidências protegidas indicadas ao final deste guia.
Não comprova histórico anterior. Não há migration, mudança Laravel, Asaas ou
dos documentos jurídicos.

## Motivo e captura

O registro é produzido no Caddy 2.8.4, na conclusão de cada requisição HTTP do
domínio N1Rota. Não identifica nominalmente o motorista: documenta acesso à
aplicação por um par IP/porta, data e transporte. Não registra conexões TLS
que falham antes de uma requisição HTTP nem é registro de conexão do provedor.
O instante nativo `ts` é Unix/UTC da conclusão da requisição, não uma declaração
de que representa o instante inicial de uma sessão. Requisições longas registram
ao terminar. O limite de escrita/recuperação do logger também se aplica em crash.

Leitura dirigida da VPS em 19/10/2026 confirmou Python 3.12.3, UTC e NTP
sincronizado; disco raiz de 96 GiB, 91 GiB livres aproximadamente. A borda atual
usa bridge sem IPv6, publica IPv4/IPv6 e o host possui IPv6 global. O caminho
IPv6 pode usar docker-proxy e perder IP/porta de origem. Não se pode corrigir
essa perda aceitando X-Forwarded-For de qualquer cliente.

A configuração preparada usa `network_mode: host` exclusivamente no Caddy Linux:
80/443 TCP e 443 UDP observam o peer diretamente, sem DNAT/userland proxy do
Docker. O upstream passa a `127.0.0.1:18080`; o web publica somente esse loopback.
App, worker, scheduler, PostgreSQL e seus volumes não mudam. A rede edge do web
é conservada para evitar alterações adicionais. Homologação, se usada no futuro,
precisa de `N1ROTA_WEB_PORT=18081` e do bloco comentado correspondente.

O nginx continua encaminhando HTTPS ao PHP; leitura dirigida confirmou que os
gateways atuais das redes do web estão dentro de TRUSTED_PROXIES já configurado.
Não foi necessário alterar essa variável, liberar curinga ou modificar autenticação.

A API administrativa usa socket Unix `/run/caddy-admin.sock` 0600 no
filesystem privado do contêiner, sem porta TCP2019 no host. Reload é feito
por `docker exec` autorizado; usuários locais alheios não ganham acesso à API.

Nenhum trusted proxy nem PROXY protocol foi habilitado. `request.remote_ip` e
`remote_port` são o peer do transporte, não XFF, client_ip, porta 443, porta
18080 nem porta do nginx. NAT do assinante/CGNAT está fora da VPS: observa-se o
par público que chegou ao servidor; sua correlação cabe ao provedor competente.
Se CDN/LB/proxy externo for introduzido, esta premissa precisa ser revalidada;
um cabeçalho IP isolado não prova a porta original. Não ativar tal proxy sem
captura de origem autenticada e teste do percurso completo.

## Esquema e minimização

Registro bruto privado do Caddy, JSONL:

| Campo | Origem |
| --- | --- |
| `level` | info/error do logger |
| `ts` | instante Unix UTC observado pelo Caddy |
| `logger` | `http.log.access.n1rota_legal`, fixo |
| `msg` | `handled request`, fixo |
| `application` | `n1rota`, fixo |
| `request.remote_ip` | IP completo IPv4/IPv6 do socket |
| `request.remote_port` | porta de origem observada no transporte |
| `request.proto` | HTTP/1.0, HTTP/1.1, HTTP/2.0 ou HTTP/3.0 |

Arquivo selado gzip/JSONL, esquema canônico exato:

```json
{"app":"n1rota","at":"2026-10-19T12:34:56.123456Z","ip":"198.51.100.23","port":54321,"transport":"tcp","v":1}
```

`transport` é tcp ou quic (HTTP/3); `at` é o mesmo instante de `ts` em UTC.
Não se usa Host fornecido pelo cliente como identificação da aplicação.
Não são persistidos caminhos, query strings, métodos, cabeçalhos completos,
corpos, tokens, cookies, cartões ou documentos pessoais nessa guarda. Isso
inclui caminhos secretos `/contratar/{publicId}`, recuperação e ativação.
Os logs operacionais minimizados continuam separados em stdout/Docker.

O filtro foi validado contra a versão fixada do Caddy. A CLI recusa campos
inesperados, preservando a origem. Atualizar Caddy exige repetir o teste do
esquema antes de publicar; não se presume compatibilidade de versões futuras.
Na 2.8.4, `log_name` com os dois nomes é indispensável para produzir ambos os logs.

## Volume, permissões e limite físico

Preparar um filesystem ext4 dedicado de **16 GiB**, em arquivo pré-alocado no
disco atual, montado em `/var/lib/n1rota-legal`. A pré-alocação reserva esse
espaço e evita que uma explosão de logs ocupe todo o filesystem do PostgreSQL.
Não é outro disco nem redundância. Recusar inicialização se o arquivo já existir.

Estrutura root:root, diretórios 0700 e arquivos 0600:

```text
/var/lib/n1rota-legal/
  records/incoming/   # único diretório montado RW no Caddy
  records/archive/    # gzip + .meta (hash, contagem, intervalo e vencimento)
  records/holds/      # cópias de preservação + .meta + .hold
  records/audit/      # eventos privados de acesso/gestão, sem IP consultado
  records/state.json # último sucesso/rotação/verificação
  backup/{archive,live,holds,audit}/
```

Nenhum diretório é servido por HTTP ou montado em app, worker, scheduler,
PostgreSQL ou no site estático. O bind do Caddy usa `create_host_path: false`:
volume ausente não deve criar diretórios silenciosamente no disco raiz. A CLI
também recusa o caminho padrão se o volume não estiver montado.

Proteção local equivalente adotada: isolamento, permissões, SSH/sudo autorizado,
nenhuma exposição HTTP e registros de acesso ao acervo. **O volume não está
criptografado**: administrador root/provedor da VPS continuam na fronteira de
confiança. Não se declara conformidade automática nem imutabilidade absoluta.
SHA-256 detecta divergência em relação ao manifesto; quem controla root pode
alterar dado e manifesto. Cópia externa com criptografia e controle de acesso
independente reduzirá esse risco. Não foi configurada nesta etapa.

Identificar individualmente o operador em `--actor`, usar SSH com chaves
atribuídas a pessoas e registrar a autorização em `--authority`. Não compartilhar
identificações. A ferramenta exige root; a autoridade informada é referência de
um procedimento humano, não aprovação jurídica automática. Root/Docker podem
contornar o procedimento: acesso extraordinário requer registro de incidente.

## Rotação, retenção e holds

`n1rota-legal-access.timer` executa a cada 15 minutos, com lock exclusivo,
umask 077, prioridade de CPU/I/O reduzida e teto de memória de 256 MiB.
Cada dia UTC a rotina pede **reload --force, sem restart**, ao Caddy. O nome
do writer usa o timestamp de abertura; trocar o writer fecha o anterior.
A rotação nativa adicional de 10 MiB comprime segmentos. Sem copytruncate.

`roll_keep=-1` desativa descarte por quantidade no lumberjack usado pela 2.8.4;
o piso nativo é 200 dias. Nunca usar zero: essa versão restaura os defaults
de 10 arquivos/90 dias. O prazo de 200 dias é contingência caso o job falhe,
não a política normal. Holds são copiados imediatamente fora do incoming,
portanto não dependem dessa retenção nativa nem de execuções futuras do job.

Arquivo fechado há pelo menos cinco minutos e sem descritor aberto no host
é normalizado, compactado, conferido, copiado e conferido no backup antes de
remover a origem. Escritor aberto recebe snapshot dos registros completos.
O job não apaga inode ainda aberto. Cada pacote tem SHA-256, contagem, primeiro
e último instante e vencimento calculado a partir do último registro.

O descarte só ocorre depois de **seis meses de calendário** do último registro
do pacote, ajustando fins de mês. Ex.: 01/03 -> 01/09 (184 dias em 2026), e
31/08 -> último dia de fevereiro. Não há simplificação para 180 dias. A
granularidade é o pacote, normalmente um dia ou menos, mais até 15 minutos do
timer; registros mais antigos no mesmo pacote podem ficar um pouco além do
prazo. Se rotação falhar, a retenção extra é incidente, nunca justificativa
para apagar antes da hora. Backups seguem o mesmo vencimento e os mesmos holds.
A auditoria operacional tem retenção técnica de seis meses de cada evento.

Relógio sem NTP confirmado interrompe a rotina antes de rolar ou descartar.
Verificação de integridade de todos os pacotes ocorre diariamente. Falha não
avança last_success; o healthcheck existente acusa ausência de sucesso >30 min.
Alerta de capacidade: 9 GiB utilizados ou <5 GiB livres; crítico: 12 GiB ou
<2 GiB livres. Soma primário+backup. Crítico interrompe a rotina, sem apagar
registros dentro do prazo. Há reserva até o teto físico de 16 GiB para resposta.
No limite físico, novas escritas de log podem falhar; não se promete captura
sob disco cheio nem bloqueio automático de vendas. Tratar como incidente,
ampliar capacidade ou restringir tráfego com autorização; não excluir logs
vigentes. O filesystem dedicado preserva o espaço dos demais serviços.

O healthcheck reaproveita ALERT_WEBHOOK_URL se já configurado. Sem destino,
só registra erro: na publicação é necessário confirmar que um responsável
recebe/acompanha os alertas pelo procedimento existente. Não criar destino
externo nem expor registros nesses avisos.

Preservação extraordinária (intervalo passado, referência única, sem dados
pessoais nos argumentos):

```sh
python3 /srv/n1rota/repo/deploy/scripts/legal-access.py hold \
  --actor OPERADOR --authority ORDEM-INTERNA --reference CASO-UNICO \
  --start 2026-10-19T00:00:00Z --end 2026-10-19T12:00:00Z
```

A cópia cobre exatamente registros localizados no intervalo, inclusive ativos,
e fica retida sem prazo automático enquanto a determinação persistir. Ausência
de registros ou falha não confirma cumprimento. Ordens prospectivas exigem
novas capturas do intervalo após ele ocorrer: não usar hold com data futura.
Liberar com `release --reference CASO-UNICO`, apenas após autorização documentada.
Se o prazo normal ainda não acabou, a cópia liberada aguarda seu vencimento.
Monitorar volume e revisar vigência das determinações; holds não têm tamanho
infinito garantido. Não substituir referência existente nem apagar manualmente.

## Consulta, exportação e backup

Recebimento/análise da ordem e delimitação de titular/período/finalidade devem
preceder consulta e fornecimento. Criar arquivo JSON privado 0600 em /root com
`start`, `end` UTC e `ip` opcional. O IP consultado não vai ao histórico do shell.
Criar diretório `/root/exports` 0700 e executar:

```sh
python3 /srv/n1rota/repo/deploy/scripts/legal-access.py export \
  --actor OPERADOR --authority ORDEM-INTERNA \
  --request /root/criterios.json --output /root/exports/CASO-UNICO.jsonl
```

A ferramenta não imprime registros, só status. Export JSONL inclui o nome do
segmento de origem. Cópias de holds podem repetir registros; não deduplicar por
IP/data, pois acessos distintos podem coincidir. Audita responsável, referência,
instantes, duração, arquivos, contagem e hash da exportação. Não sobrescreve
destino existente. Transferir somente por canal protegido ao destinatário
autorizado; registrar entrega e eliminar critérios/export temporários depois
da entrega validada, salvo preservação formal aplicável. Exports em /root não
entram no backup automático e não devem virar um arquivo paralelo permanente.

A cada 15 minutos há snapshot privado dos registros completos de writers
abertos; arquivos selados e holds têm cópias com manifesto verificado. Auditoria
também é copiada. RPO local do snapshot ativo: aproximadamente 15 minutos em
operação normal, mais duração do job; crash antes da escrita de uma linha pode
perder esse acesso. Cópias ficam no mesmo filesystem/disco e não protegem sua
perda total. Não reutilizar o backup PostgreSQL de 14 dias como guarda legal.

Restauração com escritor parado e destino NOVO/privado vazio, nunca sobre o
acervo ativo: `restore --root NOVO/records --backup BACKUP/ --actor ...
--authority ...`. A ferramenta verifica hashes/estrutura, recupera snapshots
como pacotes, preserva holds e **não ressuscita** registros já vencidos sem hold.
Rodar verify, comparar contagens/intervalos e só depois apontar a borda ao
acervo recuperado. A auditoria histórica copiada permanece no backup para
conferência do incidente; não misturar eventos históricos e novos silenciosamente.

Continuidade fora da VPS depende de destino e autorização do proprietário.
Pode reaproveitar rclone crypt já previsto no projeto, com acesso independente,
manifestação de hashes e teste de restore. Não basta copiar a imagem ext4
indefinidamente: espelhar pacotes/holds e cumprir seus vencimentos também em
versões, lixeira e snapshots externos. Não aplicar retenção genérica de 14 dias
nem prometer descarte que o destino não suporte. Este destino não foi configurado.

## Dimensionamento

Os testes medem bytes de JSONL reais do esquema; não medem tráfego da produção.
Os exemplos canônicos medidos têm 110 bytes (IPv4) e 137 bytes (IPv6/QUIC).
Adotar margem de **180 bytes/registro canônico**, sem contar ganho de gzip, e
até 350 bytes para bruto. Usar 184 dias como estimativa conservadora de seis
meses, não como regra do descarte. Primário + cópia = 2 x registros/dia x
184 x 180 bytes, mais bruto corrente, snapshots, manifestos, auditoria, exports
temporários e holds. A expiração automática limita o crescimento normal, não
determinações extraordinárias indefinidas.

| Hipótese explícita | Primário + backup, sem compressão |
| --- | ---: |
| 10 mil requisições/dia | 0,62 GiB |
| 100 mil requisições/dia | 6,17 GiB |
| 200 mil requisições/dia | 12,34 GiB: excede orçamento de 12 GiB |

Para 100 mil/dia, bruto de um dia é ~33,4 MiB antes da compactação. Reservar
folga para metadados/auditoria e holds; não declarar capacidade para 200 mil/dia
sem redimensionar. Após publicação observar bytes e taxa reais através de
contagens agregadas, sem expor IPs; não houve teste de carga na produção.

## Publicação coordenada e reversão

Somente após autorização específica:

1. Preservar as minutas jurídicas. Revisar diff restrito, manter commit
   anterior e backup das configurações ativas. Não usar deploy-n1rota.sh nesta
   alteração: não há build de aplicação nem migration necessários.
2. Confirmar Docker Linux >=28, livre loopback18080, disco/NTP e
   regra de firewall TCP80/443 + UDP443 **na INPUT do host**, inclusive IPv6.
   Host networking deixa de passar pelo DNAT Docker; conservar acesso SSH.
   Confirmar não haver processo externo concorrente usando essas portas.
3. Criar arquivo NOVO `/srv/n1rota/legal-access.ext4` com noclobber e umask077;
   pré-alocar 16 GiB, conferir caminho/arquivo regular e espaço reservado e
   formatar **somente esse arquivo novo** como ext4. Nenhum disco/block device
   existente deve ser formatado. Montar loop em `/var/lib/n1rota-legal` com
   nodev,nosuid,noexec; configurar montagem persistente por UUID/arquivo em
   fstab, com nofail, x-systemd.before=docker.service e permissões0700. Manter
   a pré-alocação usando nodiscard na formatação. Verificar mountpoint, filesystem e teto
   de 16 GiB antes de criar records/incoming, archive, holds, audit e backup.
   Nunca executar o job com volume ausente nem criar incoming fora do volume.
4. Instalar legal-access.caddy junto ao Caddyfile em /srv/edge. Validar Caddy
   2.8.4 e os dois Compose **sem imprimir configurações resolvidas/segredos**.
   Recriar **somente web** com o Compose existente para publicar127.0.0.1:18080;
   confirmar loopback/up antes de substituir a borda. O Caddy antigo ainda
   funciona pelo caminho edge, permitindo reversão se este passo falhar.
5. Copiar o Caddyfile preparado e Compose da borda; recriar **somente caddy**
   para host networking e novo bind. Esta transição requer breve janela da
   borda/site institucional; não fingir que apenas reload altera rede Docker.
   App/worker/scheduler/banco não precisam de restart. Verificar site e /up,
   HTTPS/IPv4/IPv6/QUIC, IP/porta completos e ausência de segredos em acesso
   sintético **não financeiro** previamente autorizado.
6. Instalar as duas units de deploy/systemd em /etc/systemd/system, conferir
   systemd-analyze verify e daemon-reload; habilitar/iniciar o timer. Executar
   um maintain, verify e health e confirmar job+snapshot+auditoria. Confirmar
   entrega/acompanhamento dos alertas existentes e procedimento de hold/export.
   A partir daqui inicia-se a acumulação comprovável; não há retroatividade.

Reversão: suspender o timer; preservar integralmente o volume, snapshots,
manifestações e holds. Restaurar Caddyfile/Compose anteriores e recriar somente
Caddy para a rede edge e portas anteriores; o web continua acessível na edge.
Após saúde, restaurar Compose anterior do web e remover seu publish loopback
por recriação somente se necessário. Não desmontar/apagar a guarda nem desfazer
banco. Registrar intervalo sem captura e manter a comercialização bloqueada
até corrigir a guarda. Reversão de conectividade não comprova conformidade.

## Verificação e limites de aprovação

`powershell -NoProfile -ExecutionPolicy Bypass -File deploy/tests/run-legal-access-tests.ps1`
cria imagem de teste com cliente aioquic1.3.0, Caddy efêmero e volume próprio.
Não instala essa dependência na VPS. Testa armazenamento via Python/stdlib,
cliente TCP e QUIC reais IPv4/IPv6, cabeçalhos falsos, segredo sintético,
porta comparada ao socket do cliente, tempo, upstream, rotação nativa gzip,
contagens, writer reload, restart/recreate, permissões e recusa de UID alheio.
Os testes de retenção injetam datas apenas em objetos temporários locais.
Nenhum teste modifica o relógio do host nem usa eventos financeiros.

Resultado local em 19/10/2026: **20 testes de armazenamento aprovados** e
integração Caddy aprovada, com 5.208 registros sintéticos contados após rotação,
restart, recreate e reload. Recusa de UID alheio e do socket administrativo
também aprovada. Dois Compose e Caddyfile válidos; ShellCheck sem avisos de
severidade warning/error nas alterações; units verificadas em ambiente isolado
com dependência docker.service simulada. `git diff --check` passou. O volume
ext4, firewall e percurso público ainda exigem verificação na aplicação autorizada.

Arquivos desta implementação (14, sem incluir minutas previamente modificadas):

- deploy/vps/Caddyfile, compose.yml e legal-access.caddy;
- deploy/n1rota/compose.yml;
- deploy/scripts/legal-access.py e healthcheck.sh;
- deploy/systemd/n1rota-legal-access.service e n1rota-legal-access.timer;
- deploy/tests/run-legal-access-tests.ps1;
- deploy/tests/legal-access/Caddyfile, Dockerfile, test_store.py e test_caddy.py;
- docs/operations/legal-access-records.md.

Classificação e condições de operação:

| Item | Classificação e impacto |
| --- | --- |
| Antes da implantação: produção sem esta guarda e caminho IPv6 sem prova de origem preservada | Impedimento para declarar este requisito regularizado até aplicar e verificar o mecanismo |
| Aplicar volume, configuração de rede, timer e verificar captura real | Autorizado e concluído; somente borda/web foram recriados |
| Ausência de cópia independente da VPS | Risco residual alto de perda total; depende de destino/autorização. Impede afirmar continuidade diante de falha de disco/VPS, sem equivaler por si só a irregularidade legal comprovada |
| Resposta operacional aos alertas e ordens de preservação | Timer, healthcheck e execução do cron verificados; avisos permanecem locais, sem novo canal externo configurado |
| Prova histórica dos seis meses | Só existe futuramente com acumulação; não se fabrica nem se exige esperar seis meses para começar captura correta |
| Criptografia local adicional/assinatura com chave independente/WORM | Melhoria futura sujeita a risco e recursos; não implementada nem prometida |

Fundamento consultado: [Lei12.965/2014, arts.5 VIII,10 e15](https://www.planalto.gov.br/ccivil_03/_ato2011-2014/2014/lei/l12965.htm),
[Decreto8.771/2016, arts.13,15 e15-A](https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2016/decreto/d8771.htm),
[Decreto12.975/2026](https://www.planalto.gov.br/ccivil_03/_ato2023-2026/2026/decreto/d12975.htm).
O art.15-A abrange porta lógica quando necessária à identificação inequívoca;
fornecimento segue autorização legal aplicável, não acesso público aos logs.
Detalhes da versão: [filewriter2.8.4](https://github.com/caddyserver/caddy/blob/v2.8.4/modules/logging/filewriter.go),
[logging2.8.4](https://github.com/caddyserver/caddy/blob/v2.8.4/modules/caddyhttp/logging.go).

## Implantação verificada

Código de infraestrutura: `fd4c773`, com ajuste de minimização de cabeçalhos
operacionais em `afd2485`. Não houve build ou troca das imagens Laravel/React,
migration ou reinício de app, worker, scheduler ou PostgreSQL.

Backup preventivo e evidências: `/var/backups/n1rota/legal-access-20261020T024436Z/`,
root0700/arquivos0600. Inclui configurações/certificados, hash validado, baseline
de serviços e banco, resultados e rollback.sh. Dump preventivo validado:
`/var/backups/n1rota/n1rota-20261020T024436Z.dump`. Nenhuma credencial foi publicada.

Volume ext4 de 16 GiB pré-alocado, montado com nodev/nosuid/noexec e dependência
de ordenação anterior ao Docker. Criados timer de 15 minutos e monitoramento
de saúde a cada cinco minutos em `/etc/cron.d/n1rota-legal-healthcheck` (não havia
agendamento anterior instalado); execução observada no journal. UDP443 foi
permitido persistentemente no UFW para HTTP/3, inclusive IPv6. SSH preservado.

Validação pública externa: ambos os sites HTTPS200, certificados válidos,
HTTP308 e assets React200; oferta indisponível, acesso não autenticado401,
webhook sem token ou com token inválido401, sem eventos financeiros. IPv4 e
QUIC/HTTP3 externos200; origem IP/porta de requisições TCP comparada ao socket
do kernel, sem aceitar IP falsificado. Os domínios **não publicam AAAA**:
IPv6 público não foi declarado validado. IPv6 loopback e captura local foram
verificados; publicar AAAA futuramente exige teste externo desse percurso.

Preservação dos arquivos conferida após recriação do Caddy. Segmento real
fechado normalizado/gzip, SHA-256 e cópia conferidos; restauração em diretório
privado separado aprovada. Exportação autorizada de sete registros de validação,
sem impressão dos dados; cópias temporárias de teste removidas. Retenção,
descarte e hold/release verificados em acervo sintético isolado no volume,
sem alterar relógio ou descartar registros vigentes do acervo real.

Baselines finais iguais: contas, três concessões, RLS/policies e plano mensal
29,90/draft. Zero assinaturas/pagamentos. Arquivos de ambiente e credenciais
inalterados por hash; charges_enabled=false, enforce=false, gateway vazio.
As minutas jurídicas permaneceram apenas no workspace local.

Resultado: guarda operacional desde a implantação, sem prova retroativa.
Reversão automática de contingência desarmada após aprovação das verificações;
procedimento manual preservado. Risco residual: cópias no mesmo disco, sem
recuperação garantida em perda total da VPS e sem canal externo novo de alertas.
Não foi configurado ou contratado armazenamento externo.
