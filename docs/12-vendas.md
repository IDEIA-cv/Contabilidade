# 12. Vendas e documentos comerciais

Módulo antecipado da Fase 2 por decisão do responsável do projeto (27/11/2026): a emissão de documentos está completa e a **comunicação à DNRE (e-Fatura) fica para quando houver especificações e credenciais**. Até lá, os documentos fiscais ficam marcados como *e-Fatura: por comunicar*.

Código: `src/Sales.php` (regras), `src/SalesPrint.php` (impressão A4), `assets/js/views/sales.js` (ecrãs). Testes: `tests/unit/SalesTest.php` e o fluxo de vendas em `tests/e2e/smoke.mjs`.

## Tipos de documento

| Código | Documento | Cliente obrigatório | Lançamento contabilístico | Tipo na e-Fatura | Prazo por omissão |
|---|---|---|---|---|---|
| OR | Orçamento | sim | não | — | validade 30 dias |
| PF | Fatura pró-forma | sim | não | — | validade 15 dias |
| GE | Guia de entrega | sim | não | DTE | — |
| GT | Guia de transporte | sim | não | DTE (numeração comum com GE) | — |
| FT | Fatura | sim | sim (cliente a débito) | FTE | vencimento 30 dias |
| FR | Fatura-recibo | NIF obrigatório (ficha ou NIF sem ficha) | sim (caixa/banco a débito) | FRE | — |
| TV | Talão de venda | não (consumidor final); nome e NIF a partir de 20 000 ECV | sim (caixa/banco a débito) | TVE | — |
| ND | Nota de débito | sim | sim | NDE | vencimento 30 dias |
| NC | Nota de crédito | da fatura de origem | sim (movimentos ao contrário) | NCE | — |
| RC | Recibo | sim | sim (caixa/banco a débito, cliente a crédito) | RCE | — |
| DC | Devolução a cliente (v0.9) | da fatura | sim (cliente a débito, caixa/banco a crédito) | — (documento interno) | — |

NC, ND e RC nascem sempre de uma fatura e ficam com o cliente dela (a ND passou a herdá-lo na v0.23.1; antes pedia o cliente). As notas exigem o motivo de emissão (artigo 65.º do CIVA).

- **Nota de crédito**: botão na lista de vendas (escolhe-se a fatura, fatura-recibo, talão ou nota de débito emitidos numa janela com pesquisa) ou **Emitir nota de crédito** na página da fatura.
- **Recibo**: botão na lista de vendas (escolhe-se uma fatura por receber e abre o registo do pagamento) ou **Emitir recibo** na página da fatura. Uma fatura pode ter vários recibos (pagamentos parciais); cada recibo não pode passar do valor ainda em dívida, que a janela mostra junto com o já recebido.
- **Nota de débito**: **Emitir nota de débito** na página da fatura.
- **Devolução a cliente** (v0.9): **Devolver ao cliente** na página da fatura quando uma nota de crédito deixou o cliente com saldo a favor; o valor não passa desse saldo.
- **Fatura de adiantamento** (v0.9): caixa *Fatura de adiantamento* no formulário (receita na 218, IVA na emissão); na fatura final, **Deduzir adiantamento** acrescenta a linha de dedução.
- **Retenção na fonte e moeda estrangeira** (v0.9): campos no cabeçalho do formulário; ver [fiscalidade e pessoal](18-fiscalidade-e-pessoal.md).

### Documentos relacionados, associar e duplicar

- A página de cada documento mostra o documento de origem, as notas, os recibos, as conversões e as **associações**.
- **Associar documento** liga dois documentos do mesmo cliente que nasceram separados (ex.: o orçamento à fatura feita à parte, a guia à fatura). A associação não muda valores nem a numeração e pode ser removida. Um orçamento ou pró-forma associado a uma fatura emitida deixa de contar como "em aberto" e sai no SAF-T como faturado (`WorkStatus` F).
- **Duplicar** pede o tipo do novo documento (fatura, talão, fatura-recibo, orçamento, pró-forma ou guia) e pergunta se a cópia fica associada ao original (proposto quando o tipo muda). A cópia é um rascunho com a data de hoje.

Isenções e unidades usam as listas oficiais da e-Fatura (códigos). Com a e-Fatura ativa, cada documento fiscal recebe IUD e código QR na emissão. Ver [15-efatura](15-efatura.md).

