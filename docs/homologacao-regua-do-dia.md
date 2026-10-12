# Homologação da Régua do Dia — política `regua-v1`

> **Status: HOMOLOGADA** pelas decisões REG-D1 (hoje conta como dia restante), REG-D2 (estimativas
> temporárias identificadas, substituídas por dados estruturados sem soma) e REG-D3 (taxa média como
> estimativa) — Sprint 03.
> Testes: `backend/tests/Unit/Finance/DailyTargetCalculatorTest.php` (fórmula pura) e
> `backend/tests/Feature/Finance/DailyTargetApiTest.php` (dados persistidos no PostgreSQL).
> Código: `App\Domain\Finance\DailyTarget\DailyTargetCalculator`, conversão em `App\Domain\Finance\PlatformFee`.

## 1. Semântica adotada

| Conceito | Definição em regua-v1 |
|---|---|
| Base de cálculo | **Recebido líquido** — o que cai na conta do motorista |
| Necessidade mensal N | renda desejada + despesas pessoais (se incluídas) + parcelas + custos do veículo previstos + tributos + reserva |
| Reserva | renda desejada × reserva% (premissa preservada do Rota Livre) |
| Faturamento bruto equivalente B | N / (1 − taxa) — **informativo**, nunca comparado com valores líquidos |
| Ganho lançado como líquido | entra como está (valor + gorjeta) |
| Ganho lançado como bruto | valor × (1 − taxa) + gorjeta (gorjeta não sofre taxa) |
| Meta diária base Md | N / D (D = dias planejados no mês) |
| Dias restantes Dr | min(D − dias com ganho até ontem, dias corridos restantes do mês contando hoje) |
| Meta de hoje Ma | max(0, N − recebido até ontem) / Dr |
| Status do dia | ≥ 100% "Meta de hoje atingida"; ≥ 70% "No caminho certo"; < 70% "Precisa acelerar" (limiares do Rota Livre) |
| Estados especiais | necessidade coberta; sem dias restantes (Dr = 0); mês encerrado |
| Arredondamento | intermediários com 10 casas (bcmath); saída meio-para-cima em centavos |
| Parâmetros | versionados por competência (`finance.financial_settings.effective_from`), separados por perfil |

## 2. Comparação com o Rota Livre (cenários da auditoria §6)

Entradas de C1: renda 3.000; 22 dias; reserva 10%; taxa 22%; DAS 75,90; despesas recorrentes 1.500;
parcela 500; custos do veículo 1.450; ganhos líquidos 01/10 = 260,00 e 02/10 = 350,00; hoje = 02/10.

| Cenário | Indicador | Rota Livre | regua-v1 | Divergência e justificativa |
|---|---|---:|---:|---|
| C1 | Total necessário | 6.825,90 | **6.825,90** | Igual |
| C1 | Bruto necessário | 8.751,15 | **8.751,15** | Igual; agora rotulado como *faturamento bruto equivalente* |
| C1 | Meta diária base | 397,78 (bruta) | **310,27** líquida · 397,78 bruta | O legado chamava de "meta diária" um valor bruto e o comparava com ganhos líquidos |
| C1 | Meta ajustada | (8.751,15 − 610) / 20 = **407,06** | (6.825,90 − 260) / 21 = **312,66** | (a) Não reaplica a taxa sobre ganhos já líquidos (L01, doc. mestre §10.2); (b) hoje conta como dia restante e o recebido de hoje não reduz a meta do próprio dia |
| C1 | Progresso de hoje | 88% "No caminho certo" | **111% "Meta de hoje atingida"** | Consequência de (a) e (b) |
| C2 | Total / bruto (alugado) | 8.472,90 / 10.862,69 | **8.472,90 / 10.862,69** | Igual (custo do aluguel informado como previsão mensal) |
| C2 | Meta diária | 493,76 (bruta) | **385,13** líquida · 493,76 bruta | Mesma causa de C1 |
| C3 | 2 dias planejados, 1 trabalhado | metaAjust 8.141,15 | **6.565,90** | Taxa não reaplicada |
| C3 | Dias planejados esgotados | divide por 1 (piso) | **estado "sem dias restantes"** | Doc. mestre §10.2: "Se Dr = 0, retornar estado específico" |
| C3 | Fim do mês próximo | ignorava o calendário | **Dr limitado aos dias do calendário** | Não é possível trabalhar 22 dias se restam 3 |
| C4 | Parâmetros em zero | trocados por 3000/22/10/22/75,90 | **zero respeitado** | Motorista sem MEI ou sem reserva (L03) |
| C5 | Taxa 100% | "R$ ∞" | **rejeitada (422)** | Taxa válida: 0 ≤ t < 100 (L05) |
| C6 | Data às 22:30 de 11/10 (BRT) | 12/10 (UTC) | **11/10** | Fuso operacional do motorista (L02) |
| — | Perfil novo (alugado) | herdava a Régua do próprio | **sem parâmetros** | Isolamento owner/renter (L14) |

## 3. Pontos que dependem de decisão para homologar

1. **Hoje conta como dia restante (b).** No legado, um ganho registrado hoje já "consumia" o dia, e a meta
   ajustada passava a valer para os dias seguintes. Em regua-v1 a meta de hoje é fixada pelo recebido até
   ontem, e o recebido de hoje é o progresso contra ela. É a leitura direta de "quanto preciso fazer hoje",
   mas é uma mudança perceptível de comportamento.
2. **Custos do veículo, despesas pessoais e parcelas são estimativas mensais digitadas** nesta fase. Com
   M06/M07/M08/M10 (F2–F3), passarão a vir dos módulos, com regras de não duplicidade (L08, L09).
3. **Conversão de ganhos brutos usa a taxa média informada**, não a taxa efetiva de cada corrida.

Até a homologação, a interface exibe "Política de cálculo regua-v1 · em homologação".
