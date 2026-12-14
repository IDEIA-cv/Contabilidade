# DPR — Declaração Periódica de Rendimentos (v0.27)

A DPR é a declaração mensal das retenções na fonte, entregue em XML no portal **Porton di Nos Ilha**. Fontes: *DPR/DCI – Especificação Técnica Gerador XML V07* (NOSi), *DPR – Folha de Rosto Editável v1.0.0* e *DPR – Perguntas Frequentes (FAQ) v6* (DNRE, página de documentos do Ministério das Finanças).

## O que o programa gera

Em **Pessoal → DPR (XML)**, para um mês com o processamento de salários **lançado**:

| Ficheiro | Conteúdo |
|---|---|
| `dpr_mod.xml` | Folha de rosto: tipo de entrega (`dec`), anexos (`sal=1`, `cli=0`, `for=0`), ano, período, repartição (`cd_af`), NIF e nome, G1–G7, total a pagar, observações e data de emissão |
| `dpr_sal.xml` | Anexo de salários: uma linha por trabalhador e período, e os totais de controlo |

Os dois vão num zip (`dpr_<NIF>_<AAAA-MM>.zip`) e também se descarregam em separado. Cada exportação fica guardada em `dpr_declarations` tal como foi gerada.

**Ainda não gerados:** anexo de fornecedores (G2–G7) e anexo de clientes. O ecrã avisa quando há pagamentos a fornecedores ou recebimentos de clientes com retenção no mês.

## Linhas do anexo de salários

| Atributo | Linha do mês (`AAAA-MM`) | Linhas `AAAA-13` (Natal), `AAAA-14` (prémio), `AAAA-15` (férias) |
|---|---|---|
| `base` | vencimento base − faltas | valor do subsídio |
| `aces` | abonos que contam para o IRPS (sem os de retenção autónoma) | 0 |
| `isento` | abonos que não contam para o IRPS | 0 |
| `trib` | `base` + `aces` | valor do subsídio |
| `ir_teu` | IRPS do mês (total − retenções autónomas) | retenção autónoma do subsídio |
| `inps` | INPS do trabalhador do mês | INPS do subsídio |
| `outros` | descontos do tipo penhora, quota sindical e seguro (`Payroll::DPR_OTHER_DEDUCTIONS`) | 0 |
| `tipologia` | ficha do trabalhador (A.1 a A.5, por omissão A.1) | igual |
| `tp_oper` | `N` | `N` |

Regras (FAQ e scripts da folha de rosto): valores em escudos inteiros, arredondamento comum por retenção (0,5 para cima); sem negativos; totais somados a partir das linhas arredondadas; G1 = total de `ir_teu`; total a pagar = G1 + G2…G7; data de emissão depois do fim do mês; NIF com 9 algarismos, o primeiro de 1 a 5. Trabalhadores com retenção 0 também entram (a FAQ pede as linhas mesmo à taxa 0).

## Retenção autónoma por subsídio (correção do cálculo)

O art. 70.º, n.os 9 e 10, do CIRPS e a FAQ dizem que o subsídio de Natal, o prémio de produtividade e o subsídio de férias têm retenção autónoma **cada um pela sua fórmula**. Até à v0.26 o programa somava todos os abonos de retenção autónoma numa só base. Desde a v0.27 (`Payroll::compute`):

- cada tipo de abono com retenção autónoma é calculado em separado (tabela ou taxa da ficha);
- a parte de cada um (IRPS e INPS) fica em `payroll_lines.separate_detail`;
- com o IRPS indicado à mão, o total manda e a parte de cada subsídio fica na proporção do cálculo.

Os processamentos já lançados não mudam. Na DPR de um processamento anterior, o IRPS lançado é repartido pelo cálculo atual sem mudar o total (só pode haver 1 escudo de diferença por linha no arredondamento; o ecrã avisa).

Cada tipo de abono com retenção autónoma precisa da **linha da DPR** (13, 14 ou 15) em Pessoal → Tipos de abono. A migração v25 põe-na nos três abonos criados pela aplicação; para outros, a exportação recusa até ser indicada.

## Tipo de entrega

Sugerido pelo programa: **4** (substituição) se o mês já foi exportado; senão **1** (no prazo) até ao prazo do IRPS do processamento, **2** (fora do prazo) depois. Uma substituição reenvia a declaração completa, dentro do prazo e antes de pagar o DUC.

## Validação (XSD)

A especificação V07 manda validar os XML com os XSD em `https://nosiapps.gov.cv/grexsd/2015/dpr/`, mas esse endereço já não responde e os ficheiros não estão na página da DNRE nem em efatura.cv. Por isso, a pasta `resources/dpr/xsd/` tem XSD **escritos por nós** a partir da especificação (campos, valores permitidos e exemplos), da folha de rosto oficial (inteiros sem negativos, NIF de 9 algarismos começado por 1 a 5, códigos das repartições) e da Portaria n.º 6/2015: `comum.xsd`, `dpr_mod.xsd`, `dpr_sal.xsd`, e ainda `dpr_cli.xsd` e `dpr_for.xsd` para a fase 2.

`Dpr::validate()` valida cada ficheiro com o seu XSD e confere as somas que um XSD não consegue: tributável = base + acessórios, totais = soma das linhas (C e A subtraem) e `tp` = G1 + … + G7. A exportação só grava e descarrega se os dois ficheiros passarem; senão mostra os primeiros 5 problemas.

Não são os XSD oficiais. Quando a DNRE ou a NOSi os fornecerem, substituem os ficheiros com o mesmo nome. Os testes em `DprTest` mostram logo se os XML gerados deixam de passar.

## Por confirmar

- **XSD oficiais**: pedir à DNRE ou à NOSi. Até lá, valem os nossos (ver acima). A prova definitiva é uma primeira entrega no Porton di Nos Ilha, que valida no momento do envio (Portaria n.º 6/2015, art. 3.º).
- **Pagamentos fracionados de um subsídio**: a FAQ pede o valor total do ano na coluna `base`; o programa põe o valor pago no mês e avisa quando o mesmo subsídio já foi pago noutro mês do ano.
- **Correções fora do prazo** (`tp_oper` O, C, E, A): não geradas (fase 3).
- **Coluna `outros`**: penhoras, quotas sindicais e seguros (confirmar com o contabilista).
