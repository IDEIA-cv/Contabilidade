<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Lembretes de cobrança aos clientes com faturas vencidas.
 *
 * - O texto sobe de tom a partir do último lembrete enviado desde a fatura vencida mais antiga: 1 aviso amigável, 2 segundo aviso
 *   (prazo de 8 dias), 3 último aviso. O utilizador pode alterar o texto antes de enviar.
 * - Envio por email (o programa de email do computador, sem SMTP) ou carta impressa; cada envio fica registado com as faturas
 *   e o total desse dia, para se saber quem já foi lembrado e quando.
 * - O Painel avisa dos clientes com valores vencidos sem lembrete há mais de REMIND_AFTER dias.
 */
final class Reminders
{
    /** Dias depois do último lembrete para voltar a avisar no Painel. */
    public const REMIND_AFTER = 15;
    public const LEVELS = [1 => 'Aviso amigável', 2 => 'Segundo aviso', 3 => 'Último aviso'];

    private static function dmy(?string $iso): string
    {
        return $iso ? substr($iso, 8, 2) . '/' . substr($iso, 5, 2) . '/' . substr($iso, 0, 4) : '';
    }

    /** Faturas vencidas e por pagar de um cliente. */
    public static function overdueDocs(Db $db, int $party, ?string $asOf = null): array
    {
        return array_values(array_filter(Sales::openDocs($db, $party, $asOf), static fn($d) => $d['days_overdue'] > 0));
    }

    /** Último lembrete por cliente: [third_party => ['date', 'level', 'count']]. */
    public static function lastByParty(Db $db): array
    {
        $out = [];
        foreach ($db->all('SELECT third_party, MAX(date) AS date, COUNT(*) AS count FROM sales_reminders GROUP BY third_party') as $r) {
            $level = (int) $db->value('SELECT level FROM sales_reminders WHERE third_party = ? ORDER BY date DESC, id DESC LIMIT 1', [(int) $r['third_party']]);
            $out[(int) $r['third_party']] = ['date' => $r['date'], 'level' => $level, 'count' => (int) $r['count']];
        }
        return $out;
    }

    /** Nível do próximo lembrete: o seguinte ao mais alto enviado desde o vencimento mais antigo ainda em dívida (máximo 3). */
    private static function nextLevel(Db $db, int $party, array $docs): int
    {
        if (!$docs) {
            return 1;
        }
        $oldest = min(array_map(static fn($d) => $d['due_date'] ?: $d['date'], $docs));
        $last = (int) $db->value('SELECT COALESCE(MAX(level), 0) FROM sales_reminders WHERE third_party = ? AND date >= ?', [$party, $oldest]);
        return min(3, $last + 1);
    }

    /** Lembrete proposto para um cliente: faturas, total, nível, assunto e mensagem, e os lembretes anteriores. */
    public static function preview(Db $db, int $party, ?string $asOf = null, ?int $level = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        $p = $db->one('SELECT id, name, nif, email, address, city FROM third_parties WHERE id = ?', [$party]);
        if (!$p) {
            throw new UserError('Cliente não encontrado.');
        }
        $docs = self::overdueDocs($db, $party, $asOf);
        $total = array_sum(array_map(static fn($d) => (int) $d['open_cents'], $docs));
        $level = $level && isset(self::LEVELS[$level]) ? $level : self::nextLevel($db, $party, $docs);
        [$subject, $body] = self::text($db, $p, $docs, $total, $level, $asOf);
        return [
            'party' => $p, 'as_of' => $asOf, 'docs' => $docs, 'total_cents' => $total, 'level' => $level, 'level_name' => self::LEVELS[$level],
            'subject' => $subject, 'body' => $body,
            'history' => $db->all('SELECT id, date, level, channel, total_cents, user FROM sales_reminders WHERE third_party = ? ORDER BY date DESC, id DESC LIMIT 20', [$party]),
        ];
    }

