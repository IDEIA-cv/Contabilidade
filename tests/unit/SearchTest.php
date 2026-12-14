<?php
use Ideia\Auth;
use Ideia\Ledger;
use Ideia\Payroll;
use Ideia\Search;

/** Pesquisa global (v0.26): grupos, sem acentos, valores, permissões do Pessoal e dados do utilizador tratados como texto. */

function searchKeys(array $r): array
{
    return array_column($r['groups'], 'key');
}

function searchHrefs(array $r, string $key): array
{
    foreach ($r['groups'] as $g) {
        if ($g['key'] === $key) {
            return array_column($g['items'], 'href');
        }
    }
    return [];
}

return [
    'pesquisa: sem acentos nem maiúsculas, por NIF, código de conta e descrição; menos de 2 letras não procura' => function () {
        $db = demoCompany('Pesquisa');
        $tp = Ledger::saveThirdParty($db, ['name' => 'Pastelaria São João', 'nif' => '287654321', 'kind' => 'A']);
        same([], Search::run($db, 'a')['groups'], 'uma letra');
        same(['terceiro/' . $tp['id']], searchHrefs(Search::run($db, 'sao joao'), 'terceiros'));
        same(['terceiro/' . $tp['id']], searchHrefs(Search::run($db, 'PASTELARIA'), 'terceiros'));
        same(['terceiro/' . $tp['id']], searchHrefs(Search::run($db, '28765'), 'terceiros'), 'início do NIF');
        check(in_array('relatorios/razao?account=211', searchHrefs(Search::run($db, '211'), 'contas'), true), 'conta pelo código');
        check(in_array('relatorios/razao?account=111', searchHrefs(Search::run($db, 'caixa principal'), 'contas'), true), 'conta pelo nome');
        $hits = Search::run($db, 'realizacao de capital');
        same(1, count(searchHrefs($hits, 'lancamentos')), 'lançamento pela descrição, sem acentos');
        check(str_starts_with(searchHrefs($hits, 'lancamentos')[0], 'lancamento/'));
        same('Realização de capital', $hits['groups'][0]['items'][0]['label']);
    },

    'pesquisa: documentos de venda e compra, artigos e valores; caracteres especiais não apanham tudo' => function () {
        [$db, $cli, $prod] = salesSetup();
        $doc = \Ideia\Sales::save($db, ['type' => 'FT', 'date' => '2025-03-10', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '2', 'price' => '1000']]]);
        $doc = \Ideia\Sales::issue($db, (int) $doc['id']);
        $r = Search::run($db, (string) $doc['doc_no']);
        same(['vendas/' . $doc['id']], searchHrefs($r, 'vendas'));
        $total = \Ideia\Money::format((int) $doc['total_cents']);
        check(in_array('vendas/' . $doc['id'], searchHrefs(Search::run($db, $total), 'vendas'), true), "valor {$total} encontra o documento");
        check(searchHrefs(Search::run($db, $prod['name']), 'artigos') !== [], 'artigo pela descrição');
        same([], Search::run($db, '%%')['groups'], '"%" não é um curinga');
        same([], Search::run($db, '__')['groups'], '"_" não é um curinga');
        $r = Search::run($db, 'cliente', 2);
        foreach ($r['groups'] as $g) {
            check(count($g['items']) <= 2, 'limite por grupo');
        }
        same(80, mb_strlen(Search::run($db, str_repeat('x', 200))['q']), 'texto cortado em 80');
    },

    'pesquisa: trabalhadores só para quem tem acesso ao Pessoal' => function () {
        $db = demoCompany('Pesquisa Pessoal');
        Payroll::saveEmployee($db, ['name' => 'Joana Évora', 'nif' => '123123123', 'base' => '50000', 'start_date' => '2025-01-01']);
        same(['trabalhadores'], searchKeys(Search::run($db, 'joana evora')));
        try {
            Auth::actAs(['username' => 'maria', 'role' => 'colaborador', 'payroll' => false]);
            same([], Search::run($db, 'joana evora')['groups'], 'sem acesso ao Pessoal');
            Auth::actAs(['username' => 'maria', 'role' => 'colaborador', 'payroll' => true]);
            same(['trabalhadores'], searchKeys(Search::run($db, 'joana')));
        } finally {
            Auth::actAs(null);
        }
        same('joao evora', Search::norm('  JOÃO   Évora '));
    },
];
