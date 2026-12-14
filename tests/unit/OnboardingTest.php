<?php
use Ideia\Companies;
use Ideia\Ledger;
use Ideia\Onboarding;
use Ideia\Regime;

/** Assistente de arranque (v0.26): estado calculado dos dados, escolhas gravadas, saldos de abertura em rascunho. */

function obCompany(string $regime = 'contabilidade_organizada'): \Ideia\Db
{
    $c = Companies::create(['name' => 'Arranque ' . uniqid(), 'year' => 2026, 'regime' => $regime, 'rempe_category' => 'micro']);
    return Companies::open($c['id']);
}

return [
    'estado: empresa nova abre o assistente; cada passo fica feito pelos dados, mesmo preenchidos noutro ecrã' => function () {
        $db = obCompany();
        $s = Onboarding::status($db);
        same(Onboarding::STEPS, $s['steps']);
        same(true, $s['auto_open']);
        same(false, $s['finished']);
        same(false, $s['done']['empresa'], 'sem NIF nem morada');
        same(['irpc_rate_bp'], array_column($s['fiscal'], 'key'), 'organizada sem trabalhadores: só a taxa de IRPC (opcional)');
        same(true, $s['done']['fiscal'], 'o IRPC não é obrigatório');
        same('2026-01-01', $s['opening_date']);
        \Ideia\Company::update($db, ['name' => 'Arranque Lda', 'nif' => '200000001', 'address' => 'Achada Santo António', 'legal_form' => 'lda']);
        $s = Onboarding::status($db);
        same(true, $s['done']['empresa']);
        check(in_array('capital social', $s['company']['missing'], true), 'menções em falta para a Lda');
        \Ideia\Sales::saveItem($db, ['name' => 'Consultoria', 'kind' => 'S', 'price' => '5000']);
        $s = Onboarding::status($db);
        same(true, $s['done']['faturacao']);
        same(false, $s['auto_open'], 'com artigos já não abre sozinho');
    },

    'escolhas: trabalhadores acrescentam INPS, IRPS e salário mínimo; REMPE pede o TEU; ponto de partida e conclusão' => function () {
        $db = obCompany();
        throws(fn() => Onboarding::save($db, ['employees' => 'talvez']), 'trabalhadores');
        $s = Onboarding::save($db, ['employees' => 'sim']);
        same(true, $s['done']['regime']);
        same(['irpc_rate_bp', 'inps_employee_bp', 'inps_employer_bp', 'irps_table', 'min_wage_cents'], array_column($s['fiscal'], 'key'));
        same(false, $s['done']['fiscal'], 'taxas do Pessoal por preencher');
        \Ideia\FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'min_wage_cents' => '17 000',
            'irps_table' => json_encode(['brackets' => [['upto' => '80 000', 'rate' => '14', 'deduct' => '5125'], ['upto' => '', 'rate' => '25', 'deduct' => '16725']], 'min' => '100'])]);
        same(true, Onboarding::status($db)['done']['fiscal']);
        throws(fn() => Onboarding::save($db, ['start' => 'outro']), 'ponto de partida');
        same(true, Onboarding::save($db, ['start' => 'novo'])['done']['inicio']);
        $s = Onboarding::save($db, ['start' => 'importar']);
        same(false, $s['done']['inicio'], 'importar só fica feito depois de uma importação');
        $s = Onboarding::save($db, ['later' => 1]);
        same(true, $s['later']);
        same(false, $s['auto_open'], '"Fazer mais tarde" não volta a abrir sozinho');
        $s = Onboarding::save($db, ['finish' => 1]);
        same(true, $s['finished']);
        same(false, $s['later']);
        check((bool) $db->value("SELECT 1 FROM audit_log WHERE action = 'arranque.concluido'"), 'conclusão no histórico');
        $r = obCompany(Regime::REMPE);
        same(['teu_rate_bp', 'teu_micro_exempt_cents'], array_column(Onboarding::status($r)['fiscal'], 'key'));
        same(true, Onboarding::status($r)['rempe']);
    },

    'saldos de abertura: equilibrados, contas de movimento e de balanço; rascunho no diário ABE que se substitui até ser validado' => function () {
        $db = obCompany();
        $base = ['date' => '2026-01-01'];
        throws(fn() => Onboarding::opening($db, $base + ['lines' => [['account' => '111', 'debit' => '1000']]]), 'pelo menos dois');
        throws(fn() => Onboarding::opening($db, $base + ['lines' => [['account' => '111', 'debit' => '1000'], ['account' => '51', 'credit' => '900']]]), 'não batem certo');
        throws(fn() => Onboarding::opening($db, $base + ['lines' => [['account' => '11', 'debit' => '1000'], ['account' => '51', 'credit' => '1000']]]), 'não é de movimento');
        throws(fn() => Onboarding::opening($db, $base + ['lines' => [['account' => '111', 'debit' => '1000'], ['account' => '721', 'credit' => '1000']]]), 'não é de balanço');
        throws(fn() => Onboarding::opening($db, $base + ['lines' => [['debit' => '1000'], ['account' => '51', 'credit' => '1000']]]), 'sem conta');
        throws(fn() => Onboarding::opening($db, ['date' => '2019-01-01', 'lines' => [['account' => '111', 'debit' => '1000'], ['account' => '51', 'credit' => '1000']]]), 'Não existe o exercício 2019');
        $s = Onboarding::opening($db, $base + ['lines' => [['account' => '111', 'debit' => '50 000,00'], ['account' => '121', 'debit' => '450 000'],
            ['account' => '211', 'debit' => ''], ['account' => '51', 'credit' => '500 000'], ['account' => '', 'debit' => '', 'credit' => '']]]);
        same(true, $s['done']['inicio']);
        same('saldos', $s['start']);
        same('rascunho', $s['opening']['status']);
        same(['111', '121', '51'], array_column($s['opening']['lines'], 'account'));
        $id = $s['opening']['id'];
        $e = $db->one('SELECT journal, source, total_cents FROM entries WHERE id = ?', [$id]);
        same(['journal' => 'ABE', 'source' => 'abertura', 'total_cents' => 50000000], ['journal' => $e['journal'], 'source' => $e['source'], 'total_cents' => (int) $e['total_cents']], 'PHP 8.0 devolve inteiros como texto');
        // gravar de novo substitui o mesmo rascunho
        $s = Onboarding::opening($db, $base + ['lines' => [['account' => '121', 'debit' => '600 000'], ['account' => '51', 'credit' => '500 000'], ['account' => '56', 'credit' => '100 000']]]);
        same($id, $s['opening']['id']);
        same(1, (int) $db->value("SELECT COUNT(*) FROM entries WHERE journal = 'ABE'"));
        same(false, $s['auto_open'], 'o lançamento de abertura não conta como movimento, mas a empresa já foi tratada no assistente');
        Ledger::validateEntry($db, $id);
        throws(fn() => Onboarding::opening($db, $base + ['lines' => [['account' => '121', 'debit' => '1'], ['account' => '51', 'credit' => '1']]]), 'já foi validado');
        // apagado o lançamento (outro caminho), o passo volta a ficar por fazer
        $db2 = obCompany();
        $s2 = Onboarding::opening($db2, $base + ['lines' => [['account' => '121', 'debit' => '10'], ['account' => '51', 'credit' => '10']]]);
        Ledger::deleteDraft($db2, $s2['opening']['id']);
        same(null, Onboarding::status($db2)['opening']);
        same(false, Onboarding::status($db2)['done']['inicio']);
    },

    'API: estado para todos, escolhas e saldos só para o administrador' => function () {
        $db = obCompany();
        $c = basename($db->path, '.ideia');
        $r = callApi('onboarding.status', ['c' => $c]);
        same(true, $r['ok']);
        same(true, \Ideia\Routes\Route::has('onboarding.save', \Ideia\Routes\Route::ADMIN));
        same(true, \Ideia\Routes\Route::has('onboarding.opening', \Ideia\Routes\Route::ADMIN));
        same(true, \Ideia\Routes\Route::has('onboarding.status', \Ideia\Routes\Route::READ));
        $r = callApi('onboarding.save', ['c' => $c], 'POST', ['employees' => 'nao'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same(true, $r['ok']);
        same('nao', $r['data']['employees']);
    },
];