## Numeração

- Cada tipo tem a sua numeração e a série é o ano da data do documento: `FT 2026/1`, `FT 2026/2`, `OR 2026/1`…
- O número só é atribuído na **emissão**. Os rascunhos não têm número e podem ser apagados sem deixar buracos.
- A numeração segue a ordem das datas: não é possível emitir um documento com data anterior ao último da mesma série.
- Um recibo, uma nota de crédito ou uma nota de débito não pode ter data anterior à da fatura a que se refere.
- Documentos fiscais não podem ter data futura.
- Um número nunca é reutilizado: um documento anulado mantém o número.
- Tabela `doc_series` guarda o último número, a última data e o último hash de cada série.

## Integridade

- Ao emitir calcula-se `hash = SHA-256(data; momento da emissão; n.º; total; NIF do cliente; hash anterior da série)`.
- `Sales::verifyChain` verifica números sem saltos e hashes. O resultado aparece em **Empresa e cópias → Numeração dos documentos de venda**.
- Os dados do cliente (nome, NIF, morada) são copiados para o documento na emissão. Alterar a ficha do cliente depois não altera documentos emitidos.
- Documentos emitidos não podem ser alterados. **Corrigem-se com nota de crédito.** A anulação (com motivo, estorna o lançamento na data do documento) serve só para erros detetados logo a seguir à emissão e é recusada (`Sales::cancelBlock`, mostrado no ecrã em vez do botão) quando:
  - o documento já foi comunicado à DNRE (estado e-Fatura autorizado ou enviado);
  - o IVA do mês do documento já foi apurado;
  - o período está bloqueado ou o exercício fechado;
  - há recibos, notas de crédito ou notas de débito ativos sobre o documento.
- **Notas de crédito:** podem emitir-se várias sobre a mesma fatura (ex.: duas devoluções, devolução e depois desconto), desde que a soma não ultrapasse o total da fatura. O rascunho criado a partir da fatura traz só as quantidades ainda por creditar e mostra o total, o já creditado e o que falta; o limite é verificado na emissão.
- **Conta de caixa/banco:** faturas-recibo, talões e recibos têm o campo *Conta de caixa/banco* (contas de tesouraria de movimento). Por omissão: a conta de caixa para numerário e a conta bancária para os outros meios, definidas em *Empresa e cópias* (`sales_cash_account`, `sales_bank_account`; sem definição, 111 e 121). Se a conta por omissão tiver subcontas, é obrigatório escolher.
- As linhas de venda e os artigos só aceitam contas de rendimentos (classe 7).

## Cálculos

Valores em centavos e quantidades em milésimas (`qty_milli`). Para cada linha:

```
bruto    = arred(qtd × preço)
desconto = arred(bruto × desconto%)
líquido  = bruto − desconto
IVA      = arred(líquido × taxa)
```

Arredondamento ao centavo, metade para cima. A mesma função existe no servidor (`Sales::lineAmounts`) e no browser (`lineAmounts` em `sales.js`), para o total no ecrã ser igual ao gravado. Linhas isentas exigem motivo de isenção nos documentos fiscais e nas guias.

## Lançamento automático

Na emissão de FT, FR, TV, ND, NC e RC é criado e validado um lançamento, ligado ao documento por `entry_id`.

| Documento | Diário | Débito | Crédito |
|---|---|---|---|
| FT / ND | VEN | conta corrente do cliente (`third_parties.account`, por omissão 211) | rendimentos por conta do artigo (71x/72x) + IVA liquidado (conta do código de IVA, 2433) |
| FR, TV | VEN | caixa (111) ou banco (121), conforme o meio de pagamento | igual à FT |
| NC | VEN | rendimentos + IVA (base negativa no mapa do IVA) | cliente |
| RC | CXA (numerário) ou BCO | caixa / banco (+ 241 pela retenção; + 698 se diferença de câmbio desfavorável) | cliente (+ 788 se favorável) |
| DC | CXA ou BCO | cliente | caixa / banco |
| Fatura de adiantamento | VEN | cliente ou caixa/banco | 218 + IVA liquidado |
| Linha de dedução de adiantamento | VEN | 218 (base deduzida) | — (o IVA liquidado é abatido) |

