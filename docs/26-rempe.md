# REMPE (micro e pequenas empresas)

> **Estado (v0.18.0):** fase 1 "faturar certo" (v0.17, `src/Regime.php`) e fase 2 "TEU" (v0.18, `src/Teu.php`) feitas, sem mudar o esquema (v18). Testes em `tests/unit/RempeTest.php`, `tests/unit/TeuTest.php` e `tests/e2e/rempe.mjs`. As fases 3 e 4 (Modelo 107 e livros, limites e saída do regime) continuam por fazer.

Regime Jurídico Especial das Micro e Pequenas Empresas: **Lei n.º 70/VIII/2014, de 26/08**, republicada no B.O. I Série n.º 53 de 28/04/2020 (com a Lei n.º 86/IX/2020) e alterada nos art. 28.º e 31.º pela Lei n.º 116/IX/2021. Certificação: Decreto Regulamentar n.º 6/2015 (Pró-Empresa, ex-ADEI). A análise completa (regras, o que falta e plano por fases) está nos ficheiros do projeto: `legal/analise-rempe.md` e `legal/plano-rempe.md`.

## Regras que o programa aplica (v0.17)

O **Tributo Especial Unificado (TEU)** substitui o IRPC/IRPS, o IVA, o imposto de incêndio e a contribuição da entidade patronal para a segurança social (art. 24.º, n.º 3). Por isso, nas datas em que a empresa está no REMPE:

| Regra | Artigo | Onde |
|---|---|---|
| Faturas, faturas-recibo, talões e notas de débito sem IVA, com a menção "Tributo Especial Unificado" (motivo oficial 20 da e-Fatura). Exportação (motivo 4) e serviços fora do território (motivo 13) aceites, a confirmar com a DNRE | 28.º, n.º 3 | `Regime::assertSale` em `Sales::issue`; `Regime::saleProblems` em `Efatura::buildXml`. Notas de crédito seguem a fatura que corrigem; orçamentos, pró-formas e guias não são verificados |
| Código de IVA "TEU" (0%, isento) criado na empresa e proposto nas linhas e artigos novos; motivo 20 preenchido sozinho | 28.º | `Regime::ensureCodes`, `Regime::defaultSaleCode`, `Sales::normalizeLines`/`saveItem`, `sales.js` |
| IVA das compras não dedutível: vai para o gasto, qualquer que seja o código | 28.º, n.º 4 | `Purchases` (lançamento), aviso em `purchases.js` |
| Salários sem INPS da entidade (0%, "incluído no TEU"); a parte do trabalhador e a retenção de IRPS continuam | 24.º, n.os 3 e 6 | `Payroll::employerRate` (processamento, recálculo, simulador); assistente não pede a taxa da entidade |
| Sem aviso de apuramento de IVA, sem estimativa de IRPC, sem indicador de IVA no Painel | 24.º, n.º 3 | `Calendar::vatPending`, `Closing::irpcPreview`/`irpcPost`, `Stats::dashboard`, `settings.js` |

## Regime com data

- O regime pergunta-se sempre pela **data do documento ou do período**: `Regime::at($db, $data)`, `Regime::isRempe($db, $data)`, `Regime::rempeBetween($db, $de, $ate)`.
- Histórico em `meta.regime_history` (JSON `[{from, regime, category, by, at}]`, por ordem de data; `from = 0000-01-01` = desde o início). `meta.tax_regime` guarda só o regime de hoje, para compatibilidade com cópias antigas.
- **Empresas anteriores à v0.17** não têm histórico: valem o `tax_regime` desde o início. Ao abrir uma empresa no REMPE, `company.info` cria o código TEU se faltar. Não há migração de esquema.
- **Mudar de regime** (Empresa e cópias → Dados da empresa → "Mudar de regime"; `regime.change`, só administrador): a nova data tem de ser depois da última mudança. Recusa se já houver documentos de venda emitidos desde essa data que não estejam de acordo com o regime novo (com IVA, ao entrar no REMPE; com o motivo 20, ao sair). Depois da saída, uma fatura nova com o motivo 20 é recusada (`Regime::saleProblems`, v0.23.1; antes era aceite sem IVA). Ao escolher o REMPE, o diálogo mostra as exclusões do art. 2.º, n.º 2 e pede confirmação; pede também a categoria (micro ou pequena).
- **Desfazer** a última mudança (`regime.undo`) com a mesma verificação. Tudo fica no registo de auditoria (`empresa.regime`, `empresa.regime_desfeito`).

## TEU (v0.18)

