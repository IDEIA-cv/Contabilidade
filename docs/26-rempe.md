# REMPE (micro e pequenas empresas)

> **Estado (v0.17.0):** fase 1 "faturar certo" feita (sem mudar o esquema, v18): `src/Regime.php`, testes em `tests/unit/RempeTest.php` e `tests/e2e/rempe.mjs`. As fases 2 a 4 (TEU, Modelo 107 e livros, limites e saída do regime) continuam por fazer.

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
- **Mudar de regime** (Empresa e cópias → Dados da empresa → "Mudar de regime"; `regime.change`, só administrador): a nova data tem de ser depois da última mudança. Recusa se já houver documentos de venda emitidos desde essa data que não estejam de acordo com o regime novo (com IVA, ao entrar no REMPE; com o motivo 20, ao sair). Ao escolher o REMPE, o diálogo mostra as exclusões do art. 2.º, n.º 2 e pede confirmação; pede também a categoria (micro ou pequena).
- **Desfazer** a última mudança (`regime.undo`) com a mesma verificação. Tudo fica no registo de auditoria (`empresa.regime`, `empresa.regime_desfeito`).

## Por fazer (plano)

- **v0.18.0, TEU**: cálculo trimestral (4% do volume de negócios sem dedução de descontos, reduções do art. 41.º, isenção da micro até 1.000.000$), lançamento (681 / 2441), prazos no Calendário (último dia útil de abril, julho, outubro e janeiro), indicador no Painel, pacote de regras `cv-rempe`, ficha REMPE em `Company` (certidão, data de constituição, POS).
- **v0.19.0**: mapa do Modelo 107 com anexos de clientes e fornecedores, livro de registo do negócio, fornecedor marcado como REMPE.
- **v0.20.0**: limites do regime em unidades de trabalho-ano, assistente de saída, aviso de pagamentos em numerário de 20.000$ ou mais, aviso de comunicação à Pró-Empresa (DR 6/2015, art. 13.º).
- A confirmar fora do programa: entrega da parte do trabalhador no INPS (mês ou trimestre), notas de crédito no volume de negócios do TEU, motivos aceites nas exportações, autoliquidação de IVA em compras de uma empresa REMPE.
