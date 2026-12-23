# 8. Estatísticas

Módulo `Ideia\Stats` (ecrãs Painel e Estatísticas). Princípios:

- calculado **localmente** a partir dos lançamentos validados (`v_movements`), sem cloud;
- tudo comparável com o **mesmo período do ano anterior** quando existe;
- **do número ao documento**: gráficos e linhas são clicáveis e levam aos lançamentos ou ao extrato da conta;
- tudo exporta para CSV ou imprime/guarda em PDF.

O período por omissão é de janeiro até ao **último mês com movimentos** (`Stats::lastMonth`), para que um exercício a decorrer não seja comparado com um ano inteiro.

## Painel (`stats.dashboard`)

O ecrã tem dois separadores: **Resumo** (indicadores, gráficos e tabelas; abre por omissão) e **Notificações** (primeiros passos, prazos, dívidas, avenças, rascunhos e outros avisos), com o número de avisos no próprio separador. O endereço guarda o separador aberto (`#/c/<empresa>/painel?tab=notificacoes`).

KPIs com variação face ao ano anterior: volume de negócios, margem bruta, EBITDA, resultado líquido, meios financeiros líquidos, IVA apurado. Séries mensais: vendas, gastos, resultado e tesouraria (meios financeiros no fim de cada mês). Os meses depois do período ficam vazios nos gráficos.

Cada cartão indica, em letra discreta, se o valor é com ou sem IVA (`vatLabels` em `dashboard.js`):

| Cartões | Regime normal | REMPE |
|---------|---------------|-------|
| Volume de negócios, vendas do mês, mais vendidos, maiores clientes | sem IVA | sem IVA |
| Margem bruta, EBITDA, resultado líquido, vendas e gastos por mês | sem IVA | compras com IVA |
| Estrutura de gastos, imobilizado | sem IVA (o não dedutível fica no gasto ou no custo) | com IVA |
| Meios financeiros | com IVA | com IVA |
| Dívidas em aberto | com IVA | fornecedores com IVA |
| Dívidas vencidas de clientes | com IVA | sem indicação |

IVA apurado e TEU não levam indicação. O regime é o do fim do período: num ano com mudança de regime, os meses anteriores à mudança seguem as regras do regime antigo.

### Saldos de anos ainda sem abertura (`Reports::balanceYears`)

Os saldos (Balanço, meios financeiros, dívidas em aberto, contas com saldo credor, rácios e antiguidade de saldos) somam os anos anteriores seguidos até ao primeiro que tenha lançamento de abertura validado. A abertura já traz tudo o que está para trás, por isso nada conta duas vezes: o valor é o mesmo antes e depois de fechar e abrir. `carried_years` diz que anos foram somados e o ecrã explica-o. No Balanço e nos rácios, os resultados desses anos entram em Resultados transitados (56).

O balancete, os extratos de conta e a declaração de IVA continuam a mostrar só o que está lançado no exercício.

### Indicadores do painel (`stats.panel`, `BusinessStats::panel`)

O Resumo mostra as vendas do mês e as dívidas vencidas. Os cartões dos orçamentos e dos prazos médios estão escondidos para reduzir a informação no ecrã (`SHOW_QUOTES_AND_TERMS` em `assets/js/views/dashboard.js`); a API continua a devolvê-los. Os prazos médios veem-se em Estatísticas > Prazos de pagamento e os orçamentos em aberto em Vendas.

- **Vendas do mês**: contas 71 e 72 do último mês com movimentos, comparadas com o mês anterior (dezembro do ano anterior quando é janeiro) e com o mesmo mês do ano anterior. Num mês em curso conta de 1 até hoje e compara com os mesmos dias.
- **Dívidas vencidas de clientes**: faturas e notas de débito em aberto (`Sales::debtors`) já vencidas, por escalão de dias depois do vencimento (1-30, 31-60, 61-90, >90), e os 3 maiores devedores em atraso. Data de referência: hoje, ou 31/12 num exercício passado.
- **Orçamentos do ano**: emitidos, convertidos (há um documento feito a partir dele não anulado, ou uma fatura associada), caducados (validade passada) e em aberto. Taxa de conversão = convertidos / (convertidos + caducados), em número e em valor.
- **Prazos médios**: PMR e PMP de `BusinessStats::terms` (janeiro até ao mês do painel), com o mesmo período do ano anterior.