Ecrã **Relatórios → Apuramento do TEU** (`#teu`, `assets/js/views/teu.js`; só aparece a empresas que estão ou estiveram no REMPE). Cálculo em `Teu::quarter($db, $ano, $trimestre)`, sem gravar nada:

| Passo | Regra | Artigo |
|---|---|---|
| Volume de negócios | Faturas, faturas-recibo, talões e notas de débito emitidos nos dias em que a empresa estava no REMPE, **antes de descontos** e sem IVA (`net_cents + discount_cents`); as notas de crédito abatem (a confirmar com a DNRE) e aparecem à parte | 3.º, n.º 1, b) |
| Incentivo POS | Se a empresa aderiu (data na ficha), durante 2 anos: base −25% nos trimestres com **mais de 80%** recebido por cartão (FR/TV e recibos com meio `CC`) | 41.º, n.os 9 e 11 |
| Taxa | Regra com data `teu_rate_bp` (4%) | 25.º |
| Redução do início | Opção na ficha + data de constituição (depois de 27/08/2014): micro −30% nos 2 primeiros anos; pequena −30% no 1.º e −20% no 2.º, contados da constituição | 41.º, n.os 1 e 2 |
| Micro isenta | Categoria micro no fim do trimestre e volume de negócios de referência até `teu_micro_exempt_cents` (1.000.000$): TEU 0 e declaração anual em janeiro. Referência = ano anterior; sem vendas no ano anterior, o ano em curso até ao fim do trimestre (provisório) | 41.º, n.º 5; 26.º, n.º 5; 4.º |
| Prazo | Último dia útil de abril, julho, outubro e janeiro (`Teu::dueDate`, reaproveita `Payroll::salaryDueDate`: sábados, domingos e 15 de agosto) | 26.º |

- **Lançar** (`teu.post`, administrador): diário DIV, data do fim do trimestre, origem `teu`, débito `acc_teu_cost` (681), crédito `acc_teu` (2441 "TEU a pagar", criada sozinha debaixo de 244 se 244 não tiver movimentos). Se o valor mudar depois (documentos novos ou anulados), o estado passa a "Valor mudou" e "Corrigir lançamento" estorna o anterior e lança o novo. Depois de pago, não se corrige (declaração de substituição, fora do programa).
- **Pagar** (`teu.pay`): débito 2441, crédito caixa/banco (meio e conta como nos salários).
- **Estado** de cada trimestre em `meta.teu_quarters` (`{"2026-1": {amount, entry_id, payment_entry_id, by, at}}`); entregas da declaração anual em `meta.teu_declarations` (`teu.declare`).
- **Calendário** (`Teu::calendarItems` em `Calendar::upcoming`, grupo `teu`): trimestres terminados do ano anterior e do corrente por lançar, por pagar ou com valor mudado, e a declaração anual da micro isenta por registar.
- **Painel**: o indicador "IVA apurado" passa a "TEU do N.º trimestre" (trimestre do último mês do período).
- **Dados do REMPE** (`teu.ficha`, no próprio ecrã do TEU): n.º e data da certidão da Pró-Empresa (aviso se não tiver o formato "número/código da ilha/ano" e lembrete dos 30 dias úteis para comunicar alterações, DR 6/2015, art. 13.º), data de constituição, redução do início, adesão ao incentivo POS. Em `meta.rempe_*`.
- **Regras** no pacote `resources/regras/cv-rempe.json` (desde 27/08/2014, a confirmar pelo contabilista): `teu_rate_bp`, `teu_micro_exempt_cents`, `teu_start_reduction_bp`, `teu_start_reduction_y2_small_bp`, `teu_pos_base_reduction_bp`, `teu_pos_min_share_bp`. Só aparecem (Parâmetros fiscais e "regras por confirmar") a empresas que estão ou estiveram no REMPE (`FiscalParams::REMPE_KEYS`, `everRempe`).

## Por fazer (plano)

- **v0.19.0**: mapa do Modelo 107 com anexos de clientes e fornecedores, livro de registo do negócio, fornecedor marcado como REMPE.
- **v0.20.0**: limites do regime em unidades de trabalho-ano, assistente de saída, aviso de pagamentos em numerário de 20.000$ ou mais, aviso de comunicação à Pró-Empresa (DR 6/2015, art. 13.º).
- A confirmar fora do programa: entrega da parte do trabalhador no INPS (mês ou trimestre), notas de crédito no volume de negócios do TEU, motivos aceites nas exportações, autoliquidação de IVA em compras de uma empresa REMPE.
