# Auditoria funcional do Rota Livre desktop v1.0.0

> **Documento:** N1R-AUD-001 · **Data:** 11/10/2026 · **Fonte auditada:** `legacy/rota-livre/rota-livre-electron`
> (extraída de `C:\dev\Rota_Livre_Fonte_Verificado.zip`, SHA-256 `5ac5fe000bc947d4cb237319792f01dc437faec5f2e8644ae6b912ce35bcde6c`).
>
> Esta auditoria atende ao item P08/P09 do documento-mestre (N1R-DM-001 §18) e orienta a implementação dos
> módulos. Ela **descreve** o comportamento original; não altera a semântica financeira. Divergências
> intencionais do N1Rota estão marcadas como **[N1Rota]** e precisam de homologação numérica antes de virar regra.

## 1. Estrutura do código-fonte

| Arquivo | Tamanho | Papel |
|---|---:|---|
| `package.json` | 983 B | Electron `^31.0.0`, electron-builder `^24.13.3`, alvo NSIS Windows x64 |
| `main.js` | 984 B | Janela 1280×840 (mín. 960×640), sem moldura, `contextIsolation: true`, `nodeIntegration: false` |
| `preload.js` | 254 B | Expõe somente `window.rl.minimize/maximize/close` via IPC |
| `src/renderer/index.html` | 88.496 B | **Toda** a aplicação: HTML, CSS e JavaScript (~1.385 linhas) |
| `build/icon.ico` | 285.478 B | Ícone |
| `INSTALAR.bat` / `INSTALAR.ps1` | — | Executa `npm install` e cria atalho para `electron.exe` (**não executados nesta auditoria**) |

Observações:

- Confirma a limitação documental §3.2: a "instalação em poucos cliques" depende de Node.js/npm instalados
  (`INSTALAR.ps1` aborta sem `npm`). Não há instalador NSIS pré-gerado no ZIP.
- Chart.js 4.4.1 é carregado de CDN (`cdnjs.cloudflare.com`). **O app não é 100% offline**: sem rede, os
  gráficos do Dashboard não renderizam (o restante funciona).
- Não há testes, módulos JS separados nem build. Código global, funções acopladas ao DOM.

## 2. Estado e persistência

### 2.1 Chaves de `localStorage`

| Chave | Conteúdo |
|---|---|
| `rl_global` | `{ nome, cidade, plataformas, perfil }` — `perfil` é o perfil ativo (`owner`/`renter`) |
| `rl_profiles` | `{ owner: {...}, renter: {...} }` — dados financeiros separados por perfil |

### 2.2 Objeto de perfil (`DEF_STATE`)

```text
ganhos[]     { id, data(YYYY-MM-DD), plat, turno, val, gort, corr, km, h }
custos[]     { id, data, cat, desc, val, lit }
despesas[]   { id, cat, sub, desc, val, venc(dia), rec(bool), ativa(bool) }
dividas[]    { id, desc, cred, tot, parc, np, pagas, venc(dia) }
manutencao[] { id, data, tipo, desc, km, custo, prox, oficina }
pagAluguel[] { id, sem(texto livre), val, dias, data }
meiMeses[]   { mes(YYYY-MM), fat, das, ret }
regua        { sal:3000, dias:22, res:10, taxa:22, das:75.90, inclDesp:true }
veiculo      { nome, ano, kma, cmp, res, kmm, ipva, seg, fin, comb }
cfgAluguel   { val:0, dias:6, comb:0, out:0 }
metas        { bruto, liq, sem, dia, km, cor, h, eco }
```

- `id` = `Date.now() + '_' + random(5)`; valores numéricos são `Number` (float binário).
- `save()` regrava **todo** o estado a cada alteração; não há versionamento de schema nem migração.
- Exclusões são físicas (`filter`), sem histórico.

### 2.3 Mapeamento para o N1Rota (doc. mestre §15)

