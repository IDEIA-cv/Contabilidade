# 4. Modelo de dados

Cada empresa é um ficheiro SQLite `data/<id>.ideia`. O esquema completo está em [`database/schema.sql`](../database/schema.sql); aqui explica-se o significado e as regras que o código garante.

## Diagrama

```
fiscal_years 1───* entries 1───* entry_lines *───1 accounts (código SNCRF, hierarquia por parent)
                     │  *                │ *
                     │  └─1 journals     ├───1 third_parties
                     │                   └───1 vat_codes
                     └ reverses / reversed_by (auto-referência: estornos)

budgets (account, year, month)     meta (chave/valor)     audit_log     import_log
```

## Tabelas

### `meta`
Chave/valor da empresa: `app` (= `ideia-contabilidade`, usado para reconhecer ficheiros no restauro), `schema_version`, `company_name`, `company_nif`, `company_address`, `company_city`, `tax_regime` (`contabilidade_organizada` ou `rempe`: o regime de hoje), `regime_history` (v0.17: JSON `[{from, regime, category, by, at}]`, o regime com data; ver [docs/26](26-rempe.md)), `custom_indicators` (JSON com as fórmulas próprias), `created_at`.
Desde a v0.16 (sem mudar o esquema), dados legais para as menções obrigatórias ([análise do CC e do CSC](25-codigo-comercial-sociedades.md)): `company_legal_form` (`lda`, `unipessoal`, `sa`, `ei`, `ace`, `outra`), `company_capital_cents`, `company_capital_paid_cents`, `company_registry_no`, `company_registry_office`, `company_establishment`, `company_liquidation` (data), `company_supervision` (`1` = tem conselho fiscal, fiscal único ou auditor) e `contas_anuais` (JSON `{ano: {approved, minutes, deposited}}`). Desde a v0.21: `company_managers` (JSON, lista de {name, role, since, until, employee_id}) e `contas_textos` (JSON `{ano: {chave: texto, absent: {nome: razão}}}`).

### Sócios e aplicação de resultados (v19)

- `partners`: sócios (nome, NIF, `third_party` ligado a um terceiro com `related = 1`, `shares` nas SA, `nominal_cents`, `paid_cents`, `since`, `until`). Registo simples; não substitui o livro de registo de ações das SA.
- `profit_allocations`: aplicação do resultado de `year` deliberada em `date` (ata `minutes`): lucro, prejuízos cobertos, reserva legal, outras reservas, dividendos, o que fica em transitados, `below_min_reason` (dividendo abaixo de metade) e `entry_id`. Conta a mais recente cujo lançamento não foi estornado.
- `third_parties.related`: sócio ou parte relacionada (relatório de gestão, art. 72.º; sócio único, art. 230.º).
- Plano: a migração acrescenta 253, 262, 263 e 265 quando o código está livre e a conta-mãe já tem subcontas.

### `fiscal_years`
Um registo por exercício (`year` único). `status` é `aberto` ou `fechado`. `locked_until` bloqueia lançamentos em datas até esse dia inclusive (para períodos já declarados).

### `accounts`
Plano de contas. `code` só com dígitos; `parent` é o maior prefixo existente (ex.: `2432` → `243`); `class` é o primeiro dígito; `level` é a profundidade. **Uma conta é "de movimento" se não tiver filhas**: só essas aceitam linhas de lançamento. Não se pode criar uma subconta debaixo de uma conta que já tem movimentos (a história ficaria na conta-mãe).

### `third_parties`
Clientes (`C`), fornecedores (`F`), ambos (`A`) ou outros (`O`). NIF de Cabo Verde validado com 9 dígitos quando `country = CV`. `account` é a conta corrente habitual (211, 221…). `external_id` guarda o código do sistema de origem numa importação SAF-T.

### `journals`
Diários. Por omissão: `ABE` abertura, `DIV` diversos, `VEN` vendas, `COM` compras, `CXA` caixa, `BCO` bancos, `SAL` salários, `APU` apuramento. `kind` (`normal`, `abertura`, `apuramento`) é usado pelos relatórios: a DR exclui o diário de apuramento e o saldo de abertura vem dos diários de abertura.

### `vat_codes`
`NOR` (IVA liquidado 15 %, conta 2433), `DED` (dedutível 15 %, 2432), `ISE` (isento). `rate_bp` em pontos base (1500 = 15 %). Desde a v13: `active`, `deductible_bp` (10000 = 100 % dedutível) e `reverse_charge` (autoliquidação); códigos novos criados no ecrã Códigos de IVA.

### `sales_recurring`, `sales_reminders` (v15)

