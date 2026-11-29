# Fiscalidade e pessoal (v0.9)

Funcionalidades acrescentadas na versão 0.9 para fechar as lacunas do relatório de testes funcionais de 28/11/2026
(cenários B8, B9, B13, B14, C6, C7, C8, G1 e H7). Esquema v13.

> **Taxas e regras legais:** a aplicação **não traz taxas pré-preenchidas** de INPS, IRPS ou IRPC. São configuráveis em
> *Empresa e cópias → Parâmetros fiscais* e começam em branco; as operações que precisam delas recusam-se até serem
> definidas. Confirme sempre os valores em vigor com o contabilista certificado.

## Parâmetros fiscais (`FiscalParams`)

Guardados em `meta` com o prefixo `fp_`. Ações `fiscal.params` (leitura) e `fiscal.save` (contabilista).

| Chave | Por omissão | Uso |
|-------|-------------|-----|
| `irpc_rate_bp` | por definir | Estimativa do IRPC |
| `inps_employee_bp`, `inps_employer_bp` | por definir | Processamento de salários (copiadas para cada processamento) |
| `acc_withholding_suffered` | 241 | Retenções sofridas (clientes que retêm) |
| `acc_withholding_made` | 242 | Retenções feitas (a fornecedores e IRPS dos trabalhadores) |
| `acc_fx_loss` / `acc_fx_gain` | 698 / 788 | Diferenças de câmbio desfavoráveis / favoráveis |
| `acc_irpc` | 241 | Conta do imposto estimado |
| `acc_payroll_payable`, `acc_payroll_cost`, `acc_payroll_charges`, `acc_inps`, `acc_payroll_other` | 231, 632, 635, 245, 238 | Lançamento dos salários |

As contas por omissão são uma primeira proposta (SNCRF) a validar com o contabilista.

## Códigos de IVA (ecrã *Dados e configuração → Códigos de IVA*)

- Criar códigos novos (código até 10 letras ou algarismos, aceite no SAF-T): liquidado (conta 2433…), dedutível (2432…) ou isento.
- **% dedutível** (compras): abaixo de 100, a parte não dedutível vai para a conta de gasto da linha (IVA não dedutível, pro rata).
- **Autoliquidação** (compras de serviços ao estrangeiro): o IVA não entra no total a pagar ao fornecedor; é lançado na 2433 (crédito, com base) e deduzido na 2432 (pela % dedutível).
- Um código já usado só pode mudar de nome e de estado (ativo/inativo); os inativos deixam de aparecer nos formulários.
- O mapa do IVA por código mostra o liquidado (2433) e o dedutível (2432) em colunas separadas.

## Retenção na fonte

- Por linha (`withholding_bp`) em vendas e compras; o cabeçalho do formulário aplica a mesma % a todas as linhas.
- **Vendas**: a e-Fatura leva um segundo imposto na linha (`TaxTypeCode` IR) e `WithholdingTaxTotalAmount`; o recibo debita a 241 pelo valor retido (proporcional ao valor liquidado, pode ser alterado). FR/TV com retenção: caixa = total − retenção, mais 241.
- **Compras**: o pagamento credita a 242 pela retenção. FP com retenção: caixa = total − retenção, mais 242.
- O SAF-T leva `WithholdingTax` nos pagamentos com retenção.

## Moeda estrangeira

Seguindo a regra da e-Fatura, os documentos ficam **em CVE**; a moeda e o câmbio são informativos (`PayableAlternativeAmount`).
No recebimento ou pagamento pode indicar o valor efetivo em CVE: a diferença vai para 698 (perda) ou 788 (ganho). A diferença só é aceite em documentos com moeda estrangeira.

## Adiantamentos de clientes

1. **Fatura de adiantamento** (caixa *Fatura de adiantamento* no formulário): a receita vai para a 218 e o IVA é liquidado na emissão.
2. Na fatura final, **Deduzir adiantamento** acrescenta uma linha de dedução (`line_type = 'D'`, e-Fatura `LineTypeCode` D) que debita a 218 e abate a base e o IVA. Só em FT/FR/TV, do mesmo cliente e até ao valor por deduzir.
3. Uma fatura de adiantamento já deduzida não pode ser anulada.

## Devolução a cliente (DC)

Quando uma nota de crédito deixa o cliente com saldo a favor (fatura já paga), o botão **Devolver ao cliente** emite um documento interno DC (não vai à e-Fatura): débito 211, crédito caixa/banco. O valor não pode passar do saldo a favor.

## Salários (módulo *Pessoal*, modelo simplificado)

- **Trabalhadores**: nome, NIF, n.º INPS, função, vencimento base, subsídios fixos (contam ou não para INPS/IRPS), taxa de IRPS, datas de admissão e saída, IBAN.
- **Processamento mensal** (um por mês): uma linha por trabalhador ativo. Editáveis em rascunho: base, subsídios, outros abonos, faltas, IRPS e outros descontos.
  - INPS = taxa × (ilíquido − subsídios fora da base).
  - IRPS = taxa da ficha × mesma base, **ou** o valor indicado à mão (`irps_manual = 1`); apagar o campo volta à taxa da ficha. A aplicação não tem as tabelas de retenção.
- **Lançamento** (diário SAL): D 632 ilíquido, D 635 INPS da entidade, C 245 INPS total, C 242 IRPS, C 238 outros descontos, C 231 líquido.
- **Pagamento**: D 231, C caixa/banco. Depois de pago, o lançamento já não se anula.
- **Recibo de vencimento** (HTML para imprimir) e **mapa INPS/IRPS** em Excel.
- O estorno manual do lançamento de salários é recusado: anula-se no processamento.

## Estimativa de IRPC (*Exercícios e fecho*)

Resultado antes de impostos + acréscimos − deduções (indicados pelo contabilista) = matéria coletável × taxa. Mostra as retenções e pagamentos por conta (saldo devedor da conta de imposto) e o valor a pagar ou a recuperar.
O lançamento (DIV, 31/12) é D 812 / C conta de imposto, uma vez por exercício; para refazer, estorna-se.
**Não calcula** derrama, tributações autónomas, benefícios fiscais nem reporte de prejuízos.

## Pressupostos por confirmar com contabilista

- IVA exigível na emissão da fatura de adiantamento.
- Base de INPS/IRPS dos subsídios (a opção por trabalhador existe para cobrir os dois casos).
- Contas de diferenças de câmbio 698/788 e de imposto 241.
- Simplificações da estimativa de IRPC acima.
