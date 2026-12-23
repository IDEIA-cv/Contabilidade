# 6. API (`api.php`)

API JSON local, usada pela interface. Pode também ser usada por scripts na mesma máquina.

## Convenções

- URL: `api.php?action=<ação>&c=<empresa>&…`
- Ações de leitura aceitam **GET**; as restantes exigem **POST** com o cabeçalho `X-Requested-With: IDEIA`.
- Corpo do POST: JSON (`Content-Type: application/json`) ou `multipart/form-data` (envio de ficheiros, campo `file`; os campos `map` e `options` podem vir como texto JSON).
- Resposta: `{"ok": true, "data": …}` ou `{"ok": false, "error": "mensagem"}` com HTTP 400 (erro de utilizador) ou 500 (erro interno, registado com `error_log`). Desde a v0.11.2, parâmetros com o tipo errado (ex.: uma lista `x[]=` no endereço, ou uma lista onde se espera uma data) respondem 400 "Pedido com dados inválidos." em vez de erro interno, e `from` e `to` fora de 1–12 passam ao valor por omissão; `from` maior do que `to` é recusado.
- Ações de descarga devolvem o ficheiro diretamente (`Content-Disposition: attachment`, ou `inline` para páginas HTML de impressão, servidas com uma Content-Security-Policy restrita).
- Com utilizadores ativos, as ações exigem sessão iniciada e o perfil adequado (ver [Permissões](#permissões)).
- Parâmetros comuns: `c` (id da empresa), `year` (exercício), `from` e `to` (meses 1–12).
- Só responde a pedidos locais, salvo `allow_remote = true` em `config.php`. No modo servidor (v0.12, [docs/21](21-servidor.md)) aceita pedidos de fora mas só em HTTPS (HTTP responde 403), exige sempre sessão (sem utilizadores, só `ping`, `auth.status`, `auth.login` e `auth.setup` com o código de instalação) e os erros internos respondem só "Erro interno" com uma referência que fica no registo do servidor.
- Conflito de edição (v0.12): `sales.get`, `purchases.get`, `entries.get` e `recurring.get` devolvem `rev`; os respetivos `*.save` aceitam `rev` e recusam a gravação se o registo mudou entretanto ("Este documento foi alterado por X às HH:MM…"). Sem `rev`, gravam como antes. A resposta do `*.save` traz o novo `rev`.

Exemplo:

```bash
curl 'http://localhost/contabilidade/api.php?action=reports.trial&c=empresa-demonstracao-lda&year=2025&from=1&to=10'
curl -X POST -H 'X-Requested-With: IDEIA' -H 'Content-Type: application/json' \
     -d '{"c":"empresa-demonstracao-lda","id":42}' 'http://localhost/contabilidade/api.php?action=entries.validate'
```

## Ações globais (sem empresa)

| Ação | Método | Parâmetros | Devolve |
|------|--------|-----------|---------|
| `ping` | GET | — | versão da aplicação e modo (`local`/`servidor`); PHP, SQLite e pasta de dados só no modo local e no próprio computador |
| `companies.list` | GET | — | lista de empresas (id, nome, NIF, exercícios, tamanho, data de alteração) |
| `companies.create` | POST | `name`, `nif`, `year`, `address`, `city`, `regime` | empresa criada |
| `companies.restore` | POST | ficheiro `.ideia`; `password` se for uma cópia encriptada | empresa restaurada (sempre com id novo) |
| `portfolio` | GET | — | carteira: KPIs e alertas de todas as empresas |

## Empresa, plano e terceiros

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `company.info` | GET | — (faz a cópia automática diária, se devida; devolve nome, NIF, morada, regime, ficheiro, exercícios, diários, códigos de IVA, nº de rascunhos) |
| `company.update` | POST | `name`, `nif`, `address`, `city`, `cash_account_default?`, `bank_account_default?` (contas de caixa/banco por omissão, classe 1 de movimento); v0.16: `legal_form?`, `capital?`, `capital_paid?`, `registry_no?`, `registry_office?`, `establishment?`, `liquidation?`, `supervision?`. Tudo numa transação; devolve `{ok, warnings, missing}` (avisos da firma e menções em falta). `company.info` traz `legal`, `legal_forms`, `identity`, `legal_missing`, `firma_warnings`, `annual_accounts` |
| `regime.change` | POST (admin) | v0.17: `regime` (`contabilidade_organizada` ou `rempe`), `from` (data), `category?` (`micro` ou `pequena`): muda de regime a partir da data; recusa documentos emitidos em conflito. `company.info` traz `regime` (hoje) e `regime_info` (histórico) |
| `regime.undo` | POST (admin) | v0.17: desfaz a última mudança de regime |
| `teu.year` | GET | v0.18: `year`: os 4 trimestres do TEU (vendas, notas de crédito, volume de negócios, parte por cartão, reduções, taxa, valor, prazo, estado, lançamento e pagamento), dados do REMPE e declaração anual da micro isenta |
| `teu.ficha` | POST (admin) | v0.18: `certificate`, `certificate_date`, `constitution`, `start_reduction`, `pos_from`: grava os dados do REMPE; devolve `{ficha, warnings}` |
| `teu.post` | POST (admin) | v0.18: `year`, `quarter`: lança o TEU (ou corrige: estorna o lançamento por pagar e lança o valor novo) |
| `teu.pay` | POST | v0.18: `year`, `quarter`, `date?`, `payment_method?`, `cash_account?`: regista o pagamento |
| `teu.declare` | POST (admin) | v0.18: `year`, `date` (vazio retira): entrega da declaração anual da micro isenta |
| `accounts.list` | GET | — (com saldo, nível e indicação de movimento) |
| `accounts.save` | POST | `code`, `name`, `active` |
| `thirdparties.list` | GET | `q` (pesquisa) |
| `thirdparties.save` | POST | `id?`, `nif`, `name`, `kind` (C/F/A/O), `address`, `city`, `country`, `email`, `phone`, `account` |

## Exercícios

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `years.create` | POST | `year` |
| `years.lock` | POST | `year`, `until` (data; vazio desbloqueia) |
| `years.close` | POST | `year` |
| `years.open_next` | POST | `year` (o que fecha); devolve `{year, entry}` |
| `partners.list` | GET | `year?`: sócios, avisos legais, capital pela contabilidade (`subscribed`, `unpaid`, `paid` e os dos dados legais), aplicações de resultados e dividendos por pagar (v0.19) |
| `partners.save` / `partners.delete` | POST (admin) | `id?`, `name`, `nif?`, `shares?`, `nominal`, `paid?`, `since?`, `until?`, `notes?` / `id`: grava o sócio (e o terceiro parte relacionada) e devolve os avisos |
| `partners.related` | GET | `year`: movimentos com terceiros marcados como sócio / parte relacionada; `missing_document` na unipessoal |
| `capital.operation` | POST (admin) | `kind` (`subscricao`, `realizacao`, `incorporacao`), `date`, `amount`, `cash_account?`, `from_account?`, `partner_id?`, `document?`: lança e atualiza o capital dos dados legais |
| `capital.sync` | POST (admin) | `year`: o capital social e realizado dos dados legais passam a ser os da contabilidade |
| `profits.preview` | GET | `year` (fechado, com o seguinte aberto): lucro, prejuízos cobertos, reserva legal mínima, distribuível, limites dos arts. 40.º e 254.º, dividendo mínimo e proposta |
| `profits.post` / `profits.undo` | POST (admin) | `year`, `date`, `minutes`, `legal_reserve`, `other_reserves`, `dividends`, `below_min_reason?` / `year`, `date?`: regista a aplicação (lançamento 56 → 551/552/264) ou anula-a por estorno |
| `contas.get` | GET | `year`: textos do Anexo e do relatório de gestão (com títulos e textos por omissão), estado (`closed`, `society`, `missing`), gerência, cargos e trabalhadores (v0.21) |
| `contas.save` | POST (admin) | `year`, `texts` (objeto chave → texto, até 8000 caracteres; `absent` = {nome: razão}) |
| `company.managers` | POST (admin) | `managers`: lista de {`name`, `role`, `since`, `until?`, `employee_id?`} |
| `contas.print` | GET | `year`: pacote de contas em HTML para imprimir (`contas-ANO.html`) |
| `contas.minutes` | GET | `year`: modelo de ata em HTML (`ata-contas-ANO.html`); só sociedades |
| `years.accounts` | POST (admin) | `year`, `approved?`, `minutes?`, `deposited?` (datas vazias limpam): regista a aprovação e o depósito das contas anuais (v0.16); tira o prazo do Calendário |

## Lançamentos

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `entries.list` | GET | `year`, `journal`, `status`, `account`, `from`, `to` (datas), `q`, `limit`, `offset` |
| `entries.get` | GET | `id` (com linhas e anexos) |
| `entries.save` | POST | `id?`, `date`, `journal`, `description`, `document`, `lines[]`, `validate` (bool) |
| `entries.validate` | POST | `id` |
| `entries.delete` | POST | `id` (só rascunhos) |
| `entries.reverse` | POST | `id`, `date?` — recusado em lançamentos gerados por documentos/operações (`entries.get` devolve `origin_doc`) |
| `attachments.list` | GET | `entry_id` |
| `attachments.upload` | POST | ficheiro (`file`), `entry_id` |
| `attachments.download` | GET | `id`, `inline=1` (abre PDF/imagem no browser) |
| `attachments.delete` | POST | `id` (só em rascunhos) |

Cada linha: `account`, `debit` ou `credit` (texto, ex. `"1.234,56"`) **ou** `debit_cents`/`credit_cents`, `third_party` (id), `description`, `vat_code`, `vat_base` ou `vat_base_cents`.

## Reconciliação bancária

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `bank.accounts` | GET | — contas de depósitos com nº de movimentos e pendentes |
| `bank.template` | GET | — modelo CSV de extrato |
| `bank.preview` / `bank.import` | POST | ficheiro, `account`, `opening?` (saldo inicial); a importação concilia automaticamente |
| `bank.statements` | GET | `account` |
| `bank.delete_statement` | POST | `id` |
| `bank.pending` | GET | `account` — pendentes dos dois lados e resumo |
| `bank.set_start` | POST | `account`, `date` (vazio repõe o valor por omissão) |
| `bank.match` | POST | `account`, `bank_ids[]`, `ledger_ids[]` (totais iguais) |
| `bank.unmatch` | POST | `match_id` |
| `bank.matches` | GET | `account` — últimas 100 conciliações |
| `bank.auto` | POST | `account` |
| `bank.create_entry` | POST | `bank_line_id`, `counterpart`, `description?`, `third_party?` |
| `bank.report` | GET | `account`, `date?` (por omissão, a data do último movimento do extrato) |

## Vendas

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `sales.meta` | GET | — tipos de documento, conversões possíveis, meios de pagamento, motivos de isenção (código => menção), unidades comuns, motivos das notas, limite do talão, `efatura` (ativa) |
| `items.list` | GET | `q?`, `kind?` (P/S), `family?` (id ou `none`), `active?` (1, 0, all) |
| `items.save` | POST | `id?`, `code?` (automático), `name`, `kind`, `unit`, `price` ou `price_cents`, `vat_code`, `exemption?`, `account?`, `barcode?`, `family_id?`, `active?` |
| `items.delete` | POST | `id` — apaga se nunca usado, senão inativa |
| `items.families` | GET | — famílias com o número de artigos |
| `items.family_save` | POST | `id?`, `name`, `kind`, `vat_code?`, `exemption?`, `account?`, `active?` |
| `items.family_delete` | POST | `id` — os artigos ficam sem família |
| `sales.list` | GET | `type?` (código, `faturas` ou `creditaveis` = FT, FR, TV, ND), `status?`, `pay?` (aberto, vencido, pago), `party?`, `q?`, `from?`, `to?`, `limit`, `offset` |
| `sales.get` | GET | `id` |
| `sales.save` | POST | `id?`, `type`, `date`, `due_date?`, `third_party?`, `customer_name?`/`customer_nif?` (FR e TV sem ficha), `reference?`, `notes?`, `payment_method?`, `cash_account?` (FR, TV, RC), `delivery_place?`, `origin_id?`, `issue_reason?` (NC, ND), `lines[]`, `issue?` |
| `sales.issue` | POST | `id` — atribui número, hash e lançamento |
| `sales.cancel` | POST | `id`, `reason` — recusado se comunicado à DNRE, IVA apurado, período bloqueado ou com recibos/NC/ND ativos (`sales.get` devolve `cancel_block`) |
| `sales.delete` | POST | `id` (só rascunhos) |
| `sales.derive` | POST | `id`, `type`, `mode` (convert, credit, copy), `link?` (só em copy: associa a cópia ao original) — novo rascunho a partir de outro documento |
| `sales.link` | POST | `id`, `other` — associa dois documentos do mesmo cliente; devolve o documento com `links` |
| `sales.unlink` | POST | `id`, `other` — remove a associação |
| `sales.pay` | POST | `id` (FT/ND), `date`, `amount?` (por omissão o valor em dívida), `payment_method`, `cash_account?`, `notes?` — emite recibo |
| `sales.print` | GET | `id` — página HTML A4 |
| `sales.export_zip` | GET | `ids` (lista separada por vírgulas) ou os mesmos filtros de `sales.list` — ZIP com HTML, XML da e-Fatura e CSV |
| `sales.summary` | GET | `year` — faturado, por receber, vencido, rascunhos, orçamentos em aberto |
| `sales.debtors` | GET | `q?`, `overdue?`, `as_of?` — dívida por cliente com antiguidade |
| `sales.customer` | GET | `id`, `year` — ficha do cliente com faturas por pagar |
| `sales.statement` | GET | `id`, `from`, `to` — movimentos dos documentos de venda do cliente |
| `party.statement` / `party.statement_print` | GET | `id` (cliente ou fornecedor), `year`, `from?`, `to?`, `account?` — extrato de conta corrente a partir da contabilidade (JSON / página A4) |
| `sales.series` / `sales.verify` | GET | — numeração por série / verificação da cadeia |
| `company.logo` | POST | ficheiro (`file`) ou `remove=1` |

Linhas: `item_id?`, `description`, `qty` (texto, ex. `"1,5"`) ou `qty_milli`, `price` ou `price_cents`, `discount` (%) ou `discount_bp`, `vat_code`, `exemption?` (código oficial, 1–21), `unit?` (código UN/ECE, ex. `EA`, `KGM`), `account?`.

## e-Fatura

| Ação | Método | Parâmetros / resposta |
|---|---|---|
| `efatura.overview` | GET | — configuração (sem a chave), o que falta, contagens por estado, repositórios, motivos de contingência, documentos oficiais, ligações, extensões PHP |
| `efatura.codes` | GET | — listas oficiais: isenções, unidades, motivos das notas |
| `efatura.save` | POST | `enabled`, `since`, `repo` (1/2/3), `led`, `software_code`, `transmitter_nif`, `contingency_reason`, `mw_url`, `mw_key?`, `mw_key_clear?`, `mw_verify` |
| `efatura.test` | POST | — `{ok, message}` do pedido ao Middleware |
| `efatura.documents` | GET | `status?`, `from?`, `to?` — documentos fiscais com estado, IUD e resposta; `counts`; `since` |
| `efatura.check` | GET | `id` — `{ok, errors[]}` (dados em falta ou erros do XSD) |
| `efatura.xml` | GET | `id` — descarrega `<IUD>.xml` (sem assinatura) |
| `efatura.send` | POST | `ids[]` ou `pending=1` — resultado por documento (`status`, `message`) |
| `efatura.exclude` | POST | `ids[]`, `exclude` (true = não comunicar, false = repor na fila) |
| `efatura.doc` | GET | `id` (manual, certificado, motivos, unidades) — ficheiro oficial |
| `efatura.received_preview` | POST | ficheiro XML ou ZIP — `rows[]` (`status` novo/duplicado/ignorado/erro, `message`, tipo, número, fornecedor, IVA, total) e `counts` |
| `efatura.received_import` | POST | ficheiro, `register` (registar quando o fornecedor tem conta habitual) — `rows[]` com `created_id`, `created` |
| `efatura.conference` | GET | `year` — `rows[]` por mês (IVA das vendas por estado, IVA das compras da e-Fatura e manuais, contabilidade, diferenças, `before_since`), `totals`, `manual_docs[]` |

## Compras

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `purchases.meta` | GET | — tipos (FC, FP, NF, PG), meios de pagamento, códigos de IVA de compras, contas permitidas (classes 3, 4, 6) |
| `purchases.list` | GET | `type?`, `status?`, `pay?` (aberto, vencido, pago), `party?`, `q?`, `from?`, `to?`, `limit`, `offset` |
| `purchases.export_zip` | GET | `ids` ou os filtros de `purchases.list` — ZIP com CSV e anexos |
| `purchases.get` | GET | `id` |
| `purchases.save` | POST | `id?`, `type`, `date`, `due_date?`, `third_party?`, `supplier_doc`, `payment_method?`, `notes?`, `origin_id?` (NF), `lines[]` (com `account`), `settlements[]` (PG), `register?` |
| `purchases.register` | POST | `id` — número interno e lançamento |
| `purchases.cancel` | POST | `id`, `reason` |
| `purchases.delete` | POST | `id` (só rascunhos) |
| `purchases.credit` | POST | `id` (FC registada) — rascunho de nota de crédito com as mesmas linhas |
| `purchases.pay` | POST | `invoices[]` ou `id`, `amount?` (só com uma fatura), `date`, `payment_method`, `cash_account?`, `notes?` |
| `purchases.creditors` | GET | `q?`, `overdue?`, `as_of?` — dívida por fornecedor com antiguidade |
| `purchases.schedule` | GET | `as_of?` — mapa de pagamentos |
| `purchases.supplier` | GET | `id`, `year` — ficha do fornecedor |
| `purchases.summary` | GET | `year` — compras, por pagar, vencido, próximos 7 dias, rascunhos |
| `purchases.last_account` | GET | `id` (fornecedor) — última conta usada |

Desde a v0.9, `purchases.save` aceita também `withholding`/`withholding_bp` por linha, `fx_currency`, `fx_rate`, e `purchases.pay` aceita `withholding?` e `cash_paid?` (valor efetivo em CVE, só para faturas em moeda estrangeira). Em vendas, `sales.save` aceita `is_advance`, linhas com `line_type: 'D'` e `advance_doc_id`, `withholding` por linha, `fx_currency`, `fx_rate`; `sales.pay` aceita `withholding?` e `cash_received?`.

## Imobilizado e inventário

As ações `assets.*` estão em [imobilizado](16-imobilizado.md#api); as de inventário (`inventory.status`, `inventory.preview`, `inventory.post`, `inventory.unpost`) recebem `year`; `status` aceita `date?`, `preview`/`post` recebem `date` e o inventário final por tipo em `final[<tipo>]` (ou `final_<tipo>`; tipos em `Inventory::KINDS`), e `unpost` recebe `entry` (só o último apuramento se anula) — ver [regras do CMVMC](05-regras-contabilisticas.md#inventário-e-custo-das-mercadorias-vendidas-cmvmc).

## Fiscalidade e pessoal (v0.9)

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `vat.codes` | GET | — códigos de IVA com `used` |
| `vat.code_save` | POST (contabilista) | `code`, `name`, `kind`, `rate`, `account?`, `deductible?`, `reverse_charge?`, `active?`, `new?` |
| `fiscal.params` / `fiscal.save` | GET / POST (contabilista) | parâmetros fiscais (taxas em %, contas) |
| `sales.advances` | GET | `party` — adiantamentos por deduzir |
| `sales.refund` | POST | `id` (fatura), `date`, `payment_method`, `cash_account?`, `amount?` — devolução DC |
| `irpc.preview` | GET | `year`, `additions?`, `deductions?` |
| `irpc.post` | POST (contabilista) | `year`, `additions?`, `deductions?` |
| `payroll.employees` / `payroll.employee_save` | GET / POST | ficha do trabalhador |
| `payroll.runs` / `payroll.get` | GET | `year?` / `id` (`other_costs`: salários do mês já na contabilidade que não vieram do Pessoal, ou `null`) |
| `payroll.create` | POST | `year`, `month`, `date?` |
| `payroll.line_save` | POST | `id` (linha) e só os campos alterados: `base`, `allowance`, `other`, `absence`, `irps` (vazio = taxa da ficha), `other_deductions` |
| `payroll.post` / `payroll.unpost` / `payroll.delete` | POST | `id` |
| `payroll.pay` | POST | `id`, `date`, `payment_method`, `cash_account?` |
| `payroll.payslip` | GET | `line` — recibo de vencimento (HTML) |
| `payroll.attendance` | GET | `year`, `employee_id?` — faltas e horas extra do ano, tipos de ausência, acréscimos e avisos (v0.20) |
| `payroll.leave` | GET | `year` — saldo de férias de cada trabalhador, períodos, 13.º mês proposto e acertos (v0.22) |
| `payroll.leave_adjust` | POST | `employee_id`, `year`, `kind` (inicial, gozado, dinheiro, ajuste), `days`, `notes` — acerto do saldo; devolve o saldo |
| `payroll.leave_adjust_delete` | POST | `id` |
| `payroll.absence_swap` | POST | `id`, `swap` (1/0) — troca uma falta que desconta por férias (art. 191.º, até 1/3); devolve `runs` e `balance` |
| `payroll.christmas` | POST | `id` (processamento em rascunho) — propõe o 13.º mês pela assiduidade (art. 206.º) |
| `payroll.exit_leave` | POST | `id` (processamento em rascunho) — propõe as férias da saída de quem sai nesse mês (art. 62.º) |
| `payroll.annual` | GET | `year` — mapa anual por trabalhador e mês (só lançados), totais e conferência com 245/242/231 do diário SAL (v0.23) |
| `payroll.declaration` | GET | `employee_id`, `year`, `autoprint?` — declaração de rendimentos e retenções (HTML) |
| `payroll.dpr` | GET | `year`, `month` — pré-visualização da DPR: linhas do anexo de salários (escudos), totais, G1, erros, avisos, tipo de entrega sugerido e exportações do mês (v0.27, [DPR](28-dpr.md)) |
| `payroll.dpr_export` | POST | `year`, `month`, `dec` (1, 2, 4), `issued_on`, `notes?` — gera e guarda `dpr_mod.xml` e `dpr_sal.xml`; devolve `id`, `g1`, `lines` |
| `payroll.dpr_file` | GET | `id`, `file?` (`zip` por omissão, `mod`, `sal`) — ficheiros de uma exportação guardada |
| `month.close` | GET | `year`, `month` — lista do fecho do mês com o estado de cada item (feito, manual, pendente, na) |
| `month.close_year` | GET | `year` — resumo dos 12 meses |
| `month.close_mark` | POST | `year`, `month`, `item`, `done` (1/0), `note?` — marca ou desmarca à mão |
| `month.close_items` | POST | `items` (lista de textos) — itens da empresa, repetidos em todos os meses |
| `payroll.import_preview` / `payroll.import` | POST (multipart, admin) | `file` (.xlsx ou .csv), `year` (saldos de férias), `map?` (JSON campo → coluna) — pré-visualiza ou grava tudo ou nada |
| `payroll.history_template` | GET (admin) | — colunas do modelo dos recibos de meses já lançados |
| `payroll.history_preview` / `payroll.history_import` | POST (multipart, admin) | `file` (.xlsx ou .csv) — recibos de meses cujos salários já estão na contabilidade; pré-visualiza ou grava tudo ou nada, sem lançamentos |
| `payroll.absence_save` | POST | `id?`, `employee_id`, `kind`, `date_from`, `date_to?`, `hours?` (parte do dia), `certificate?`, `inps_subsidy?`, `notes?` — divide por mês; devolve os processamentos em rascunho atualizados |
| `payroll.overtime_save` | POST | `id?`, `employee_id`, `date`, `hours`, `night?`, `notes?` |
| `payroll.absence_delete` / `payroll.overtime_delete` | POST | `id` (recusado se já entrou num processamento lançado) |
| `payroll.sync` | POST | `id` (processamento em rascunho) — volta a ler as faltas e horas extra |
| `payroll.recalculate` | POST | `items` = [{type: absence\|overtime, id}] — recalcula registos em aberto com o calendário atual |
| `calendar.holidays` | GET | `year` — feriados, histórico, sugeridos em falta, dias de trabalho da empresa |
| `calendar.holiday_save` / `calendar.holiday_remove` | POST (admin) | `id?`, `date`, `name`, `scope`, `reason?` / `id`, `reason?` — devolvem `affected` (registos em aberto que mudariam) |
| `calendar.holidays_fill` | POST (admin) | `year` — grava os feriados sugeridos em falta |
| `calendar.holiday_work` | POST (admin) | `date`, `works` (a empresa trabalha nesse feriado) |
| `calendar.workweek_save` | POST (admin) | `weekdays` (1 = segunda … 7 = domingo, separados por vírgulas), `valid_from?` |
| `recurring.list` / `recurring.get` / `recurring.summary` | GET | `as_of?` / `id` / — avenças, histórico e resumo do Painel |
| `recurring.save` / `recurring.delete` | POST | `id?`, `name`, `third_party`, `doc_type`, `frequency`, `next_date`, `end_date?`, `due_days?`, `payment_method?`, `notes?`, `active`, `lines` / `id` |
| `recurring.generate` | POST | `date?` (hoje ou anterior), `ids?`, `issue?` — gera os períodos por faturar; devolve `created` e `errors` |
| `recurring.issue` | POST | `ids?` — emite os rascunhos gerados por avenças |
| `reminders.preview` / `reminders.summary` | GET | `party`, `date?`, `level?` — lembrete proposto / clientes por lembrar |
| `reminders.record` | POST | `third_party`, `level?`, `channel` (`email`/`carta`), `date?` |
| `reminders.print` | GET | `party`, `level?`, `body?`, `autoprint?` — carta de cobrança (HTML) |

## Acesso e diagnóstico

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `auth.status` | GET | — `{enabled, logged, user, role, roles, mode, needs_setup, remote_blocked}` (disponível sem sessão; `needs_setup`: servidor sem utilizadores; `remote_blocked`: rede local sem utilizadores) |
| `auth.login` | POST | `username`, `password` (disponível sem sessão) |
| `auth.logout` | POST | — |
| `auth.setup` | POST | `username`, `name`, `password`, `code` (modo servidor: código de instalação) — ativa os acessos com o primeiro contabilista; no modo local só no próprio computador |
| `auth.password` | POST | `current`, `password` — muda a palavra-passe do próprio |
| `auth.profile` | POST | `name` — muda o nome do próprio (menu do avatar → A minha conta; v0.12.1). Devolve o utilizador. O perfil e o estado não mudam por aqui |
| `auth.users` | GET | — lista de utilizadores (contabilista) |
| `auth.log` | GET | — últimos 300 registos de acesso, do mais recente (contabilista) |
| `auth.user_save` | POST | `username`, `name`, `role`, `password?`, `active?`, `existing?` (contabilista) |
| `auth.user_delete` | POST | `username` (contabilista) |
| `auth.disable` | POST | `password` — apaga os utilizadores e desliga os acessos (contabilista); recusado no modo servidor |
| `system.check` | GET | — verificações da instalação, com instruções de correção |

Com acessos ativos, qualquer outra ação sem sessão responde HTTP 401 `{ok:false, auth:true}` e o browser mostra o ecrã de entrada. Uma ação fora do perfil (ver [utilizadores](17-utilizadores.md)) responde com erro: "Só leitura…" ou "…reservada ao contabilista". Desde a v0.11.1 `sales.cancel`, `entries.reverse` e `efatura.exclude` são só do contabilista. As ações do imobilizado (`assets.*`) estão em [16-imobilizado](16-imobilizado.md#api).

## Relatórios e IVA

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `reports.trial` | GET | `year`, `from`, `to`, `level?` |
| `reports.ledger` | GET | `account`, `year`, `from`, `to` |
| `reports.journal` | GET | `year`, `from`, `to`, `journal?` |
| `reports.balance` | GET | `year`, `to`; desde a v0.21 devolve também `previous` (Balanço do exercício anterior, se existir); `carried_years`: anos ainda sem abertura somados aos saldos |
| `reports.income` | GET | `year`, `from`, `to` (inclui `previous` se existir o ano anterior) |
| `vat.settlement` | GET | `year`, `from`, `to` |
| `vat.post` | POST | `year`, `from`, `to` |

## Estatísticas

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `stats.dashboard` | GET | `year`, `to?` (`carried_years`: anos ainda sem abertura somados aos saldos) |
| `stats.panel` | GET | `year`, `to?` (vendas do mês, dívidas vencidas por antiguidade, orçamentos, PMR/PMP) |
| `stats.ratios` | GET | `year`, `to?` (com `carried_years`) |
| `stats.costs` | GET | `year`, `from`, `to` |
| `stats.top` | GET | `year`, `kind` (C/F), `limit` |
| `stats.open` | GET | `year`, `kind` (C/F): saldos em aberto e antiguidade |
| `stats.forecast` | GET | `year` |
| `stats.payroll` | GET | `year`: estatísticas do Pessoal (custo, efetivo, função, absentismo, horas extra, quadro de pessoal), só processamentos lançados |
| `stats.budget` | GET | `year`, `to?` |
| `stats.budget_save` | POST | `year`, `account`, `months[12]` |
| `stats.custom` | GET | `year`, `to?` |
| `stats.custom_save` | POST | `items[]` = `{name, formula, unit}` |
| `inventory.status` | GET | `year`, `date?` — compras por passar ao inventário, inventário contabilístico, apuramentos do ano |
| `inventory.preview` | GET | `year`, `date?`, `final_mercadorias?`, `final_materias?` |
| `inventory.post` / `inventory.unpost` | POST | `year`, `date?`, `final_*` / `year`, `entry` (contabilista) |
| `stats.sales` | GET | `year`, `from?`, `to?`, `family?` (id, 0 = sem família), `party?` — vendas por artigo, família, cliente e mês, com margem |
| `stats.purchases` | GET | `year`, `from?`, `to?` — compras por fornecedor, conta e mês |
| `stats.terms` | GET | `year`, `from?`, `to?` — prazos reais de recebimento e pagamento |

## Integridade, cópias e importação

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `chain.verify` | GET | — devolve `{ok, count, broken_at?}` |
| `audit.list` | GET | — últimas 300 operações (colaborador e só leitura: só as suas, v0.12.2) |
| `activity.list` | GET | `user` (`''` todos, `-` sem utilizador, ou o nome), `area` (prefixo da operação, ex.: `venda`; `acessos` = registo de acessos), `from`, `to` (AAAA-MM-DD), `q` (texto nos pormenores), `access=1` (junta entradas e saídas), `mine=1`, `page`, `limit` (10–200 ou `all`, até 10 000) — `{rows: [{ts, user, source: empresa\|acessos, action, details, ip?}], total, page, limit, admin, me, user, users, areas}`. Colaborador e só leitura veem só a sua atividade (o `user` é imposto no servidor); o IP só para o contabilista. v0.12.2 |
| `imports.list` | GET | — histórico de importações |
| `backup.create` | POST | — grava cópia em `backup_dir` |
| `backup.download` | GET | — descarrega cópia `.ideia` |
| `backup.encrypted` | POST | `password` (mín. 8) — descarrega cópia encriptada (AES-256-GCM, `IDEIAENC` no início); permitido ao perfil só leitura |
| `saft.export` | GET | `year`, `type` (C contabilidade, F completo) — descarrega `SAFT_CV_<NIF>_<ano>_<tipo>.xml` |
| `saft.validate` | GET | `year`, `type` — `{ok, errors[]}` contra o XSD SAF-T CV 1.01_01 |
| `saft.preview` | POST | ficheiro XML (ou `.gz`) |
| `saft.import` | POST | ficheiro, `map` (JSON `{código_origem: conta_destino}`), `create_opening` |
| `import.template` | GET | `type` = `contas`, `terceiros`, `saldos`, `lancamentos` |
| `csv.preview` / `csv.import` | POST | ficheiro, `type` (`contas`, `terceiros`, `saldos`, `lancamentos`, `compras`), `year` (saldos), `validate` (1/0) — em `compras` devolve também `skipped`, `suppliers`, `paid` e `total_cents` |
| `vendus.connect` / `vendus.masters` | POST | `key` (chave da API; vazia usa a guardada) e, em `connect`, `remember` (guardá-la neste computador) — conta do Vendus e NIF; clientes e artigos importados. Só o contabilista. v0.30 |
| `vendus.key` / `vendus.forget` | GET / POST | — `{available, saved, saved_at}`: se há chave guardada neste computador (nunca a devolve); apagar a guardada. Só o contabilista. v0.31 |
| `vendus.listing` | POST | `key`, `from`, `to` (mesmo ano) — `{read, todo: [ids por ordem], gone, ignored}` |
| `vendus.import` | POST | `key`, `ids` (até 10) — `{done: [{number, ok, message}], left, wait}` |
| `vendus.compare` | GET | `from`, `to` — comparação por mês, por receber e diferenças. As ações com `key` devolvem `{wait: segundos}` quando o Vendus pede uma pausa. Ver [31](31-importacao-vendus.md) |

## Assistente de arranque e pesquisa global (v0.26)

| Ação | Método | Parâmetros |
|------|--------|-----------|
| `onboarding.status` | GET | — estado dos 6 passos (`steps`, `done{empresa, regime, fiscal, inicio, faturacao, fim}`), `finished`, `later`, `auto_open`, dados da empresa, `employees` (`sim`/`nao`), `fiscal` (parâmetros a confirmar: `key, label, type, value, required`), `start`, `starts`, `opening` (lançamento de abertura feito pelo assistente), `opening_date`, `imported`, `series`, `items`, `issued`. Cada passo fica feito pelos dados, mesmo preenchidos noutro ecrã |
| `onboarding.save` | POST (admin) | `employees` (`sim`\|`nao`), `start` (`novo`\|`saldos`\|`importar`), `later=1`, `finish=1` — devolve o estado |
| `onboarding.opening` | POST (admin) | `date`, `lines[{account, debit, credit}]` — saldos de abertura (classes 1 a 5, contas de movimento, débitos = créditos) num lançamento **em rascunho** no diário ABE; gravar de novo substitui o rascunho |
| `search.global` | GET | `q` (2 a 80 caracteres), `limit` (1–20, 6 por omissão) — `{q, groups[{key, label, items[{label, sub, href}]}]}`. Grupos: `terceiros`, `vendas`, `compras`, `artigos`, `contas`, `lancamentos` e `trabalhadores` (só com acesso ao Pessoal). Sem maiúsculas nem acentos; um valor (`115 000`, `1150,50`) procura totais. `href` é relativo à empresa (`#/c/<id>/<href>`) |

## Organização do código das ações (v0.26)

As ações estão em `src/Routes/`, um ficheiro por módulo (`SalesRoutes.php`, `PayrollRoutes.php`…). Cada módulo devolve em `routes()` uma tabela:

```php
'bank.accounts' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Bank::accounts($db)],
'bank.match'    => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => ['match_id' => Bank::match(...)]],
```

- `Route` junta os módulos (`Route::MODULES`), recusa nomes repetidos e responde a `Route::find()`, `Route::has($acao, $marca)` e `Route::with($marca)`.
- `Request` traz o nome da ação, o exercício pedido (`$req->year()`, valida 1900–2999), o intervalo de meses (`$req->from`, `$req->to`) e as funções comuns (`Request::int()`, `Request::month()`, `Request::upload()`, `Request::withRev()`…).
- `Api` fica só com o pedido HTTP: guarda de rede e HTTPS, cabeçalho, JSON, sessão, permissões, bloqueios (atualização, integridade), e-Fatura automática, notificações e a resposta.
- O mesmo prefixo fica sempre no mesmo módulo (o teste `RoutesTest` verifica): quem procura `sales.*` encontra tudo em `SalesRoutes.php`.

## Permissões

`Api::authorize()` decide pelas **marcas** de cada ação (`src/Routes/Route.php`):

| Marca | Efeito |
|---|---|
| `Route::WRITE` | O caso normal: escrita, exige POST |
| `Route::READ` | Leitura: aceita GET e é a única permitida ao perfil **só leitura** (mais `READONLY_OK`) |
| `Route::ADMIN` | Reservada ao **contabilista** (utilizadores, empresa, plano, exercícios, apuramentos, lançamentos de fecho, códigos de IVA, parâmetros fiscais, IRPC, assistente de arranque…) |
| `Route::GLOBAL` | Não precisa de empresa aberta (`c`) |
| `Route::PUBLIC` | Disponível sem sessão (estado e entrada) |
| `Route::PUBLIC_LOCAL` | Sem sessão só no modo local (envio de erros); no servidor pede sessão |
| `Route::READONLY_OK` | Escrita permitida ao só leitura (sair, mudar a própria palavra-passe e o próprio nome, cópia encriptada) |
| `Route::PAYROLL` | Dados do Pessoal: exige o acesso ao Pessoal (todas as `payroll.*`) |

As marcas somam-se: `Route::READ | Route::GLOBAL`. O **colaborador** pode tudo o que não tem `ADMIN`. Sem utilizadores configurados não há verificação de perfil (uso individual).

## Acrescentar uma ação

1. Implemente a lógica numa classe de domínio (`src/`), com testes em `tests/unit/` (o teste chama a classe diretamente; `ApiAuthTest.php` cobre as regras da API).
2. Acrescente a linha no ficheiro do módulo em `src/Routes/` (ex.: `SalesRoutes.php`). Leia os parâmetros de `$in` (use `Request::int($in, 'id', 0)` para inteiros e `$req->year()` para o exercício). Devolva um valor serializável em JSON, `true`, ou um `new Download($conteudo, $ficheiro, $tipo, $inline)` para ficheiros.
3. Escolha as marcas: leitura → `Route::READ`; só contabilista → `Route::ADMIN` (operações fiscais irreversíveis, configuração); sem empresa → `Route::GLOBAL`; dados do Pessoal → `Route::PAYROLL`. Sem `READ` a ação exige POST; sem `ADMIN` fica aberta ao colaborador.
4. Lance `UserError` (pt-PT) para erros que o utilizador deve ver.
5. Documente-a nesta página (ou na página do módulo, com ligação daqui). `ApiPercursoTest` e o fuzz (`tests/quality/api-fuzz.php`) passam a chamá-la sozinhos, porque leem a tabela `Route::table()`.

**Módulo novo:** crie `src/Routes/<Nome>Routes.php` com `final class <Nome>Routes` e `public static function routes(): array`, junte a classe a `Route::MODULES` e use um prefixo que ainda não exista.
