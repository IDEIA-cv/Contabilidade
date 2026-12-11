# Fiscalidade e pessoal (v0.9)

Funcionalidades acrescentadas na versão 0.9 para fechar as lacunas do relatório de testes funcionais de 28/11/2026
(cenários B8, B9, B13, B14, C6, C7, C8, G1 e H7). Esquema v13.

> **Taxas e regras legais:** a aplicação **não traz taxas pré-preenchidas** de INPS, IRPS ou IRPC. São configuráveis em
> *Empresa e cópias → Parâmetros fiscais* e começam em branco; as operações que precisam delas recusam-se até serem
> definidas. Confirme sempre os valores em vigor com o contabilista certificado.

## Parâmetros fiscais (`FiscalParams`)

As **taxas** (IRPC, INPS, tabela de IRPS, salário mínimo: `FiscalParams::RULE_KEYS`) têm data de vigência desde a v0.14 (esquema v17), na tabela `fiscal_rules` (`key`, `valid_from`, `valid_to`, `value` JSON, `source`, `origin`). As **contas** continuam em `meta` com o prefixo `fp_`. Ações `fiscal.params` (leitura, com `date` opcional), `fiscal.save` (contabilista; `valid_from` opcional), `fiscal.rules`, `fiscal.rule_decide` e `fiscal.rule_delete`.

### Regras com data de vigência (v0.14)

- Cada taxa vale de `valid_from` a `valid_to` (em branco = sem fim). `0000-01-01` = desde sempre (as taxas que existiam antes da v0.14 passaram a regras desde sempre na migração v17, por isso os cálculos do passado não mudam).
- Gravar com "Em vigor a partir de": a regra que estava em vigor nesse dia passa a acabar na véspera; a nova acaba na véspera da regra seguinte, se houver. Sem data, corrige a regra em vigor hoje. Apagar uma regra devolve o período à anterior.
- O código pede a regra pela data do período: salários pelo último dia do mês processado (dezembro processado em janeiro usa a regra de dezembro); IRPC pela taxa em vigor a 31/12 do exercício.
- Pacotes publicados pela IDEIA em `resources/regras/*.json` ([formato](../resources/regras/LEIA-ME.md)): as regras sem data alimentam o botão "Preencher com os valores publicados"; as regras com data aparecem como "por confirmar" (cartão *Regras fiscais por data* e aviso no sino) e só são gravadas quando o contabilista confirma (`origin = pacote:<id>`). Ignorar fica registado em `meta.regras_decididas` e na auditoria.
- O SAF-T escolhe a versão do ficheiro pela data de início do exercício (`Saft\Exporter::VERSIONS`).

| Chave | Por omissão | Uso |
|-------|-------------|-----|
| `irpc_rate_bp` | por definir | Estimativa do IRPC |
| `inps_employee_bp`, `inps_employer_bp` | por definir | Processamento de salários (copiadas para cada processamento) |
| `irps_table` | por definir | Tabela de retenção de IRPS: escalões `{até, taxa, parcela a abater}` e mínimo (v0.10) |
| `min_wage_cents` | por definir | Salário mínimo nacional, para os avisos (v0.10) |
| `acc_withholding_suffered` | 241 | Retenções sofridas (clientes que retêm) |
| `acc_withholding_made` | 242 | Retenções feitas (a fornecedores e IRPS dos trabalhadores) |
| `acc_fx_loss` / `acc_fx_gain` | 698 / 788 | Diferenças de câmbio desfavoráveis / favoráveis |
| `acc_irpc` | 241 | Conta do imposto estimado |
| `acc_payroll_payable`, `acc_payroll_cost`, `acc_payroll_charges`, `acc_inps`, `acc_payroll_other` | 231, 632, 635, 245, 238 | Lançamento dos salários |

As contas por omissão são uma primeira proposta (SNCRF) a validar com o contabilista.

### Limites do Código das Sociedades Comerciais (v0.16)

Chaves novas com data de vigência, no pacote `cv-sociedades-2019` (em vigor desde 22/10/2019, por confirmar pelo contabilista): `audit_turnover_cents` e `audit_employees` (revisão legal de contas das Lda sem órgão de fiscalização, art. 222.º, n.º 2), `legal_reserve_min_lda_cents` e `legal_reserve_min_sa_cents` (reserva legal mínima, arts. 184.º e 254.º; usadas na fase 2). `audit_employees` é do tipo novo `count` (número inteiro). Sem regra confirmada, o aviso de revisão legal não aparece. Ver [docs/25](25-codigo-comercial-sociedades.md).

