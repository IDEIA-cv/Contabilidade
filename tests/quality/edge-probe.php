<?php
declare(strict_types=1);

/**
 * Sonda de casos-limite por módulo (revisão de qualidade): cada caso diz se o programa deve recusar (com mensagem para
 * o utilizador) ou aceitar. Uma recusa com erro interno (exceção que não é UserError) ou uma aceitação de dados
 * impossíveis conta como falha do módulo.
 *   php tests/quality/edge-probe.php [filtro-do-módulo]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('IDEIA_TESTS', true);
require __DIR__ . '/../../src/bootstrap.php';
$tmp = sys_get_temp_dir() . '/ideia-sonda-' . getmypid();
@mkdir($tmp, 0777, true);
\Ideia\Config::override(['data_dir' => $tmp, 'backup_dir' => $tmp . '/backups', 'bugcatcher_enabled' => false]);
require __DIR__ . '/../helpers.php';

use Ideia\Assets;
use Ideia\Attendance;
use Ideia\Bank;
use Ideia\Holidays;
use Ideia\Ledger;
use Ideia\Partners;
use Ideia\Payroll;
use Ideia\Purchases;
use Ideia\Recurring;
use Ideia\Sales;
use Ideia\UserError;
use Ideia\Vat;

[$db, $cli, $prod, $serv] = salesSetup();
$sup = (int) Ledger::saveThirdParty($db, ['name' => 'Fornecedor Sonda', 'nif' => '222222222', 'kind' => 'F'])['id'];
$ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']], 'issue' => true]);
$validated = Ledger::saveEntry($db, ['date' => '2025-03-15', 'journal' => 'BCO', 'description' => 'Depósito', 'validate' => true,
    'lines' => [['account' => '121', 'debit' => '500'], ['account' => '51', 'credit' => '500']]]);
$line = fn(string $acc, string $d, string $c = '') => ['account' => $acc, 'debit' => $d, 'credit' => $c];

/** [módulo, caso, 'recusa'|'aceita', fn] */
$cases = [
    // ---------------------------------------------------------------- lançamentos
    ['Lançamentos', 'débito diferente do crédito', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'x', 'validate' => true, 'lines' => [$line('121', '10'), $line('51', '', '9')]])],
    ['Lançamentos', 'conta inexistente', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'x', 'lines' => [$line('999999', '10'), $line('51', '', '10')]])],
    ['Lançamentos', 'conta de agregação (não de movimento)', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'x', 'validate' => true, 'lines' => [$line('1', '10'), $line('51', '', '10')]])],
    ['Lançamentos', 'data 31/02', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-02-31', 'journal' => 'DIV', 'description' => 'x', 'lines' => [$line('121', '10'), $line('51', '', '10')]])],
    ['Lançamentos', 'data fora de qualquer exercício', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2019-04-01', 'journal' => 'DIV', 'description' => 'x', 'lines' => [$line('121', '10'), $line('51', '', '10')]])],
    ['Lançamentos', 'diário inexistente', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'ZZZ', 'description' => 'x', 'lines' => [$line('121', '10'), $line('51', '', '10')]])],
    ['Lançamentos', 'sem descrição', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => '  ', 'lines' => [$line('121', '10'), $line('51', '', '10')]])],
    ['Lançamentos', 'valor negativo numa linha', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'x', 'validate' => true, 'lines' => [$line('121', '-10'), $line('51', '', '-10')]])],
    ['Lançamentos', 'uma só linha', 'recusa', fn() => Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'x', 'validate' => true, 'lines' => [$line('121', '0')]])],
    ['Lançamentos', 'alterar um validado', 'recusa', fn() => Ledger::saveEntry($db, ['id' => $validated['id'], 'date' => '2025-03-15', 'journal' => 'BCO', 'description' => 'mudado', 'lines' => [$line('121', '1'), $line('51', '', '1')]])],
    ['Lançamentos', 'apagar um validado', 'recusa', fn() => Ledger::deleteDraft($db, (int) $validated['id'])],
    ['Lançamentos', 'estornar duas vezes', 'recusa', function () use ($db) {
        $e = Ledger::saveEntry($db, ['date' => '2025-03-16', 'journal' => 'BCO', 'description' => 'D2', 'validate' => true, 'lines' => [['account' => '121', 'debit' => '5'], ['account' => '51', 'credit' => '5']]]);
        Ledger::reverseEntry($db, (int) $e['id'], '2025-03-17');
        Ledger::reverseEntry($db, (int) $e['id'], '2025-03-18');
    }],
    ['Lançamentos', 'lançamento simples válido', 'aceita', fn() => Ledger::saveEntry($db, ['date' => '2025-04-02', 'journal' => 'DIV', 'description' => 'ok', 'validate' => true, 'lines' => [$line('121', '10'), $line('51', '', '10')]])],
    // ---------------------------------------------------------------- plano de contas
    ['Plano de contas', 'código com letras', 'recusa', fn() => Ledger::saveAccount($db, ['code' => '12A', 'name' => 'x', 'new' => true])],
    ['Plano de contas', 'código repetido', 'recusa', fn() => Ledger::saveAccount($db, ['code' => '121', 'name' => 'x', 'new' => true])],
    ['Plano de contas', 'sem conta-mãe', 'recusa', fn() => Ledger::saveAccount($db, ['code' => '9999999', 'name' => 'x', 'new' => true])],
    ['Plano de contas', 'sem nome', 'recusa', fn() => Ledger::saveAccount($db, ['code' => '1219', 'name' => ' ', 'new' => true])],
    ['Plano de contas', 'subconta válida', 'aceita', fn() => Ledger::saveAccount($db, ['code' => '125', 'name' => 'Banco Sonda', 'new' => true])],
    // ---------------------------------------------------------------- terceiros
    ['Clientes e fornecedores', 'NIF CV com 8 dígitos', 'recusa', fn() => Ledger::saveThirdParty($db, ['name' => 'X', 'nif' => '12345678', 'kind' => 'C'])],
    ['Clientes e fornecedores', 'NIF repetido', 'recusa', fn() => Ledger::saveThirdParty($db, ['name' => 'Outro', 'nif' => '123456789', 'kind' => 'C'])],
    ['Clientes e fornecedores', 'email inválido', 'recusa', fn() => Ledger::saveThirdParty($db, ['name' => 'X', 'email' => 'a@', 'kind' => 'C'])],
    ['Clientes e fornecedores', 'sem nome', 'recusa', fn() => Ledger::saveThirdParty($db, ['name' => '', 'kind' => 'C'])],
    ['Clientes e fornecedores', 'alterar inexistente', 'recusa', fn() => Ledger::saveThirdParty($db, ['id' => 999999, 'name' => 'X', 'kind' => 'C'])],
    ['Clientes e fornecedores', 'estrangeiro com NIF alfanumérico', 'aceita', fn() => Ledger::saveThirdParty($db, ['name' => 'Cliente PT', 'nif' => 'PT500000000', 'country' => 'PT', 'kind' => 'C'])],
    // ---------------------------------------------------------------- vendas
    ['Vendas', 'fatura sem linhas', 'recusa', fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-03', 'third_party' => $cli, 'lines' => [], 'issue' => true])],
    ['Vendas', 'quantidade zero', 'recusa', fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-03', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '0']], 'issue' => true])],
    ['Vendas', 'quantidade negativa', 'recusa', fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-03', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '-1']], 'issue' => true])],
    ['Vendas', 'desconto acima de 100%', 'recusa', fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-03', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '1', 'discount' => '150']], 'issue' => true])],
    ['Vendas', 'data anterior à última fatura emitida da série', 'recusa', fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-05-01', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']], 'issue' => true])],
    ['Vendas', 'tipo de documento inexistente', 'recusa', fn() => Sales::save($db, ['type' => 'XX', 'date' => '2025-06-03', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]])],
    ['Vendas', 'recibo maior do que a dívida', 'recusa', fn() => Sales::pay($db, (int) $ft['id'], ['date' => '2025-06-10', 'amount' => '999999', 'method' => 'TB'])],
    ['Vendas', 'anular sem motivo', 'recusa', fn() => Sales::cancel($db, (int) $ft['id'], '')],
    ['Vendas', 'artigo isento sem motivo de isenção', 'recusa', fn() => Sales::saveItem($db, ['name' => 'Isento', 'kind' => 'S', 'price' => '10', 'vat_code' => 'ISE'])],
    ['Vendas', 'artigo com preço negativo', 'recusa', fn() => Sales::saveItem($db, ['name' => 'Neg', 'kind' => 'P', 'price' => '-10', 'vat_code' => 'NOR'])],
    ['Vendas', 'fatura válida', 'aceita', fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-05', 'third_party' => $cli, 'lines' => [['item_id' => $serv['id'], 'qty' => '1']], 'issue' => true])],
    // ---------------------------------------------------------------- compras
    ['Compras', 'fatura de fornecedor sem fornecedor', 'recusa', fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2025-06-03', 'supplier_doc' => 'A1', 'lines' => [['description' => 'Serviço', 'price' => '100', 'account' => '624', 'vat_code' => 'DED']], 'register' => true])],
    ['Compras', 'sem número do documento do fornecedor', 'recusa', fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2025-06-03', 'third_party' => $sup, 'supplier_doc' => '', 'lines' => [['description' => 'Serviço', 'price' => '100', 'account' => '624', 'vat_code' => 'DED']], 'register' => true])],
    ['Compras', 'conta de gasto inexistente', 'recusa', fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2025-06-03', 'third_party' => $sup, 'supplier_doc' => 'A2', 'lines' => [['description' => 'Serviço', 'price' => '100', 'account' => '999999', 'vat_code' => 'DED']], 'register' => true])],
    ['Compras', 'documento do fornecedor repetido', 'recusa', function () use ($db, $sup) {
        Purchases::save($db, ['type' => 'FC', 'date' => '2025-06-03', 'third_party' => $sup, 'supplier_doc' => 'REP-1', 'lines' => [['description' => 'Serviço', 'price' => '100', 'account' => '624', 'vat_code' => 'DED']], 'register' => true]);
        Purchases::save($db, ['type' => 'FC', 'date' => '2025-06-04', 'third_party' => $sup, 'supplier_doc' => 'REP-1', 'lines' => [['description' => 'Serviço', 'price' => '100', 'account' => '624', 'vat_code' => 'DED']], 'register' => true]);
    }],
    ['Compras', 'pagamento sem faturas', 'recusa', fn() => Purchases::pay($db, ['date' => '2025-06-10', 'third_party' => $sup, 'method' => 'TB', 'settlements' => []])],
    ['Compras', 'valor negativo', 'recusa', fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2025-06-03', 'third_party' => $sup, 'supplier_doc' => 'NEG', 'lines' => [['description' => 'Serviço', 'price' => '-100', 'account' => '624', 'vat_code' => 'DED']], 'register' => true])],
    // ---------------------------------------------------------------- reconciliação
    ['Reconciliação bancária', 'extrato vazio', 'recusa', fn() => Bank::import($db, '121', '', true)],
    ['Reconciliação bancária', 'conta que não é de depósitos', 'recusa', fn() => Bank::import($db, '624', "Data;Descrição;Montante\n2025-01-01;x;10", true)],
    ['Reconciliação bancária', 'ficheiro sem colunas reconhecidas', 'recusa', fn() => Bank::import($db, '121', "a;b;c\n1;2;3", true)],
    ['Reconciliação bancária', 'conciliar sem movimentos', 'recusa', fn() => Bank::match($db, '121', [], [])],
    ['Reconciliação bancária', 'data de início inválida', 'recusa', fn() => Bank::setStartDate($db, '121', '2025-13-01')],
    // ---------------------------------------------------------------- imobilizado
    ['Imobilizado', 'sem descrição', 'recusa', fn() => Assets::save($db, ['category' => 'informatica', 'description' => '', 'acquisition_date' => '2025-01-10', 'cost' => '1000'])],
    ['Imobilizado', 'custo zero', 'recusa', fn() => Assets::save($db, ['category' => 'informatica', 'description' => 'PC', 'acquisition_date' => '2025-01-10', 'cost' => '0'])],
    ['Imobilizado', 'conta que não é de imobilizado', 'recusa', fn() => Assets::save($db, ['category' => 'informatica', 'description' => 'PC', 'account' => '624', 'acquisition_date' => '2025-01-10', 'cost' => '1000'])],
    ['Imobilizado', 'taxa acima de 100%', 'recusa', fn() => Assets::save($db, ['category' => 'informatica', 'description' => 'PC', 'acquisition_date' => '2025-01-10', 'cost' => '1000', 'rate' => '150'])],
    ['Imobilizado', 'data de aquisição inválida', 'recusa', fn() => Assets::save($db, ['category' => 'informatica', 'description' => 'PC', 'acquisition_date' => '2025-02-30', 'cost' => '1000'])],
    // ---------------------------------------------------------------- pessoal
    ['Pessoal', 'trabalhador sem nome', 'recusa', fn() => Payroll::saveEmployee($db, ['name' => '', 'start_date' => '2025-01-01', 'base' => '50000'])],
    ['Pessoal', 'saída antes da admissão', 'recusa', fn() => Payroll::saveEmployee($db, ['name' => 'Ana', 'start_date' => '2025-05-01', 'end_date' => '2025-04-01', 'base' => '50000'])],
    ['Pessoal', 'NIF com 8 dígitos', 'recusa', fn() => Payroll::saveEmployee($db, ['name' => 'Ana', 'nif' => '12345678', 'start_date' => '2025-01-01', 'base' => '50000'])],
    ['Pessoal', 'vencimento negativo', 'recusa', fn() => Payroll::saveEmployee($db, ['name' => 'Ana', 'start_date' => '2025-01-01', 'base' => '-5'])],
    ['Pessoal', 'processamento no mês 13', 'recusa', fn() => Payroll::create($db, 2025, 13)],
    ['Pessoal', 'processamento num ano sem exercício', 'recusa', fn() => Payroll::create($db, 2030, 1)],
    ['Pessoal', 'falta com fim antes do início', 'recusa', function () use ($db) {
        $e = Payroll::saveEmployee($db, ['name' => 'Rui Sonda', 'start_date' => '2025-01-01', 'base' => '60000', 'nif' => '133333333']);
        Attendance::saveAbsence($db, ['employee_id' => $e['id'], 'kind' => 'injustificada', 'date_from' => '2025-03-10', 'date_to' => '2025-03-05']);
    }],
    ['Pessoal', 'falta de tipo inexistente', 'recusa', function () use ($db) {
        $id = (int) $db->value("SELECT id FROM employees WHERE name = 'Rui Sonda'");
        Attendance::saveAbsence($db, ['employee_id' => $id, 'kind' => 'inventada', 'date_from' => '2025-03-10', 'date_to' => '2025-03-10']);
    }],
    ['Pessoal', 'horas extra negativas', 'recusa', function () use ($db) {
        $id = (int) $db->value("SELECT id FROM employees WHERE name = 'Rui Sonda'");
        Attendance::saveOvertime($db, ['employee_id' => $id, 'date' => '2025-03-10', 'hours' => '-2']);
    }],
    // ---------------------------------------------------------------- avenças
    ['Avenças e lembretes', 'avença sem cliente', 'recusa', fn() => Recurring::save($db, ['name' => 'A', 'doc_type' => 'FT', 'frequency' => 1, 'next_date' => '2025-07-01', 'lines' => [['item_id' => $serv['id'], 'qty' => '1']]])],
    ['Avenças e lembretes', 'periodicidade inexistente', 'recusa', fn() => Recurring::save($db, ['name' => 'A', 'third_party' => $cli, 'doc_type' => 'FT', 'frequency' => 5, 'next_date' => '2025-07-01', 'lines' => [['item_id' => $serv['id'], 'qty' => '1']]])],
    ['Avenças e lembretes', 'fim antes da próxima data', 'recusa', fn() => Recurring::save($db, ['name' => 'A', 'third_party' => $cli, 'doc_type' => 'FT', 'frequency' => 1, 'next_date' => '2025-07-01', 'end_date' => '2025-06-01', 'lines' => [['item_id' => $serv['id'], 'qty' => '1']]])],
    ['Avenças e lembretes', 'tipo de documento não faturável (orçamento)', 'recusa', fn() => Recurring::save($db, ['name' => 'A', 'third_party' => $cli, 'doc_type' => 'OR', 'frequency' => 1, 'next_date' => '2025-07-01', 'lines' => [['item_id' => $serv['id'], 'qty' => '1']]])],
    // ---------------------------------------------------------------- IVA
    ['Apuramento do IVA', 'código de IVA com taxa acima de 100%', 'recusa', fn() => Vat::saveCode($db, ['code' => 'X1', 'name' => 'x', 'kind' => 'liquidado', 'rate' => '150', 'new' => '1'])],
    ['Apuramento do IVA', 'código de IVA com espaços', 'recusa', fn() => Vat::saveCode($db, ['code' => 'X 2', 'name' => 'x', 'kind' => 'liquidado', 'rate' => '15', 'new' => '1'])],
    ['Apuramento do IVA', 'código de IVA de tipo inexistente', 'recusa', fn() => Vat::saveCode($db, ['code' => 'X3', 'name' => 'x', 'kind' => 'outro', 'rate' => '15', 'new' => '1'])],
    ['Apuramento do IVA', 'dedutível parcial acima de 100%', 'recusa', fn() => Vat::saveCode($db, ['code' => 'X4', 'name' => 'x', 'kind' => 'dedutivel', 'rate' => '15', 'deductible' => '120', 'new' => '1'])],
    ['Apuramento do IVA', 'apurar meses invertidos', 'recusa', fn() => Vat::postSettlement($db, 2025, 6, 3)],
    // ---------------------------------------------------------------- exercícios
    ['Exercícios e fecho', 'exercício 1800', 'recusa', fn() => Ledger::createFiscalYear($db, 1800)],
    ['Exercícios e fecho', 'exercício repetido', 'recusa', fn() => Ledger::createFiscalYear($db, 2025)],
    ['Exercícios e fecho', 'exercício com intervalo', 'recusa', fn() => Ledger::createFiscalYear($db, 2028)],
    ['Exercícios e fecho', 'bloqueio em 31/02', 'recusa', fn() => Ledger::lockPeriod($db, 2025, '2025-02-31')],
    ['Exercícios e fecho', 'bloqueio noutro ano', 'recusa', fn() => Ledger::lockPeriod($db, 2025, '2026-01-31')],
    // ---------------------------------------------------------------- sócios
    ['Sócios, capital e lucros', 'sócio sem nome', 'recusa', fn() => Partners::save($db, ['name' => '', 'nominal' => '1000'])],
    ['Sócios, capital e lucros', 'saída antes da entrada', 'recusa', fn() => Partners::save($db, ['name' => 'Sócio', 'nominal' => '1000', 'since' => '2025-05-01', 'until' => '2025-01-01'])],
    ['Sócios, capital e lucros', 'quota negativa', 'recusa', fn() => Partners::save($db, ['name' => 'Sócio', 'nominal' => '-1000'])],
    // ---------------------------------------------------------------- feriados
    ['Calendário e feriados', 'feriado com data inválida', 'recusa', fn() => Holidays::save($db, ['date' => '2025-02-30', 'name' => 'X', 'scope' => 'municipal'])],
    ['Calendário e feriados', 'feriado sem nome', 'recusa', fn() => Holidays::save($db, ['date' => '2025-02-20', 'name' => '', 'scope' => 'municipal'])],
    ['Calendário e feriados', 'semana de trabalho vazia', 'recusa', fn() => Holidays::saveWorkweek($db, [])],
    ['Calendário e feriados', 'dia da semana inexistente', 'recusa', fn() => Holidays::saveWorkweek($db, [1, 2, 9])],
];

$filter = $argv[1] ?? '';
$by = [];
$fails = [];
foreach ($cases as [$mod, $desc, $want, $fn]) {
    if ($filter !== '' && stripos($mod, $filter) === false) {
        continue;
    }
    $by[$mod] ??= [0, 0];
    $by[$mod][0]++;
    try {
        $fn();
        $got = 'aceita';
        $msg = '';
    } catch (UserError $e) {
        $got = 'recusa';
        $msg = $e->getMessage();
    } catch (\Throwable $e) {
        $got = 'erro interno';
        $msg = get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    if (getenv('VERBOSE')) {
        echo "  [{$mod}] {$desc}: {$got}" . ($msg !== '' ? " — {$msg}" : '') . "\n";
    }
    if ($got !== $want) {
        $by[$mod][1]++;
        $fails[] = "[{$mod}] {$desc}: esperado {$want}, foi {$got}" . ($msg !== '' ? " — {$msg}" : '');
    }
}
\Ideia\Updates::removeTree($tmp);
$total = array_sum(array_column($by, 0));
printf("%d casos em %d módulos, %d com resultado errado\n", $total, count($by), count($fails));
foreach ($by as $mod => [$n, $f]) {
    printf("  %-28s %2d casos%s\n", $mod, $n, $f ? ", {$f} falha(s)" : '');
}
foreach ($fails as $f) {
    echo '  - ', $f, "\n";
}
exit($fails ? 1 : 0);
