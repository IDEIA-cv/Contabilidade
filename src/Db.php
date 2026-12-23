<?php
declare(strict_types=1);

namespace Ideia;

use PDO;

/**
 * Ligação ao ficheiro de uma empresa (.ideia = base SQLite).
 */
final class Db
{
    public const SCHEMA_VERSION = 27;

    /**
     * v24: proteções na própria base de dados (revisão de qualidade v0.25). Lançamentos validados e documentos de venda
     * emitidos ou anulados não mudam nem se apagam: um erro do programa que o tentasse falha logo, em vez de só ser
     * apanhado mais tarde pela cadeia de integridade. Só ficam livres as ligações e estados que mudam depois
     * (estorno, pagamento, e-Fatura, anulação). Índices nas chaves estrangeiras usadas em listas e ao apagar.
     */
    private const GUARDS_V24 = <<<'SQL'
CREATE TRIGGER IF NOT EXISTS entries_validated_no_update BEFORE UPDATE ON entries
WHEN OLD.status = 'validado' AND (NEW.status IS NOT OLD.status OR NEW.fiscal_year IS NOT OLD.fiscal_year OR NEW.journal IS NOT OLD.journal
    OR NEW.number IS NOT OLD.number OR NEW.date IS NOT OLD.date OR NEW.description IS NOT OLD.description OR NEW.document IS NOT OLD.document
    OR NEW.total_cents IS NOT OLD.total_cents OR NEW.validated_at IS NOT OLD.validated_at OR NEW.validated_seq IS NOT OLD.validated_seq
    OR NEW.hash IS NOT OLD.hash OR NEW.prev_hash IS NOT OLD.prev_hash OR NEW.hash_v IS NOT OLD.hash_v)
BEGIN SELECT RAISE(ABORT, 'Lançamento validado: não pode ser alterado (use o estorno).'); END;
CREATE TRIGGER IF NOT EXISTS entries_validated_no_delete BEFORE DELETE ON entries WHEN OLD.status = 'validado'
BEGIN SELECT RAISE(ABORT, 'Lançamento validado: não pode ser apagado (use o estorno).'); END;
CREATE TRIGGER IF NOT EXISTS entry_lines_validated_no_insert BEFORE INSERT ON entry_lines
WHEN (SELECT status FROM entries WHERE id = NEW.entry_id) = 'validado'
BEGIN SELECT RAISE(ABORT, 'Lançamento validado: não pode ser alterado (use o estorno).'); END;
CREATE TRIGGER IF NOT EXISTS entry_lines_validated_no_update BEFORE UPDATE ON entry_lines
WHEN (SELECT status FROM entries WHERE id = OLD.entry_id) = 'validado'
BEGIN SELECT RAISE(ABORT, 'Lançamento validado: não pode ser alterado (use o estorno).'); END;
CREATE TRIGGER IF NOT EXISTS entry_lines_validated_no_delete BEFORE DELETE ON entry_lines
WHEN (SELECT status FROM entries WHERE id = OLD.entry_id) = 'validado'
BEGIN SELECT RAISE(ABORT, 'Lançamento validado: não pode ser alterado (use o estorno).'); END;
CREATE TRIGGER IF NOT EXISTS sales_issued_no_update BEFORE UPDATE ON sales_docs
WHEN OLD.status <> 'rascunho' AND (NEW.status = 'rascunho' OR NEW.type IS NOT OLD.type OR NEW.series IS NOT OLD.series OR NEW.number IS NOT OLD.number
    OR NEW.doc_no IS NOT OLD.doc_no OR NEW.date IS NOT OLD.date OR NEW.third_party IS NOT OLD.third_party OR NEW.customer_name IS NOT OLD.customer_name
    OR NEW.customer_nif IS NOT OLD.customer_nif OR NEW.net_cents IS NOT OLD.net_cents OR NEW.discount_cents IS NOT OLD.discount_cents
    OR NEW.vat_cents IS NOT OLD.vat_cents OR NEW.total_cents IS NOT OLD.total_cents OR NEW.withholding_cents IS NOT OLD.withholding_cents
    OR NEW.hash IS NOT OLD.hash OR NEW.prev_hash IS NOT OLD.prev_hash)
BEGIN SELECT RAISE(ABORT, 'Documento emitido: não pode ser alterado (emita uma nota de crédito ou anule).'); END;
CREATE TRIGGER IF NOT EXISTS sales_issued_no_delete BEFORE DELETE ON sales_docs WHEN OLD.status <> 'rascunho'
BEGIN SELECT RAISE(ABORT, 'Documento emitido: não pode ser apagado.'); END;
CREATE TRIGGER IF NOT EXISTS sales_lines_issued_no_insert BEFORE INSERT ON sales_doc_lines
WHEN (SELECT status FROM sales_docs WHERE id = NEW.doc_id) <> 'rascunho'
BEGIN SELECT RAISE(ABORT, 'Documento emitido: não pode ser alterado (emita uma nota de crédito ou anule).'); END;
CREATE TRIGGER IF NOT EXISTS sales_lines_issued_no_update BEFORE UPDATE ON sales_doc_lines
WHEN (SELECT status FROM sales_docs WHERE id = OLD.doc_id) <> 'rascunho'
BEGIN SELECT RAISE(ABORT, 'Documento emitido: não pode ser alterado (emita uma nota de crédito ou anule).'); END;
CREATE TRIGGER IF NOT EXISTS sales_lines_issued_no_delete BEFORE DELETE ON sales_doc_lines
WHEN (SELECT status FROM sales_docs WHERE id = OLD.doc_id) <> 'rascunho'
BEGIN SELECT RAISE(ABORT, 'Documento emitido: não pode ser alterado (emita uma nota de crédito ou anule).'); END;
CREATE INDEX IF NOT EXISTS ix_lines_party ON entry_lines(third_party) WHERE third_party IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_entries_reverses ON entries(reverses) WHERE reverses IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_bank_lines_statement ON bank_lines(statement_id);
CREATE INDEX IF NOT EXISTS ix_bank_lines_match ON bank_lines(match_id) WHERE match_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_bank_match_ledger_match ON bank_match_ledger(match_id);
CREATE INDEX IF NOT EXISTS ix_sales_entry ON sales_docs(entry_id) WHERE entry_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_sales_lines_item ON sales_doc_lines(item_id) WHERE item_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_purchases_entry ON purchase_docs(entry_id) WHERE entry_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_purchase_lines_item ON purchase_doc_lines(item_id) WHERE item_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_items_family ON items(family_id) WHERE family_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_depreciations_entry ON fixed_asset_depreciations(entry_id) WHERE entry_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_payroll_runs_entry ON payroll_runs(entry_id) WHERE entry_id IS NOT NULL;
SQL;