Desde a v0.19, no mesmo pacote: `legal_reserve_capital_bp` (1/5 do capital, art. 254.º, n.º 2; nas Lda pelo art. 184.º, n.º 2, com o mínimo de 200.000$ em vez de 2.500.000$), `legal_reserve_profit_bp` (1/20 do lucro), `dividend_min_bp` (metade do distribuível, arts. 183.º e 252.º), `dividend_due_days` (30 dias), `quota_min_cents` (100$, art. 185.º), `share_min_cents` (1.000$, art. 237.º), `deferral_max_lda_bp` (50%, art. 176.º), `deferral_max_sa_bp` (70%, art. 238.º) e `deferral_years_lda` (3 anos). A aplicação de resultados pede as quatro primeiras confirmadas, na versão em vigor no fim do exercício; os avisos dos sócios só usam as que estiverem confirmadas.

## Códigos de IVA (ecrã *Dados e configuração → Códigos de IVA*)

- Criar códigos novos (código até 10 letras ou algarismos, aceite no SAF-T): liquidado (conta 2433…), dedutível (2432…) ou isento.
- **% dedutível** (compras): abaixo de 100, a parte não dedutível vai para a conta de gasto da linha (IVA não dedutível, pro rata).
- **Autoliquidação** (compras de serviços ao estrangeiro): o IVA não entra no total a pagar ao fornecedor; é lançado na 2433 (crédito, com base) e deduzido na 2432 (pela % dedutível).
- Um código já usado só pode mudar de nome e de estado (ativo/inativo); os inativos deixam de aparecer nos formulários.
- **Vigência** (v0.14): `valid_from`/`valid_to`. Vendas e compras recusam um código fora das datas do documento e indicam o código a usar (as notas de crédito ficam com o IVA da fatura que corrigem). A vigência de um código usado tem de incluir as datas em que foi usado.
- **Nova taxa a partir de uma data** (`vat.change_rate`): o código atual acaba na véspera, é criado um código novo com a nova taxa (mesma conta e tipo) e os artigos passam para ele. Os documentos emitidos não mudam.
- O mapa do IVA por código mostra o liquidado (2433) e o dedutível (2432) em colunas separadas.

## Retenção na fonte

- Por linha (`withholding_bp`) em vendas e compras; o cabeçalho do formulário aplica a mesma % a todas as linhas.
- **Vendas**: a e-Fatura leva um segundo imposto na linha (`TaxTypeCode` IR) e `WithholdingTaxTotalAmount`; o recibo debita a 241 pelo valor retido (proporcional ao valor liquidado, pode ser alterado). FR/TV com retenção: caixa = total − retenção, mais 241.
- **Compras**: o pagamento credita a 242 pela retenção. FP com retenção: caixa = total − retenção, mais 242.
- O SAF-T leva `WithholdingTax` nos pagamentos com retenção.

## Moeda estrangeira

Seguindo a regra da e-Fatura, os documentos ficam **em CVE**; a moeda e o câmbio são informativos (`PayableAlternativeAmount`).
No recebimento ou pagamento pode indicar o valor efetivo em CVE: a diferença vai para 698 (perda) ou 788 (ganho). A diferença só é aceite em documentos com moeda estrangeira.

## Adiantamentos de clientes

1. **Fatura de adiantamento** (caixa *Fatura de adiantamento* no formulário): a receita vai para a 218 e o IVA é liquidado na emissão.
2. Na fatura final, **Deduzir adiantamento** acrescenta uma linha de dedução (`line_type = 'D'`, e-Fatura `LineTypeCode` D) que debita a 218 e abate a base e o IVA. Só em FT/FR/TV, do mesmo cliente e até ao valor por deduzir.
3. Uma fatura de adiantamento já deduzida não pode ser anulada.

## Devolução a cliente (DC)

Quando uma nota de crédito deixa o cliente com saldo a favor (fatura já paga), o botão **Devolver ao cliente** emite um documento interno DC (não vai à e-Fatura): débito 211, crédito caixa/banco. O valor não pode passar do saldo a favor.

## Salários (módulo *Pessoal*)

Desde a v0.10 (esquema v14). Regras legais usadas e fontes: [20-pessoal-v0.10-plano.md](20-pessoal-v0.10-plano.md).

