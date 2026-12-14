<?php
declare(strict_types=1);

namespace Ideia;

use Ideia\Import\Csv;

/**
 * Importar trabalhadores e saldos de férias de uma folha de cálculo (v0.22, Pessoal fase B2, ponto 7 do plano).
 *
 * - Aceita .xlsx (lido com ZipArchive e SimpleXML, sem bibliotecas novas; só a primeira folha) e .csv (; , ou tabulação).
 * - Colunas reconhecidas pelo nome (modelo da aplicação ou nomes habituais de outros programas); o utilizador pode
 *   escolher outra coluna para cada campo e a escolha fica guardada para a próxima vez (meta payroll_import_map).
 * - Pré-visualização: cada linha diz se cria um trabalhador, se atualiza um existente (pelo NIF ou, sem NIF, pelo nome) ou
 *   o erro. Usa as mesmas validações da ficha (Payroll::saveEmployee) dentro de uma transação que é desfeita.
 * - Gravar: tudo numa transação, ou nada se alguma linha tiver erro. Num trabalhador existente só mudam os campos com valor.
 * - Saldos de férias do ano escolhido: "por gozar (transitadas)" entra como acerto "Saldo inicial" e "já gozadas" como
 *   "Dias já gozados antes do programa", com a nota "Importação de DD/MM/AAAA" (uma nova importação substitui-os).
 */
final class PayrollImport
{
    /** Campos: [rótulo no modelo, nomes de coluna aceites (normalizados), formato/ajuda]. */
    public const FIELDS = [
        'name' => ['Nome', ['nome', 'nome_completo', 'trabalhador', 'funcionario', 'colaborador', 'empregado', 'name'], 'obrigatório'],
        'nif' => ['NIF', ['nif', 'contribuinte', 'n_contribuinte', 'numero_contribuinte', 'num_contribuinte', 'taxid'], '9 dígitos'],
        'inps_number' => ['N.º INPS', ['n_inps', 'inps', 'numero_inps', 'num_inps', 'n_seguranca_social', 'seguranca_social', 'nss'], ''],
        'role' => ['Categoria profissional', ['categoria_profissional', 'categoria', 'funcao', 'cargo', 'role'], ''],
        'base' => ['Vencimento base', ['vencimento_base', 'vencimento', 'salario_base', 'salario', 'remuneracao_base', 'ordenado', 'base'], 'CVE por mês, ex.: 45 000,00'],
        'start_date' => ['Admissão', ['admissao', 'data_admissao', 'data_de_admissao', 'data_inicio', 'inicio', 'entrada'], 'DD/MM/AAAA'],
        'email' => ['Email', ['email', 'e_mail', 'correio_eletronico'], ''],
        'iban' => ['IBAN/NIB', ['iban_nib', 'iban', 'nib', 'conta_bancaria'], ''],
        'irps_mode' => ['IRPS (tabela ou taxa)', ['irps_tabela_ou_taxa', 'modo_irps', 'irps_modo', 'retencao_irps', 'irps'], 'tabela ou taxa'],
        'irps' => ['Taxa de IRPS (%)', ['taxa_de_irps', 'taxa_irps', 'irps_taxa'], 'só com "taxa"'],
        'contract_type' => ['Tipo de contrato', ['tipo_de_contrato', 'tipo_contrato', 'contrato'], 'sem termo, termo ou outro'],
        'contract_end' => ['Fim do contrato', ['fim_do_contrato', 'fim_contrato'], 'DD/MM/AAAA, contratos a termo'],
        'weekly_hours' => ['Horas semanais', ['horas_semanais', 'horas_por_semana', 'horas_semana'], 'vazio = 44'],
        'leave_carried' => ['Férias por gozar (transitadas)', ['ferias_por_gozar_transitadas', 'ferias_por_gozar', 'ferias_transitadas', 'dias_transitados', 'saldo_de_ferias', 'saldo_ferias', 'transitado', 'transitados'], 'dias úteis'],
        'leave_taken' => ['Férias já gozadas no ano', ['ferias_ja_gozadas_no_ano', 'ferias_gozadas', 'dias_gozados', 'gozado', 'gozados'], 'dias úteis, antes do programa'],
    ];