    public PDO $pdo;
    public string $path;

    public function __construct(string $path, bool $create = false)
    {
        if (!$create && !is_file($path)) {
            throw new UserError('Ficheiro da empresa não encontrado.');
        }
        $this->path = $path;
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        // journal DELETE (não WAL): o ficheiro fica sempre completo e pode ser copiado sem ficheiros -wal/-shm
        $this->pdo->exec('PRAGMA journal_mode = DELETE');
        $this->pdo->exec('PRAGMA synchronous = FULL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        if ($create) {
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
            $this->setMeta('app', 'IDEIA Contabilidade');
        }
        $this->migrate();
    }

    private function migrate(): void
    {
        $v = (int) ($this->meta('schema_version') ?? 0);
        if ($v > self::SCHEMA_VERSION) {
            throw new UserError('Este ficheiro foi criado por uma versão mais recente da aplicação. Atualize a aplicação.');
        }
        if ($v < self::SCHEMA_VERSION) {
            // antes de mudar o esquema fica uma cópia verificada do ficheiro como estava (para voltar atrás se for preciso);
            // a migração corre numa só transação: ou fica toda feita, ou o ficheiro fica como estava
            $this->backupBeforeMigration($v);
            $this->transaction(function (): void {
                $now = (int) ($this->meta('schema_version') ?? 0); // outro pedido pode ter migrado entretanto
                if ($now < self::SCHEMA_VERSION) {
                    $this->migrateFrom($now);
                }
            });
        }
        $this->ensureIndexes();
    }