- **Parâmetros fiscais**: o botão *Preencher com os valores publicados* enche os campos em branco (INPS 8,5% / 16%, tabela de retenção, salário mínimo 17 000) e mostra a fonte; só grava com *Guardar parâmetros*.
- **Trabalhadores**: nome, NIF, n.º INPS, função, vencimento base, **abonos fixos** (por tipo), **retenção de IRPS** (tabela ou taxa fixa), datas de admissão e saída, IBAN. Avisos (não bloqueiam): base abaixo do salário mínimo, NIF ou n.º de INPS em falta.
- **Tipos de abono** (Pessoal → Tipos de abono, perfil contabilista): conta para o INPS, conta para o IRPS, retenção autónoma. Criados por omissão: alimentação, transporte, horas extra, prémio de produtividade (autónoma), subsídio de férias (autónoma), subsídio de Natal (autónoma), outros abonos. Todos começam com INPS e IRPS marcados: altere conforme o contabilista indicar. As marcas ficam copiadas em cada abono do mês.
- **Processamento mensal** (um por mês): uma linha por trabalhador ativo, com os abonos fixos. Editáveis em rascunho: base, abonos do mês, faltas, IRPS e outros descontos.
  - Base de INPS = base − faltas + abonos com INPS. INPS = taxa × base.
  - Base de IRPS do mês = base − faltas + abonos com IRPS sem retenção autónoma; base autónoma = abonos com IRPS e retenção autónoma.
  - IRPS (tabela) = fórmula(base do mês) + fórmula(base autónoma); fórmula = taxa × R − parcela, ao centavo, ≤ 0 → 0, abaixo do mínimo → mínimo. IRPS (taxa fixa) = taxa × (base do mês + base autónoma). Um valor escrito à mão sobrepõe-se (apagar volta ao cálculo).
  - As taxas de INPS e a tabela de IRPS ficam **copiadas** no processamento; *Atualizar taxas* volta a copiá-las e recalcula (mantém o IRPS manual).
- **Lançamento** (diário SAL): D 632 ilíquido, D 635 INPS da entidade, C 245 INPS total, C 242 IRPS, C 238 outros descontos, C 231 líquido.
- **Pagamento dos salários**: D 231, C caixa/banco. Prazo: último dia útil do mês a que respeitam (art. 200.º do Código Laboral; sábado, domingo e 15 de agosto não contam). Aparece como "Salários líquidos" no cartão de pagamentos, com estado em atraso (v0.14.2).
- **Obrigações do dia 15**: INPS (trabalhador + entidade) e IRPS retido de cada processamento lançado, com data-limite no dia 15 do mês seguinte (sábado, domingo e 15 de agosto passam para o dia útil seguinte; outros feriados não são considerados) e estado *por pagar*, *em atraso* ou *pago* (com "fora do prazo" se pago depois). O pagamento cria D 245 (ou D 242) / C caixa-banco.
- Depois de pagos os salários, o INPS ou o IRPS, o processamento já não se anula.
- **Recibo de vencimento** (cada abono, modo de IRPS e bases), **mapa INPS/IRPS** e **folha de remunerações (FOS)** em Excel. A FOS é um mapa de apoio: o formato oficial do ficheiro do INPS não foi confirmado.
- **Recibos e entrega** (v0.10): email e IBAN/NIB na ficha (o IBAN é verificado pelos dígitos de controlo; o NIB de 21 algarismos é aceite sem verificação). Em cada linha de um processamento lançado, *email* abre a mesma janela do envio das vendas (sem SMTP): 1. guardar o recibo em PDF, 2. abrir o programa de email com o endereço, o assunto e a mensagem preenchidos (ou copiar a mensagem para o webmail). *Recibos (todos)* abre os recibos de todos os trabalhadores, um por página, para imprimir ou guardar num só PDF.
- **Transferências bancárias**: lista dos líquidos a pagar por trabalhador com IBAN/NIB, com total e descritivo "Salario MM/AAAA"; os que não têm IBAN ficam indicados à parte. Descarrega em CSV (separador ";", decimais com vírgula, UTF-8) ou Excel. Cada banco tem o seu formato de pagamentos em lote: confirmar com o banco da empresa se aceita este ficheiro ou se é preciso adaptá-lo.
- O estorno manual do lançamento de salários é recusado: anula-se no processamento.

### Fase A do Código Laboral (v0.15, esquema v18)

