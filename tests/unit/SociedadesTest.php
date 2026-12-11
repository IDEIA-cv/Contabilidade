<?php
/**
 * v0.16: Código Comercial (DL 1/2019) e Código das Sociedades Comerciais (DL 2/2019), fase 1:
 * dados legais e menções obrigatórias, avisos (dados em falta, metade do capital, revisão legal) e prazo das contas.
 * Usa payrollSetup() de PayrollTest.php (carregado antes, por ordem alfabética).
 */
use Ideia\Auth;
use Ideia\Calendar;
use Ideia\Closing;
use Ideia\Company;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Notifications;
use Ideia\Payroll;
use Ideia\Reminders;
use Ideia\Sales;
use Ideia\SalesPrint;

/** Dados legais completos de uma Lda (capital 1.000.000, metade realizada). */
function legalLda(\Ideia\Db $db): void
{
    $db->setMeta('company_name', 'Construções Atlântico, Lda');
    $db->setMeta('company_address', 'Avenida Cidade de Lisboa');
    $db->setMeta('company_city', 'Praia');
    Company::saveLegal($db, ['legal_form' => 'lda', 'capital' => '1 000 000', 'capital_paid' => '500 000,00', 'registry_no' => '1234/2019', 'registry_office' => 'Praia']);
}

/** Confirma as regras do pacote cv-sociedades-2019 (limites do CSC) nesta empresa. */
function confirmSociedadesPack(\Ideia\Db $db): void
{
    foreach (FiscalParams::pendingRules($db) as $r) {
        if ($r['pack'] === 'cv-sociedades-2019') {
            FiscalParams::decideRule($db, $r['id'], true);
        }
    }
}