FR e TV com retenção: caixa/banco pelo total menos a retenção e 241 pela retenção.

As contas de caixa e banco podem ser mudadas em `meta.sales_cash_account` e `meta.sales_bank_account`. As linhas de IVA levam `vat_code` e `vat_base_cents`, e as linhas isentas levam o código ISE na conta de rendimentos. Assim as vendas entram automaticamente no **Apuramento do IVA**.

## Dívidas de clientes

- **Em dívida** de uma FT/ND = total − recibos emitidos − notas de crédito emitidas (`Sales::openAmount`).
- **Dívidas de clientes** (`Sales::debtors`): total por cliente com antiguidade a partir da data de vencimento (a vencer, 1–30, 31–60, 61–90, mais de 90 dias), à data escolhida. Exporta para Excel e imprime.
- **Ficha do cliente** (`#/c/<empresa>/cliente/<id>`): em dívida, vencido, faturado e recebido no ano. Tem três separadores: faturas por pagar (com **Emitir recibo** em cada linha), extrato de conta corrente com saldo acumulado, e últimos documentos.
- **Movimentos e extrato** (clientes e fornecedores): extrato de conta corrente a partir da **contabilidade** (`Reports::partyStatement`), com saldo inicial do exercício, todos os movimentos validados do terceiro nas contas correntes (classe 2, exceto Estado 24: 21 clientes, 22 fornecedores, 27/28 outros), saldo acumulado, filtro por conta, Excel e impressão. Inclui faturas emitidas aqui, faturas de fornecedores, pagamentos e histórico importado.
  - O saldo segue o sentido natural: num cliente é positivo quando o cliente deve; num fornecedor é positivo quando a empresa deve.
  - A ficha do fornecedor abre em `#/c/<empresa>/terceiro/<id>`. Em **Clientes e fornecedores**, cada linha tem a ligação "extrato".
- **Imprimir extrato** (`party.statement_print`) gera uma página A4 para enviar em PDF. No cliente junta a lista de faturas por pagar e o IBAN da empresa.
- O painel mostra o total por receber e o vencido, com ligação para esta página.

### Lembretes de cobrança (v0.11)

- **Lembrete** em cada cliente com valores vencidos (na lista de dívidas e na ficha): a mensagem traz as faturas vencidas, dias de atraso, valores, total e o IBAN da empresa (`Reminders::preview`).
- Três tons: aviso amigável, segundo aviso (prazo de 8 dias) e último aviso. O programa propõe o seguinte ao último enviado desde a fatura vencida mais antiga; o utilizador pode mudar o tom e o texto.
- Envio pelo programa de email do computador (sem SMTP, como os documentos) com a **carta de cobrança** em PDF, ou carta impressa (`reminders.print`) e "Registar carta entregue". Cada envio fica em `sales_reminders` (um por dia e por meio) e no registo de auditoria.
- A coluna "Último lembrete" mostra a data (cor pelo nível). O Painel avisa dos clientes com valores vencidos sem lembrete há mais de 15 dias.

## Avenças (faturas recorrentes, v0.11)

- Ecrã **Vendas → Avenças** (`#/c/<empresa>/avencas`): cliente, fatura ou fatura-recibo, linhas, periodicidade (mensal, bimestral, trimestral, semestral, anual), próxima fatura, data de fim opcional, prazo de pagamento, meio de pagamento e observações.
- Nas descrições e observações `{mes}`, `{ano}` e `{periodo}` passam a "novembro", "2026" e "novembro de 2026" (ou "novembro de 2026 a janeiro de 2027" numa trimestral).
- Ao gravar, as linhas são validadas como numa fatura (ensaio de gravação de um rascunho, desfeito no fim) e o total fica guardado.
- **Gerar faturas** cria um documento por cada período por faturar até à data escolhida (hoje ou anterior), que é também a data dos documentos; no máximo 12 períodos por avença de cada vez. A próxima data avança na mesma transação: gerar duas vezes, ou dois utilizadores ao mesmo tempo, não duplica.
- Os documentos ficam em **rascunho** por omissão; "Emitir já" ou "Emitir os rascunhos" emite-os (numeração, e-Fatura, lançamento). Se um falhar (ex.: fatura-recibo sem NIF), fica em rascunho e o erro é indicado; as outras avenças continuam.
- O Painel avisa das faturas de avenças por gerar e dos rascunhos de avenças por emitir. A lista mostra a faturação mensal recorrente.