Avenças: cliente, `doc_type` (`FT`/`FR`), `lines` (JSON com as linhas como no editor de vendas), `frequency` (meses), `day` (dia do mês, 31 = último), `next_date`, `end_date`, `due_days`, `payment_method`, `notes` (aceita `{mes}`, `{ano}`, `{periodo}`), `total_cents` (calculado ao gravar), `active` e `last_doc_id`. Os documentos gerados guardam `sales_docs.recurring_id`. Lembretes de cobrança: cliente, data, `level` (1 a 3), `channel` (`email`/`carta`), faturas e total desse dia (JSON), autor.

### `payroll_items`, `employee_items`, `payroll_line_items` (v14)

Tipos de abono (`inps`, `irps`, `irps_separate` = retenção autónoma, `active`; não se apagam), abonos fixos da ficha e abonos de cada linha do processamento (com cópia do nome e das marcas). Colunas novas: `employees.irps_mode` (`tabela`/`taxa`), `employees.email`, `payroll_runs.irps_table` (cópia JSON da tabela de retenção), `inps_payment_entry_id`, `irps_payment_entry_id`, e `payroll_lines.inps_base_cents`, `irps_base_cents`, `irps_separate_base_cents`. `employees.allowance_cents` passa a ser o total dos abonos fixos e `allowance_taxable` deixa de ser usado.

