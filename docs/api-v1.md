# API v1 — contratos implementados (Sprint 01)

Base: `/api/v1`. Autenticação por sessão (ADR-0003). Respostas de sucesso em `{ "data": ... }`.
Contrato OpenAPI 3.1 completo: pendência P05.

## Erros

```json
{ "error": { "code": "validation_failed", "message": "Verifique os campos destacados.",
             "fields": { "amount": ["Informe um valor maior que zero."] },
             "correlation_id": "uuid" } }
```

| HTTP | `code` |
|---|---|
| 401 | `unauthenticated` |
| 403 | `forbidden`, `tenant_context_unavailable` |
| 404 | `not_found` (inclui recursos de outro tenant) |
| 405 | `method_not_allowed` |
| 409 | `conflict` |
| 419 | `csrf_token_mismatch` |
| 422 | `validation_failed` |
| 429 | `too_many_requests` (com `Retry-After`) |
| 500 | `internal_error` |

Todo response traz o header `X-Correlation-Id`, gerado pelo servidor e registrado no log.

## Endpoints

| Método | Rota | Descrição |
|---|---|---|
| GET | `/sanctum/csrf-cookie` | Emite o cookie `XSRF-TOKEN` |
| POST | `/auth/register` | `name, email, password, password_confirmation, profile_type (owner\|renter)` → 201 |
| POST | `/auth/login` | `email, password` → 200 |
| POST | `/auth/logout` | 204 |
| GET | `/me` | Usuário autenticado |
| GET | `/tenant-context` | Tenant autorizado (`today` no fuso do tenant), papel e perfis |
| GET / POST | `/profiles` | Lista perfis / cria o outro perfil (409 se já existir) |
| GET | `/profiles/{profile}` | Perfil |
| GET | `/profiles/{profile}/earnings?month=YYYY-MM&page=N` | Ganhos da competência (50 por página) |
| POST | `/profiles/{profile}/earnings` | Cria ganho → 201 |
| GET / PUT / DELETE | `/profiles/{profile}/earnings/{earning}` | Consulta, substitui, exclui (lógica) |
| GET | `/profiles/{profile}/dashboard?month=YYYY-MM` | Totais do mês por base e plataforma |

### Ganho (entrada)

| Campo | Regra |
|---|---|
| `work_date` | `YYYY-MM-DD`, não futura (fuso do tenant) |
| `platform` | `uber`, `ninety_nine`, `indrive`, `private` |
| `shift` | `morning`, `afternoon`, `night`, `dawn`, `full_day` |
| `amount` | decimal > 0, até 2 casas, ≤ 100.000 |
| `amount_basis` | `net` (líquido) ou `gross` (bruto) |
| `tips` | decimal ≥ 0, opcional |
| `rides_count` | inteiro ≥ 0, opcional |
| `distance_km` | decimal ≥ 0, até 3 casas, opcional |
| `worked_minutes` | inteiro 0–1440, opcional |
| `tenant_id`, `profile_id` | **proibidos** (422) |

Saída adicional: `received_total` = `amount + tips` (equivalente ao "ganho" do Rota Livre).

## Sprint 02

Todas as rotas de competência aceitam `?month=YYYY-MM` (padrão: mês corrente no fuso do tenant) e
recusam meses futuros (422).

| Método | Rota | Descrição |
|---|---|---|
| PUT | `/account` | `name, city, platforms[] (uber\|ninety_nine\|indrive\|private), timezone` (fusos do Brasil) → contexto do tenant |
| GET / POST | `/profiles/{profile}/operating-expenses?month=&category=&page=` | Custos do mês (50/página) / cria → 201 |
| GET / PUT / DELETE | `/profiles/{profile}/operating-expenses/{id}` | Consulta, substitui, exclui (lógica) |
| GET / PUT | `/profiles/{profile}/financial-settings` | Parâmetros vigentes (ou `null`) / grava a versão do mês → 200 |
| GET | `/profiles/{profile}/daily-target` | `{ month, configured, settings, result }` — Régua do Dia calculada no servidor |
| GET / PUT | `/profiles/{profile}/goals` | Metas vigentes + progresso (`monthly[]`, `week`, `today`, `week_days[7]`, `recent_weeks[4]`) / grava metas do mês |