| Legado | N1Rota | Situação |
|---|---|---|
| `rl_global.nome` | `core.users.name`, `core.tenants.display_name` | **Implementado** (Sprint 01) |
| `rl_global.perfil` + `rl_profiles` | `finance.driver_profiles` (único por `tenant_id, profile_type`) | **Implementado** |
| `rl_global.cidade`, `plataformas` | Perfil do motorista (M13) | Pendente (F1) |
| `ganhos` | `finance.earnings` | **Implementado** (CRUD) |
| `ganhos[].h` (horas decimais) | `worked_minutes` (inteiro) | **Implementado** — conversão `round(h × 60)` na importação |
| `ganhos[].plat` | `platform` = `uber`, `ninety_nine`, `indrive`, `private` | **Implementado** |
| `ganhos[].turno` | `shift` = `morning`, `afternoon`, `night`, `dawn`, `full_day` | **Implementado** |
| `ganhos[].val` ("Valor líquido") | `amount` + `amount_basis = net` | **Implementado** (ver §5.1) |
| demais coleções | tabelas previstas no doc. mestre §6.3 | Pendente (F1–F4) |

## 3. Navegação e fluxos

- **Setup inicial** (sem `rl_global`): escolha *Carro próprio* (🔑 "Depreciação e manutenção") ou *Carro alugado*
  (🤝 "Aluguel semanal rateado"), nome, cidade e plataformas (`Uber`, `Uber + 99`, `Uber + InDrive`,
  `Uber + 99 + InDrive`, `99`, `InDrive`). Botão "Começar →".
- **Sidebar** (235 px), seções e itens:
  - *Financeiro*: Dashboard, Ganhos, Régua do Dia, Metas
  - *Custos*: Custos operacionais, Despesas pessoais, Dívidas & parcelas
  - *Veículo*: Aluguel semanal (**somente renter**), Manutenção e Veículo & depreciação (**somente owner**)
  - *Fiscal*: MEI & impostos, Relatório
  - *Conta*: Meu perfil
- Topo da sidebar: nome + badge do perfil ativo (verde owner / azul renter) e "trocar perfil →".
- Troca de perfil em *Meu perfil* (cards owner/renter com borda âmbar no ativo).
- Feedback por *toast* (canto inferior direito, 2,5 s). Exclusões sem confirmação.

## 4. Catálogos

| Domínio | Valores originais |
|---|---|
| Plataformas (ganho) | Uber, 99, InDrive, Particular |
| Turnos | Manhã, Tarde, Noite, Madrugada, Dia todo |
| Custos operacionais | Combustível, Lavagem, Pedágio, Estacionamento, Multa, Outros |
| Despesas pessoais (8) | Moradia, Utilidades, Alimentação, Saúde, Educação, Lazer, Transporte pessoal, Outros |
| Manutenção | Revisão geral, Troca de óleo, Pneus, Freios, Suspensão, Elétrica, Funilaria, Outros |

Subcategorias de despesas (`SUBCATS`):

| Categoria | Subcategorias |
|---|---|
| Moradia | Aluguel/Prestação, Condomínio, IPTU, Reforma/Manutenção |
| Utilidades | Luz, Água, Gás, Internet, Telefone celular, Streaming, TV a cabo, Outros |
| Alimentação | Supermercado, Açougue, Feira/Hortifruti, Padaria, Refeições fora, Outros |
| Saúde | Plano de saúde, Medicamentos, Consultas, Exames, Academia, Outros |
| Educação | Escola dos filhos, Faculdade, Cursos, Material escolar, Outros |
| Lazer | Passeios, Jogos/Hobbies, Roupas, Outros |
| Transporte pessoal | Combustível pessoal, Transporte público, App passageiro, Outros |
| Outros | Presentes, Doações, Pet, Outros |

> Saúde contém dados potencialmente sensíveis (LGPD, doc. mestre §13.1).

## 5. Fórmulas originais

Notação: `Σ` sobre registros filtrados; `mês` = `YYYY-MM` do campo `data`.

### 5.1 Ganhos