- **Admissão ou saída a meio do mês**: a linha do processamento fica com o vencimento base e os abonos fixos proporcionais aos dias de contrato no mês (dias de calendário ÷ dias do mês; arredondado ao centavo). Os tipos de abono marcados "não proporcional" (horas extra, prémio, subsídios de férias e de Natal) ficam inteiros. A linha e o recibo mostram "Admitido a DD/MM · X de Y dias". A confirmar: se deve ser pelas horas do art. 210.º.
- **Descontos por tipo** (art. 203.º): cada linha tem uma lista de descontos (penhora ou desconto judicial, indemnização à empresa, multa disciplinar, refeição/habitação/serviço pedido, adiantamento, outro autorizado pelo trabalhador). O adiantamento pede a referência do documento assinado e o "outro" pede a descrição. Aviso quando judiciais + indemnizações + multas passam 1/3 da retribuição base do mês (e se a multa sozinha passa 10 dias, art. 374.º). O lançamento tem uma linha por tipo na conta 238. Os "outros descontos" antigos passaram, na migração, a um desconto do tipo "outro".
- **Tipos de abono com mínimo legal**: isenção de horário (mínimo 20% da base, art. 158.º), subsídio nocturno (25%, art. 169.º) e subsídio de turno (valor acordado) criados na migração; qualquer tipo pode ter um mínimo em % da base. Aviso na ficha e no processamento quando o valor fica abaixo.
- **Ficha**: tipo de contrato (sem termo, a termo com data de fim, outro; aviso 30 dias antes do fim e quando passou sem saída registada) e horas semanais (vazio = 44 h). Em tempo parcial o aviso do salário mínimo usa o mínimo × horas ÷ 44 (art. 178.º).
- **Calendário** (`Calendar::upcoming`, Painel → Ver calendário): salários por pagar, INPS e IRPS por entregar, processamento do mês anterior (ou do mês corrente a partir do dia 25) por criar ou por lançar, e meses com IVA movimentado e ainda sem apuramento (sem data-limite: o prazo da declaração não está confirmado). O Painel mostra os vencidos (amarelo) e os dos próximos 10 dias (azul); a parte do Pessoal só aparece a quem tem acesso ao Pessoal. A notificação do Pessoal (sino) usa a mesma lista.
- **Assistente de configuração**: na primeira entrada no Pessoal sem taxas de INPS ou sem tabela de IRPS, abre um assistente (INPS, tabela de IRPS, salário mínimo, resumo), com "Preencher com os valores publicados" e a fonte em cada passo. Só grava no fim, com as mesmas validações dos Parâmetros fiscais. "Fazer mais tarde" não volta a abrir sozinho nessa empresa; o botão *Configurar* reabre-o. Só o administrador grava; os outros perfis veem "Peça ao administrador para configurar os parâmetros". O Painel tem o 4.º passo "Confirme os parâmetros fiscais" nos primeiros passos (não abre nenhuma janela).
- **Simulador** (Pessoal → Simulador de custo): a partir do vencimento base ou do líquido pretendido (procura o menor vencimento base com esse líquido, a menos de 1 centavo), com abonos, IRPS pela tabela ou taxa fixa, e os subsídios de férias e de Natal opcionais no custo anual. Usa o mesmo cálculo do processamento com os parâmetros de hoje e não grava nada. Imprimir e exportar para Excel.

## Estimativa de IRPC (*Exercícios e fecho*)

Resultado antes de impostos + acréscimos − deduções (indicados pelo contabilista) = matéria coletável × taxa. Mostra as retenções e pagamentos por conta (saldo devedor da conta de imposto) e o valor a pagar ou a recuperar.
O lançamento (DIV, 31/12) é D 812 / C conta de imposto, uma vez por exercício; para refazer, estorna-se.
**Não calcula** derrama, tributações autónomas, benefícios fiscais nem reporte de prejuízos.

## Pressupostos por confirmar com contabilista

- IVA exigível na emissão da fatura de adiantamento.
- Incidência de INPS/IRPS de cada tipo de abono e limites de isenção (subsídios de refeição e transporte).
- Fórmula de retenção do IRPS, mínimo de 100 CVE e método da retenção autónoma (a aplicação usa a mesma fórmula sobre o valor isolado).
- Prazo do dia 15 e feriados; formato oficial da FOS.
- Formato do ficheiro de pagamentos em lote do banco da empresa (BCA, CECV, BAI, Ecobank…).
- Contas de diferenças de câmbio 698/788 e de imposto 241.
- Simplificações da estimativa de IRPC acima.
