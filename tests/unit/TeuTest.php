<?php
/**
 * v0.18: TEU (Tributo Especial Unificado) das empresas no REMPE: volume de negócios do trimestre antes de descontos,
 * notas de crédito, incentivo POS, redução do início de atividade, micro isenta, lançamento, correção, pagamento,
 * prazos e Calendário.
 */
use Ideia\Auth;
use Ideia\Calendar;
use Ideia\Companies;
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Regime;
use Ideia\Sales;
use Ideia\Stats;
use Ideia\Teu;

/** Empresa REMPE (2025) com as regras do TEU confirmadas, um cliente e um artigo de 10.000$00. */
function teuSetup(string $category = 'pequena', ?string $regimeFrom = null): array
{
    Auth::actAs(null);
    $c = Companies::create(['name' => 'Loja REMPE ' . uniqid(), 'nif' => '200000002', 'year' => 2025,
        'regime' => $regimeFrom ? 'contabilidade_organizada' : 'rempe', 'rempe_category' => $category]);
    $db = Companies::open($c['id']);
    if ($regimeFrom) {
        Regime::change($db, ['regime' => 'rempe', 'from' => $regimeFrom, 'category' => $category]);
    }
    foreach (FiscalParams::packs() as $p) {
        if ($p['id'] === 'cv-rempe') {
            foreach ($p['rules'] as $r) {
                FiscalParams::decideRule($db, $r['id'], true);
            }
        }
    }
    $cli = Ledger::saveThirdParty($db, ['name' => 'Cliente Mindelo', 'nif' => '123456789', 'kind' => 'C']);
    $item = Sales::saveItem($db, ['name' => 'Serviço', 'kind' => 'S', 'price' => '10 000,00']);
    return [$db, (int) $cli['id'], (int) $item['id']];
}

function teuSale(Db $db, int $cli, int $item, string $date, string $qty = '1', string $discount = '0', string $type = 'FT', string $method = ''): array
{
    return Sales::save($db, ['type' => $type, 'date' => $date, 'third_party' => $cli, 'issue' => true, 'payment_method' => $method ?: null,
        'lines' => [['item_id' => $item, 'qty' => $qty, 'discount' => $discount]]]);
}

