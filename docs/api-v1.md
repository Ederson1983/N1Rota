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