    /** Assunto e mensagem do lembrete, conforme o nível. */
    private static function text(Db $db, array $p, array $docs, int $total, int $level, string $asOf): array
    {
        $company = (string) $db->meta('company_name');
        $list = implode("\n", array_map(static fn($d) => '- ' . $d['doc_no'] . ' de ' . self::dmy($d['date']) . ', vencida em ' . self::dmy($d['due_date'] ?: $d['date'])
            . ' (' . $d['days_overdue'] . ' dias): ' . Money::format((int) $d['open_cents']) . ' ECV', $docs));
        $n = count($docs);
        $what = $n === 1 ? 'a fatura abaixo' : "as {$n} faturas abaixo";
        $bank = $db->meta('company_bank') ? "\n\nPode pagar por transferência bancária para o IBAN/NIB " . $db->meta('company_bank') . ', indicando o número da fatura.' : '';
        $deadline = self::dmy(date('Y-m-d', strtotime($asOf . ' +8 days')));
        $sign = "\n\nCom os melhores cumprimentos,\n" . implode("\n", array_filter([$company, (string) $db->meta('company_phone'), (string) $db->meta('company_email')]))
            . "\n\n" . Company::identityText($db); // menções obrigatórias também no email (art. 169.º do CSC); na carta vão no rodapé
        $amount = "\n\n{$list}\n\nTotal em atraso: " . Money::format($total) . ' ECV';
        [$subject, $intro, $close] = match ($level) {
            1 => ['Lembrete de pagamento',
                "Esperamos que esteja bem. Verificámos que {$what} já passou a data de vencimento e ainda não recebemos o pagamento:",
                'Se já fez o pagamento, agradecemos que nos envie o comprovativo e pedimos desculpa pelo incómodo.'],
            2 => ['Segundo aviso de pagamento',
                "Voltamos a lembrar que {$what} continua por pagar, apesar do aviso anterior:",
                "Pedimos que regularize o pagamento até {$deadline}. Se houver algum problema com a fatura ou precisar de combinar um plano de pagamento, responda a este email."],
            default => ['Último aviso de pagamento',
                "Apesar dos avisos anteriores, {$what} continua por pagar:",
                "Este é o último aviso. Se o pagamento não for feito até {$deadline}, seremos obrigados a suspender os fornecimentos e serviços e a avançar com a cobrança por outros meios. Se já pagou, envie-nos o comprovativo."],
        };
        if ($n !== 1) {
            $intro = str_replace(['já passou', 'continua por'], ['já passaram', 'continuam por'], $intro);
        }
        return ["{$subject} · {$company}", "Bom dia,\n\n{$intro}{$amount}\n\n{$close}{$bank}{$sign}"];
    }

    /** Regista o envio de um lembrete (email ou carta) com as faturas vencidas nesse dia. */
    public static function record(Db $db, array $d): array
    {
        $party = (int) ($d['third_party'] ?? 0);
        $asOf = (string) (($d['date'] ?? '') ?: date('Y-m-d'));
        $channel = ($d['channel'] ?? 'email') === 'carta' ? 'carta' : 'email';
        $p = self::preview($db, $party, $asOf, isset($d['level']) ? (int) $d['level'] : null);
        if (!$p['docs']) {
            throw new UserError('Este cliente não tem faturas vencidas.');
        }
        return $db->transaction(static function () use ($db, $party, $asOf, $channel, $p) {
            // um lembrete por dia e por meio (ex.: abrir o email duas vezes) só fica registado uma vez
            $same = $db->value('SELECT id FROM sales_reminders WHERE third_party = ? AND date = ? AND channel = ?', [$party, $asOf, $channel]);
            if (!$same) {
                $docs = array_map(static fn($x) => ['id' => (int) $x['id'], 'doc_no' => $x['doc_no'], 'due_date' => $x['due_date'], 'open_cents' => (int) $x['open_cents']], $p['docs']);
                $db->insert('sales_reminders', ['third_party' => $party, 'date' => $asOf, 'level' => $p['level'], 'channel' => $channel,
                    'docs' => json_encode($docs, JSON_UNESCAPED_UNICODE), 'total_cents' => $p['total_cents'], 'user' => Auth::author()]);
                $db->audit('cobranca.lembrete', ['cliente' => $party, 'nivel' => $p['level'], 'meio' => $channel, 'total' => $p['total_cents']]);
            }
            return self::preview($db, $party, $asOf);
        });
    }

    /** Resumo para o Painel: clientes com valores vencidos sem lembrete nos últimos REMIND_AFTER dias. */
    public static function summary(Db $db, ?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        $last = self::lastByParty($db);
        $limit = date('Y-m-d', strtotime($asOf . ' -' . self::REMIND_AFTER . ' days'));
        $due = 0;
        $amount = 0;
        foreach (Sales::debtors($db, ['as_of' => $asOf, 'overdue' => 1])['rows'] as $r) {
            if (!$r['third_party']) {
                continue;
            }
            $l = $last[(int) $r['third_party']] ?? null;
            if (!$l || $l['date'] < $limit) {
                $due++;
                $amount += (int) $r['overdue'];
            }
        }
        return ['due' => $due, 'overdue_cents' => $amount, 'after_days' => self::REMIND_AFTER];
    }