return [
    'TEU: 4% do volume de negócios antes de descontos, menos notas de crédito; lançamento 681/2441 e pagamento' => function () {
        [$db, $cli, $item] = teuSetup();
        $ft = teuSale($db, $cli, $item, '2025-02-10', '10', '10'); // 100.000 brutos, 10% de desconto
        same(9000000, (int) $ft['net_cents'], 'a fatura vale 90.000 depois do desconto');
        teuSale($db, $cli, $item, '2025-03-05', '5');               // 50.000
        Sales::save($db, ['type' => 'NC', 'date' => '2025-03-20', 'origin_id' => $ft['id'], 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $item, 'qty' => '1']]]);
        teuSale($db, $cli, $item, '2025-04-02', '3');               // 2.º trimestre: não conta no 1.º
        $q = Teu::quarter($db, 2025, 1);
        same(15000000, $q['sales'], 'vendas sem deduzir o desconto');
        same(1000000, $q['credits'], 'nota de crédito de 10.000');
        same(14000000, $q['turnover']);
        same(400, $q['rate_bp']);
        same(560000, $q['amount'], 'TEU = 4% de 140.000 = 5.600');
        same('2025-04-30', $q['due'], 'último dia útil de abril');
        same('atraso', $q['status']);
        // calendário (a 10/04/2025 o 1.º trimestre está por lançar, prazo dentro de 45 dias)
        $cal = array_values(array_filter(Calendar::upcoming($db, 45, '2025-04-10', false)['items'], static fn($i) => $i['group'] === 'teu'));
        same(1, count($cal), 'um prazo do TEU');
        same(560000, $cal[0]['amount']);
        same('2025-04-30', $cal[0]['due']);
        // lançar
        $p = Teu::post($db, 2025, 1);
        check($p['entry'] !== null, 'lançamento criado');
        $e = Ledger::getEntry($db, (int) $p['entry']['id']);
        same('2025-03-31', $e['date']);
        same('681', $e['lines'][0]['account']);
        same(560000, (int) $e['lines'][0]['debit_cents']);
        same('2441', $e['lines'][1]['account'], 'subconta TEU a pagar criada');
        same('TEU a pagar', (string) $db->value("SELECT name FROM accounts WHERE code = '2441'"));
        throws(fn() => Teu::post($db, 2025, 1), 'já está lançado');
        // pagar
        throws(fn() => Teu::pay($db, 2025, 1, ['date' => '2025-03-15']), 'anterior ao fim do trimestre');
        $paid = Teu::pay($db, 2025, 1, ['date' => '2025-04-28', 'payment_method' => 'TB']);
        same('pago', $paid['status']);
        same(0, (int) $db->value("SELECT COALESCE(SUM(credit_cents - debit_cents), 0) FROM entry_lines WHERE account = '2441'"), '2441 saldada');
        same([], array_values(array_filter(Calendar::upcoming($db, 45, '2025-04-10', false)['items'], static fn($i) => $i['group'] === 'teu' && $i['period'] === 'T1/2025')), 'pago: sai do calendário');
        throws(fn() => Teu::post($db, 2025, 1), 'já foi pago');
        check(Ledger::verifyChain($db)['ok'], 'cadeia de integridade');
    },

    'TEU: documento novo depois do lançamento → "valor mudou", correção estorna e lança de novo' => function () {
        [$db, $cli, $item] = teuSetup();
        teuSale($db, $cli, $item, '2025-05-10', '10');
        $p = Teu::post($db, 2025, 2);
        same(400000, $p['amount']);
        teuSale($db, $cli, $item, '2025-06-30', '5');
        $q = Teu::quarter($db, 2025, 2);
        same('alterado', $q['status']);
        same(400000, $q['posted_amount']);
        same(600000, $q['amount']);
        throws(fn() => Teu::pay($db, 2025, 2, []), 'Corrija o lançamento');
        $old = (int) $q['entry']['id'];
        $p2 = Teu::post($db, 2025, 2);
        check(Ledger::getEntry($db, $old)['reversed_by'] !== null, 'lançamento anterior estornado');
        same(600000, $p2['posted_amount']);
        same(600000, (int) $db->value("SELECT SUM(credit_cents - debit_cents) FROM entry_lines WHERE account = '2441'"), 'saldo 2441 = valor novo');
    },

    'TEU: incentivo POS reduz a base em 25% só com mais de 80% recebido por cartão e durante 2 anos' => function () {
        [$db, $cli, $item] = teuSetup();
        Teu::saveFicha($db, ['pos_from' => '2025-01-01']);
        teuSale($db, $cli, $item, '2025-02-01', '9', '0', 'FR', 'CC');  // 90.000 por cartão
        teuSale($db, $cli, $item, '2025-02-02', '1');                    // 10.000 a crédito
        $q = Teu::quarter($db, 2025, 1);
        same(9000, $q['card_share_bp'], '90% por cartão');
        same(2500000, $q['pos_reduction']);
        same(300000, $q['amount'], '4% de 75.000');
        // 2.º trimestre: só 50% por cartão
        teuSale($db, $cli, $item, '2025-05-01', '1', '0', 'FR', 'CC');
        teuSale($db, $cli, $item, '2025-05-02', '1');
        $q2 = Teu::quarter($db, 2025, 2);
        same(0, $q2['pos_reduction']);
        same(80000, $q2['amount']);
        check((bool) array_filter($q2['notes'], static fn($n) => str_contains($n, 'Incentivo POS')), 'nota a explicar');
        // adesão há mais de 2 anos: sem redução
        Teu::saveFicha($db, ['pos_from' => '2022-12-31']);
        same(0, Teu::quarter($db, 2025, 1)['pos_reduction']);
    },

    'TEU: redução do início de atividade (pequena −30% no 1.º ano, −20% no 2.º; só depois da lei)' => function () {
        [$db, $cli, $item] = teuSetup('pequena');
        throws(fn() => Teu::saveFicha($db, ['start_reduction' => '1']), 'data de constituição');
        throws(fn() => Teu::saveFicha($db, ['start_reduction' => '1', 'constitution' => '2014-05-01']), '27/08/2014');
        $r = Teu::saveFicha($db, ['start_reduction' => '1', 'constitution' => '2024-07-01', 'certificate' => 'abc']);
        check((bool) array_filter($r['warnings'], static fn($w) => str_contains($w, 'número/código da ilha/ano')), 'aviso do formato da certidão');
        teuSale($db, $cli, $item, '2025-02-01', '10');
        teuSale($db, $cli, $item, '2025-08-01', '10');
        $q1 = Teu::quarter($db, 2025, 1);  // termina a 31/03/2025: 1.º ano (até 30/06/2025)
        same(1, $q1['start_year']);
        same(280000, $q1['amount'], '4% de 100.000 = 4.000, menos 30%');
        $q3 = Teu::quarter($db, 2025, 3);  // termina a 30/09/2025: 2.º ano
        same(2, $q3['start_year']);
        same(320000, $q3['amount'], '4.000 menos 20%');
        // micro: 30% também no 2.º ano
        Regime::change($db, ['regime' => 'rempe', 'from' => '2025-07-01', 'category' => 'micro']);
        FiscalParams::setRule($db, 'teu_micro_exempt_cents', '2014-08-27', 100); // sem isenção, para ver a redução
        same(280000, Teu::quarter($db, 2025, 3)['amount']);
        // sem a opção: sem redução
        Teu::saveFicha($db, ['constitution' => '2024-07-01']);
        same(400000, Teu::quarter($db, 2025, 1)['amount']);
    },

    'TEU: micro com volume de negócios do ano anterior até 1.000.000$ está isenta e entrega a declaração anual em janeiro' => function () {
        [$db, $cli, $item] = teuSetup('micro');
        teuSale($db, $cli, $item, '2025-03-01', '50'); // 500.000 em 2025
        $q = Teu::quarter($db, 2025, 1);
        check($q['exempt'], 'isenta (provisório: sem vendas em 2024)');
        same(true, $q['reference']['provisional']);
        same(0, $q['amount']);
        same('isento', $q['status']);
        throws(fn() => Teu::post($db, 2025, 1), 'isenta');
        Ledger::createFiscalYear($db, 2026);
        teuSale($db, $cli, $item, '2026-02-01', '200'); // 2.000.000 em 2026, mas a referência é 2025
        $q26 = Teu::quarter($db, 2026, 1);
        same(2025, $q26['reference']['year']);
        check($q26['exempt'], 'referência do ano anterior (500.000)');
        // declaração anual de 2025: em janeiro de 2026, no calendário até ser registada
        same('2026-01-30', Teu::declarationDue(2025), 'último dia útil de janeiro de 2026 (31 é sábado)');
        $y = Teu::year($db, 2025);
        same(5000000000 / 100, $y['declaration']['turnover']);
        $cal = array_values(array_filter(Calendar::upcoming($db, 45, '2026-01-10', false)['items'], static fn($i) => $i['kind'] === 'teu_declaracao'));
        same(1, count($cal));
        Teu::declare($db, 2025, '2026-01-20');
        same([], array_values(array_filter(Calendar::upcoming($db, 45, '2026-01-10', false)['items'], static fn($i) => $i['kind'] === 'teu_declaracao')));
        // acima do limite no ano anterior: deixa de estar isenta
        outsideEdit($db, "UPDATE sales_docs SET net_cents = 200000000 WHERE date = '2025-03-01'");
        same(false, Teu::quarter($db, 2026, 1)['exempt']);
    },

    'TEU: só contam os dias no REMPE; prazos dos 4 trimestres; painel e regras só nas empresas REMPE' => function () {
        [$db, $cli, $item] = teuSetup('pequena', '2025-02-15');
        // antes de 15/02 a empresa fatura com IVA (artigo sem código: NOR)
        Sales::save($db, ['type' => 'FT', 'date' => '2025-02-01', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $item, 'qty' => '10', 'vat_code' => 'NOR']]]);
        teuSale($db, $cli, $item, '2025-03-01', '5');
        $q = Teu::quarter($db, 2025, 1);
        same(5000000, $q['turnover'], 'só a fatura depois da entrada no REMPE');
        same(200000, $q['amount']);
        same(['2025-04-30', '2025-07-31', '2025-10-31', '2026-01-30'], array_map(static fn($n) => Teu::dueDate(2025, $n), [1, 2, 3, 4]));
        same('2026-10-30', Teu::dueDate(2026, 3), '31/10/2026 é sábado');
        $kpis = array_column(Stats::dashboard($db, 2025, 3)['kpis'], null, 'key');
        check(isset($kpis['teu']) && !isset($kpis['iva']), 'Painel: TEU no lugar do IVA');
        same(200000, $kpis['teu']['value']);
        // empresa em contabilidade organizada: nem regras do TEU por confirmar nem prazos
        Auth::actAs(null);
        $o = Companies::open(Companies::create(['name' => 'Organizada ' . uniqid(), 'nif' => '200000001', 'year' => 2025])['id']);
        same([], array_values(array_filter(FiscalParams::pendingRules($o), static fn($r) => str_starts_with($r['key'], 'teu_'))));
        same('fora', Teu::quarter($o, 2025, 1)['status']);
        same([], array_values(array_filter(Calendar::upcoming($o, 400, '2025-04-10', false)['items'], static fn($i) => $i['group'] === 'teu')));
        throws(fn() => Teu::post($o, 2025, 1), 'não estava no REMPE');
    },
];