## Rácios (`stats.ratios`)

Calculados a partir do balanço à data e da DR do período (`dias = meses × 30,4`).

| Grupo | Rácio | Fórmula |
|-------|-------|---------|
| Liquidez | Liquidez geral | Ativo corrente / Passivo corrente |
| | Liquidez reduzida | (Ativo corrente − Inventários) / Passivo corrente |
| | Liquidez imediata | Meios financeiros líquidos / Passivo corrente |
| Estrutura | Autonomia financeira | Capital próprio / Ativo |
| | Solvabilidade | Capital próprio / Passivo |
| | Endividamento | Passivo / Ativo |
| Rendibilidade | ROE | Resultado líquido / Capital próprio |
| | ROA | Resultado líquido / Ativo |
| | Rendibilidade das vendas | Resultado líquido / Volume de negócios |
| Atividade | PMR | Prazo real a partir dos recibos (ver abaixo); sem documentos: Clientes / (Vendas × 1,15) × dias |
| | PMP | Prazo real a partir dos pagamentos; sem documentos: Fornecedores / ((CMVMC + FSE) × 1,15) × dias (aproximação) |

O fator 1,15 assume IVA a 15 % nos saldos de clientes e fornecedores. Cada rácio traz uma frase de leitura para o empresário.

## A partir dos documentos (`Ideia\BusinessStats`)

Separadores **Vendas e artigos**, **Compras** e **Prazos de pagamento**. Usam os documentos de venda emitidos e as compras registadas, para ver o que os lançamentos não mostram: artigos, quantidades, margens e datas reais. Período escolhido por meses (De / Até); tabelas exportam para Excel.

### Vendas e artigos (`stats.sales`)

- Documentos emitidos FT, FR, TV e ND somam; NC subtrai valor e quantidade. Orçamentos, pró-formas, guias e recibos não contam. Valores sem IVA.
- KPIs: vendas (com variação face ao mesmo período do ano anterior), n.º de documentos e valor médio, clientes, notas de crédito, margem bruta dos artigos.
- Tabelas: por família, por cliente (ligação à ficha) e por artigo (quantidade, preço médio, vendas, peso, custo médio, margem e margem %). Filtro por família (incluindo "sem família").
- **Custo e margem**: custo médio das compras registadas (FC e FP) com esse artigo até ao fim do período (`BusinessStats::itemCosts`). Em Compras, a linha liga-se ao artigo escolhendo-o na descrição. Serviços e artigos sem compras ficam sem margem; o KPI mostra a percentagem das vendas que tem custo conhecido.

### Compras (`stats.purchases`)

FC e FP menos NF, sem IVA: totais, série mensal, por fornecedor (com IVA) e por conta de gasto (agrupada a 2 dígitos, com detalhe e ligação ao extrato). Mostra também o investimento (linhas em contas 43/44). Para todos os gastos, incluindo salários e depreciações, use o separador Gastos.

### Prazos de pagamento (`stats.terms`)

Para cada valor liquidado no período (recibos de clientes, pagamentos a fornecedores): dias desde a data da fatura e atraso face ao vencimento, ponderados pelo valor. Faturas-recibo, talões e despesas pagas contam 0 dias. Mostra prazo médio, % do valor liquidado dentro do prazo, atraso médio, valor vencido em aberto (situação atual) e a lista dos clientes/fornecedores, primeiro os que mais se atrasam.

Quando há estes dados, os rácios **PMR** e **PMP** passam a usar os prazos reais (a fórmula mostrada muda); sem documentos, mantêm a aproximação pelos saldos.

### Imobilizado no painel

Com bens registados, o painel mostra o investimento do ano (bens adquiridos), as depreciações do exercício (com peso nos gastos e quantos bens estão por lançar) e o valor líquido dos bens (`BusinessStats::assets`, em `stats.dashboard.assets`).

## Estrutura de gastos (`stats.costs`)

Gastos da classe 6 agrupados por conta de 2 dígitos (61, 62, 63…), com detalhe por conta de 3 dígitos e peso percentual.

## Clientes e fornecedores

