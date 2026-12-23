<?php
/**
 * v0.21: Código Comercial e Código das Sociedades Comerciais, fase 3 (prestação de contas): Balanço com o ano anterior,
 * gerência / administração, textos do Anexo e do relatório de gestão, pacote de contas com assinaturas e ata.
 * Usa legalLda(), confirmSociedadesPack() e closedLda() de tests/helpers.php.
 */
use Ideia\AccountsPack;
use Ideia\Auth;
use Ideia\Closing;
use Ideia\Company;
use Ideia\Ledger;
use Ideia\Partners;
use Ideia\Profits;

return [
    'Balanço: coluna do ano anterior na API (como na DR)' => function () {
        $db = closedLda();
        $id = basename($db->path, '.ideia');
        $r = callApi('reports.balance', ['c' => $id, 'year' => '2026']);
        same(2025, $r['data']['previous']['year'] ?? null, json_encode(array_keys($r['data'] ?? $r)));
        same($r['data']['previous']['total_ativo'], \Ideia\Reports::balanceSheet($db, 2025)['total_ativo']);
        same(null, callApi('reports.balance', ['c' => $id, 'year' => '2025'])['data']['previous'], 'sem 2024');
    },

    'Balanço e contas anuais: somam os anos anteriores ainda sem abertura, e ficam iguais depois de fechar e abrir' => function () {
        $db = demoCompany();
        $id = basename($db->path, '.ideia');
        \Ideia\Assets::save($db, ['category' => 'informatica', 'description' => 'Portátil', 'acquisition_date' => '2025-07-01', 'cost' => '120.000,00']);
        Ledger::saveEntry($db, ['date' => '2025-07-01', 'journal' => 'DIV', 'description' => 'Portátil', 'validate' => true, 'lines' => [
            ['account' => '435', 'debit' => '120.000,00'], ['account' => '121', 'credit' => '120.000,00']]]);
        Ledger::createFiscalYear($db, 2026);
        Ledger::saveEntry($db, ['date' => '2026-02-10', 'journal' => 'DIV', 'description' => 'Monitor', 'validate' => true, 'lines' => [
            ['account' => '435', 'debit' => '10.000,00'], ['account' => '121', 'credit' => '10.000,00']]]);
        $sheet = static function (string $year) use ($id): array {
            $d = callApi('reports.balance', ['c' => $id, 'year' => $year])['data'];
            return ['carried' => $d['carried_years'], 'balance' => array_diff_key($d, ['carried_years' => 1])];
        };
        $before = $sheet('2026');
        same([2025], $before['carried']);
        same(0, $before['balance']['difference']);
        same(13000000, $before['balance']['sections'][0]['lines'][0]['value'], 'imobilizado dos dois anos');
        same([], $sheet('2025')['carried']);
        same($before['balance']['previous'], array_diff_key($sheet('2025')['balance'], ['previous' => 1]), 'a coluna de 2025 é o Balanço de 2025');
        $html = AccountsPack::packHtml($db, 2026);
        check(str_contains($html, 'Inclui os saldos de 2025'));
        $row = '/<td>435 [^<]*<\/td><td class=num>120\D?000,00<\/td><td class=num>10\D?000,00<\/td><td class=num>0,00<\/td><td class=num>130\D?000,00/u';
        check((bool) preg_match($row, $html), 'Anexo com saldo inicial de 2025');

        Closing::closeYear($db, 2025);
        Closing::openNextYear($db, 2025);
        $after = $sheet('2026');
        same([], $after['carried']);
        same($before['balance'], $after['balance'], 'a abertura não conta duas vezes');
        $html = AccountsPack::packHtml($db, 2026);
        check(!str_contains($html, 'Inclui os saldos de'));
        check((bool) preg_match($row, $html), 'Anexo igual com a abertura');
    },

    'gerência: lista com qualidade, datas e trabalhador ligado; quem está em funções numa data' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $emp = $db->insert('employees', ['name' => 'Ana Lopes']);
        $list = AccountsPack::saveManagers($db, [
            ['name' => ' Ana  Lopes ', 'role' => 'gerente', 'employee_id' => $emp, 'since' => '2020-01-01'],
            ['name' => 'Bruno Silva', 'role' => 'gerente', 'until' => '2025-06-30'],
            ['name' => '', 'role' => 'gerente'],
        ]);
        same(2, count($list));
        same('Ana Lopes', $list[0]['name']);
        same(['Ana Lopes', 'Bruno Silva'], array_column(AccountsPack::currentManagers($db, '2025-03-01'), 'name'));
        same(['Ana Lopes'], array_column(AccountsPack::currentManagers($db, '2026-03-01'), 'name'));
        throws(fn() => AccountsPack::saveManagers($db, [['name' => 'X', 'role' => 'rei']]), 'Qualidade desconhecida');
        throws(fn() => AccountsPack::saveManagers($db, [['name' => 'X', 'role' => 'gerente', 'employee_id' => 999]]), 'não encontrado');
        throws(fn() => AccountsPack::saveManagers($db, [['name' => 'X', 'role' => 'gerente', 'since' => '2025-01-01', 'until' => '2024-01-01']]), 'anterior');
    },

    'textos: propostos, gravados por exercício, datas validadas e o que falta' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        $t = AccountsPack::texts($db, 2025);
        check(str_contains($t['an_referencial'], 'SNCRF'), 'texto proposto');
        same('', $t['rel_evolucao']);
        $st = AccountsPack::status($db, 2025);
        check(str_contains(implode(' ', $st['missing']), 'Fechar o exercício 2025'), implode(' | ', $st['missing']));
        check(str_contains(implode(' ', $st['missing']), 'gerentes ou administradores'), 'gerência em falta');
        check(str_contains(implode(' ', $st['missing']), 'Evolução dos negócios'), 'texto em falta');
        AccountsPack::saveTexts($db, 2025, ['rel_evolucao' => "Ano de crescimento.\r\n\r\nNovos clientes.", 'an_referencial' => '', 'place' => 'Praia', 'date' => '2026-03-15',
            'absent' => ['Bruno Silva' => 'ausente no estrangeiro']]);
        $t = AccountsPack::texts($db, 2025);
        same("Ano de crescimento.\n\nNovos clientes.", $t['rel_evolucao']);
        same('', $t['an_referencial'], 'apagar um texto proposto fica apagado');
        same(['Bruno Silva' => 'ausente no estrangeiro'], $t['absent']);
        same('', AccountsPack::texts($db, 2024)['place'] ?? '', 'cada exercício tem os seus textos');
        throws(fn() => AccountsPack::saveTexts($db, 2025, ['date' => '2025-12-31']), 'posterior ao fim do exercício');
        throws(fn() => AccountsPack::saveTexts($db, 2025, ['ata_data' => '31/03/2026']), 'Data inválida');
        throws(fn() => AccountsPack::saveTexts($db, 1999, []), 'inexistente');
    },

    'pacote de contas: capa, Balanço e DR, Anexo, relatório de gestão (art. 72.º), proposta e assinaturas' => function () {
        Auth::actAs(null);
        $db = closedLda(true);
        Partners::save($db, ['name' => 'Ana Lopes', 'nif' => '111222333', 'nominal' => '750 000']);
        Partners::save($db, ['name' => 'Bruno Silva', 'nif' => '444555666', 'nominal' => '250 000']);
        $emp = $db->insert('employees', ['name' => 'Ana Lopes', 'start_date' => '2025-01-01']);
        $run = $db->insert('payroll_runs', ['year' => 2025, 'month' => 5, 'date' => '2025-05-31', 'status' => 'lancado']);
        $db->insert('payroll_lines', ['run_id' => $run, 'employee_id' => $emp, 'gross_cents' => 9000000]);
        AccountsPack::saveManagers($db, [['name' => 'Ana Lopes', 'role' => 'gerente', 'employee_id' => $emp], ['name' => 'Bruno Silva', 'role' => 'gerente']]);
        AccountsPack::saveTexts($db, 2025, ['place' => 'Praia', 'date' => '2026-03-15', 'rel_evolucao' => 'Ano de arranque.', 'absent' => ['Bruno Silva' => 'em viagem, assina na assembleia']]);
        $h = AccountsPack::packHtml($db, 2025);
        foreach (['Prestação de contas do exercício de 2025', 'Balanço em 31 de dezembro de 2025', 'Demonstração dos resultados por naturezas — 2025', 'Anexo às demonstrações financeiras de 2025',
            'Relatório de gestão do exercício de 2025', 'Referencial contabilístico', 'Ativos fixos tangíveis e intangíveis', 'Número médio de trabalhadores: 1,0',
            'Ano de arranque.', 'Quotas ou ações próprias', 'A sociedade não adquiriu', '90 000,00', 'Proposta de aplicação de resultados', 'A gerência propõe',
            'Dividendos', 'Praia, 15 de março de 2026', 'Não assinado: em viagem, assina na assembleia', 'Capital social 1 000 000 ECV', 'Ana Lopes', '<span>Gerente</span>',
            '[Principais riscos e incertezas (art. 72.º, n.º 1) — por escrever]'] as $s) {
            check(str_contains($h, $s), "falta no pacote: {$s}");
        }
        check(!str_contains($h, 'Rascunho'), 'exercício fechado não é rascunho');
        check(str_contains($h, 'Sócios em 31/12/2025'), 'sócios no Anexo');
        // aplicação registada: o relatório mostra a deliberação
        Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 4', 'dividends' => '40 000', 'other_reserves' => '0']);
        check(str_contains(AccountsPack::packHtml($db, 2025), 'Aplicação deliberada em 20/03/2026 (ata Ata 4)'), 'deliberação registada');
        // 2026 (aberto): rascunho e coluna de 2025
        $h26 = AccountsPack::packHtml($db, 2026);
        check(str_contains($h26, 'Rascunho: o exercício ainda não está fechado'), 'rascunho');
        check(str_contains($h26, '<th class=num>2025</th>'), 'coluna do ano anterior');
        check(str_contains($h26, 'Aplicação do resultado de 2025 (deliberação de 20/03/2026)'), 'aplicação anterior no Anexo');
        // empresário em nome individual: relatório da atividade, sem as alíneas das sociedades
        Company::saveLegal($db, ['legal_form' => 'ei', 'capital' => '']);
        $hei = AccountsPack::packHtml($db, 2025);
        check(str_contains($hei, 'Relatório da atividade do exercício de 2025') && !str_contains($hei, 'Quotas ou ações próprias'), 'EI');
    },

    'ata: conteúdo do art. 63.º, sócios com as quotas, aplicação; decisão do sócio único' => function () {
        Auth::actAs(null);
        $db = closedLda(true);
        Partners::save($db, ['name' => 'Ana Lopes', 'nif' => '111222333', 'nominal' => '750 000']);
        Partners::save($db, ['name' => 'Bruno Silva', 'nominal' => '250 000']);
        AccountsPack::saveTexts($db, 2025, ['ata_numero' => '4', 'ata_data' => '2026-03-20', 'ata_hora' => '10h00', 'ata_local' => 'sede social', 'ata_presidente' => 'Ana Lopes']);
        $h = AccountsPack::minutesHtml($db, 2025);
        foreach (['Ata n.º 4', '20 de março de 2026, pelas 10h00', 'reuniu em sede social', 'sob a presidência de Ana Lopes', 'Ana Lopes, NIF 111222333, titular de uma quota no valor nominal de 750 000,00 ECV',
            'Ordem de trabalhos', 'Documentos apresentados', 'Ponto um', 'resultado líquido de 80 000,00 ECV', 'A gerência propõe', 'Votações', 'aprovadas por unanimidade', 'transcrita no livro de atas'] as $s) {
            check(str_contains($h, $s), "falta na ata: {$s}");
        }
        Company::saveLegal($db, ['legal_form' => 'unipessoal']);
        $u = AccountsPack::minutesHtml($db, 2025);
        check(str_contains($u, 'Decisão do sócio único') && str_contains($u, 'art. 230.º, n.º 1') && !str_contains($u, 'Votações'), 'sócio único');
        Company::saveLegal($db, ['legal_form' => 'ei', 'capital' => '']);
        throws(fn() => AccountsPack::minutesHtml($db, 2025), 'sociedades comerciais');
    },

    'API: prestação de contas (ler, gravar gerência e textos)' => function () {
        $db = closedLda();
        $id = basename($db->path, '.ideia');
        $r = callApi('contas.get', ['c' => $id, 'year' => '2025']);
        check(isset($r['data']['texts']['an_referencial'], $r['data']['roles']['gerente']), json_encode(array_keys($r['data'] ?? $r)));
        $r = callApi('company.managers', ['c' => $id], 'POST', ['managers' => json_encode([['name' => 'Ana Lopes', 'role' => 'gerente']])], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same('Ana Lopes', $r['data'][0]['name'] ?? null, json_encode($r));
        $r = callApi('contas.save', ['c' => $id, 'year' => '2025'], 'POST', ['place' => 'Mindelo'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same('Mindelo', $r['data']['place'] ?? null, json_encode($r));
        check(str_contains(AccountsPack::packHtml(\Ideia\Companies::open($id), 2025), 'Mindelo, '), 'HTML do pacote com o local gravado pela API');
    },
];
