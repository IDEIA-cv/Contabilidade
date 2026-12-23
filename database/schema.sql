-- IDEIA Contabilidade — esquema do ficheiro da empresa (.ideia, SQLite)
-- Versão do esquema: ver tabela meta (schema_version). Valores monetários em centavos de ECV (INTEGER).

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS meta (
    key   TEXT PRIMARY KEY,
    value TEXT
);

CREATE TABLE IF NOT EXISTS fiscal_years (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    year         INTEGER NOT NULL UNIQUE,
    start_date   TEXT NOT NULL,
    end_date     TEXT NOT NULL,
    locked_until TEXT,                      -- datas <= locked_until não aceitam lançamentos
    status       TEXT NOT NULL DEFAULT 'aberto' CHECK (status IN ('aberto','fechado'))
);

CREATE TABLE IF NOT EXISTS accounts (
    code       TEXT PRIMARY KEY,            -- código SNCRF, só dígitos
    name       TEXT NOT NULL,
    parent     TEXT REFERENCES accounts(code),
    class      INTEGER NOT NULL,            -- 1 a 8
    level      INTEGER NOT NULL,
    taxonomy   TEXT,                        -- reservado para códigos de taxonomia oficiais
    active     INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS ix_accounts_parent ON accounts(parent);

CREATE TABLE IF NOT EXISTS third_parties (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    nif      TEXT,
    name     TEXT NOT NULL,
    kind     TEXT NOT NULL DEFAULT 'C' CHECK (kind IN ('C','F','A','O')),  -- Cliente, Fornecedor, Ambos, Outro
    address  TEXT,
    city     TEXT,
    country  TEXT NOT NULL DEFAULT 'CV',
    email    TEXT,
    phone    TEXT,
    account  TEXT REFERENCES accounts(code),  -- conta corrente por omissão
    external_id TEXT,                         -- identificador no sistema de origem (importação)
    related  INTEGER NOT NULL DEFAULT 0,      -- v19: sócio ou parte relacionada (CSC 72.º, n.º 3, f); 230.º)
    dpr_type TEXT                             -- v26: tipologia da DPR das retenções feitas a este fornecedor (B.1…E.3)
);
CREATE INDEX IF NOT EXISTS ix_tp_nif ON third_parties(nif);

CREATE TABLE IF NOT EXISTS journals (
    code TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    kind TEXT NOT NULL DEFAULT 'normal'      -- normal, abertura, apuramento
);

CREATE TABLE IF NOT EXISTS vat_codes (
    code     TEXT PRIMARY KEY,
    name     TEXT NOT NULL,
    rate_bp  INTEGER NOT NULL,               -- taxa em pontos base (1500 = 15%)
    kind     TEXT NOT NULL CHECK (kind IN ('liquidado','dedutivel','isento')),
    account  TEXT REFERENCES accounts(code),
    active   INTEGER NOT NULL DEFAULT 1,             -- v13: códigos desativados não aparecem em documentos novos
    deductible_bp  INTEGER NOT NULL DEFAULT 10000,   -- v13: compras: % do IVA dedutível (0 = não dedutível; o resto vai para o gasto)
    reverse_charge INTEGER NOT NULL DEFAULT 0,       -- v13: compras com autoliquidação (o adquirente liquida e deduz o IVA)
    valid_from TEXT,                                 -- v17: em vigor a partir de (NULL = sem início)
    valid_to   TEXT                                  -- v17: em vigor até (NULL = sem fim); mudar a taxa = fechar este e criar outro
);

CREATE TABLE IF NOT EXISTS entries (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    fiscal_year   INTEGER NOT NULL REFERENCES fiscal_years(year),
    journal       TEXT NOT NULL REFERENCES journals(code),
    number        INTEGER,                   -- sequencial por diário e exercício, atribuído na validação
    date          TEXT NOT NULL,
    description   TEXT NOT NULL,
    document      TEXT,
    status        TEXT NOT NULL DEFAULT 'rascunho' CHECK (status IN ('rascunho','validado')),
    source        TEXT NOT NULL DEFAULT 'manual',
    reverses      INTEGER REFERENCES entries(id),
    reversed_by   INTEGER REFERENCES entries(id),
    total_cents   INTEGER NOT NULL DEFAULT 0,
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    validated_at  TEXT,
    validated_seq INTEGER,                   -- ordem de validação (cadeia de hash)
    hash          TEXT,
    prev_hash     TEXT,
    hash_v        INTEGER NOT NULL DEFAULT 1,  -- v12: versão do cálculo do hash (2 inclui IVA e descrição das linhas)
    UNIQUE (fiscal_year, journal, number)
);
CREATE INDEX IF NOT EXISTS ix_entries_date ON entries(date);
CREATE INDEX IF NOT EXISTS ix_entries_seq ON entries(validated_seq);              -- v4: cadeia de hash e numeração
CREATE INDEX IF NOT EXISTS ix_entries_year ON entries(fiscal_year, status, date);  -- v4: relatórios por exercício

CREATE TABLE IF NOT EXISTS entry_lines (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    entry_id      INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
    line_no       INTEGER NOT NULL,
    account       TEXT NOT NULL REFERENCES accounts(code),
    third_party   INTEGER REFERENCES third_parties(id),
    description   TEXT,
    debit_cents   INTEGER NOT NULL DEFAULT 0 CHECK (debit_cents >= 0),
    credit_cents  INTEGER NOT NULL DEFAULT 0 CHECK (credit_cents >= 0),
    vat_code      TEXT REFERENCES vat_codes(code),
    vat_base_cents INTEGER,
    cost_center   TEXT
);
CREATE INDEX IF NOT EXISTS ix_lines_entry ON entry_lines(entry_id);
CREATE INDEX IF NOT EXISTS ix_lines_account ON entry_lines(account);

CREATE TABLE IF NOT EXISTS budgets (
    account      TEXT NOT NULL REFERENCES accounts(code),
    year         INTEGER NOT NULL,
    month        INTEGER NOT NULL CHECK (month BETWEEN 1 AND 12),
    amount_cents INTEGER NOT NULL,          -- valor esperado com o sinal natural (gastos e rendimentos positivos)
    PRIMARY KEY (account, year, month)
);

CREATE TABLE IF NOT EXISTS audit_log (
    id      INTEGER PRIMARY KEY AUTOINCREMENT,
    ts      TEXT NOT NULL DEFAULT (datetime('now')),
    action  TEXT NOT NULL,
    details TEXT,
    user    TEXT                                 -- v11: utilizador que fez a operação (vazio sem acessos configurados)
);
CREATE INDEX IF NOT EXISTS ix_audit_action ON audit_log(action, ts);              -- v4

