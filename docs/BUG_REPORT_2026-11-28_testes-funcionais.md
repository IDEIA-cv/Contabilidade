# Correções dos testes funcionais — 28/11/2026 (v0.8.0, esquema v12)

Falhas encontradas no teste funcional "como contabilista" (68 cenários em código + browser; relatório PDF entregue à parte) e corrigidas na mesma sessão. Cada falha foi reproduzida antes da correção e verificada depois em código (`tests/unit/CorrectionsTest.php`, cenários) e no browser (instância isolada).

## N9 + D4 — Anulação de documentos fiscais já comunicados ou declarados

- **Problema:** `Sales::cancel` anulava qualquer documento emitido. Uma fatura com estado e-Fatura "autorizado" era anulada sem aviso (o quadro da e-Fatura desaparecia e nada era comunicado); uma fatura de um mês com IVA já apurado era anulada e o estorno caía nesse mês (com a data original), alterando um período declarado sem entrar em nenhum apuramento. Uma nota de débito sobre a fatura anulada ficava ativa.
- **Regra de negócio:** uma fatura comunicada à DNRE não se anula; corrige-se com nota de crédito.
- **Correção:** `Sales::cancelBlock()` / `Purchases::cancelBlock()` recusam a anulação quando o documento foi comunicado (autorizado/enviado), o IVA do mês já foi apurado (`Vat::postedPeriods`), o período está bloqueado ou o exercício fechado, ou há recibos/NC/**ND** ativos. `get()` devolve `cancel_block` e o ecrã mostra o motivo em vez do botão "Anular".
- **Verificação:** testes unitários "anular: …" (3); cenários D4, D5, N9; browser: FT autorizada e FT de janeiro apurado sem botão e com a mensagem, e o servidor recusa o pedido direto.

## N1 — Segunda nota de crédito sobre a mesma fatura impossível no ecrã

- **Problema:** `Sales::derive` gravava o rascunho da NC com as quantidades completas da fatura e `Sales::save` validava logo o limite (total ≤ ainda por creditar); depois de uma NC parcial, o botão falhava sempre.
- **Correção:** o rascunho traz só as quantidades ainda por creditar (`linesStillToCredit`); o limite passou para `Sales::issue`; `get()` devolve `credit_info` (total, já creditado, por creditar) e o ecrã mostra-o na NC; fatura totalmente creditada dá mensagem clara.
- **Verificação:** teste "notas de crédito: várias…"; cenário N1; browser: segunda NC proposta com 8 de 10 unidades, 9 recusadas com a mensagem do limite, 3 emitidas.

## N2 — Estorno manual de lançamentos gerados por documentos

- **Problema:** o botão "Estornar" do ecrã de lançamentos estornava o lançamento de uma fatura; o documento ficava "emitido" sem contabilidade e deixava de poder ser anulado ("Este lançamento já foi estornado").
- **Correção:** `Ledger::originDoc()` identifica a origem (venda, compra, imobilizado, CMVMC, fecho/abertura); `entries.reverse` passa a usar `Ledger::reverseManual()`, que recusa esses lançamentos. Os estornos internos (anulação de documentos, imobilizado, inventário) continuam a usar `reverseEntry`. O ecrã esconde "Estornar" e mostra a ligação à origem. O apuramento do IVA continua estornável (é o caminho documentado para o refazer).
- **Verificação:** teste "estorno manual…"; cenário N2; browser: VEN/1 sem botão, com "Abrir FT 2025/1", e pedido direto recusado.

## N3 — Mapa do IVA por código mostrava a base como IVA nas isenções

- **Problema:** em `Vat::settlement` o IVA de cada código era crédito − débito de todas as linhas com esse código; nas isenções a linha é de rendimento, por isso aparecia a base (ex.: ISE base 3 000, IVA 3 000).
- **Correção:** o IVA por código e por terceiro soma só as linhas das contas 243x.
- **Verificação:** teste "mapa do IVA…"; cenário N3; browser: ISE base 3 000,00, IVA 0,00.

## I7/I8 — Hash não protegia o IVA dos lançamentos nem as linhas dos documentos

- **Problema:** o hash dos lançamentos cobria conta, débito, crédito e terceiro; alterar no ficheiro a base/código de IVA não era detetado. O hash dos documentos de venda cobria data, hora, número, total e NIF; as linhas podiam ser alteradas mantendo o total.
- **Correção (esquema v12):** colunas `entries.hash_v` e `sales_docs.hash_v`. Versão 2: lançamentos incluem código de IVA, base de IVA e descrição de cada linha; documentos incluem o resumo SHA-256 das linhas (e liquidações dos recibos). Registos antigos ficam com `hash_v = 1` e são verificados com o cálculo antigo (cópias das empresas de demonstração migradas: 447 e 482 lançamentos e 31 documentos continuam válidos).
- **Limitação que se mantém:** sem chave/assinatura, quem conheça o algoritmo pode recalcular a cadeia (aviso I9 do relatório).
- **Verificação:** teste "hash v2…"; cenários I7, I8; browser: depois de adulterar, "cadeia quebrada no lançamento 1" e "O documento FT 2025/2 foi alterado depois de emitido".

## F2 — Contas de caixa/banco fixas (subcontas bloqueavam recebimentos)

- **Problema:** `Sales::cashAccount` usava `sales_bank_account`/`sales_cash_account` (por omissão 121/111) sem forma de as alterar nem de escolher a conta no documento; com 1211/1212 criadas, qualquer recebimento por transferência falhava.
- **Correção:** campo `cash_account` (FR, TV, RC, FP, PG; colunas novas no esquema v12), validado como conta de tesouraria de movimento; contas por omissão editáveis em Empresa e cópias (`company.update`); mensagem clara quando a conta por omissão tem subcontas. No ecrã, o campo propõe a conta do meio de pagamento e fica vazio (obrigando a escolher) se essa conta não for de movimento.
- **Verificação:** teste "conta de caixa/banco…"; cenário F2; browser: FR em 1212, recibo em 1211 (por omissão), pagamento a fornecedor em 1212.

## B17 — Vendas aceitavam qualquer conta

- **Correção:** `Sales::requireRevenueAccount` exige classe 7 (artigos, famílias e linhas).
- **Verificação:** teste "vendas: só contas de rendimentos"; cenário B17; browser: artigo com conta 111 recusado.

## Testes

- `php tests/run.php`: 79 passam (70 anteriores + 9 novos).
- Cenários funcionais em código: as 8 falhas corrigidas passam; mantêm-se os avisos e as lacunas não abrangidos (ex.: "1.500" lido como 1,50, crédito de IVA do período anterior, retenções).