## Artigos

Tabela `items`: código (automático P0001/S0001 se vazio), descrição, tipo (produto/serviço), unidade, preço sem IVA, código de IVA, motivo de isenção, conta de rendimentos (por omissão 711 para produtos e 721 para serviços), código de barras e ativo.

- No formulário pode escrever o preço com IVA, e o preço sem IVA é calculado.
- Um artigo já usado em documentos não se apaga: fica inativo.
- **Famílias de artigos** (esquema v6, tabela `item_families`): tipos definidos pelo utilizador, por exemplo Bebidas, Materiais ou Formação. Criam-se em **Artigos → Famílias de artigos**.
  - Cada família tem tipo (produtos/serviços), IVA, motivo de isenção e conta de rendimentos por omissão.
  - Ao escolher a família num artigo, esses campos são preenchidos, e pode alterá-los.
  - A lista de artigos filtra por família.
  - Apagar uma família não apaga os artigos: ficam sem família.

## Impressão

`sales.print` devolve uma página HTML A4 com logótipo, dados da empresa, cliente, linhas, quadro de IVA por taxa com motivos de isenção, totais, observações, IBAN e rodapé.

- O botão **Imprimir / guardar PDF** usa o diálogo do browser, que funciona offline e sem bibliotecas.
- O botão **Enviar por email** (documentos emitidos) não envia nada sozinho nem pede configuração (sem SMTP): (1) abre a impressão do documento com o diálogo de impressão já aberto (`sales.print&autoprint=1`) para guardar o PDF; (2) abre o programa de email do computador por `mailto:` com o email da ficha do cliente, o assunto e uma mensagem já preenchidos (editáveis), e o utilizador só anexa o PDF. Para quem usa email no navegador há **Copiar a mensagem**. Sem email na ficha, o campo fica vazio e a janela indica onde o acrescentar.
- Os rascunhos e os documentos anulados levam uma marca de água.
- Os dados da empresa para os documentos editam-se em **Empresa e cópias**: telefone, email, IBAN, rodapé e logótipo (PNG/JPG até 300 KB, guardado no ficheiro da empresa).

## Exportar documentos em ZIP

Na lista, marque as caixas dos documentos (a seleção mantém-se ao mudar de página e limpa-se quando os filtros mudam) e use **Exportar N em ZIP**. Sem nada marcado, o botão **Exportar ZIP** exporta todos os documentos que cumprem os filtros (com confirmação). Máximo de 1000 documentos de cada vez (`DocExport::MAX_DOCS`).

O ZIP (`documentos_vendas_<NIF>_<data>.zip`) tem uma pasta por tipo com cada documento em HTML pronto a imprimir ou guardar em PDF, o XML da e-Fatura dos documentos com IUD, `documentos.csv` (um documento por linha), `linhas.csv` e `LEIA-ME.txt`. Os CSV usam ponto e vírgula e UTF-8 com BOM para abrir diretamente no Excel.

## Esquema (v5, v6, v8 e v10)

v10: `sales_doc_links (a_id, b_id)` com `a_id < b_id`, para as associações livres. A origem fiscal (notas, recibos, conversões) continua em `sales_docs.origin_id`.


Na v8 `sales_docs` ganhou `iud`, `efatura_message`, `efatura_at`, `efatura_mode` e `issue_reason`. Tabelas `item_families` (v6), `items` (com `family_id` desde a v6), `doc_series`, `sales_docs`, `sales_doc_lines`, `sales_settlements` (recibo → faturas liquidadas). Ver [modelo de dados](04-modelo-de-dados.md).

## Desempenho

5 000 faturas e 2 500 recibos foram emitidos em 19 s (cerca de 2,5 ms cada, com lançamento contabilístico). A lista, a lista de dívidas, o resumo e a verificação da cadeia demoram 10 a 25 ms.

## Falta

- Homologação do envio pelo Middleware com uma conta de teste da DNRE.
- Secção `SourceDocuments/SalesInvoices` no SAF-T CV (o XSD 1.01_01 já está em `resources/efatura/xsd`).
