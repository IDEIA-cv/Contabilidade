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

### Fase B1 do Código Laboral (v0.20, esquema v20): feriados, faltas e horas extra

- **Feriados** (`src/Holidays.php`, Calendário → Feriados e dias de trabalho): tabela `holidays` com histórico. Nada se apaga: retirar marca `removed_at` com o motivo; alterar a data ou o nome cria um registo novo que aponta para o antigo (`replaces_id`). As consultas aceitam uma data de referência e respondem como o calendário estava nesse momento. A lista sugerida (`resources/feriados/cv.json`: 9 fixos, Sexta-feira Santa e Quarta-feira de Cinzas calculadas pela Páscoa) só é gravada quando o utilizador carrega em "Preencher" (no ecrã ou no passo 5 do assistente). O Código não fixa os feriados (art. 208.º, n.º 2): a lista é **a confirmar** no diploma, e a Quarta-feira de Cinzas pode ser só tolerância de ponto.
- **Dois calendários**. O oficial (feriados) dá os prazos legais: `Payroll::dueDate` e `salaryDueDate` saltam os feriados gravados nesse ano; num ano sem feriados gravados mantém-se a regra antiga (só o 15 de agosto), para não mudar prazos sem confirmação. O da empresa (`work_calendar`, por versões com data de início; `holiday_work`, feriados em que a empresa não fecha) conta os dias de trabalho nas faltas. Trabalhar num feriado não lhe tira o acréscimo de feriado.
- **Prazos guardados**: ao lançar, o processamento guarda `salary_due_date`, `inps_due_date` e `irps_due_date`. Um feriado alterado depois não muda os prazos de um mês lançado (anular o lançamento limpa-os).
- **Parâmetros** (pacote `cv-codigo-laboral`, sem data): horas semanais 44 (art. 149.º), horas extra em dia de trabalho 35% (art. 207.º, DL 1/2016), descanso ou feriado 100% (art. 208.º), nocturno 25% (arts. 169.º e 174.º). Copiados para cada processamento (`payroll_runs.labour`) e atualizados com "Atualizar taxas".
- **Valor-hora** (art. 210.º) = (base do contrato + abonos fixos marcados "conta para o valor-hora") × 12 ÷ (52 × horas semanais). Horas da ficha (tempo parcial) ou do parâmetro, senão 44. Horas extra, prémios, subsídios de férias e de Natal e o complemento de baixa não contam (`payroll_items.hourly = 0`). Um dia de falta = horas semanais ÷ dias de trabalho da semana da empresa (44 ÷ 5 = 8 h 48 min).
- **Faltas** (`src/Attendance.php`, Pessoal → Faltas e horas extra): tipos do art. 186.º e das licenças parentais (Lei 32/X/2023), com artigo e limite (casamento 6, falecimento 8 ou 3, assistência à família 5 por ano, maternidade 90 dias, paternidade 10 dias úteis). Cada registo guarda os dias de trabalho contados e as datas que não contaram. Uma ausência que passa de um mês para o outro fica em dois registos. Descontam: injustificadas (art. 190.º), assistência à família e autorizadas sem retribuição (art. 189.º), baixa e maternidade (pagas pelo INPS). Não descontam: as restantes justificadas, a dispensa de amamentação (só por horas, até 2 h por dia) e a licença de paternidade (quem paga **a confirmar**). Se as faltas que descontam cobrem todos os dias de trabalho do mês, desconta a base toda (e não horas × valor-hora).
- **Doença** (art. 211.º): com atestado ou declaração, a empresa paga os 3 primeiros dias de trabalho de cada baixa, até 15 por ano; registos seguidos contam como a mesma baixa. Com o subsídio do INPS indicado, o complemento = (valor dos dias descontados − INPS do trabalhador) − subsídio, nos primeiros 90 dias, entra como abono "Complemento de baixa" (tipo `CBAI`, incidência **a confirmar**). Na maternidade, o mesmo complemento em toda a licença (art. 212.º). É uma estimativa: sem o subsídio, a linha avisa.
- **Horas extra**: data, horas e nocturno; o tipo de dia (útil, descanso, feriado) vem do calendário e fica guardado. Valor = minutos × valor-hora ÷ 60 × (1 + acréscimo); descanso e feriado usam o maior dos dois acréscimos (não se somam); o nocturno soma-se (art. 209.º). Entram como abonos do tipo "Horas extra" com as horas, o valor-hora e o acréscimo (no recibo: "3h00 × 461,54 + 100%"). Sem acréscimos definidos, não entram e a linha avisa.
- **Processamento**: os registos entram sozinhos no mês em rascunho (ao criar, ao gravar ou apagar um registo, e no botão "Atualizar faltas e horas"). O campo "Faltas" da linha passa a ser só o valor indicado à mão (`absence_manual_cents`); as registadas somam-se. Um registo de um mês já lançado entra no processamento seguinte como "Acerto de MM/AAAA"; o lançado não muda e o registo ligado a um lançado não se altera nem se apaga. Os abonos gerados (horas extra, complemento) não aparecem no editor de abonos do mês.
- **Feriado alterado**: gravar, retirar, marcar "a empresa trabalha" ou mudar os dias da semana devolve os registos em aberto cuja contagem mudaria. O utilizador escolhe "Recalcular estes registos" ou mantê-los como foram contados.
- **Avisos** (não bloqueiam): horas extra acima de 2 h num dia ou 160 h no ano (art. 161.º); ausência acima do limite do tipo; baixa sem atestado; amamentação acima de 2 h; faltas injustificadas a chegar a 10 seguidas ou 20 em 12 meses (pode ser justa causa: confirmar com o jurista); acréscimo abaixo do mínimo legal; faltas que passam a base do mês.
- **Recibo**: uma linha por falta que desconta (tipo, datas, dias ou horas, acerto), horas extra com o cálculo e o valor-hora usado.
- **Fora desta fase**: troca de faltas por férias (feita na fase B2), arredondamento de ausências curtas (art. 185.º), trabalhador sem INPS na baixa (100% e 2/3), horário por trabalhador (fase D).