- Formulário: data, plataforma, turno, **"Valor líquido (R$)"**, gorjetas, corridas, km, horas (passo 0,5).
- Validação única: `if (!val)` — aceita valores negativos, rejeita apenas zero/vazio.
- "Ganho" em todos os indicadores = `val + gort`.

### 5.2 Dashboard (`renderDash`) — mês corrente

```text
ganho  = Σ (val + gort) dos ganhos do mês
custo  = Σ val dos custos operacionais do mês
desp   = Σ val das despesas ATIVAS (recorrentes OU pontuais, sem filtro de mês)
parcel = Σ parc das dívidas com pagas < np
liq    = ganho − custo − desp − parcel           ("Saldo líquido")
R$/km  = (ganho − custo) / km                     (se km > 0)
Custos totais = custo + desp + parcel
```

Alertas: saldo < 0; `desp > 50% do ganho`; parcelas > 0; nenhum ganho.
Gráficos: barras ganhos × custos (6 meses) e rosca de custos (operacionais + despesas por categoria).

### 5.3 Régua do Dia (`calcRegua`) — núcleo do produto

```text
desp      = inclDesp ? Σ val das despesas ativas E recorrentes : 0
divM      = Σ parc das dívidas com pagas < np
custoV    = owner : depr + ipva + seg + fin + comb
            renter: cfgAluguel.val × 4,33 + cfgAluguel.comb × 30
depr      = (cmp − res) / 100.000 × kmm            (0 se cmp, res ou kmm = 0)
reserva   = sal × res%
conta     = sal + custoV + das + divM + reserva + desp      ("Total necessário/mês")
bruto     = conta / (1 − taxa%)                              ("Bruto necessário")
metaDia   = bruto / dias                                     ("Meta diária base")
ganhoM    = Σ (val + gort) do mês
diasTrab  = nº de datas distintas com ganho no mês
diasRest  = max(1, dias − diasTrab)
falta     = max(0, bruto − ganhoM)
metaAjust = falta / diasRest                                 ("Meta ajustada")
pct hoje  = min(100, ganhoHoje / metaDia × 100)
status    = ≥100% "Meta atingida!" · ≥70% "No caminho certo" · <70% "Precisa acelerar"
```

### 5.4 Veículo (`calcV`, owner)

```text
depr  = (cmp − res) / 100.000 × kmm
fixo  = ipva + seg + fin
total = depr + fixo + comb           ("Custo total do veículo/mês")
/dia  = total / 30        /km = total / kmm
```

### 5.5 Aluguel (renter)

- Configuração: valor semanal, dias/semana, combustível/dia, outros custos/mês.
- Pagamento: `semana` (texto livre, ex. "10/06 a 16/06"), valor, dias; `custo/dia = val / dias`.
- Na Régua: `val × 4,33 + comb × 30`. **`dias` e `out` da configuração não entram em nenhum cálculo.**

### 5.6 Dívidas

- `parc` padrão = `tot` quando vazio; `np` padrão = 1; "Pagar parcela" incrementa `pagas` (sem data/valor pago).
- Restante = `(np − pagas) × parc`. Progresso = `pagas / np`.

### 5.7 Metas

- Metas mensais: bruto, líquido, semanal, diária, km, corridas, horas, economia.
- `liqM = ganhoM − custoM − despM` (**sem parcelas**, diferente do Dashboard).
- Semana = segunda a domingo; comparativo das últimas 4 semanas. Meta "economia" é salva mas nunca exibida.

### 5.8 MEI

- Lançamento por mês: faturamento, DAS pago, retenção; `líquido = fat − das − ret`.
- Limite anual fixo `81.000` (premissa histórica, doc. mestre §3.2); alerta acima de 90%.

### 5.9 Relatório

- Mesmas fórmulas do Dashboard para o mês escolhido, porém despesas e parcelas são **sempre as atuais**
  (não históricas): relatórios de meses passados mudam quando as despesas mudam.

## 6. Cenários numéricos de referência