    /** Carta de cobrança para imprimir ou guardar em PDF (o mesmo texto do email, com a tabela das faturas). */
    public static function letterHtml(Db $db, int $party, ?string $asOf = null, ?int $level = null, bool $autoprint = false, ?string $body = null): string
    {
        $p = self::preview($db, $party, $asOf, $level);
        $e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $m = static fn($v) => Money::format((int) $v);
        $cu = $p['party'];
        $text = trim($body ?? $p['body']);
        // na carta a tabela substitui a lista de faturas da mensagem
        $identity = Company::identityText($db); // na carta as menções legais vão no rodapé (não se repetem no texto)
        $paras = array_filter(preg_split('/\n{2,}/', $text), static fn($x) => !preg_match('/^- /m', $x) && !str_starts_with($x, 'Total em atraso') && trim($x) !== $identity);
        $split = 2; // tabela depois do parágrafo de introdução
        $parts = array_values($paras);
        $before = implode('', array_map(static fn($x) => '<p>' . nl2br($e($x)) . '</p>', array_slice($parts, 0, $split)));
        $after = implode('', array_map(static fn($x) => '<p>' . nl2br($e($x)) . '</p>', array_slice($parts, $split)));
        $rows = '';
        foreach ($p['docs'] as $d) {
            $rows .= "<tr><td>{$e($d['doc_no'])}</td><td>" . self::dmy($d['date']) . '</td><td>' . self::dmy($d['due_date'] ?: $d['date']) . "</td><td class=num>{$d['days_overdue']}</td><td class=num>{$m($d['total_cents'])}</td><td class=num>{$m($d['open_cents'])}</td></tr>";
        }
        $logo = $db->meta('company_logo');
        $logoHtml = $logo ? '<img class=logo src="' . $e($logo) . '" alt="">' : '';
        $legal = Company::identityHtml($db); // menções obrigatórias na correspondência (art. 169.º do CSC)
        $company = $e(Company::firma($db)) . '<br>NIF ' . $e($db->meta('company_nif')) . '<br>' . $e(implode(', ', array_filter([$db->meta('company_address'), $db->meta('company_city')])))
            . '<br>' . $e(implode(' · ', array_filter([$db->meta('company_phone'), $db->meta('company_email')])));
        $title = $e(self::LEVELS[$p['level']]);
        $city = $e($db->meta('company_city') ?: '');
        $date = self::dmy($p['as_of']);
        $auto = $autoprint ? '<script>window.addEventListener("load",()=>setTimeout(()=>window.print(),300))</script>' : '';
        return <<<HTML
<!doctype html>
<html lang="pt"><head><meta charset="utf-8"><title>Lembrete de pagamento {$e($cu['name'])}</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  @page { size: A4; margin: 18mm; }
  body { font: 12.5px/1.55 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1c2430; margin: 0; background: #eef1f5; }
  .page { background: #fff; max-width: 210mm; margin: 16px auto; padding: 18mm; box-shadow: 0 4px 24px rgba(0,0,0,.08); }
  .bar { max-width: 210mm; margin: 16px auto 0; display: flex; gap: 8px; justify-content: flex-end; }
  .bar button { font: inherit; font-size: 14px; padding: 8px 16px; border-radius: 6px; border: 1px solid #c8d0da; background: #fff; cursor: pointer; }
  .bar button.primary { background: #0f5ea8; color: #fff; border-color: #0f5ea8; }
  header { display: flex; justify-content: space-between; gap: 24px; }
  .logo { max-height: 60px; max-width: 200px; display: block; margin-bottom: 8px; }
  .to { margin: 28px 0 20px auto; width: 45%; }
  h1 { font-size: 16px; margin: 0 0 12px; }
  table { width: 100%; border-collapse: collapse; margin: 8px 0 16px; }
  th { text-align: left; font-size: 10px; text-transform: uppercase; color: #5b6675; border-bottom: 1.5px solid #1c2430; padding: 6px 4px; }
  td { padding: 5px 4px; border-bottom: 1px solid #e3e7ec; }
  tfoot td { border-top: 1.5px solid #1c2430; border-bottom: 0; font-weight: 700; }
  .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .legal-id { margin-top: 32px; padding-top: 8px; border-top: 1px solid #e3e7ec; color: #3d4756; font-size: 10px; }
  @media print { body { background: #fff; } .page { box-shadow: none; margin: 0; padding: 0; max-width: none; } .bar { display: none; } }
</style></head><body>
<div class="bar"><button onclick="window.close()">Fechar</button><button class="primary" onclick="window.print()">Imprimir / guardar PDF</button></div>
<div class="page">
  <header><div>$logoHtml<b>$company</b></div><div style="text-align:right">{$city}{$e($city ? ', ' : '')}{$date}</div></header>
  <div class="to"><b>{$e($cu['name'])}</b><br>NIF {$e($cu['nif'] ?: '—')}<br>{$e(implode(', ', array_filter([$cu['address'] ?? '', $cu['city'] ?? ''])))}</div>
  <h1>{$title}: faturas por pagar</h1>
  $before
  <table><thead><tr><th>Fatura</th><th>Data</th><th>Vencimento</th><th class=num>Dias de atraso</th><th class=num>Total</th><th class=num>Em dívida</th></tr></thead>
    <tbody>$rows</tbody><tfoot><tr><td colspan=5>Total em atraso</td><td class=num>{$m($p['total_cents'])} ECV</td></tr></tfoot></table>
  $after
  $legal
</div>$auto
</body></html>
HTML;
    }
}