### `employees`, `payroll_runs`, `payroll_lines` (v13)
Trabalhadores e processamentos de salários (um por `year`+`month`, `status` `rascunho`/`lancado`, taxas de INPS copiadas, `entry_id` e `payment_entry_id`). Ver [fiscalidade e pessoal](18-fiscalidade-e-pessoal.md#salários-módulo-pessoal).

### `entries`
Cabeçalho do lançamento.

| Campo | Regra |
|-------|-------|
| `status` | `rascunho` (editável, apagável, fora dos relatórios) ou `validado` (imutável) |
| `number` | Atribuído só na validação: sequencial por (`fiscal_year`, `journal`), sem buracos. `UNIQUE` |
| `total_cents` | Soma dos débitos (= soma dos créditos) |
| `source` | `manual`, `saft`, `csv`, `fecho`, `abertura`, `apuramento_iva`, `estorno`, `salarios`, `irpc`, … |
| `reverses` / `reversed_by` | Ligação entre um lançamento e o seu estorno |
| `validated_seq`, `hash`, `prev_hash` | Cadeia de integridade (ver [regras](05-regras-contabilisticas.md#integridade)) |

### `entry_lines`
Linhas com débito **ou** crédito em centavos (≥ 0; nunca os dois na mesma linha). `vat_code` e `vat_base_cents` alimentam o mapa de IVA por código e por terceiro. `cost_center` está reservado para analítica.

### `budgets`
Orçamento mensal por conta (qualquer nível: `62` orçamenta todos os FSE). Valor com o sinal natural (gastos e rendimentos positivos).

### `entry_attachments` (v2)
Documentos anexos aos lançamentos (PDF, imagens, XML, Excel, Word; até 10 MB cada). O conteúdo fica **dentro do ficheiro `.ideia`** (BLOB), por isso viaja com as cópias. Guarda nome, tipo, tamanho e SHA-256 (impede anexar o mesmo ficheiro duas vezes). Num lançamento validado podem acrescentar-se anexos mas não retirá-los; os anexos não entram no hash do lançamento.

### `audit_log`
Registo de operações (`empresa.criada`, `conta.criada`, `lancamento.validado`, `lancamento.apagado`, `exercicio.fechado`, `periodo.bloqueado`, `importacao.saft`, `importacao.csv`, `saft.exportado`, `copia.seguranca`, `registo.gravado` (v0.12: `{tabela, id}` em cada gravação de rascunho, usado no aviso de conflito de edição)…), com detalhes em JSON e o autor em `user` (utilizador com sessão; vazio sem acessos ativos).

### `ext_docs` e `ext_refs` (v0.30)
Documentos de venda, clientes e artigos trazidos do Vendus: identificador e valores de origem, ligação ao registo daqui, estado e motivo. São só tabelas novas, criadas ao abrir o ficheiro, sem mudar a versão do esquema. Ver [31](31-importacao-vendus.md).

### `import_log`
Histórico de importações com o ficheiro original comprimido (gzip) em `content`, para auditoria.

### Pessoal: feriados, faltas e horas extra (v20)
- `holidays`: feriados oficiais com histórico (`created_at`/`removed_at`, `reason`, `replaces_id`); nada se apaga.
- `work_calendar`: dias da semana em que a empresa trabalha, por versões (`valid_from`, `0000-01-01` = desde sempre); `holiday_work`: feriados em que a empresa trabalha.
- `employee_absences` (tipo, datas, dias de trabalho contados, datas excluídas, minutos, atestado, subsídio do INPS) e `employee_overtime` (data, minutos, nocturno, tipo de dia guardado), ligados à linha do processamento onde entraram (`line_id`). v21: `leave_swap` = falta trocada por dias de férias (art. 191.º).
- `leave_adjustments` (v21): acertos do saldo de férias por trabalhador e ano (`inicial`, `gozado`, `dinheiro`, `ajuste`), com nota e autor. O saldo calcula-se sempre; não se grava.
- `month_close` (v22): marcações à mão do fecho do mês (ano, mês, item, quem, quando, nota; único por ano, mês e item). Os itens automáticos calculam-se; os itens da empresa estão em `meta month_close_custom`.
- `efatura_files` (v23, DL 79/2020, art. 10.º): XML da e-Fatura tal como enviados (`enviado`, com a resposta), assinados e autorizados (`assinado`) e recebidos (`recebido`), com SHA-256. Só se acrescentam linhas (gatilhos recusam `UPDATE` e `DELETE`); sem chaves estrangeiras, para o XML recebido ficar mesmo que a compra em rascunho seja apagada.
- `integrity_incidents` (v23, art. 9.º): falhas de integridade que bloquearam a empresa, relatório técnico descarregado e relato técnico do produtor (referência, conclusões, ficheiro) que desbloqueou. Falhas aceites em `meta integrity_accepted`; última verificação em `meta integrity_check`.
- v23: `sales_docs.credit_manifest` (`pendente`/`aceite`/`recusada`) e `credit_manifest_at`; `purchase_docs.manifest_at`. Meta `efatura_auto_send` (envio ao emitir) e `efatura_communicated` (dados comunicados à AT, com data e autor).
- Colunas novas: `payroll_runs.labour` (horas e acréscimos copiados) e prazos guardados no lançamento; `payroll_lines.absence_manual_cents`, `hourly_cents`, `absence_detail`; `payroll_items.hourly`; `payroll_line_items.source`, `minutes`, `hourly_cents`, `uplift_bp`.
- `dpr_declarations` (v25): DPR exportadas (ano, mês, tipo de entrega `dec`, data de emissão, código da repartição, G1, total, n.º de linhas, observações, os dois XML tal como gerados, autor). v25: `employees.dpr_type` (A.1 a A.5), `payroll_items.dpr_period` (13 Natal, 14 prémio, 15 férias), `payroll_lines.separate_detail` (JSON da retenção autónoma e do INPS por tipo de abono). Meta `company_tax_office` (código da repartição de finanças). Ver [DPR](28-dpr.md).

## Vista `v_movements`

Junta linhas, cabeçalho e tipo de diário **só dos lançamentos validados**. Todos os relatórios e estatísticas leem desta vista: um rascunho nunca entra nos números.

## Invariantes garantidas pelo código

1. Lançamento validado: débito total = crédito total, pelo menos 2 linhas, todas as contas de movimento e ativas, data dentro de um exercício aberto e depois de `locked_until`.
2. Lançamento validado nunca é alterado nem apagado: corrige-se com estorno. Desde a v24 a própria base de dados recusa-o (gatilhos `entries_validated_no_*`, `entry_lines_validated_no_*`), tal como alterar ou apagar um documento de venda emitido (`sales_issued_no_*`, `sales_lines_issued_no_*`).
3. Numeração sequencial sem buracos por diário e exercício.
4. Cadeia de hash contínua pela ordem `validated_seq`.
5. Exercício fechado não aceita lançamentos.

## Versões do esquema

### Acrescentar uma migração

As empresas são ficheiros que o utilizador guarda e restaura, por isso **um ficheiro de qualquer versão anterior tem de abrir sem perder dados**:

1. Suba `Db::SCHEMA_VERSION` e acrescente um bloco `if ($v < N) { … $this->setMeta('schema_version', …); }` no fim de `Db::migrate()`.
2. Só operações **aditivas**: `CREATE TABLE IF NOT EXISTS` (reaplicando `schema.sql`) e `ALTER TABLE … ADD COLUMN` com o ajudante `$add` (verifica antes se a coluna existe). Nunca apague nem renomeie colunas ou tabelas; colunas novas têm valor por omissão compatível com os registos antigos.
3. Atualize também `database/schema.sql`, que cria os ficheiros novos (e é reaplicado nas migrações, por isso só `IF NOT EXISTS`). Índices sobre colunas acrescentadas por `ALTER` criam-se em `migrate()`, depois das migrações.
4. Se a alteração toca em dados protegidos pela cadeia de hash, veja [Alterar o cálculo do hash](05-regras-contabilisticas.md#integridade).
5. Teste a migração a partir da versão anterior (ver os testes `migração vX→vY` em `tests/unit/`) e numa cópia de um ficheiro real antigo; acrescente a linha na tabela abaixo.

`Db::SCHEMA_VERSION` (atualmente `25`) é gravado em `meta.schema_version`. Ao abrir um ficheiro de versão inferior, `Db::migrate()` aplica as migrações em falta; um ficheiro de versão superior é recusado ("atualize a aplicação"). As migrações nunca alteram dados de lançamentos validados.

| Versão | Alteração |
|--------|-----------|
| 1 | Esquema inicial |
| 2 | Tabela `entry_attachments` (documentos anexos) |
| 3 | Reconciliação bancária: `bank_statements`, `bank_lines`, `bank_matches`, `bank_match_ledger` (ver [reconciliação](11-reconciliacao-bancaria.md#dados-esquema-v3)) |
| 4 | Índices de desempenho: `ix_entries_seq` (`entries.validated_seq`), `ix_entries_year` (`fiscal_year, status, date`), `ix_audit_action` (`audit_log.action, ts`) |
| 5 | Vendas: `items`, `doc_series`, `sales_docs`, `sales_doc_lines`, `sales_settlements` (ver [vendas](12-vendas.md#esquema-v5-v6-v8-e-v10)) |
| 6 | Famílias de artigos: tabela `item_families` e coluna `items.family_id` (primeira migração com `ALTER TABLE`, feita em `Db::migrate`) |
| 7 | Compras: `purchase_docs`, `purchase_doc_lines`, `purchase_settlements` (ver [compras](14-compras.md#esquema-v7)) |
| 8 | e-Fatura: colunas `sales_docs.iud` (índice único), `efatura_message`, `efatura_at`, `efatura_mode`, `issue_reason`; chaves `efatura_*` em `meta` (ver [e-Fatura](15-efatura.md)) |
| 9 | Documentos recebidos da e-Fatura: coluna `purchase_docs.iud` (índice único `ux_purchase_iud`) |
| 10 | Associações entre documentos de venda: `sales_doc_links` (ver [vendas](12-vendas.md#documentos-relacionados-associar-e-duplicar)) |
| 11 | Imobilizado: `fixed_assets`, `fixed_asset_depreciations` (ver [imobilizado](16-imobilizado.md#dados-esquema-v11)); coluna `audit_log.user` com o autor (ver [utilizadores](17-utilizadores.md)) |
| 12 | `entries.hash_v` e `sales_docs.hash_v` (versão do hash: 2 inclui IVA e descrição das linhas dos lançamentos e o resumo das linhas dos documentos; registos antigos ficam com 1); `sales_docs.cash_account` e `purchase_docs.cash_account` (conta de caixa/banco escolhida) |
| 13 | `vat_codes.active`, `deductible_bp`, `reverse_charge`; retenção (`withholding_bp` nas linhas, `withholding_cents` nos documentos), `cash_cents`, `fx_currency`, `fx_rate` (e `purchase_docs.fx_total_cents`); `sales_docs.is_advance`, `sales_doc_lines.line_type` (`N`/`D`) e `advance_doc_id`; tipo de venda `DC`; tabelas `employees`, `payroll_runs`, `payroll_lines` (com `irps_manual`). Ver [fiscalidade e pessoal](18-fiscalidade-e-pessoal.md) |
| 14 | Pessoal: `payroll_items`, `employee_items`, `payroll_line_items`; `employees.irps_mode`; `payroll_runs.irps_table`, `inps_payment_entry_id`, `irps_payment_entry_id`; bases de incidência em `payroll_lines`. A migração converte os subsídios das fichas e os abonos dos rascunhos em abonos por tipo |
| 15 | Avenças e lembretes de cobrança: `sales_recurring`, `sales_reminders`, `sales_docs.recurring_id` |
| 23 | DL 79/2020 (fatura eletrónica): `efatura_files`, `integrity_incidents`, `sales_docs.credit_manifest`/`credit_manifest_at`, `purchase_docs.manifest_at`; a migração marca como "pendente" as NC com IVA já emitidas a clientes com NIF (ver [e-Fatura](15-efatura.md#regime-jurídico-da-fatura-eletrónica-dl-792020-v024)) |
| 24 | Proteções na base de dados (v0.25): gatilhos que recusam alterar ou apagar lançamentos validados e as suas linhas, e documentos de venda emitidos e as suas linhas; 12 índices nas chaves estrangeiras (`ix_lines_party`, `ix_sales_entry`, `ix_purchases_entry`, …). Ficam em `Db::GUARDS_V24` e são recriados sempre que a empresa abre (um gatilho apagado fora do programa volta). `tests/migracao.php` confere que um ficheiro migrado fica com as mesmas tabelas, colunas, índices e gatilhos que um ficheiro novo |
| 25 | DPR em XML (v0.27): `dpr_declarations`, `employees.dpr_type`, `payroll_items.dpr_period` (a migração põe 13, 14 e 15 no Natal, prémio e férias), `payroll_lines.separate_detail` (retenção autónoma por tipo de abono) |
| 27 | `payroll_runs.historic` (v0.37): recibos importados de um mês já lançado fora do Pessoal, sem lançamento próprio |