Calculados reproduzindo literalmente as funções originais (Node 24, float IEEE-754; valores arredondados
para exibição). Servirão de *fixtures* de equivalência quando a Régua for implementada (F1).

**Base comum:** salário 3.000; 22 dias; reserva 10%; taxa 22%; DAS 75,90; despesas ativas: Moradia 1.000 (rec.),
Utilidades 200 (rec.), Alimentação 300 (rec.), Lazer 100 (pontual); dívida parcela 500 (2/10 pagas);
veículo compra 50.000, residual 30.000, 3.000 km/mês, IPVA 100, seguro 150, financiamento 0, combustível 600;
ganhos 01/10 250 + 10 gorjeta, 02/10 300 e 50; custos 01/10 combustível 120, 02/10 lavagem 30; hoje = 02/10/2026.

| # | Cenário | Saída original |
|---|---|---|
| C1 | Owner, Régua | custoV 1.450,00 · conta 6.825,90 · bruto **8.751,15** (8751,153846…) · metaDia **397,78** · ganhoM 610,00 · diasTrab 2 · diasRest 20 · falta 8.141,15 · metaAjust **407,06** · hoje 350,00 (88%) |
| C1 | Owner, Dashboard | ganho 610,00 · custo 150,00 · desp **1.600,00** (inclui pontual) · parcelas 500,00 · saldo **−1.640,00** · km 280 · R$/km 1,64 |
| C1 | Owner, Veículo | depreciação 600,00 · fixos 250,00 · total 1.450,00 · 48,33/dia · 0,48/km |
| C2 | Renter, sem despesas/dívidas/ganhos | custoV **5.097,00** (900×4,33 + 40×30) · conta 8.472,90 · bruto 10.862,69 · metaDia **493,76** |
| C3 | 2 dias planejados, 2 trabalhados | diasRest **1** (piso artificial) · metaAjust 8.141,15 (deveria indicar "sem dias restantes") |
| C4 | Configuração toda em zero | Idêntico a C1: zeros são **substituídos pelos padrões** (3000, 22, 10, 22, 75,90) |
| C5 | Taxa 100% | bruto = conta / 0 = **∞**; metas exibidas como "R$ ∞" |
| C6 | `hoje()` às 22:30 de 11/10 (BRT) | retorna **2026-10-12** (UTC) |

## 7. Inconsistências identificadas