`GET /tenant-context` passou a incluir `tenant.city` e `tenant.platforms`. `GET /profiles/{profile}/dashboard`
ganhou `costs` (total, litros, por categoria) e `results` (`received_net`, `operating_result`,
`operating_result_per_km`, `unconverted_gross_amount`).

### Custo operacional (entrada)

| Campo | Regra |
|---|---|
| `expense_date` | `YYYY-MM-DD`, não futura |
| `category` | `fuel`, `car_wash`, `toll`, `parking`, `fine`, `other` |
| `amount` | decimal > 0, até 2 casas, ≤ 100.000 |
| `fuel_liters` | opcional, só para `fuel`; > 0, até 3 casas |
| `description` | opcional, até 255 caracteres |

### Parâmetros da Régua (entrada)

`desired_income` (≥ 0), `include_personal_expenses` (bool), `personal_expenses_monthly`,
`debt_installments_monthly`, `operating_costs_monthly`, `taxes_monthly` (≥ 0, opcionais),
`reserve_percentage` (0–100), `platform_rate` (0 ≤ t < 100), `planned_workdays` (1–31), `month`.
Semântica do cálculo: [homologacao-regua-do-dia.md](homologacao-regua-do-dia.md).

## Sprint 03

| Método | Rota | Descrição |
|---|---|---|
| GET / POST | `/profiles/{p}/personal-expenses?month=` | Despesas aplicáveis ao mês (status `paid`/`pending`/`overdue`), `summary` e `catalog` de subcategorias / cria |
| PUT / DELETE | `/profiles/{p}/personal-expenses/{id}` | Substitui / exclui (lógica) |
| POST / DELETE | `/profiles/{p}/personal-expenses/{id}/payment` | Registra / desfaz o pagamento da competência (`month`, `amount`, `paid_at`) |
| GET / POST | `/profiles/{p}/debts?month=` | Dívidas com parcelas e progresso + `summary` / cria e gera as parcelas |
| GET / PUT / DELETE | `/profiles/{p}/debts/{id}` | Consulta / edita descrição e credor / exclui |
| POST / DELETE | `/profiles/{p}/debts/{id}/installments/{n}/payment` | Paga / estorna a parcela `n` |
| GET | `/profiles/{p}/rental?month=` | **Somente carro alugado (403 caso contrário).** Configuração vigente, estimativa mensal e pagamentos |
| PUT | `/profiles/{p}/rental/settings` | `weekly_amount, workdays_per_week, daily_fuel_estimate, other_monthly_costs, month` |
| POST / DELETE | `/profiles/{p}/rental/payments[/{id}]` | Pagamento semanal (`period_start`, `amount`, `workdays`, `paid_at`) |
| GET / PUT | `/profiles/{p}/vehicle` | **Somente carro próprio.** Veículo e custos (depreciação, fixos, total, /dia, /km) |
| GET / POST | `/profiles/{p}/maintenance-records` | **Somente carro próprio.** Histórico, km de referência e alertas (`soon` ≤ 1.000 km, `overdue`) |
| PUT / DELETE | `/profiles/{p}/maintenance-records/{id}` | Substitui / exclui |
| GET | `/mei?year=` | Lançamentos do ano (por tenant), limite e indicadores (`alert`: `warning` ≥ 75%, `critical` ≥ 90%) |
| PUT / DELETE | `/mei/{YYYY-MM}` | Faturamento, DAS, data de pagamento e retenção da competência |
| PUT | `/mei/limit` | `annual_limit` (informado pelo motorista; `null` remove) |
| GET | `/profiles/{p}/reports/monthly?month=` | Relatório consolidado com `kpis` e `comparison` com o mês anterior |
| GET | `/profiles/{p}/reports/monthly.csv?month=` | Exportação CSV (UTF-8 com BOM, separador `;`) |

`GET /daily-target` passou a incluir `sources` (`structured` | `estimate`) para despesas pessoais,
parcelas, custos do veículo e tributos. `GET /dashboard` ganhou `vehicle`, `personal_expenses`, `debts`
e `results.work_costs_total` / `results.final_balance`.