### Fase B2 do Código Laboral (v0.22, esquema v21): férias, 13.º mês e importação

- **Direito** (`src/Leave.php`, arts. 52.º e 53.º): 22 dias úteis por ano (parâmetro `leave_days`, pacote `cv-codigo-laboral`), vencidos a 1 de janeiro. No ano de admissão, 7 dias se admitido no 1.º semestre, vencidos após 6 meses de serviço; admitido no 2.º semestre não tem férias nesse ano e as do ano seguinte vencem após 6 meses. Contrato a termo de menos de 1 ano: proporcionais à duração, vencidas a meio do prazo.
- **Saldo** (calculado, nunca gravado) = transitado + direito vencido + acertos − gozado − marcado − faltas trocadas − dias em dinheiro. Gozado e marcado são ausências do tipo "Férias" (dias de trabalho da empresa, sem desconto), antes e depois de hoje. O transitado é o saldo do fim do ano anterior, a partir do primeiro ano em que a empresa marcou férias ou fez acertos; o que vem de antes entra com o acerto "Saldo inicial". Outros acertos (`leave_adjustments`): dias já gozados antes do programa, dias pagos em dinheiro (art. 54.º) e outro acerto com nota.
- **Trocar por férias** (art. 191.º): numa falta de dias completos que desconta e não está lançada, "Trocar por férias" marca `employee_absences.leave_swap`: deixa de descontar no processamento em rascunho e tira os dias ao saldo. Recusa acima de 1/3 das férias do ano. Corrigir o registo mantém a troca.
- **Doença nas férias** (art. 61.º): uma baixa de mais de 5 dias de trabalho com atestado (registos seguidos contam juntos) devolve os dias de férias que coincidem.
- **Avisos**: férias acima do saldo; mais de 44 dias acumulados (`leave_max_days`, art. 56.º); dias do ano anterior por marcar; trocas acima de 1/3; dinheiro acima de metade.
- **Saída** (art. 62.º): no processamento em rascunho do mês da saída, "Propor férias da saída" põe no abono "Férias pagas na cessação" (`FERC`, incidência **a confirmar**) as férias vencidas e não gozadas e as proporcionais do ano (direito × meses ÷ 12) ao valor de um dia de trabalho (valor-hora × horas do dia, art. 55.º). Regra de cálculo **a confirmar** com o contabilista.
- **13.º mês** (art. 206.º, n.os 5 a 7), só para quem o paga: "Propor 13.º mês" no processamento em rascunho põe no abono "Subsídio de Natal" a percentagem do vencimento base pela assiduidade dos 12 meses até ao fim desse mês (até 3 faltas 100%, 4 a 6 75%, 7 a 10 50%, mais de 10 nada). Injustificadas contam a dobrar; ausências de parte do dia somam-se em dias; não contam casamento, falecimento, férias, faltas trocadas por férias e as licenças parentais (estas **a confirmar**). O valor fica editável.
- **Ecrã Pessoal → Férias e 13.º mês**: saldo de cada trabalhador (ativos e os que saíram no ano), mapa das férias do ano, 13.º mês proposto, acertos; Excel de cada quadro e impressão.
- **Importar** (`src/PayrollImport.php`, Pessoal → Importar, só administrador): .xlsx (ZipArchive e SimpleXML, primeira folha, números e datas de série do Excel) ou .csv. Colunas reconhecidas pelo nome (modelo descarregável ou nomes habituais: "Funcionário", "Contribuinte", "Salário"…) ou escolhidas à mão; a escolha fica guardada (`meta payroll_import_map`). Pré-visualização com as validações da ficha (transação desfeita); gravar é tudo ou nada. Um trabalhador existente (mesmo NIF ou, sem NIF, mesmo nome) só muda nos campos com valor. Os saldos do ano escolhido entram como acertos com a nota "Importação de DD/MM/AAAA" e uma nova importação substitui-os. O modelo é uma só folha (trabalhadores e saldos juntos), mais simples do que as duas folhas previstas no plano.
- **Fora desta fase**: subsídio de férias (não obrigatório: continua a ser um abono à escolha), férias por trabalhador com horário próprio (fase D), mapa anual e fecho do mês (fase C).