| ID | Achado | Impacto | Tratamento no N1Rota |
|---|---|---|---|
| L01 | Campo "Valor líquido" + Régua aplica `/(1 − taxa)` sobre a meta, mas o progresso compara ganhos **líquidos** com meta **bruta** | Meta superestimada (≈ +28% com taxa 22%) | **Corrigido (regua-v1)**: base líquida, taxa nunca reaplicada; aguardando homologação |
| L02 | `hoje()`/`mes()` usam UTC (`toISOString`) | Ganhos após 21h caem no dia seguinte; virada de mês errada | **Corrigido**: data civil no fuso do tenant (`Tenant::today()`), coberto por teste |
| L03 | Defaults via `\|\|` impedem valores zero (reserva 0%, DAS 0, taxa 0) | Motorista sem MEI/sem reserva não consegue configurar | **Corrigido**: zero aceito e respeitado |
| L04 | `diasRest = max(1, …)` | Mascara "sem dias restantes" | **Corrigido**: estado "sem dias restantes" e Dr limitado ao calendário |
| L05 | Taxa 100% ou > 100% não validada | Divisão por zero / meta negativa | **Corrigido**: taxa validada (0 ≤ t < 100) |
| L06 | Dashboard soma despesas recorrentes **e pontuais** sem mês; Régua só recorrentes | Indicadores divergentes entre telas | Separar recorrência, previsão e pagamento (M06) |
| L07 | Parcelas contam todo mês enquanto `pagas < np`, sem data de pagamento | Sem histórico; relatório retroativo muda | `debt_installments` com `due_date`/`paid_at` (M07) |
| L08 | Owner: `fin` (financiamento) no custo do veículo **e** possível dívida "Financiamento do carro" (exemplo do próprio formulário) | Dupla contagem | Regra de não duplicidade (§10.4) |
| L09 | Owner: combustível estimado do veículo na Régua × combustível lançado em custos operacionais no Dashboard | Bases diferentes entre telas | Definir fonte única por indicador |
| L10 | Renter: `cfgAluguel.dias` e `out` coletados e nunca usados; combustível × 30 dias corridos (não dias trabalhados) | Custos subestimados/inconsistentes | Homologar rateio (M08) |
| L11 | Metas "líquido" ignora parcelas; Dashboard as inclui | Dois "líquidos" diferentes | **Corrigido**: "Recebido" e "Resultado após custos" nomeados e calculados separadamente |
| L12 | Reserva = % apenas do salário | Premissa não documentada | Registrar como regra versionada |
| L13 | Relatório usa despesas/dívidas atuais para meses passados | Relatório não reprodutível | Dados históricos por competência (M12) |
| L14 | Troca de perfil: `loadProfile` só sobrescreve `regua/veiculo/cfgAluguel/metas` se existirem no perfil novo | **Configurações do owner vazam para o renter** na primeira troca | **Corrigido**: parâmetros e metas por perfil e competência (Sprint 02) |
| L15 | Valores negativos aceitos em ganhos/custos (`if (!val)`) | Lançamentos inválidos | CHECK no banco + validação (Sprint 01 para ganhos) |
| L16 | Float binário em todos os cálculos | Erros de centavos acumulados | NUMERIC/bcmath (Sprint 01) |
| L17 | `innerHTML` com textos do usuário (descrição, credor, oficina) | XSS local | React escapa por padrão |
| L18 | Exclusões sem confirmação nem histórico | Perda acidental de dados | Soft delete + confirmação (Sprint 01) |
| L19 | Limite MEI 81.000 fixo | Desatualizável | Parâmetro por vigência (M11) |
| L20 | Chart.js via CDN | Contradiz "offline" | Dependência empacotada no build do frontend |

## 8. Identidade visual (referência para o Design System)

Tokens CSS originais (`:root`):

| Token | Valor | Uso |
|---|---|---|
| `--bg` | `#0f1117` | fundo |
| `--bg2` | `#161b27` | sidebar, cards, titlebar |
| `--bg3` | `#1d2436` | inputs, blocos internos |
| `--bg4` | `#242b3d` | trilho de progresso, scrollbar |
| `--border` | `rgba(255,255,255,.07)` | bordas (doc. mestre aprova `#2A3347`) |
| `--border2` | `rgba(255,255,255,.13)` | bordas de inputs/botões secundários |
| `--text` / `--text2` / `--text3` | `#e8eaf0` / `#8b90a0` / `#555c70` | hierarquia de texto |
| `--amber` | `#f5a623` | acento, CTA, item ativo (fundo `rgba(245,166,35,.1)`) |
| `--green` / `--red` / `--blue` | `#22c55e` / `#ef4444` / `#3b82f6` | positivo / negativo / informativo |
| `--purple` / `--teal` | `#a855f7` / `#14b8a6` | séries secundárias (metas de corridas/horas) |
| `--r` / `--rs` | `12px` / `8px` | raios de card / controles |

Padrões: fonte do sistema (`-apple-system, Segoe UI`), base 14 px; títulos de página 20 px/700; rótulos de card
12 px caixa-alta com tracking; KPI 22 px/700 com cor semântica; botão primário âmbar com texto `#0f1117`;
alertas com fundo translúcido 8% e borda 20% da cor semântica; badges arredondados (20 px).

Problemas de usabilidade a **não** reproduzir: layout fixo desktop (mín. 960 px, grids de 3–4 colunas sem
quebra), tabelas largas com rolagem horizontal, fonte de 10–11 px em rótulos, uso exclusivo de cor para status,
`outline: none` sem foco visível, alvos de toque pequenos (botão ✕ de 28 px).
