# Pessoal v0.10: plano de execução

Pedido do Bruno (30/11/2026): executar os 4 pontos prioritários do módulo Pessoal, com plano avaliado em ≥ 9/10, testes unitários, testes no browser e correções.

## Regras legais usadas (e o que falta confirmar)

| Regra | Valor usado | Fonte | Estado |
|---|---|---|---|
| Retenção mensal de IRPS, categoria A | R ≤ 80 000: 14% × R − 5 125; 80 000 < R ≤ 150 000: 21% × R − 10 725; R > 150 000: 25% × R − 16 725 (R = rendimento bruto mensal sujeito) | PwC Tax Summaries (05/2026), Teamed (10/2026), INOVE (06/2026); CIRPS republicado pela Lei n.º 116/IX/2021 | 3 fontes secundárias coincidem; a fórmula é contínua nos limites (6 075 e 20 775). **Confirmar com o contabilista** |
| Mínimo de retenção | 100 CVE quando a fórmula dá um valor positivo inferior | Teamed, INOVE | Frase truncada na fonte. **Confirmar** |
| Limiar | ~36 607 CVE/mês (resulta da fórmula: 0,14 × R − 5 125 ≤ 0) | INOVE | Coerente com a fórmula |
| Subsídios de férias, de Natal e prémios | Retenção autónoma, não somada ao mês | Teamed, INOVE | O método da retenção autónoma não é indicado nas fontes. A aplicação aplica a mesma fórmula ao valor isolado. **Confirmar** |
| INPS | 8,5% trabalhador, 16% entidade | Teamed (Portaria Conjunta n.º 28/2024) | Já configurável; a aplicação não preenche |
| Prazo INPS (FOS) e IRPS retido | Dia 15 do mês seguinte; fim de semana passa para o dia útil seguinte | Teamed | **Confirmar** o tratamento de feriados (a aplicação trata o 15 de agosto como feriado) |
| Salário mínimo nacional | 17 000 CVE (setor privado, 2026) | WageIndicator, Teamed (Resolução n.º 4/2026) | Valor pedido ao utilizador, com botão "preencher valor publicado" |
| Subsídios de refeição/transporte isentos? | Não assumido: incidência marcada por tipo de abono | — | **Confirmar** limites de isenção |

Princípio do projeto mantido: **nenhuma taxa entra sem o utilizador a confirmar**. Os valores publicados aparecem num botão "Preencher com os valores publicados" que só enche o formulário; só ficam gravados quando o contabilista carrega em Guardar.

## 1. IRPS automático pela fórmula

- `FiscalParams`: novo parâmetro `irps_table` (JSON: escalões `{até, taxa, parcela a abater}` + mínimo) e tipo `money` para o salário mínimo. Validação: escalões crescentes, último sem limite, taxas entre 0 e 100%.
- Ecrã *Parâmetros fiscais*: editor da tabela (3 linhas + mínimo) e botão para preencher a fórmula publicada.
- Ficha do trabalhador: `irps_mode` = `tabela` (por omissão) ou `taxa` (taxa fixa, para casos especiais, por exemplo não residentes). O valor indicado à mão no mês continua a sobrepor-se.
- Cálculo: retenção = taxa × R − parcela, arredondada ao centavo; ≤ 0 → 0; abaixo do mínimo → mínimo.
- A tabela é copiada para o processamento na criação (como as taxas de INPS), para que alterar os parâmetros não mude processamentos já feitos. O processamento em rascunho tem o botão "Atualizar taxas" que volta a copiar as taxas e recalcula.
- Se algum trabalhador usar a tabela e ela não estiver definida, a criação recusa com uma mensagem que diz onde a preencher.

## 2. Abonos com incidência por tipo

- Tabelas novas: `payroll_items` (tipos de abono: nome, conta para INPS, conta para IRPS, retenção autónoma, ativo), `employee_items` (abonos fixos da ficha) e `payroll_line_items` (abonos do mês, com cópia do nome e das marcas no momento).
- Tipos criados na migração: Subsídio de alimentação, Subsídio de transporte, Horas extra, Prémio de produtividade (autónoma), Subsídio de férias (autónoma), Subsídio de Natal (autónoma), Outros abonos. Todos começam com INPS e IRPS marcados (o caso mais conservador) e o utilizador altera conforme o contabilista indicar.
- Bases: INPS = base − faltas + abonos com INPS; IRPS do mês = base − faltas + abonos com IRPS e sem retenção autónoma; IRPS autónomo = soma dos abonos com retenção autónoma, calculado à parte. As bases ficam guardadas na linha (`inps_base_cents`, `irps_base_cents`, `irps_separate_base_cents`) e aparecem no recibo.
- Ecrã do processamento: a coluna "Abonos" abre uma janela para acrescentar, alterar ou retirar abonos da linha. O recibo lista cada abono.
- Compatibilidade: `saveEmployee` continua a aceitar `allowance` + `allowance_taxable` (convertidos em abono fixo); a migração converte os subsídios das fichas e os abonos dos processamentos em rascunho. Processamentos já lançados não mudam.