    /**
     * Cópia do ficheiro antes de uma migração de esquema: <cópias>/<empresa>_antes-esquema-v15-v16_<data>.ideia.
     * Só para ficheiros da pasta de dados (não para ficheiros temporários, ex.: uma cópia a restaurar). Se a cópia
     * falhar, a migração não corre (o ficheiro fica como estava e o erro é mostrado).
     */
    private function backupBeforeMigration(int $from): void
    {
        $dir = realpath(dirname($this->path));
        $data = realpath(Companies::dataDir());
        if ($dir === false || $data === false || $dir !== $data) {
            return;
        }
        $id = basename($this->path, '.ideia');
        $backupDir = (string) Config::get('backup_dir', $data . '/backups');
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            throw new UserError("Não foi possível criar a pasta de cópias ({$backupDir}) antes de atualizar o ficheiro da empresa.");
        }
        $prefix = $backupDir . '/' . $id . '_antes-esquema-v' . $from . '-v' . self::SCHEMA_VERSION . '_';
        if (glob($prefix . '*.ideia')) {
            return; // já existe (dois pedidos ao mesmo tempo, ou uma migração anterior interrompida)
        }
        $target = $prefix . date('Ymd_His') . '.ideia';
        self::vacuumInto($this->pdo, $target);
    }

    /**
     * Cópia consistente do ficheiro aberto (VACUUM INTO) verificada com integrity_check numa ligação à parte
     * (não se abre a cópia com Db, para não a migrar).
     */
    public static function vacuumInto(PDO $pdo, string $target): void
    {
        if (is_file($target)) {
            throw new UserError('Já existe um ficheiro com o nome da cópia: ' . basename($target));
        }
        $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
        if (!self::fileIntegrityOk($target)) {
            @unlink($target);
            throw new UserError('A cópia de segurança falhou a verificação de integridade.');
        }
    }

    /** integrity_check de um ficheiro SQLite, sem migrações nem alterações. */
    public static function fileIntegrityOk(string $file): bool
    {
        try {
            $p = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $ok = $p->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
            $p = null;
            return $ok;
        } catch (\Throwable) {
            return false;
        }
    }

    private function migrateFrom(int $v): void
    {
        if ($v < 11) {
            // v2: anexos; v3: reconciliação bancária; v4: índices; v5: vendas; v6: famílias de artigos; v7: compras;
            // v8: e-Fatura (IUD, estado da comunicação, motivo das notas); v9: IUD dos documentos de compra recebidos;
            // v10: associações entre documentos de venda (sales_doc_links); v11: imobilizado e autor no registo de auditoria.
            // O esquema só usa CREATE ... IF NOT EXISTS, por isso reaplicá-lo acrescenta apenas o que falta.
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            // colunas novas em tabelas que já existiam
            $cols = array_column($this->all('PRAGMA table_info(items)'), 'name');
            if (!in_array('family_id', $cols, true)) {
                $this->pdo->exec('ALTER TABLE items ADD COLUMN family_id INTEGER REFERENCES item_families(id)');
            }
            $cols = array_column($this->all('PRAGMA table_info(sales_docs)'), 'name');
            foreach (['iud' => 'TEXT', 'efatura_message' => 'TEXT', 'efatura_at' => 'TEXT', 'efatura_mode' => 'INTEGER', 'issue_reason' => 'TEXT'] as $c => $t) {
                if (!in_array($c, $cols, true)) {
                    $this->pdo->exec("ALTER TABLE sales_docs ADD COLUMN $c $t");
                }
            }
            $cols = array_column($this->all('PRAGMA table_info(purchase_docs)'), 'name');
            if (!in_array('iud', $cols, true)) {
                $this->pdo->exec('ALTER TABLE purchase_docs ADD COLUMN iud TEXT');
            }
            if (!in_array('user', array_column($this->all('PRAGMA table_info(audit_log)'), 'name'), true)) {
                $this->pdo->exec('ALTER TABLE audit_log ADD COLUMN user TEXT');
            }
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 12) {
            // v12: versão do hash (lançamentos e documentos de venda) e conta de caixa/banco escolhida em recebimentos e pagamentos.
            // Os registos existentes ficam com hash_v = 1 e continuam a ser verificados com o cálculo antigo.
            $add = function (string $table, array $cols): void {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            };
            $add('entries', ['hash_v' => 'INTEGER NOT NULL DEFAULT 1']);
            $add('sales_docs', ['hash_v' => 'INTEGER NOT NULL DEFAULT 1', 'cash_account' => 'TEXT']);
            $add('purchase_docs', ['cash_account' => 'TEXT']);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 13) {
            // v13: códigos de IVA (ativo, % dedutível, autoliquidação), retenção na fonte, moeda alternativa e câmbio,
            // adiantamentos (linhas de dedução) e pessoal (employees, payroll_runs, payroll_lines, criadas pelo schema.sql).
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $add = function (string $table, array $cols): void {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            };
            $add('vat_codes', ['active' => 'INTEGER NOT NULL DEFAULT 1', 'deductible_bp' => 'INTEGER NOT NULL DEFAULT 10000', 'reverse_charge' => 'INTEGER NOT NULL DEFAULT 0']);
            $add('sales_doc_lines', ['withholding_bp' => 'INTEGER NOT NULL DEFAULT 0', 'line_type' => "TEXT NOT NULL DEFAULT 'N'", 'advance_doc_id' => 'INTEGER REFERENCES sales_docs(id)']);
            $add('sales_docs', ['withholding_cents' => 'INTEGER NOT NULL DEFAULT 0', 'cash_cents' => 'INTEGER', 'fx_currency' => 'TEXT', 'fx_rate' => 'TEXT', 'is_advance' => 'INTEGER NOT NULL DEFAULT 0']);
            $add('purchase_doc_lines', ['withholding_bp' => 'INTEGER NOT NULL DEFAULT 0']);
            $add('purchase_docs', ['withholding_cents' => 'INTEGER NOT NULL DEFAULT 0', 'cash_cents' => 'INTEGER', 'fx_currency' => 'TEXT', 'fx_rate' => 'TEXT', 'fx_total_cents' => 'INTEGER']);
            $add('employees', ['allowance_taxable' => 'INTEGER NOT NULL DEFAULT 1']);
            $add('payroll_lines', ['irps_manual' => 'INTEGER NOT NULL DEFAULT 0']);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 14) {
            // v14: pessoal — IRPS pela tabela (fórmula), tipos de abono com incidência de INPS/IRPS, bases guardadas na linha,
            // tabela copiada para o processamento e pagamentos das obrigações do dia 15 (INPS e IRPS).
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $add = function (string $table, array $cols): void {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            };
            $add('employees', ['irps_mode' => "TEXT NOT NULL DEFAULT 'tabela'", 'email' => 'TEXT']);
            $add('payroll_runs', ['irps_table' => 'TEXT', 'inps_payment_entry_id' => 'INTEGER REFERENCES entries(id)', 'irps_payment_entry_id' => 'INTEGER REFERENCES entries(id)']);
            $add('payroll_lines', ['inps_base_cents' => 'INTEGER NOT NULL DEFAULT 0', 'irps_base_cents' => 'INTEGER NOT NULL DEFAULT 0', 'irps_separate_base_cents' => 'INTEGER NOT NULL DEFAULT 0']);
            Payroll::seedItems($this);
            Payroll::migrateV14($this);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 15) {
            // v15: avenças (faturas recorrentes) e lembretes de cobrança aos clientes em atraso.
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $have = array_column($this->all('PRAGMA table_info(sales_docs)'), 'name');
            if (!in_array('recurring_id', $have, true)) {
                $this->pdo->exec('ALTER TABLE sales_docs ADD COLUMN recurring_id INTEGER');
            }
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 16) {
            // v16: notificações da empresa (eventos e avisos) e o estado de cada uma por utilizador (lida, apagada).
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 17) {
            // v17: regras fiscais com data de vigência (fiscal_rules) e vigência dos códigos de IVA. As taxas que estavam nos
            // Parâmetros fiscais passam a regras "desde sempre": os cálculos de hoje e do passado ficam iguais.
            $have = array_column($this->all('PRAGMA table_info(vat_codes)'), 'name');
            foreach (['valid_from', 'valid_to'] as $c) {
                if (!in_array($c, $have, true)) {
                    $this->pdo->exec("ALTER TABLE vat_codes ADD COLUMN $c TEXT");
                }
            }
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            FiscalParams::migrateV17($this);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 18) {
            // v18: Pessoal conforme o Código Laboral (fase A): tipo de contrato e horas semanais na ficha, dias de contrato
            // no mês (proporcional na admissão e saída), abonos proporcionais ou não e com mínimo legal, descontos por tipo.
            $add = function (string $table, array $cols): void {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            };
            $add('employees', ['contract_type' => "TEXT NOT NULL DEFAULT 'sem_termo'", 'contract_end' => 'TEXT', 'weekly_hours' => 'INTEGER']);
            $add('payroll_lines', ['days' => 'INTEGER', 'month_days' => 'INTEGER']);
            $add('payroll_items', ['prorate' => 'INTEGER NOT NULL DEFAULT 1', 'min_base_bp' => 'INTEGER']);
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            Payroll::migrateV18($this);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 19) {
            // v19: sócios e capital, aplicação de resultados, marca de parte relacionada nos terceiros e as subcontas de
            // sócios do SNCRF que faltavam (253, 262, 263, 265; só acrescenta, não mexe nas existentes).
            $have = array_column($this->all('PRAGMA table_info(third_parties)'), 'name');
            if (!in_array('related', $have, true)) {
                $this->pdo->exec('ALTER TABLE third_parties ADD COLUMN related INTEGER NOT NULL DEFAULT 0');
            }
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            Partners::migrateV19($this);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 20) {
            // v20: Pessoal fase B1 (Código Laboral): feriados com histórico, calendário de trabalho da empresa, registo de
            // faltas e de horas extra; prazos guardados no lançamento; valor-hora e acréscimos guardados em cada linha.
            $add = function (string $table, array $cols): void {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            };
            $add('payroll_runs', ['labour' => 'TEXT', 'salary_due_date' => 'TEXT', 'inps_due_date' => 'TEXT', 'irps_due_date' => 'TEXT']);
            $add('payroll_lines', ['absence_manual_cents' => 'INTEGER NOT NULL DEFAULT 0', 'hourly_cents' => 'INTEGER', 'absence_detail' => 'TEXT']);
            $add('payroll_items', ['hourly' => 'INTEGER NOT NULL DEFAULT 1']);
            $add('payroll_line_items', ['source' => 'TEXT', 'minutes' => 'INTEGER', 'hourly_cents' => 'INTEGER', 'uplift_bp' => 'INTEGER']);
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            Payroll::migrateV20($this);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 21) {
            // v21: Pessoal fase B2: saldo de férias (acertos por trabalhador e ano) e faltas trocadas por férias (art. 191.º).
            if (!in_array('leave_swap', array_column($this->all('PRAGMA table_info(employee_absences)'), 'name'), true)) {
                $this->pdo->exec('ALTER TABLE employee_absences ADD COLUMN leave_swap INTEGER NOT NULL DEFAULT 0');
            }
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 22) {
            // v22: Pessoal fase C: fecho do mês (marcações manuais).
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 23) {
            // v23: DL 79/2020: XML da e-Fatura conservados (efatura_files), incidentes de integridade, manifestação das notas de crédito.
            foreach (['sales_docs' => ['credit_manifest' => 'TEXT', 'credit_manifest_at' => 'TEXT'], 'purchase_docs' => ['manifest_at' => 'TEXT']] as $table => $cols) {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            }
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            // notas de crédito com IVA já emitidas a clientes com NIF: ficam a aguardar a manifestação do cliente
            $this->pdo->exec("UPDATE sales_docs SET credit_manifest = 'pendente' WHERE type = 'NC' AND status = 'emitido' AND vat_cents > 0
                AND COALESCE(customer_nif, '') <> '' AND credit_manifest IS NULL");
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 24) {
            // v24: lançamentos validados e documentos emitidos protegidos na base de dados; índices das chaves estrangeiras
            // (criados em ensureIndexes(), que corre sempre: uma proteção tirada fora do programa volta ao abrir)
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 25) {
            // v25: DPR em XML: tipologia do trabalhador, linha DPR dos abonos de retenção autónoma (Natal 13, prémio 14,
            // férias 15), retenção autónoma guardada por tipo de abono e registo das declarações exportadas.
            foreach (['employees' => ['dpr_type' => "TEXT NOT NULL DEFAULT 'A.1'"], 'payroll_items' => ['dpr_period' => 'TEXT'], 'payroll_lines' => ['separate_detail' => 'TEXT']] as $table => $cols) {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($cols as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            }
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
            Dpr::migrateV25($this);
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 26) {
            // v26: DPR fase 2: anexos de fornecedores e de clientes (tipologia por terceiro e por documento, G2 a G7) e a DPR
            // nas obrigações do dia 15 (o calendário só cobra os meses a partir da atualização).
            $cols = ['third_parties' => ['dpr_type' => 'TEXT'], 'purchase_docs' => ['dpr_type' => 'TEXT'], 'sales_docs' => ['dpr_type' => 'TEXT'],
                'dpr_declarations' => ['g2' => 'INTEGER NOT NULL DEFAULT 0', 'g3' => 'INTEGER NOT NULL DEFAULT 0', 'g4' => 'INTEGER NOT NULL DEFAULT 0',
                    'g5' => 'INTEGER NOT NULL DEFAULT 0', 'g6' => 'INTEGER NOT NULL DEFAULT 0', 'g7' => 'INTEGER NOT NULL DEFAULT 0',
                    'for_lines' => 'INTEGER NOT NULL DEFAULT 0', 'cli_lines' => 'INTEGER NOT NULL DEFAULT 0', 'cli_total' => 'INTEGER NOT NULL DEFAULT 0',
                    'xml_for' => 'TEXT', 'xml_cli' => 'TEXT']];
            foreach ($cols as $table => $add) {
                $have = array_column($this->all("PRAGMA table_info($table)"), 'name');
                foreach ($add as $c => $t) {
                    if (!in_array($c, $have, true)) {
                        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $c $t");
                    }
                }
            }
            if ($this->meta('dpr_calendar_since') === null) {
                $this->setMeta('dpr_calendar_since', date('Y-m', strtotime('first day of last month')));
            }
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
        if ($v < 27) {
            // v27: histórico no Pessoal: recibos de meses cujos salários já estavam na contabilidade (sem lançamento próprio)
            if (!in_array('historic', array_column($this->all('PRAGMA table_info(payroll_runs)'), 'name'), true)) {
                $this->pdo->exec('ALTER TABLE payroll_runs ADD COLUMN historic INTEGER NOT NULL DEFAULT 0');
            }
            $this->setMeta('schema_version', (string) self::SCHEMA_VERSION);
        }
    }

    private function ensureIndexes(): void
    {
        Payroll::seedItems($this);
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS ix_sales_recurring ON sales_docs(recurring_id) WHERE recurring_id IS NOT NULL');
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_purchase_iud ON purchase_docs(iud) WHERE iud IS NOT NULL');
        // índice criado aqui (e não no schema.sql) porque a coluna iud só existe depois da migração v8
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_sales_iud ON sales_docs(iud) WHERE iud IS NOT NULL');
        $this->pdo->exec(self::GUARDS_V24);
        // v0.30: ext_docs e ext_refs são só tabelas novas; criam-se ao abrir, sem mudar a versão do esquema, para o ficheiro
        // continuar a abrir em versões anteriores do programa
        if (!$this->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ext_refs'")) {
            $this->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
        }
        // Próximas migrações (que alterem tabelas existentes): if ($v < 4) { ...; $this->setMeta('schema_version', '4'); }
    }

    public function meta(string $key): ?string
    {
        $st = $this->pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    public function setMeta(string $key, ?string $value): void
    {
        $this->pdo->prepare('INSERT INTO meta(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute([$key, $value]);
    }

    public function all(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public function run(string $sql, array $params = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    public function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    /** Profundidade das transações (as interiores juntam-se à exterior). */
    private int $depth = 0;

    /**
     * Transação com reserva de escrita logo no início (BEGIN IMMEDIATE): com vários utilizadores a gravar ao mesmo tempo,
     * quem chega depois espera pela vez (busy_timeout) em vez de falhar com "database is locked", o que acontecia
     * com BEGIN normal quando duas transações que já tinham lido tentavam escrever.
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->depth > 0) {
            return $fn();
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->depth++;
        try {
            $r = $fn();
            $this->depth--;
            $this->pdo->exec('COMMIT');
            return $r;
        } catch (\Throwable $e) {
            $this->depth = 0;
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public function audit(string $action, array $details = []): void
    {
        $this->insert('audit_log', ['ts' => date('Y-m-d H:i:s'), 'action' => $action, 'details' => json_encode($details, JSON_UNESCAPED_UNICODE), 'user' => Auth::author()]);
    }
}