return [
    'dados legais: bloco de identificação, menções em falta e avisos da firma' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        same(['forma jurídica', 'sede'], Company::missing($db), 'sem forma jurídica nem morada');
        Company::saveLegal($db, ['legal_form' => 'lda']);
        same(['sede', 'n.º de matrícula', 'capital social', 'conservatória do registo comercial'], Company::missing($db));
        legalLda($db);
        same([], Company::missing($db));
        same('Construções Atlântico, Lda · Sede: Avenida Cidade de Lisboa, Praia · NIF 200000001 · Capital social 1 000 000 ECV (realizado 500 000 ECV) · Matrícula n.º 1234/2019 na Conservatória do Registo Comercial de Praia',
            Company::identityText($db));
        // capital totalmente realizado: não repete o valor; conservatória escrita por extenso fica como está
        Company::saveLegal($db, ['capital_paid' => '', 'registry_office' => 'Conservatória do Registo Comercial da Praia']);
        check(str_contains(Company::identityText($db), 'Capital social 1 000 000 ECV · Matrícula n.º 1234/2019 na Conservatória do Registo Comercial da Praia'), Company::identityText($db));
        // em liquidação (art. 169.º, g))
        Company::saveLegal($db, ['liquidation' => '2026-01-15']);
        check(str_starts_with(Company::identityText($db), 'Construções Atlântico, Lda — Em liquidação · '), 'firma com "Em liquidação"');
        Company::saveLegal($db, ['liquidation' => '']);
        throws(fn() => Company::saveLegal($db, ['capital_paid' => '2 000 000']), 'maior do que o capital social');
        throws(fn() => Company::saveLegal($db, ['legal_form' => 'xpto']), 'Forma jurídica');
        throws(fn() => Company::saveLegal($db, ['capital' => 'abc']), 'Capital social');
        // empresário em nome individual: estabelecimento e domicílio profissional (art. 15.º do Código Comercial)
        Company::saveLegal($db, ['legal_form' => 'ei', 'capital' => '', 'establishment' => 'Loja Atlântico']);
        same('Construções Atlântico, Lda · Estabelecimento: Loja Atlântico · Domicílio profissional: Avenida Cidade de Lisboa, Praia · NIF 200000001 · Matrícula n.º 1234/2019 na Conservatória do Registo Comercial da Praia',
            Company::identityText($db));
        same([], Company::missing($db), 'o empresário em nome individual não precisa de capital');
        // firma e forma jurídica (arts. 174.º, 229.º, 236.º do CSC; 35.º do CC)
        same([], Company::firmaWarnings('Construções Atlântico, Lda', 'lda'));
        same([], Company::firmaWarnings('Construções Atlântico, Limitada', 'lda'));
        same(1, count(Company::firmaWarnings('Construções Atlântico', 'lda')));
        same([], Company::firmaWarnings('Atlântico - Sociedade Unipessoal, Lda', 'unipessoal'));
        same(1, count(Company::firmaWarnings('Atlântico, Lda', 'unipessoal')));
        same([], Company::firmaWarnings('Banco Atlântico, S.A.', 'sa'));
        same([], Company::firmaWarnings('Banco Atlântico, Sociedade Anónima', 'sa'));
        same(1, count(Company::firmaWarnings('Banco Atlântico, Lda', 'sa')));
        same(1, count(Company::firmaWarnings('Grupo Ilhas', 'ace')));
        same([], Company::firmaWarnings('João Silva', 'ei'));
    },

    'menções obrigatórias em faturas, extratos, cartas e emails de cobrança e recibos de vencimento' => function () {
        Auth::actAs(null);
        [$db, $cli, $prod] = salesSetup();
        legalLda($db);
        $id = Company::identityText($db);
        $doc = Sales::save($db, ['type' => 'FT', 'date' => '2025-03-01', 'due_date' => '2025-03-31', 'third_party' => $cli, 'lines' => [['item_id' => $prod, 'qty' => '2']]]);
        Sales::issue($db, (int) $doc['id']);
        $html = SalesPrint::html($db, (int) $doc['id']);
        check(str_contains($html, htmlspecialchars($id, ENT_QUOTES, 'UTF-8')), 'fatura com as menções');
        foreach (['OR', 'GT'] as $t) {
            $o = Sales::save($db, ['type' => $t, 'date' => '2025-03-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod, 'qty' => '1']]]);
            check(str_contains(SalesPrint::html($db, (int) $o['id']), 'Matrícula n.º 1234/2019'), "{$t} com as menções");
        }
        check(str_contains(SalesPrint::statement($db, $cli, 2025, '2025-01-01', '2025-12-31'), 'Matrícula n.º 1234/2019'), 'extrato com as menções');
        $p = Reminders::preview($db, $cli, '2025-05-01');
        check(str_contains($p['body'], $id), 'email de cobrança com as menções');
        $letter = Reminders::letterHtml($db, $cli, '2025-05-01');
        same(1, substr_count($letter, 'Matrícula n.º 1234/2019'), 'a carta tem as menções uma só vez (no rodapé)');
        // em liquidação: também no cabeçalho
        Company::saveLegal($db, ['liquidation' => '2025-06-01']);
        check(str_contains(SalesPrint::html($db, (int) $doc['id']), 'Construções Atlântico, Lda — Em liquidação</b>'), 'cabeçalho da fatura com "Em liquidação"');

        $db = payrollSetup();
        legalLda($db);
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '60 000']);
        $r = Payroll::create($db, 2025, 7);
        check(str_contains(Payroll::payslipHtml($db, (int) $r['lines'][0]['id']), 'Matrícula n.º 1234/2019'), 'recibo de vencimento com as menções');
    },

    'API: company.update grava os dados legais numa transação e devolve avisos; company.info traz o bloco' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $c = basename($db->path, '.ideia');
        $r = callApi('company.update', ['c' => $c], 'POST', ['name' => 'Atlântico', 'nif' => '200000001', 'address' => 'Rua A', 'legal_form' => 'lda', 'capital' => '500 000',
            'registry_no' => '99', 'registry_office' => 'Mindelo', 'supervision' => ''], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same(true, $r['ok'], json_encode($r));
        same(1, count($r['data']['warnings']), 'a firma sem "Lda" dá aviso');
        same([], $r['data']['missing']);
        // erro nos dados legais: nada fica gravado (nem o nome)
        $r = callApi('company.update', ['c' => $c], 'POST', ['name' => 'Outro nome', 'nif' => '200000001', 'capital' => '100', 'capital_paid' => '200'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same(false, $r['ok']);
        $db = \Ideia\Companies::open($c);
        same('Atlântico', $db->meta('company_name'), 'transação desfeita');
        $i = callApi('company.info', ['c' => $c]);
        check(str_contains($i['data']['identity'], 'Conservatória do Registo Comercial de Mindelo'), $i['data']['identity']);
        same('lda', $i['data']['legal']['legal_form']);
    },

    'metade do capital perdida (art. 43.º): aviso urgente pelas contas do último exercício fechado' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        Ledger::createFiscalYear($db, 2026);
        same(null, Company::halfCapitalLoss($db), 'sem exercício fechado');
        Closing::closeYear($db, 2025);
        Closing::openNextYear($db, 2025);
        same(null, Company::halfCapitalLoss($db), 'capital próprio acima de metade');
        Notifications::refreshCompany($db, true);
        check(!array_filter(Notifications::list($db->pdo, 'empresa')['rows'], fn($r) => $r['type'] === 'contabilidade.metade_capital'), 'sem aviso');
        // empresa com prejuízo grande em 2026, fechado: capital próprio < 500.000
        Ledger::saveEntry($db, ['date' => '2026-02-01', 'journal' => 'DIV', 'description' => 'Perdas', 'validate' => true, 'lines' => [
            ['account' => '624', 'debit' => '700.000,00'], ['account' => '121', 'credit' => '700.000,00']]]);
        Closing::closeYear($db, 2026);
        $h = Company::halfCapitalLoss($db);
        check($h !== null && $h['year'] === 2026 && $h['capital'] === 100000000 && $h['equity'] < 50000000, json_encode($h));
        Notifications::refreshCompany($db, true);
        $n = array_values(array_filter(Notifications::list($db->pdo, 'empresa')['rows'], fn($r) => $r['type'] === 'contabilidade.metade_capital'));
        check($n && $n[0]['severity'] === 'urgente' && str_contains($n[0]['body'], 'art. 43.º'), 'aviso urgente com o artigo');
        // sem capital indicado usa o saldo da 51; empresário em nome individual não tem este aviso
        Company::saveLegal($db, ['capital' => '']);
        check(Company::halfCapitalLoss($db) !== null, 'capital pela conta 51');
        Company::saveLegal($db, ['legal_form' => 'ei']);
        same(null, Company::halfCapitalLoss($db));
    },

    'revisão legal de contas (art. 222.º): limites como regras com data, Lda acima do limite, SA sem fiscal' => function () {
        Auth::actAs(null);
        $db = payrollSetup();
        legalLda($db);
        same(null, Company::auditRequired($db), 'limites ainda não confirmados: não avisa');
        $pending = array_filter(FiscalParams::pendingRules($db), fn($r) => $r['pack'] === 'cv-sociedades-2019');
        same(13, count($pending), 'o pacote do CSC fica por confirmar');
        confirmSociedadesPack($db);
        same(1000000000, FiscalParams::get($db, 'audit_turnover_cents', '2019-10-22'));
        same(null, FiscalParams::get($db, 'audit_turnover_cents', '2019-10-21'), 'antes de o código entrar em vigor não há regra');
        same(10, FiscalParams::get($db, 'audit_employees', '2025-12-31'));
        same(20000000, FiscalParams::get($db, 'legal_reserve_min_lda_cents', '2025-12-31'));
        same(null, Company::auditRequired($db), 'volume de negócios e pessoal abaixo dos limites');
        for ($i = 1; $i <= 11; $i++) {
            Payroll::saveEmployee($db, ['name' => "Trabalhador {$i}", 'nif' => sprintf('1%08d', $i), 'base' => '30 000', 'start_date' => '2024-01-01']);
        }
        $a = Company::auditRequired($db);
        check($a !== null && $a['kind'] === 'lda' && $a['employees'] === 11 && $a['employees_limit'] === 10, json_encode($a));
        Notifications::refreshCompany($db, true);
        $n = array_values(array_filter(Notifications::list($db->pdo, 'empresa')['rows'], fn($r) => $r['type'] === 'contabilidade.revisao_legal'));
        check($n && str_contains($n[0]['body'], '11 trabalhadores (limite 10)'), 'aviso com o motivo');
        // limite em número inteiro nos Parâmetros fiscais
        throws(fn() => FiscalParams::save($db, ['audit_employees' => '10,5']), 'número inteiro');
        FiscalParams::save($db, ['audit_employees' => '20', 'valid_from' => '2025-01-01']);
        same(null, Company::auditRequired($db), 'novo limite de 2025 em diante');
        // com auditor designado não avisa; SA sem fiscal avisa sempre
        Company::saveLegal($db, ['legal_form' => 'sa']);
        same('sa', Company::auditRequired($db)['kind']);
        Company::saveLegal($db, ['supervision' => '1']);
        same(null, Company::auditRequired($db));
    },

    'contas anuais: aprovar até 31/03 no calendário, depósito depois, registo em Exercícios e fecho' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        $items = fn(string $today) => array_values(array_filter(Calendar::upcoming($db, 45, $today, false)['items'], fn($o) => $o['group'] === 'contas'));
        same([], $items('2025-12-20'), 'o exercício ainda não acabou');
        same([], $items('2026-01-10'), 'prazo fora dos 45 dias');
        $i = $items('2026-03-25');
        same(1, count($i));
        same(['2026-03-31', 'proximo'], [$i[0]['due'], $i[0]['status']]);
        same('atraso', $items('2026-04-02')[0]['status']);
        throws(fn() => Company::saveAnnualAccounts($db, 2025, ['approved' => '2025-12-31']), 'depois do fim do exercício');
        throws(fn() => Company::saveAnnualAccounts($db, 2025, ['deposited' => '2026-04-10']), 'depois da aprovação');
        throws(fn() => Company::saveAnnualAccounts($db, 2030, ['approved' => '2031-03-01']), 'inexistente');
        Company::saveAnnualAccounts($db, 2025, ['approved' => '28/03/2026', 'minutes' => 'Ata n.º 7']);
        $i = $items('2026-04-02');
        same(['contas_deposito', 'sem_prazo'], [$i[0]['kind'], $i[0]['status']], 'sociedade: falta o depósito');
        Company::saveAnnualAccounts($db, 2025, ['approved' => '2026-03-28', 'minutes' => 'Ata n.º 7', 'deposited' => '2026-04-15']);
        same([], $items('2026-04-20'));
        same(['approved' => '2026-03-28', 'minutes' => 'Ata n.º 7', 'deposited' => '2026-04-15'], Company::annualAccounts($db)['2025']);
        // empresário em nome individual: só a aprovação (sem depósito)
        Company::saveAnnualAccounts($db, 2025, ['approved' => '2026-03-28']);
        Company::saveLegal($db, ['legal_form' => 'ei']);
        same([], $items('2026-04-20'));
        // limpar as datas tira o registo
        Company::saveAnnualAccounts($db, 2025, []);
        same([], Company::annualAccounts($db));
        same(1, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'contas.anuais' AND details LIKE '%Ata n.º 7%'") >= 1 ? 1 : 0, 'fica na auditoria');
    },
];