    private const DATE_FIELDS = ['start_date', 'contract_end'];
    private const MAX_ROWS = 2000;

    public static function normalize(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = strtr($h, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c', 'º' => '', 'ª' => '', '.' => '', '(' => '', ')' => '', '%' => '']);
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }

    // ------------------------------------------------------------------ leitura

    /**
     * Lê a folha: devolve [cabeçalhos, linhas], cada linha [n.º da linha no ficheiro, células]. Células numéricas de um
     * .xlsx vêm como int/float (não se confundem com "88.000" escrito como texto).
     * @return array{0: list<string>, 1: list<array{0:int, 1:list<mixed>}>}
     */
    public static function read(string $content, string $filename): array
    {
        $rows = str_starts_with($content, "PK\x03\x04") || preg_match('/\.xlsx$/i', $filename) ? self::readXlsx($content) : self::readCsv($content);
        // cabeçalho: a primeira linha com pelo menos 2 nomes de coluna conhecidos (ou a primeira com texto)
        $known = [];
        foreach (self::FIELDS as $f => [$label, $aliases]) {
            foreach ([...$aliases, self::normalize($label)] as $a) {
                $known[$a] = true;
            }
        }
        $headerAt = null;
        $firstText = null;
        foreach (array_slice($rows, 0, 20, true) as $i => [, $cells]) {
            if (count(array_filter($cells, static fn($c) => isset($known[self::normalize((string) $c)]))) >= 2) {
                $headerAt = $i;
                break;
            }
            if ($firstText === null && array_filter($cells, static fn($c) => trim((string) $c) !== '')) {
                $firstText = $i;
            }
        }
        $headerAt ??= $firstText;
        if ($headerAt === null) {
            throw new UserError('O ficheiro está vazio.');
        }
        $headers = array_map(static fn($c) => trim((string) $c), $rows[$headerAt][1]);
        $data = array_values(array_filter(array_slice($rows, $headerAt + 1), static fn($r) => array_filter($r[1], static fn($c) => trim((string) $c) !== '') !== []));
        if (count($data) > self::MAX_ROWS) {
            throw new UserError('O ficheiro tem mais de ' . self::MAX_ROWS . ' linhas: divida-o.');
        }
        return [$headers, $data];
    }

    private static function readCsv(string $content): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $first = strtok($content, "\n") ?: '';
        $counts = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
        arsort($counts);
        $sep = (string) array_key_first($counts);
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, $content);
        rewind($fh);
        $rows = [];
        $n = 0;
        while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
            $n++;
            $rows[] = [$n, array_map(static fn($c) => (string) $c, $r)];
        }
        fclose($fh);
        return $rows;
    }

    private static function readXlsx(string $content): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UserError('Este PHP não lê ficheiros .xlsx (falta a extensão zip). Grave a folha como CSV e importe o CSV.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'ideia-xlsx');
        file_put_contents($tmp, $content);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                throw new UserError('Não foi possível abrir o ficheiro .xlsx.');
            }
            $xml = static function (string $name) use ($zip): ?\SimpleXMLElement {
                $s = $zip->getFromName($name);
                if ($s === false) {
                    return null;
                }
                $x = simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
                return $x === false ? null : $x;
            };
            // primeira folha do livro
            $sheet = 'xl/worksheets/sheet1.xml';
            $wb = $xml('xl/workbook.xml');
            $rels = $xml('xl/_rels/workbook.xml.rels');
            if ($wb && $rels && isset($wb->sheets->sheet[0])) {
                $rid = (string) $wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($rels->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $t = ltrim((string) $rel['Target'], '/');
                        $sheet = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
                    }
                }
            }
            $shared = [];
            if ($ss = $xml('xl/sharedStrings.xml')) {
                foreach ($ss->si as $si) {
                    $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map(static fn($r) => (string) $r->t, iterator_to_array($si->r, false)));
                }
            }
            $ws = $xml($sheet);
            if (!$ws) {
                throw new UserError('O ficheiro .xlsx não tem nenhuma folha legível.');
            }
            $rows = [];
            foreach ($ws->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $ref = (string) $c['r'];
                    $col = $ref !== '' ? self::colIndex($ref) : count($cells);
                    $t = (string) $c['t'];
                    $v = (string) $c->v;
                    $val = match ($t) {
                        's' => $shared[(int) $v] ?? '',
                        'inlineStr' => isset($c->is->t) ? (string) $c->is->t : implode('', array_map(static fn($r) => (string) $r->t, iterator_to_array($c->is->r, false))),
                        'str', 'e' => $v,
                        'b' => $v === '1' ? '1' : '0',
                        default => $v === '' ? '' : (preg_match('/^-?\d+$/', $v) ? (int) $v : (float) $v),
                    };
                    for ($i = count($cells); $i < $col; $i++) {
                        $cells[] = '';
                    }
                    $cells[$col] = $val;
                }
                $rows[] = [(int) $row['r'] ?: count($rows) + 1, array_values($cells)];
            }
            return $rows;
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    private static function colIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/', strtoupper($ref), $m);
        $n = 0;
        foreach (str_split($m[0] ?? 'A') as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    // ------------------------------------------------------------------ correspondência

    /** Correspondência campo → coluna: a indicada, a guardada da última vez (pelo nome da coluna) ou pelos nomes conhecidos. */
    public static function guessMap(Db $db, array $headers, ?array $given = null): array
    {
        $norm = array_map([self::class, 'normalize'], $headers);
        $map = array_fill_keys(array_keys(self::FIELDS), null);
        if ($given !== null) {
            foreach ($given as $f => $i) {
                if (array_key_exists($f, $map) && $i !== '' && $i !== null && isset($headers[(int) $i])) {
                    $map[$f] = (int) $i;
                }
            }
            return $map;
        }
        $saved = json_decode((string) $db->meta('payroll_import_map'), true) ?: [];
        $used = [];
        foreach ($map as $f => $_) {
            if (isset($saved[$f]) && ($i = array_search($saved[$f], $norm, true)) !== false && !isset($used[$i])) {
                $map[$f] = $i;
                $used[$i] = true;
            }
        }
        foreach (self::FIELDS as $f => [$label, $aliases]) {
            if ($map[$f] !== null) {
                continue;
            }
            foreach ([self::normalize($label), ...$aliases] as $a) {
                $i = array_search($a, $norm, true);
                if ($i !== false && !isset($used[$i])) {
                    $map[$f] = $i;
                    $used[$i] = true;
                    break;
                }
            }
        }
        return $map;
    }

    // ------------------------------------------------------------------ pré-visualizar e gravar

    /**
     * Pré-visualiza ($commit = false) ou grava ($commit = true, só se nenhuma linha tiver erro).
     * @param array<string,int|string|null>|null $map campo → índice da coluna
     */
    public static function run(Db $db, string $content, string $filename, ?array $map, int $year, bool $commit): array
    {
        if ($year < 2000 || $year > 2100) {
            throw new UserError('Ano dos saldos de férias inválido.');
        }
        [$headers, $data] = self::read($content, $filename);
        $map = self::guessMap($db, $headers, $map);
        if ($map['name'] === null && $map['nif'] === null) {
            throw new UserError('Escolha a coluna com o nome dos trabalhadores (ou o NIF, para atualizar trabalhadores que já existem).');
        }
        $today = date('d/m/Y');
        $note = "Importação de {$today}";
        $rows = [];
        $rollback = new \RuntimeException('importacao-desfeita');
        $saved = false;
        try {
            $db->transaction(static function () use ($db, $data, $map, $year, $note, $commit, $rollback, &$rows) {
                $seen = [];
                foreach ($data as [$line, $cells]) {
                    $get = static fn(string $f) => $map[$f] === null ? null : ($cells[$map[$f]] ?? '');
                    $txt = static fn(string $f) => $get($f) === null ? null : trim((string) $get($f));
                    $row = ['line' => $line, 'name' => (string) $txt('name'), 'nif' => $txt('nif') ?: null, 'action' => 'novo', 'errors' => [], 'leave' => null];
                    try {
                        $nif = preg_replace('/\D/', '', (string) $txt('nif')) ?: null;
                        $key = $nif ?? 'nome:' . mb_strtolower($row['name']);
                        if (isset($seen[$key])) {
                            throw new UserError('Repetido no ficheiro (linha ' . $seen[$key] . ').');
                        }
                        $seen[$key] = $line;
                        $old = $nif ? $db->one('SELECT * FROM employees WHERE nif = ?', [$nif]) : null;
                        $old ??= $row['name'] !== '' ? $db->one('SELECT * FROM employees WHERE lower(name) = lower(?)', [$row['name']]) : null;
                        $d = $old ? self::fromEmployee($old) : [];
                        foreach (['name', 'inps_number', 'role', 'email', 'iban'] as $f) {
                            if (($v = $txt($f)) !== null && $v !== '') {
                                $d[$f] = $v;
                            }
                        }
                        if ($nif !== null || ($txt('nif') ?? '') !== '') {
                            $d['nif'] = $txt('nif');
                        }
                        if (($v = $get('base')) !== null && trim((string) $v) !== '') {
                            $d['base_cents'] = self::money($v, 'Vencimento base');
                        } elseif (!$old) {
                            throw new UserError('Falta o vencimento base.');
                        }
                        foreach (self::DATE_FIELDS as $f) {
                            if (($v = $get($f)) !== null && trim((string) $v) !== '') {
                                $d[$f] = self::date($v, self::FIELDS[$f][0]);
                            }
                        }
                        $modeGiven = false;
                        if (($v = $txt('irps_mode')) !== null && $v !== '') {
                            $n = self::normalize($v);
                            $d['irps_mode'] = str_contains($n, 'taxa') || str_contains($n, 'fix') ? 'taxa' : (str_contains($n, 'tabela') ? 'tabela' : $v);
                            $modeGiven = true;
                        }
                        if (($v = $get('irps')) !== null && trim((string) $v) !== '') {
                            // célula do Excel em percentagem: 10% vem como 0,1
                            $rate = is_float($v) && $v > 0 && $v < 1 ? $v * 100 : (float) str_replace([',', '%', ' '], ['.', '', ''], (string) $v);
                            $d['irps'] = (string) $rate;
                            unset($d['irps_bp']);
                            if (!$modeGiven) {
                                $d['irps_mode'] = 'taxa';
                            }
                        }
                        if (($v = $txt('contract_type')) !== null && $v !== '') {
                            $n = self::normalize($v);
                            $d['contract_type'] = str_contains($n, 'sem') || str_contains($n, 'efetiv') || str_contains($n, 'indetermin') ? 'sem_termo' : (str_contains($n, 'termo') || str_contains($n, 'certo') ? 'termo' : 'outro');
                        }
                        if (($v = $txt('weekly_hours')) !== null && $v !== '') {
                            $d['weekly_hours'] = $v;
                        }
                        $row['name'] = (string) ($d['name'] ?? '');
                        $e = Payroll::saveEmployee($db, $d + ($old ? ['id' => (int) $old['id']] : []));
                        $row['action'] = $old ? 'atualiza' : 'novo';
                        $empId = (int) $e['id'];
                        $leave = [];
                        foreach (['leave_carried' => 'inicial', 'leave_taken' => 'gozado'] as $f => $kind) {
                            if (($v = $get($f)) === null || trim((string) $v) === '') {
                                continue;
                            }
                            $days = self::days($v, self::FIELDS[$f][0]);
                            $db->run("DELETE FROM leave_adjustments WHERE employee_id = ? AND year = ? AND kind = ? AND notes LIKE 'Importação de %'", [$empId, $year, $kind]);
                            if ($days > 0) {
                                $db->insert('leave_adjustments', ['employee_id' => $empId, 'year' => $year, 'kind' => $kind, 'days' => $days, 'notes' => $note, 'created_by' => Auth::author()]);
                            }
                            $leave[$kind] = $days;
                        }
                        $row['leave'] = $leave ?: null;
                    } catch (UserError $ex) {
                        $row['action'] = 'erro';
                        $row['errors'][] = $ex->getMessage();
                    }
                    $rows[] = $row;
                }
                $errors = count(array_filter($rows, static fn($r) => $r['action'] === 'erro'));
                if (!$commit || $errors) {
                    throw $rollback;
                }
                $db->audit('pessoal.importacao', ['linhas' => count($rows), 'novos' => count(array_filter($rows, static fn($r) => $r['action'] === 'novo')),
                    'atualizados' => count(array_filter($rows, static fn($r) => $r['action'] === 'atualiza')), 'ano_ferias' => $year]);
            });
            $saved = true;
        } catch (\RuntimeException $ex) {
            if ($ex !== $rollback) {
                throw $ex;
            }
        }
        if ($saved) {
            $norm = array_map([self::class, 'normalize'], $headers);
            $db->setMeta('payroll_import_map', json_encode(array_map(static fn($i) => $i === null ? null : $norm[$i], $map)));
        }
        $count = static fn(string $a) => count(array_filter($rows, static fn($r) => $r['action'] === $a));
        return ['headers' => $headers, 'map' => $map, 'fields' => array_map(static fn($f) => ['label' => $f[0], 'help' => $f[2]], self::FIELDS),
            'rows' => $rows, 'counts' => ['novo' => $count('novo'), 'atualiza' => $count('atualiza'), 'erro' => $count('erro')], 'year' => $year, 'saved' => $saved];
    }

    /** Dados da ficha atual no formato de Payroll::saveEmployee (para atualizar só o que vem no ficheiro). */
    private static function fromEmployee(array $e): array
    {
        return ['name' => $e['name'], 'nif' => $e['nif'], 'inps_number' => $e['inps_number'], 'role' => $e['role'], 'base_cents' => (int) $e['base_cents'],
            'irps_mode' => $e['irps_mode'], 'irps_bp' => (int) $e['irps_bp'], 'start_date' => $e['start_date'], 'end_date' => $e['end_date'], 'iban' => $e['iban'],
            'email' => $e['email'], 'active' => (int) $e['active'], 'notes' => $e['notes'], 'contract_type' => $e['contract_type'], 'contract_end' => $e['contract_end'],
            'weekly_hours' => $e['weekly_hours'] === null ? '' : (string) $e['weekly_hours']];
    }

    private static function money(mixed $v, string $label): int
    {
        if (is_int($v) || is_float($v)) {
            return (int) round($v * 100);
        }
        $s = trim((string) $v);
        if (!preg_match('/\d/', $s)) {
            throw new UserError("{$label}: valor ilegível ({$s}).");
        }
        return Money::toCents($s);
    }

    private static function date(mixed $v, string $label): string
    {
        if (is_int($v) || is_float($v)) {
            // número de série do Excel (dias desde 30/12/1899)
            return gmdate('Y-m-d', (int) round(((float) $v - 25569) * 86400));
        }
        $d = Csv::date((string) $v);
        if ($d === null) {
            throw new UserError("{$label}: data ilegível ({$v}). Use DD/MM/AAAA.");
        }
        return $d;
    }

    private static function days(mixed $v, string $label): int
    {
        $s = is_int($v) || is_float($v) ? (string) $v : str_replace(',', '.', trim((string) $v));
        if (!is_numeric($s) || (float) $s < 0 || (float) $s > 200 || (float) $s != (int) $s) {
            throw new UserError("{$label}: indique um número inteiro de dias ({$v}).");
        }
        return (int) $s;
    }
}