### Fase C (v0.23, esquema v22): mapa anual e fecho do mês

- **Mapa anual** (`src/PayrollAnnual.php`, Pessoal → Mapa anual): só processamentos lançados do ano. Por trabalhador e mês: vencimento base, abonos, faltas, ilíquido, base e INPS do trabalhador e da entidade, base e IRPS retido, outros descontos e líquido; totais por trabalhador, por mês e do ano. Os meses em rascunho aparecem num aviso e não entram.
- **Conferência**: o INPS (trabalhador + entidade), o IRPS e o líquido do mapa comparam-se com o movimento líquido das contas de INPS (245), de retenções (242) e de remunerações a pagar (231) nos lançamentos do Pessoal no diário SAL do ano (os dos processamentos e os seus estornos). Diferença ≠ 0 quer dizer que um lançamento do Pessoal foi mexido à mão. Os lançamentos feitos à mão no diário SAL nessas contas (por exemplo, salários lançados antes de usar o Pessoal) aparecem numa coluna à parte, como aviso.
- **Saídas**: Excel com as folhas "Resumo", "Por mês" e uma por trabalhador (`downloadXlsxBook` em `assets/js/xlsx.js`); declaração de rendimentos e retenções de cada trabalhador (`payroll.declaration`) para imprimir, guardar em PDF ou enviar por email pela mesma janela dos recibos. O modelo oficial da declaração anual da entidade empregadora **não está confirmado**: é um mapa de apoio, como a FOS.
- **Histórico** (v0.37, esquema v27, `src/PayrollHistory.php`, Pessoal → Importar → Recibos de meses já lançados, só administrador): .xlsx ou .csv com uma linha por trabalhador e mês e uma coluna por tipo de abono (modelo descarregável). Guarda os valores do recibo, sem recalcular; só confere o líquido (1 escudo de tolerância). O mês fica com `payroll_runs.historic = 1`, sem lançamento próprio: entra no mapa anual, nas declarações e nas estatísticas, e não gera obrigações, DPR por entregar nem pagamentos. No Fecho do mês, os salários e o INPS e IRPS desses meses pedem confirmação à mão (v0.37.1). Um mês sem salários na contabilidade é recusado, para o gasto não ficar por lançar. Uma diferença entre os recibos e a contabilidade é mostrada e não impede. Importar outra vez substitui o histórico do mês; apagar não mexe na contabilidade.
- **Salários já lançados** (v0.36, `Payroll::otherCosts`): o processamento avisa quando há gastos com remunerações (631, 632 ou a conta dos Parâmetros fiscais) com data desse mês que não vieram do Pessoal, por exemplo importados por CSV. Os lançamentos anulados e os do próprio Pessoal não contam. É só um aviso: pode haver um acerto legítimo no mesmo mês.
- **Fecho do mês** (`src/MonthClose.php`, Dados e configuração → Fecho do mês): lista de verificação de cada mês. Marcam-se sozinhos: vendas (nenhum documento do mês em rascunho), avenças (nada por faturar até ao fim do mês), bancos (em cada conta com extratos, extrato até ao fim do mês, com 4 dias de folga, e nada por conciliar até essa data), salários (processamento lançado e pago), INPS e IRPS do mês anterior entregues e IVA (o mês está num período apurado; no REMPE não se aplica). Só à mão: compras do e-Fatura importadas, bancos sem extratos e os itens da empresa (`meta month_close_custom`, até 20). As marcações à mão ficam na tabela `month_close` (com nota, quem e quando) e na auditoria. Os itens do Pessoal só aparecem a quem tem acesso aos salários. Não bloqueia lançamentos: o bloqueio mensal continua fora deste plano.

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