CREATE TABLE IF NOT EXISTS import_log (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    ts        TEXT NOT NULL DEFAULT (datetime('now')),
    source    TEXT NOT NULL,
    filename  TEXT,
    summary   TEXT,
    content   BLOB
);

-- Documentos anexos aos lançamentos (esquema v2). O conteúdo fica dentro do ficheiro da empresa, para a cópia ser completa.
CREATE TABLE IF NOT EXISTS entry_attachments (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    entry_id   INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
    filename   TEXT NOT NULL,
    mime       TEXT NOT NULL,
    size       INTEGER NOT NULL,
    sha256     TEXT NOT NULL,
    content    BLOB NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS ix_attachments_entry ON entry_attachments(entry_id);

-- ---------------------------------------------------------------- reconciliação bancária (esquema v3)

CREATE TABLE IF NOT EXISTS bank_statements (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    account       TEXT NOT NULL REFERENCES accounts(code),   -- conta de depósitos (12x)
    filename      TEXT,
    imported_at   TEXT NOT NULL,
    date_from     TEXT,
    date_to       TEXT,
    opening_cents INTEGER,                                   -- saldo inicial do extrato (indicado ou deduzido da coluna saldo)
    lines         INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS bank_matches (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    account    TEXT NOT NULL,
    created_at TEXT NOT NULL,
    auto       INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS bank_lines (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    statement_id  INTEGER NOT NULL REFERENCES bank_statements(id) ON DELETE CASCADE,
    account       TEXT NOT NULL,
    date          TEXT NOT NULL,
    description   TEXT NOT NULL,
    reference     TEXT,
    amount_cents  INTEGER NOT NULL,                          -- positivo = entrada no banco, negativo = saída
    balance_cents INTEGER,                                   -- saldo indicado pelo banco após o movimento
    fingerprint   TEXT NOT NULL,                             -- evita importar o mesmo movimento duas vezes
    match_id      INTEGER REFERENCES bank_matches(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS ix_bank_lines_account ON bank_lines(account, date);
CREATE INDEX IF NOT EXISTS ix_bank_lines_fp ON bank_lines(account, fingerprint);

CREATE TABLE IF NOT EXISTS bank_match_ledger (
    match_id      INTEGER NOT NULL REFERENCES bank_matches(id) ON DELETE CASCADE,
    entry_line_id INTEGER NOT NULL UNIQUE REFERENCES entry_lines(id)
);

-- Vendas e documentos comerciais (esquema v5) -------------------------------------------------------------
-- Famílias de artigos definidas pelo utilizador (esquema v6), com IVA e conta de rendimentos sugeridos para os artigos novos.
CREATE TABLE IF NOT EXISTS item_families (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    name      TEXT NOT NULL UNIQUE,
    kind      TEXT NOT NULL DEFAULT 'P' CHECK (kind IN ('P','S')),
    vat_code  TEXT REFERENCES vat_codes(code),
    exemption TEXT,
    account   TEXT REFERENCES accounts(code),
    active    INTEGER NOT NULL DEFAULT 1
);

-- Artigos (produtos e serviços) escolhidos na emissão dos documentos. Preços sem IVA, em centavos.
CREATE TABLE IF NOT EXISTS items (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    code        TEXT NOT NULL UNIQUE,
    name        TEXT NOT NULL,
    kind        TEXT NOT NULL DEFAULT 'P' CHECK (kind IN ('P','S')),   -- Produto, Serviço
    unit        TEXT NOT NULL DEFAULT 'UN',
    price_cents INTEGER NOT NULL DEFAULT 0,
    vat_code    TEXT REFERENCES vat_codes(code),
    exemption   TEXT,                                                -- motivo de isenção (quando a taxa é 0)
    account     TEXT REFERENCES accounts(code),                      -- conta de rendimentos (71/72)
    barcode     TEXT,
    active      INTEGER NOT NULL DEFAULT 1,
    created_at  TEXT NOT NULL DEFAULT (datetime('now')),
    family_id   INTEGER REFERENCES item_families(id)              -- v6 (acrescentada por ALTER nos ficheiros v5)
);

-- Numeração: último número emitido por tipo de documento e série (a série por omissão é o ano).
CREATE TABLE IF NOT EXISTS doc_series (
    type        TEXT NOT NULL,
    series      TEXT NOT NULL,
    last_number INTEGER NOT NULL DEFAULT 0,
    last_date   TEXT,
    last_hash   TEXT,
    PRIMARY KEY (type, series)
);

CREATE TABLE IF NOT EXISTS sales_docs (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    type            TEXT NOT NULL,                     -- OR, PF, GE, GT, FT, FR, ND, NC, RC
    series          TEXT,
    number          INTEGER,                           -- atribuído na emissão, sem saltos
    doc_no          TEXT,                              -- "FT 2026/12"
    status          TEXT NOT NULL DEFAULT 'rascunho' CHECK (status IN ('rascunho','emitido','anulado')),
    date            TEXT NOT NULL,
    due_date        TEXT,                              -- vencimento (faturas) ou validade (orçamentos)
    third_party     INTEGER REFERENCES third_parties(id),
    customer_name   TEXT,                              -- dados do cliente no momento da emissão
    customer_nif    TEXT,
    customer_address TEXT,
    reference       TEXT,                              -- requisição / encomenda do cliente
    notes           TEXT,
    origin_id       INTEGER REFERENCES sales_docs(id), -- documento de origem (conversão, nota de crédito)
    payment_method  TEXT,
    cash_account    TEXT,                              -- v12: conta de caixa/banco escolhida (FR, TV, RC)
    withholding_cents INTEGER NOT NULL DEFAULT 0,      -- v13: retenção na fonte (faturas: total das linhas; recibos: valor retido)
    cash_cents      INTEGER,                           -- v13: recibos: valor efetivamente recebido em CVE (diferença de câmbio)
    fx_currency     TEXT,                              -- v13: moeda alternativa (informativa; o documento é sempre em CVE)
    fx_rate         TEXT,                              -- v13: câmbio (CVE por unidade da moeda)
    is_advance      INTEGER NOT NULL DEFAULT 0,        -- v13: fatura(-recibo) de adiantamento
    delivery_place  TEXT,                              -- guias: local de entrega / carga
    net_cents       INTEGER NOT NULL DEFAULT 0,
    discount_cents  INTEGER NOT NULL DEFAULT 0,
    vat_cents       INTEGER NOT NULL DEFAULT 0,
    total_cents     INTEGER NOT NULL DEFAULT 0,
    entry_id        INTEGER REFERENCES entries(id),    -- lançamento contabilístico gerado
    efatura_status  TEXT,                              -- e-Fatura: pendente / autorizado / rejeitado / erro / excluido
    recurring_id    INTEGER,                           -- v15: avença que gerou o documento
    iud             TEXT,                              -- e-Fatura (v8): identificador único do DFE (45 caracteres)
    efatura_message TEXT,                              -- última resposta / erro da e-Fatura
    efatura_at      TEXT,                              -- data/hora da última tentativa
    efatura_mode    INTEGER,                           -- 1 online, 2 offline (contingência)
    issue_reason    TEXT,                              -- NC/ND: motivo de emissão (IssueReasonCode)
    credit_manifest TEXT,                              -- v23: NC com IVA: manifestação do cliente (pendente / aceite / recusada), art. 8.º, n.º 2 do DL 79/2020
    credit_manifest_at TEXT,                           -- v23: data da manifestação
    hash            TEXT,
    prev_hash       TEXT,
    hash_v          INTEGER NOT NULL DEFAULT 1,        -- v12: versão do hash (2 inclui as linhas do documento)
    cancel_reason   TEXT,
    created_at      TEXT NOT NULL DEFAULT (datetime('now')),
    issued_at       TEXT,
    dpr_type        TEXT,                              -- v26: tipologia da DPR da retenção feita pelo cliente (senão a da empresa)
    UNIQUE (type, series, number)
);
CREATE INDEX IF NOT EXISTS ix_sales_type_date ON sales_docs(type, date);
CREATE INDEX IF NOT EXISTS ix_sales_party ON sales_docs(third_party);
CREATE INDEX IF NOT EXISTS ix_sales_origin ON sales_docs(origin_id);

CREATE TABLE IF NOT EXISTS sales_doc_lines (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    doc_id       INTEGER NOT NULL REFERENCES sales_docs(id) ON DELETE CASCADE,
    line_no      INTEGER NOT NULL,
    item_id      INTEGER REFERENCES items(id),
    code         TEXT,
    description  TEXT NOT NULL,
    qty_milli    INTEGER NOT NULL DEFAULT 1000,        -- quantidade × 1000 (3 casas decimais)
    unit         TEXT,
    price_cents  INTEGER NOT NULL DEFAULT 0,           -- preço unitário sem IVA
    discount_bp  INTEGER NOT NULL DEFAULT 0,           -- desconto em pontos base (1000 = 10%)
    vat_code     TEXT REFERENCES vat_codes(code),
    vat_rate_bp  INTEGER NOT NULL DEFAULT 0,
    exemption    TEXT,
    account      TEXT REFERENCES accounts(code),
    net_cents    INTEGER NOT NULL DEFAULT 0,
    vat_cents    INTEGER NOT NULL DEFAULT 0,
    withholding_bp INTEGER NOT NULL DEFAULT 0,          -- v13: taxa de retenção na fonte (IR) da linha
    line_type    TEXT NOT NULL DEFAULT 'N',             -- v13: N normal; D dedução de adiantamento (subtrai)
    advance_doc_id INTEGER REFERENCES sales_docs(id)    -- v13: fatura de adiantamento deduzida nesta linha
);
CREATE INDEX IF NOT EXISTS ix_sales_lines_doc ON sales_doc_lines(doc_id);

-- Recibos: que faturas / notas de débito cada recibo liquida.
CREATE TABLE IF NOT EXISTS sales_settlements (
    receipt_id   INTEGER NOT NULL REFERENCES sales_docs(id) ON DELETE CASCADE,
    invoice_id   INTEGER NOT NULL REFERENCES sales_docs(id),
    amount_cents INTEGER NOT NULL,
    PRIMARY KEY (receipt_id, invoice_id)
);
CREATE INDEX IF NOT EXISTS ix_settlements_invoice ON sales_settlements(invoice_id);

-- Associações livres entre documentos de venda (v10): ex. orçamento ↔ fatura feita à parte, cópia ↔ original.
-- Não altera valores nem a cadeia de integridade; a origem fiscal (notas, recibos, conversões) continua em origin_id.
CREATE TABLE IF NOT EXISTS sales_doc_links (
    a_id       INTEGER NOT NULL REFERENCES sales_docs(id) ON DELETE CASCADE,
    b_id       INTEGER NOT NULL REFERENCES sales_docs(id) ON DELETE CASCADE,
    created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    PRIMARY KEY (a_id, b_id),
    CHECK (a_id < b_id)
);
CREATE INDEX IF NOT EXISTS ix_links_b ON sales_doc_links(b_id);

-- v0.30: documentos de venda e fichas trazidos de outro programa (Vendus), com os valores de origem para comparar.
CREATE TABLE IF NOT EXISTS ext_docs (
    source       TEXT NOT NULL,                     -- vendus
    ext_id       TEXT NOT NULL,                     -- identificador no programa de origem
    type         TEXT NOT NULL,                     -- tipo no programa de origem (FT, FS, FR, NC, RG…)
    number       TEXT NOT NULL,
    date         TEXT NOT NULL,
    cancelled    INTEGER NOT NULL DEFAULT 0,
    gross_cents  INTEGER NOT NULL DEFAULT 0,        -- valores do programa de origem, sempre positivos (para comparar)
    net_cents    INTEGER,
    unpaid_cents INTEGER,                           -- por receber no programa de origem (NULL = não indicado)
    doc_id       INTEGER REFERENCES sales_docs(id), -- documento criado aqui
    state        TEXT NOT NULL DEFAULT 'pendente',  -- pendente, importado, erro, ignorado
    message      TEXT,                              -- erro, ou aviso num documento importado
    seen_at      TEXT NOT NULL,
    PRIMARY KEY (source, ext_id)
);
CREATE INDEX IF NOT EXISTS ix_ext_docs_doc ON ext_docs(doc_id) WHERE doc_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_ext_docs_number ON ext_docs(source, number);
CREATE TABLE IF NOT EXISTS ext_refs (
    source   TEXT NOT NULL,
    kind     TEXT NOT NULL,                         -- cliente, artigo
    ext_id   TEXT NOT NULL,
    local_id INTEGER NOT NULL,
    PRIMARY KEY (source, kind, ext_id)
);

-- Imobilizado (v11): fichas dos bens e depreciações/amortizações lançadas por exercício ------------------------
CREATE TABLE IF NOT EXISTS fixed_assets (
    id                   INTEGER PRIMARY KEY AUTOINCREMENT,
    code                 TEXT NOT NULL UNIQUE,                 -- IM0001…
    description          TEXT NOT NULL,
    category             TEXT NOT NULL,                        -- chave de Assets::CATEGORIES
    account              TEXT NOT NULL REFERENCES accounts(code), -- 43x (tangível) ou 44x (intangível)
    acquisition_date     TEXT NOT NULL,
    start_date           TEXT NOT NULL,                        -- entrada em funcionamento: início das depreciações
    cost_cents           INTEGER NOT NULL CHECK (cost_cents > 0),
    residual_cents       INTEGER NOT NULL DEFAULT 0,
    rate_bp              INTEGER NOT NULL CHECK (rate_bp > 0 AND rate_bp <= 10000), -- taxa anual (quotas constantes)
    prior_cents          INTEGER NOT NULL DEFAULT 0,           -- depreciações acumuladas antes de usar a aplicação
    prior_year           INTEGER,                              -- último exercício incluído em prior_cents
    third_party          INTEGER REFERENCES third_parties(id),
    supplier_doc         TEXT,
    location             TEXT,
    notes                TEXT,
    status               TEXT NOT NULL DEFAULT 'ativo' CHECK (status IN ('ativo','abatido')),
    disposal_date        TEXT,
    disposal_value_cents INTEGER,
    disposal_reason      TEXT,
    disposal_entry_id    INTEGER REFERENCES entries(id),
    created_at           TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE TABLE IF NOT EXISTS fixed_asset_depreciations (
    asset_id     INTEGER NOT NULL REFERENCES fixed_assets(id) ON DELETE CASCADE,
    year         INTEGER NOT NULL,
    amount_cents INTEGER NOT NULL,
    entry_id     INTEGER REFERENCES entries(id),
    PRIMARY KEY (asset_id, year)
);

-- Compras (esquema v7) -------------------------------------------------------------------------------------
-- Faturas de fornecedores (FC), faturas-recibo / despesas pagas no ato (FP), notas de crédito de fornecedores (NF) e
-- pagamentos (PG). O número interno (FC 2026/1) ordena o registo; supplier_doc é o número no documento do fornecedor.
CREATE TABLE IF NOT EXISTS purchase_docs (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    type           TEXT NOT NULL CHECK (type IN ('FC','FP','NF','PG')),
    series         TEXT,
    number         INTEGER,
    doc_no         TEXT,
    supplier_doc   TEXT,
    status         TEXT NOT NULL DEFAULT 'rascunho' CHECK (status IN ('rascunho','registado','anulado')),
    date           TEXT NOT NULL,
    due_date       TEXT,
    third_party    INTEGER REFERENCES third_parties(id),
    origin_id      INTEGER REFERENCES purchase_docs(id),
    payment_method TEXT,
    cash_account   TEXT,                                 -- v12: conta de caixa/banco escolhida (FP, PG)
    withholding_cents INTEGER NOT NULL DEFAULT 0,        -- v13: retenção na fonte (faturas: das linhas; pagamentos: valor retido)
    cash_cents     INTEGER,                              -- v13: pagamentos: valor efetivamente pago em CVE (diferença de câmbio)
    fx_currency    TEXT,                                 -- v13: moeda da fatura do fornecedor
    fx_rate        TEXT,                                 -- v13: câmbio usado no registo (CVE por unidade)
    fx_total_cents INTEGER,                              -- v13: total na moeda de origem (centésimos)
    notes          TEXT,
    net_cents      INTEGER NOT NULL DEFAULT 0,
    vat_cents      INTEGER NOT NULL DEFAULT 0,
    total_cents    INTEGER NOT NULL DEFAULT 0,
    entry_id       INTEGER REFERENCES entries(id),
    cancel_reason  TEXT,
    created_at     TEXT NOT NULL DEFAULT (datetime('now')),
    registered_at  TEXT,
    iud            TEXT,                                 -- v9: IUD do DFE quando importado da e-Fatura
    manifest_at    TEXT,                                 -- v23: nota de crédito recebida: data em que a empresa se manifestou na Plataforma
    dpr_type       TEXT,                                 -- v26: tipologia da DPR desta fatura (senão a do fornecedor)
    UNIQUE (type, series, number)
);
CREATE INDEX IF NOT EXISTS ix_purchase_party ON purchase_docs(third_party, date);
CREATE INDEX IF NOT EXISTS ix_purchase_origin ON purchase_docs(origin_id);

CREATE TABLE IF NOT EXISTS purchase_doc_lines (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    doc_id       INTEGER NOT NULL REFERENCES purchase_docs(id) ON DELETE CASCADE,
    line_no      INTEGER NOT NULL,
    item_id      INTEGER REFERENCES items(id),
    description  TEXT NOT NULL,
    qty_milli    INTEGER NOT NULL DEFAULT 1000,
    price_cents  INTEGER NOT NULL DEFAULT 0,
    discount_bp  INTEGER NOT NULL DEFAULT 0,
    vat_code     TEXT REFERENCES vat_codes(code),
    vat_rate_bp  INTEGER NOT NULL DEFAULT 0,
    account      TEXT NOT NULL REFERENCES accounts(code),   -- gasto (6), compras (31) ou investimento (43/44)
    net_cents    INTEGER NOT NULL DEFAULT 0,
    vat_cents    INTEGER NOT NULL DEFAULT 0,
    withholding_bp INTEGER NOT NULL DEFAULT 0           -- v13: taxa de retenção na fonte feita ao fornecedor
);
CREATE INDEX IF NOT EXISTS ix_purchase_lines_doc ON purchase_doc_lines(doc_id);

CREATE TABLE IF NOT EXISTS purchase_settlements (
    payment_id   INTEGER NOT NULL REFERENCES purchase_docs(id) ON DELETE CASCADE,
    invoice_id   INTEGER NOT NULL REFERENCES purchase_docs(id),
    amount_cents INTEGER NOT NULL,
    PRIMARY KEY (payment_id, invoice_id)
);
CREATE INDEX IF NOT EXISTS ix_purchase_settlements_invoice ON purchase_settlements(invoice_id);

-- Vista de movimentos validados (base de todos os relatórios e estatísticas)
CREATE VIEW IF NOT EXISTS v_movements AS
SELECT l.id AS line_id, e.id AS entry_id, e.fiscal_year, e.journal, e.number, e.date,
       CAST(substr(e.date, 6, 2) AS INTEGER) AS month,
       e.description AS entry_description, e.document, l.account, l.third_party,
       l.description, l.debit_cents, l.credit_cents, l.vat_code, l.vat_base_cents, l.cost_center,
       j.kind AS journal_kind
FROM entry_lines l
JOIN entries e ON e.id = l.entry_id
JOIN journals j ON j.code = e.journal
WHERE e.status = 'validado';

-- v13: pessoal (processamento salarial simplificado)
CREATE TABLE IF NOT EXISTS employees (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    name          TEXT NOT NULL,
    nif           TEXT,
    inps_number   TEXT,
    role          TEXT,
    base_cents    INTEGER NOT NULL DEFAULT 0,         -- vencimento base mensal
    allowance_cents INTEGER NOT NULL DEFAULT 0,       -- subsídios fixos mensais (alimentação, transporte…)
    allowance_taxable INTEGER NOT NULL DEFAULT 1,     -- os subsídios contam para a base do INPS e do IRPS (confirmar com o contabilista)
    irps_bp       INTEGER NOT NULL DEFAULT 0,         -- taxa de retenção de IRPS indicada para o trabalhador (modo 'taxa')
    irps_mode     TEXT NOT NULL DEFAULT 'tabela' CHECK (irps_mode IN ('tabela','taxa')), -- v14: fórmula de retenção ou taxa fixa
    start_date    TEXT,
    end_date      TEXT,
    iban          TEXT,
    email         TEXT,                               -- v14: para enviar o recibo
    active        INTEGER NOT NULL DEFAULT 1,
    notes         TEXT,
    contract_type TEXT NOT NULL DEFAULT 'sem_termo',  -- v18: sem_termo | termo | outro
    contract_end  TEXT,                               -- v18: fim do contrato a termo
    weekly_hours  INTEGER,                            -- v18: horas semanais (vazio = tempo inteiro, 44 h)
    dpr_type      TEXT NOT NULL DEFAULT 'A.1'         -- v25: tipologia na DPR (A.1 dependente, A.2 pensionista, A.3 isento, A.4 não residente, A.5 especial)
);
CREATE TABLE IF NOT EXISTS payroll_runs (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    year        INTEGER NOT NULL,
    month       INTEGER NOT NULL,
    date        TEXT NOT NULL,                        -- data do processamento (lançamento)
    status      TEXT NOT NULL DEFAULT 'rascunho' CHECK (status IN ('rascunho','lancado')),
    inps_employee_bp INTEGER NOT NULL DEFAULT 0,      -- taxas usadas (copiadas dos parâmetros no momento)
    inps_employer_bp INTEGER NOT NULL DEFAULT 0,
    entry_id    INTEGER REFERENCES entries(id),
    payment_entry_id INTEGER REFERENCES entries(id),
    irps_table  TEXT,                                 -- v14: tabela de retenção de IRPS usada (cópia JSON dos parâmetros)
    inps_payment_entry_id INTEGER REFERENCES entries(id), -- v14: pagamento ao INPS (obrigação do dia 15)
    irps_payment_entry_id INTEGER REFERENCES entries(id), -- v14: entrega do IRPS retido
    labour      TEXT,                                 -- v20: horas semanais e acréscimos copiados dos parâmetros (JSON)
    salary_due_date TEXT,                             -- v20: prazos guardados no lançamento (um feriado alterado depois não os muda)
    inps_due_date TEXT,
    irps_due_date TEXT,
    historic    INTEGER NOT NULL DEFAULT 0,           -- v27: 1 = recibos importados de um mês já lançado fora do Pessoal (sem lançamento próprio)
    created_at  TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (year, month)
);
CREATE TABLE IF NOT EXISTS payroll_lines (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    run_id        INTEGER NOT NULL REFERENCES payroll_runs(id) ON DELETE CASCADE,
    employee_id   INTEGER NOT NULL REFERENCES employees(id),
    base_cents    INTEGER NOT NULL DEFAULT 0,
    allowance_cents INTEGER NOT NULL DEFAULT 0,
    other_cents   INTEGER NOT NULL DEFAULT 0,         -- outros abonos (horas extra, prémios)
    absence_cents INTEGER NOT NULL DEFAULT 0,         -- faltas (desconto no ilíquido)
    gross_cents   INTEGER NOT NULL DEFAULT 0,
    inps_employee_cents INTEGER NOT NULL DEFAULT 0,
    irps_cents    INTEGER NOT NULL DEFAULT 0,
    irps_manual   INTEGER NOT NULL DEFAULT 0,          -- 1 = IRPS indicado à mão; 0 = pela taxa da ficha
    other_deductions_cents INTEGER NOT NULL DEFAULT 0,
    net_cents     INTEGER NOT NULL DEFAULT 0,
    inps_employer_cents INTEGER NOT NULL DEFAULT 0,
    inps_base_cents INTEGER NOT NULL DEFAULT 0,       -- v14: base de incidência do INPS
    irps_base_cents INTEGER NOT NULL DEFAULT 0,       -- v14: base do IRPS do mês
    irps_separate_base_cents INTEGER NOT NULL DEFAULT 0, -- v14: abonos com retenção autónoma (férias, Natal, prémios)
    notes         TEXT,
    days          INTEGER,                            -- v18: dias de contrato no mês (vazio = mês completo)
    month_days    INTEGER,                            -- v18: dias do mês usados na proporção
    absence_manual_cents INTEGER NOT NULL DEFAULT 0,  -- v20: faltas indicadas em valor (as registadas somam-se)
    hourly_cents  INTEGER,                            -- v20: valor-hora usado (art. 210.º)
    absence_detail TEXT,                              -- v20: JSON das faltas descontadas (para o recibo)
    separate_detail TEXT,                             -- v25: JSON da retenção autónoma por tipo de abono [{item_id, amount_cents, irps_cents, inps_cents}]
    UNIQUE (run_id, employee_id)
);

-- v14: tipos de abono com a incidência de INPS e IRPS (a confirmar com o contabilista)
CREATE TABLE IF NOT EXISTS payroll_items (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    code          TEXT NOT NULL UNIQUE,
    name          TEXT NOT NULL,
    inps          INTEGER NOT NULL DEFAULT 1,         -- conta para a base do INPS
    irps          INTEGER NOT NULL DEFAULT 1,         -- conta para a base do IRPS
    irps_separate INTEGER NOT NULL DEFAULT 0,         -- retenção autónoma (não somada ao mês)
    active        INTEGER NOT NULL DEFAULT 1,
    sort          INTEGER NOT NULL DEFAULT 0,
    prorate       INTEGER NOT NULL DEFAULT 1,         -- v18: proporcional aos dias na admissão e na saída
    min_base_bp   INTEGER,                            -- v18: mínimo legal em % da base (isenção de horário 20%, nocturno 25%)
    hourly        INTEGER NOT NULL DEFAULT 1,         -- v20: conta para a retribuição do valor-hora (abonos regulares, art. 199.º)
    dpr_period    TEXT                                -- v25: linha própria na DPR (13 Natal, 14 prémio de produtividade, 15 férias)
);
CREATE TABLE IF NOT EXISTS employee_items (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id   INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
    item_id       INTEGER NOT NULL REFERENCES payroll_items(id),
    amount_cents  INTEGER NOT NULL DEFAULT 0,
    UNIQUE (employee_id, item_id)
);
CREATE TABLE IF NOT EXISTS payroll_line_items (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    line_id       INTEGER NOT NULL REFERENCES payroll_lines(id) ON DELETE CASCADE,
    item_id       INTEGER REFERENCES payroll_items(id),
    name          TEXT NOT NULL,                      -- cópia no momento
    amount_cents  INTEGER NOT NULL DEFAULT 0,
    inps          INTEGER NOT NULL DEFAULT 1,
    irps          INTEGER NOT NULL DEFAULT 1,
    irps_separate INTEGER NOT NULL DEFAULT 0,
    source        TEXT,                               -- v20: vazio = indicado à mão; horas_extra | complemento = gerado dos registos
    minutes       INTEGER,                            -- v20: horas extra (minutos), para o recibo
    hourly_cents  INTEGER,                            -- v20: valor-hora usado (art. 210.º)
    uplift_bp     INTEGER                             -- v20: acréscimo aplicado (arts. 207.º a 209.º)
);
CREATE INDEX IF NOT EXISTS ix_payroll_line_items ON payroll_line_items(line_id);

-- v18: descontos de cada linha por tipo (art. 203.º do Código Laboral); a soma fica em payroll_lines.other_deductions_cents
CREATE TABLE IF NOT EXISTS payroll_deductions (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    line_id       INTEGER NOT NULL REFERENCES payroll_lines(id) ON DELETE CASCADE,
    kind          TEXT NOT NULL,                      -- judicial | indemnizacao | multa | servico | adiantamento | outro
    description   TEXT,
    reference     TEXT,                               -- adiantamento: documento assinado pelo trabalhador
    amount_cents  INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS ix_payroll_deductions ON payroll_deductions(line_id);

-- v15: avenças (faturas recorrentes) e lembretes de cobrança
CREATE TABLE IF NOT EXISTS sales_recurring (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    name            TEXT NOT NULL,                      -- ex.: "Avença de contabilidade"
    third_party     INTEGER NOT NULL REFERENCES third_parties(id),
    doc_type        TEXT NOT NULL DEFAULT 'FT',         -- FT ou FR
    lines           TEXT NOT NULL,                      -- JSON: item_id, description, qty, price, discount, vat_code, exemption, withholding
    frequency       INTEGER NOT NULL DEFAULT 1,         -- meses entre faturas: 1, 2, 3, 6, 12
    day             INTEGER NOT NULL DEFAULT 1,         -- dia do mês da fatura (31 = último dia)
    next_date       TEXT NOT NULL,                      -- próxima fatura (início do período faturado)
    end_date        TEXT,                               -- última data a faturar (vazio = sem fim)
    due_days        INTEGER,                            -- prazo de pagamento em dias (vazio = o do tipo de documento)
    payment_method  TEXT,
    notes           TEXT,                               -- observações; aceita {mes}, {ano} e {periodo}
    total_cents     INTEGER NOT NULL DEFAULT 0,         -- total de cada fatura (com IVA), calculado ao gravar
    active          INTEGER NOT NULL DEFAULT 1,
    last_doc_id     INTEGER REFERENCES sales_docs(id) ON DELETE SET NULL,
    created_at      TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS ix_recurring_next ON sales_recurring(active, next_date);
CREATE TABLE IF NOT EXISTS sales_reminders (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    third_party     INTEGER NOT NULL REFERENCES third_parties(id),
    date            TEXT NOT NULL,
    level           INTEGER NOT NULL DEFAULT 1,         -- 1 aviso amigável, 2 segundo aviso, 3 último aviso
    channel         TEXT NOT NULL DEFAULT 'email',      -- email ou carta
    docs            TEXT NOT NULL,                      -- JSON: documentos em atraso nesse dia
    total_cents     INTEGER NOT NULL DEFAULT 0,
    user            TEXT,
    created_at      TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS ix_reminders_party ON sales_reminders(third_party, date);
-- v16: notificações da empresa. Eventos (ex.: fatura emitida por outro utilizador) e avisos de estado (ex.: faturas
-- vencidas), que se fecham sozinhos (resolved_at) quando o estado deixa de ser verdade. A chave evita repetições.
CREATE TABLE IF NOT EXISTS notifications (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    key             TEXT,                               -- ex.: 'estado:faturas-vencidas'; NULL nos eventos sem repetição
    kind            TEXT NOT NULL,                      -- evento | estado
    type            TEXT NOT NULL,                      -- ex.: venda.emitida, efatura.recebidos, copia.falhou
    severity        TEXT NOT NULL DEFAULT 'info',       -- info | atencao | urgente
    title           TEXT NOT NULL,
    body            TEXT,
    link            TEXT,                               -- rota dentro da empresa, ex.: 'vendas/12'
    roles           TEXT,                               -- perfis que a veem (ex.: 'admin'); NULL = todos
    actor           TEXT,                               -- quem causou o evento (não é notificado)
    created_at      TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    updated_at      TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    resolved_at     TEXT                                -- aviso de estado que deixou de ser verdade
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_notifications_key ON notifications(key) WHERE key IS NOT NULL AND resolved_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_notifications_created ON notifications(created_at);
CREATE TABLE IF NOT EXISTS notification_states (
    notification_id INTEGER NOT NULL REFERENCES notifications(id) ON DELETE CASCADE,
    user            TEXT NOT NULL,                      -- utilizador ('' quando não há utilizadores)
    read_at         TEXT,
    deleted_at      TEXT,
    PRIMARY KEY (notification_id, user)
);

-- v17: regras fiscais com data de vigência (taxas de INPS e IRPC, tabela de retenção de IRPS, salário mínimo).
-- Cada regra vale de valid_from a valid_to (NULL = sem fim); o código pede a regra pela data do documento ou do período.
-- As regras nunca se apagam por uma atualização: um pacote da IDEIA (resources/regras/*.json) só acrescenta regras
-- depois de o contabilista as confirmar (origin = 'pacote:<id>').
CREATE TABLE IF NOT EXISTS fiscal_rules (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    key         TEXT NOT NULL,
    valid_from  TEXT NOT NULL,                 -- 'AAAA-MM-DD' ('0000-01-01' = desde sempre)
    valid_to    TEXT,                          -- último dia (NULL = sem fim)
    value       TEXT NOT NULL,                 -- JSON
    source      TEXT,                          -- fonte legal
    origin      TEXT NOT NULL DEFAULT 'manual',
    created_by  TEXT,
    created_at  TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_fiscal_rules ON fiscal_rules(key, valid_from);

-- v19: sócios e capital (Código das Sociedades Comerciais, arts. 185.º, 237.º; registo simples, não substitui o livro de
-- registo de ações das SA) e aplicação de resultados (arts. 40.º, 41.º, 183.º, 184.º, 252.º, 254.º).
CREATE TABLE IF NOT EXISTS partners (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    name          TEXT NOT NULL,
    nif           TEXT,
    third_party   INTEGER REFERENCES third_parties(id),   -- terceiro (marcado como parte relacionada) para os dividendos
    shares        INTEGER,                                -- n.º de ações (SA); NULL numa quota
    nominal_cents INTEGER NOT NULL CHECK (nominal_cents > 0),  -- valor nominal da quota ou do conjunto das ações
    paid_cents    INTEGER NOT NULL DEFAULT 0 CHECK (paid_cents >= 0),
    since         TEXT,                                   -- data de entrada (contrato ou aquisição)
    until         TEXT,                                   -- data de saída (NULL = sócio atual)
    notes         TEXT
);
CREATE TABLE IF NOT EXISTS profit_allocations (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    year                INTEGER NOT NULL,                 -- exercício cujo resultado se aplica
    date                TEXT NOT NULL,                    -- data da deliberação
    minutes             TEXT,                             -- ata (n.º ou referência)
    profit_cents        INTEGER NOT NULL,
    losses_cents        INTEGER NOT NULL DEFAULT 0,       -- prejuízos transitados cobertos
    legal_reserve_cents INTEGER NOT NULL DEFAULT 0,
    other_reserves_cents INTEGER NOT NULL DEFAULT 0,
    dividends_cents     INTEGER NOT NULL DEFAULT 0,
    retained_cents      INTEGER NOT NULL DEFAULT 0,       -- fica em resultados transitados
    below_min_reason    TEXT,                             -- cláusula ou deliberação para dividendo abaixo do mínimo
    entry_id            INTEGER REFERENCES entries(id),
    created_at          TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS ix_profit_alloc_year ON profit_allocations(year);

-- v20: Pessoal, fase B1 (Código Laboral). Feriados oficiais com histórico (nada se apaga: retirar marca removed_at;
-- mudar a data cria um registo novo que substitui o antigo), calendário de trabalho da empresa por versões (vigente_de),
-- feriados em que a empresa trabalha, registo de faltas e de horas extra (ligados à linha do processamento onde entraram).
CREATE TABLE IF NOT EXISTS holidays (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    date          TEXT NOT NULL,
    name          TEXT NOT NULL,
    scope         TEXT NOT NULL DEFAULT 'nacional',   -- nacional | municipal
    origin        TEXT NOT NULL DEFAULT 'manual',     -- manual | sugerido (lista publicada, confirmada pelo utilizador)
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    created_by    TEXT,
    removed_at    TEXT,
    removed_by    TEXT,
    reason        TEXT,                               -- motivo da remoção ou da alteração
    replaces_id   INTEGER REFERENCES holidays(id)     -- alteração de data: o registo novo aponta para o antigo
);
CREATE INDEX IF NOT EXISTS ix_holidays_date ON holidays(date);
CREATE TABLE IF NOT EXISTS work_calendar (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    valid_from    TEXT NOT NULL UNIQUE,               -- 0000-01-01 = desde sempre
    weekdays      TEXT NOT NULL DEFAULT '1,2,3,4,5',  -- dias da semana em que a empresa trabalha (1 = segunda … 7 = domingo)
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    created_by    TEXT
);
CREATE TABLE IF NOT EXISTS holiday_work (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    date          TEXT NOT NULL,                      -- feriado em que a empresa trabalha (conta como dia útil para faltas e férias)
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    created_by    TEXT,
    removed_at    TEXT,
    removed_by    TEXT
);
CREATE INDEX IF NOT EXISTS ix_holiday_work_date ON holiday_work(date);
CREATE TABLE IF NOT EXISTS employee_absences (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id   INTEGER NOT NULL REFERENCES employees(id),
    kind          TEXT NOT NULL,                      -- tipo (Payroll::ABSENCE_KINDS)
    date_from     TEXT NOT NULL,
    date_to       TEXT NOT NULL,
    minutes       INTEGER,                            -- ausência de parte do dia (só num dia); vazio = dias completos
    workdays      INTEGER NOT NULL DEFAULT 0,         -- dias de trabalho contados (guardados: um feriado alterado depois não os muda)
    excluded      TEXT,                               -- JSON: datas do intervalo que não contaram (descanso, feriado)
    total_minutes INTEGER NOT NULL DEFAULT 0,         -- minutos de trabalho em falta
    certificate   INTEGER NOT NULL DEFAULT 0,         -- doença: com atestado ou declaração
    leave_swap    INTEGER NOT NULL DEFAULT 0,         -- v21: falta trocada por dias de férias a pedido do trabalhador (art. 191.º): não desconta
    inps_subsidy_cents INTEGER,                       -- baixa/maternidade: subsídio do INPS indicado (para o complemento)
    notes         TEXT,
    line_id       INTEGER REFERENCES payroll_lines(id) ON DELETE SET NULL, -- linha do processamento onde entrou
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    created_by    TEXT
);
CREATE INDEX IF NOT EXISTS ix_absences_employee ON employee_absences(employee_id, date_from);
CREATE TABLE IF NOT EXISTS employee_overtime (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id   INTEGER NOT NULL REFERENCES employees(id),
    date          TEXT NOT NULL,
    minutes       INTEGER NOT NULL,
    night         INTEGER NOT NULL DEFAULT 0,         -- feito entre as 22 h e as 6 h (acréscimo nocturno, cumulativo)
    day_type      TEXT NOT NULL,                      -- util | descanso | feriado (guardado no registo)
    notes         TEXT,
    line_id       INTEGER REFERENCES payroll_lines(id) ON DELETE SET NULL,
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    created_by    TEXT
);
CREATE INDEX IF NOT EXISTS ix_overtime_employee ON employee_overtime(employee_id, date);

-- v21: Pessoal, fase B2. Acertos do saldo de férias de cada trabalhador e ano: saldo inicial (antes de usar o programa),
-- dias pagos em dinheiro (art. 54.º) e outros acertos. O direito, o gozado e o transitado são calculados (Leave).
CREATE TABLE IF NOT EXISTS leave_adjustments (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id   INTEGER NOT NULL REFERENCES employees(id),
    year          INTEGER NOT NULL,
    kind          TEXT NOT NULL,                      -- inicial | gozado | dinheiro | ajuste
    days          INTEGER NOT NULL,                   -- dias úteis (+ acrescenta ao saldo; dinheiro e ajustes negativos tiram)
    notes         TEXT,
    created_at    TEXT NOT NULL DEFAULT (datetime('now')),
    created_by    TEXT
);
CREATE INDEX IF NOT EXISTS ix_leave_adj ON leave_adjustments(employee_id, year);

-- v22: fecho do mês (Pessoal fase C). Marcações manuais da lista de verificação de cada mês; os itens automáticos
-- (vendas, avenças, bancos, salários, INPS e IRPS, IVA) são calculados (MonthClose). Itens livres em meta month_close_custom.
CREATE TABLE IF NOT EXISTS month_close (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    year          INTEGER NOT NULL,
    month         INTEGER NOT NULL,
    item          TEXT NOT NULL,
    done_by       TEXT,
    done_at       TEXT NOT NULL,
    note          TEXT,
    UNIQUE (year, month, item)
);

-- v23: DL 79/2020 (regime jurídico da fatura eletrónica).
-- Art. 10.º e 11.º: XML dos documentos emitidos (o enviado e, quando se obtém, o assinado e autorizado) e dos recebidos,
-- conservados sem alterações. Só se acrescentam linhas: os gatilhos recusam alterar ou apagar. O SHA-256 entra na
-- verificação de integridade (Integrity). Sem chaves estrangeiras: o XML recebido fica mesmo que a compra (rascunho) seja apagada.
CREATE TABLE IF NOT EXISTS efatura_files (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    direction       TEXT NOT NULL CHECK (direction IN ('emitido','recebido')),
    kind            TEXT NOT NULL CHECK (kind IN ('enviado','assinado','recebido')),
    sales_doc_id    INTEGER,                           -- documento de venda (emitidos)
    purchase_doc_id INTEGER,                           -- compra criada a partir do DFE (recebidos)
    iud             TEXT,
    file_name       TEXT,
    xml             BLOB NOT NULL,                     -- bytes exatamente como foram enviados ou recebidos
    sha256          TEXT NOT NULL,
    response        TEXT,                              -- resposta da e-Fatura ao envio
    source          TEXT NOT NULL,                     -- envio, middleware, plataforma (carregado pelo utilizador), recebidos
    created_at      TEXT NOT NULL DEFAULT (datetime('now')),
    created_by      TEXT
);
CREATE INDEX IF NOT EXISTS ix_efatura_files_sale ON efatura_files(sales_doc_id);
CREATE INDEX IF NOT EXISTS ix_efatura_files_purchase ON efatura_files(purchase_doc_id);
CREATE INDEX IF NOT EXISTS ix_efatura_files_iud ON efatura_files(iud);
CREATE TRIGGER IF NOT EXISTS efatura_files_no_update BEFORE UPDATE ON efatura_files
BEGIN SELECT RAISE(ABORT, 'Os ficheiros da e-Fatura não podem ser alterados (DL 79/2020, art. 10.º).'); END;
CREATE TRIGGER IF NOT EXISTS efatura_files_no_delete BEFORE DELETE ON efatura_files
BEGIN SELECT RAISE(ABORT, 'Os ficheiros da e-Fatura não podem ser apagados (DL 79/2020, art. 10.º).'); END;

-- v23: art. 9.º, n.º 2, c): com a integridade quebrada o programa deixa de poder ser usado (só leitura) até haver um
-- relato técnico do produtor. Cada incidente guarda o que falhou, o relatório enviado e o relato que desbloqueou.
CREATE TABLE IF NOT EXISTS integrity_incidents (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    detected_at     TEXT NOT NULL,
    details         TEXT NOT NULL,                     -- JSON: falhas (chave, descrição, registo)
    report_at       TEXT,                              -- último relatório técnico descarregado para enviar ao produtor
    producer_ref    TEXT,                              -- referência do relato técnico do produtor
    producer_text   TEXT,                              -- conclusões do relato
    producer_file   BLOB,
    producer_file_name TEXT,
    resolved_at     TEXT,
    resolved_by     TEXT
);

-- v25: Declaração Periódica de Rendimentos (DPR) exportada em XML para o Porton di Nos Ilha (especificação DCI V07).
-- Cada exportação fica guardada tal como foi gerada (os ficheiros entregues e os totais).
CREATE TABLE IF NOT EXISTS dpr_declarations (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    year            INTEGER NOT NULL,
    month           INTEGER NOT NULL,
    dec             INTEGER NOT NULL,                  -- 1 no prazo, 2 fora do prazo, 4 substituição
    issued_on       TEXT NOT NULL,                     -- data de emissão (dt_emissao)
    tax_office      TEXT NOT NULL,                     -- código da repartição de finanças (cd_af)
    g1              INTEGER NOT NULL DEFAULT 0,        -- retenções da categoria A (escudos)
    total           INTEGER NOT NULL DEFAULT 0,        -- total a pagar (escudos)
    lines           INTEGER NOT NULL DEFAULT 0,
    notes           TEXT,
    xml_mod         TEXT NOT NULL,
    xml_sal         TEXT NOT NULL,                     -- vazio quando a declaração não tem anexo de salários (v26)
    created_at      TEXT NOT NULL DEFAULT (datetime('now')),
    created_by      TEXT,
    g2              INTEGER NOT NULL DEFAULT 0,        -- v26: categorias B, C, D, D (pessoas coletivas), E e TEU (anexo de fornecedores)
    g3              INTEGER NOT NULL DEFAULT 0,
    g4              INTEGER NOT NULL DEFAULT 0,
    g5              INTEGER NOT NULL DEFAULT 0,
    g6              INTEGER NOT NULL DEFAULT 0,
    g7              INTEGER NOT NULL DEFAULT 0,
    for_lines       INTEGER NOT NULL DEFAULT 0,        -- v26: linhas dos anexos de fornecedores e de clientes
    cli_lines       INTEGER NOT NULL DEFAULT 0,
    cli_total       INTEGER NOT NULL DEFAULT 0,        -- v26: retenções sofridas (anexo de clientes; não entram no total a pagar)
    xml_for         TEXT,
    xml_cli         TEXT
);
CREATE INDEX IF NOT EXISTS ix_dpr_period ON dpr_declarations(year, month);