## 3. Obrigações do dia 15

- `Payroll::obligations(ano)`: para cada processamento lançado, INPS (trabalhador + entidade) e IRPS retido, data-limite (dia 15 do mês seguinte, ajustada a fins de semana e 15 de agosto), estado: por pagar, pago ou em atraso.
- Pagamento ligado: `payroll.pay_obligation` cria D 245 / C caixa-banco (INPS) ou D 242 / C caixa-banco (IRPS), guarda o lançamento no processamento (`inps_payment_entry_id`, `irps_payment_entry_id`). Uma obrigação paga impede anular o processamento.
- Ecrã Pessoal: cartão "Obrigações do dia 15" com o que falta pagar à cabeça; no processamento, a mesma informação com os botões de pagamento.
- Folha de remunerações (FOS) em Excel por processamento: n.º INPS, nome, NIF, base de incidência, contribuição do trabalhador e da entidade. O formato oficial do ficheiro do INPS não foi confirmado; é um mapa de apoio.

## 4. Avisos

- `Payroll::warnings()`: vencimento base abaixo do salário mínimo (quando definido), NIF em falta, n.º de INPS em falta. Aparecem na lista de trabalhadores, na linha do processamento e no topo do processamento.
- Não bloqueiam (há casos legítimos, como tempo parcial), mas o diálogo de lançamento diz quantos avisos há.
- Se o salário mínimo não estiver definido, um aviso informativo leva aos Parâmetros fiscais.

## Esquema e versão

Esquema v14 (migração aditiva, sem apagar dados). Versão 0.10.0.

## Testes

- Unitários (`tests/unit/PayrollTest.php`): fórmula (50 000 → 1 875; 100 000 → 10 275; 200 000 → 33 275; limiar; mínimo; continuidade), validação da tabela, taxa fixa vs. tabela vs. manual, abonos e bases, retenção autónoma, cópia da tabela e "Atualizar taxas", obrigações (datas com fim de semana e 15/08, pagamento, lançamentos, anulação bloqueada), avisos, compatibilidade de `allowance`, migração v13 → v14. O teste de salários da v0.9 (`GapsTest`) continua a passar.
- Browser (`tests/e2e/payroll.mjs`): preencher parâmetros com os valores publicados, criar trabalhadores (um abaixo do mínimo e sem NIF), abono fixo, processamento, abono autónomo no mês, conferir IRPS no ecrã, avisos, lançar, pagar salários, pagar INPS e IRPS, estado "pago", recibo, sem erros na consola; teste de fumo completo.
- Correções: todos os defeitos encontrados nos testes são corrigidos e acrescentados aos testes.

## Avaliação do plano

| Critério | v1 | v2 (final) |
|---|---|---|
| Regras legais verificadas e com fonte | 0,7 | 0,9 (3 fontes; pontos incertos marcados) |
| Nenhuma taxa imposta (política do projeto) | 0,8 | 1 (botão de preenchimento, gravação explícita) |
| Migração sem perda de dados | 0,6 | 0,9 (aditiva, rascunhos convertidos, lançados intocados, teste) |
| Compatibilidade (API e testes antigos) | 0,6 | 1 |
| Correção contabilística | 0,8 | 0,9 (contas dos parâmetros, bloqueio de anulação) |
| Processamentos estáveis quando os parâmetros mudam | 0,5 | 0,9 (cópia + "Atualizar taxas") |
| Facilidade para utilizadores pouco técnicos | 0,8 | 0,9 (avisos não bloqueantes, obrigações à cabeça) |
| Testes unitários | 0,9 | 1 |
| Testes no browser | 0,7 | 0,9 |
| Documentação e pontos a confirmar | 0,8 | 0,9 |
| **Total** | **7,2** | **9,2** |

A v1 não tinha a cópia da tabela no processamento, a conversão dos rascunhos na migração, a compatibilidade da API antiga, o tratamento dos fins de semana e feriados no prazo, nem o teste de browser específico. A v2 acrescenta-os.
