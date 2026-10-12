# Design System N1Rota

Base: identidade do Rota Livre (doc. mestre §14, D11), modernizada para web responsiva mobile-first.
Tokens em `frontend/src/styles/tokens.css`; componentes em `frontend/src/components/ui`.

## Paleta (inalterada)

| Token | Hex | Uso |
|---|---|---|
| `--bg` | `#0F1117` | fundo |
| `--bg2` | `#161B27` | sidebar, cards, barras |
| `--bg3` | `#1D2436` | inputs, itens de lista |
| `--bg4` | `#242B3D` | trilhos de progresso |
| `--amber` | `#F5A623` | acento, CTA, item ativo |
| `--green` / `--red` / `--blue` | `#22C55E` / `#EF4444` / `#3B82F6` | positivo / negativo / informativo |
| `--text` / `--text2` / `--text3` | `#E8EAF0` / `#8B90A0` / `#555C70` | hierarquia de texto |
| `--border` | `#2A3347` | bordas (valor aprovado no doc. mestre) |

Derivados: transparências 6–12% das cores semânticas (padrão dos alertas e badges originais) e variantes de
texto claras (`--amber-text`, `--blue-text`, `--red-text`) para contraste AA sobre fundos translúcidos.

## Regras

- `--text3` (`#555C70`) tem contraste ~2,6:1 sobre `--bg2`: usar **apenas** em placeholders e itens
  desabilitados. Rótulos usam `--text2` (≥ 5:1).
- Status nunca só por cor: ícone e texto acompanham (alertas, badges "Bruto", "Em breve", "Ativo").
- Alvos de toque ≥ 44 px; campos com fonte de 16 px (evita zoom do iOS); foco visível âmbar.
- Sem gradientes, neon ou sombras decorativas; sombra apenas em camadas flutuantes (painel, toast).

## Layout

- **Celular (< 1024 px):** barra superior (marca + perfil), conteúdo em coluna única, navegação inferior
  com *Início, Ganhos, Registrar (ação principal âmbar) e Mais* (gaveta com todos os módulos).
- **Desktop:** sidebar fixa de 264 px com as seções originais (Financeiro, Custos, Veículo, Fiscal, Conta).
- Módulos ainda não entregues aparecem desabilitados com "Em breve" — nunca simulados.
- Tabelas largas do original foram substituídas por cartões empilhados.

## Componentes

`Button` (primary/ghost/subtle/danger/success), `Card`, `TextField`/`SelectField`, `ChoiceCards`
(radio em cartões), `Alert`, `Kpi`, `MonthNavigator`, `LoadingState`/`EmptyState`/`ErrorState`,
`ConfirmDialog` (`<dialog>` nativo), `Toast`, `Brand`, `Icon` (traços Feather do original).

## Marca

"N1**Rota**" segue o padrão "Rota **Livre**": segunda parte em âmbar e ícone em quadro âmbar arredondado
(ícone de rota no lugar do emoji 🚗). Logotipo vetorial definitivo e tipografia final: pendência P12.