- `stats.top`: maiores clientes (vendas, débitos em 21) ou fornecedores (créditos em 22) com peso no total.
- `stats.open`: saldos em aberto por terceiro com **antiguidade** em escalões 0–30, 31–60, 61–90 e mais de 90 dias. Os pagamentos são imputados às faturas mais antigas primeiro (FIFO).

## Orçamento (`stats.budget`, `stats.budget_save`)

Orçamento mensal por conta (qualquer nível, ex. `62` para todos os FSE). Compara real e orçamentado por mês e acumulado, com desvio absoluto e percentual.

## Previsão (`stats.forecast`)

Projeção do fecho do ano para vendas, gastos e resultado:

- **sazonal**, quando há ano anterior com movimentos no mesmo período: `projeção = acumulado × (total do ano anterior / acumulado do ano anterior no mesmo período)`;
- **linear**, caso contrário: `projeção = acumulado / meses × 12`.

O método usado é mostrado ao utilizador.

## Indicadores próprios (`stats.custom`, `stats.custom_save`)

O contabilista define indicadores com uma fórmula simples, guardados em `meta.custom_indicators`:

| Elemento | Significado |
|----------|-------------|
| `C(71,72)` | Saldo **credor** líquido das contas começadas por 71 ou 72 (em ECV) |
| `D(62)` | Saldo **devedor** líquido das contas começadas por 62 |
| números | `100`, `0,5`, `1.15` |
| operadores | `+ - * /`, parênteses, menos unário |

Exemplos: `(C(72) - D(62)) / C(72) * 100` (margem de serviços, %), `D(63) / C(71,72) * 100` (peso dos salários).

O avaliador (`Stats::evaluate`) é um analisador descendente recursivo próprio: não usa `eval`, só aceita os elementos acima e recusa divisões por zero e parênteses por fechar.

## Pessoal (`stats.payroll`, `Ideia\PayrollStats`, v0.25)

Separador Estatísticas → Pessoal, calculado a partir dos **processamentos de salários lançados** (os rascunhos não contam), das fichas dos trabalhadores e das faltas e horas extra registadas:

- Indicadores: custo com pessoal (ilíquido + INPS da entidade, com a variação face ao ano anterior), efetivo médio (pessoas por mês processado), custo médio mensal por pessoa, peso nas vendas (custo ÷ contas 71 e 72), absentismo e horas extra (com os dias de férias gozados).
- Gráficos: custo mensal (ilíquido, INPS da entidade e líquido pago), pessoas processadas por mês, ausências e horas extra por mês, custo por função (campo "Função" da ficha).
- Ausências por tipo (horas, sem férias) e quadro de pessoal: trabalhadores no fim do ano, contratos sem termo / a termo / outro, entradas, saídas e rotação (saídas ÷ trabalhadores no fim do ano).
- Resumo mensal exportável para Excel: pessoas, ilíquido, INPS do trabalhador, IRPS retido, líquido, INPS da entidade, custo total, ausências e horas extra.
- Conferência com a contabilidade: compara o custo dos processamentos com o saldo da conta 63; a diferença vem de gastos lançados à mão (seguros, formação, indemnizações) ou de processamentos por lançar.

Absentismo = horas de ausência (todas as faltas e licenças exceto férias, pelo mês em que começam) ÷ horas previstas nos meses processados (horas semanais da ficha, ou 44 h, × 52 ÷ 12, na proporção dos dias de contrato). Sem processamentos lançados o separador explica onde se fazem e mostra o saldo da conta 63, se houver.

## Relatório de gestão

Página imprimível que junta KPIs, gráfico mensal, DR resumida, rácios principais, principais gastos e clientes, artigos mais vendidos (com margem) e prazos de pagamento, e uma frase com a previsão do fecho. Pensada para o contabilista entregar mensalmente ao cliente.

## Carteira (`portfolio`)

No ecrã inicial, para gabinetes com várias empresas: para cada empresa, volume de negócios e resultado do ano, último lançamento, última cópia e **alertas** (rascunhos por validar, faturas vencidas por receber, documentos por comunicar à e-Fatura, depreciações do ano por lançar, sem cópia de segurança há mais de 7 dias, cadeia de integridade quebrada, ficheiro ilegível).
