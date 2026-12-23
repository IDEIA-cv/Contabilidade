# Documentação técnica do IDEIA Contabilidade, versão 0.37.1

Documentação para a Administração Fiscal prevista no regime jurídico da fatura eletrónica (Decreto-Lei n.º 79/2020, de 12 de novembro, art. 9.º, n.os 3 e 5). Uma cópia de cada versão publicada fica em `docs/tecnica/` no pacote do programa e está disponível no próprio programa (Fatura eletrónica → Documentação oficial → Documentação técnica).

| Item | Valor |
|---|---|
| Programa | IDEIA Contabilidade |
| Produtor | IDEIA |
| Versão | 0.37.1 |
| Versão do esquema de dados | 27 |
| Licença | Código aberto (ver LICENSE) |
| Tecnologia | PHP 8 com SQLite (um ficheiro `.ideia` por empresa), interface no browser, sem nuvem |

## 1. Funcionalidades

- Contabilidade (SNCRF): plano de contas, diários, lançamentos com numeração sequencial por diário e exercício, balancete, extratos, balanço, demonstração dos resultados, fecho e abertura de exercícios.
- Faturação: orçamentos, pró-formas, guias, faturas, faturas-recibo, talões de venda, notas de débito e de crédito e recibos, com numeração sem saltos por tipo e série.
- Fatura eletrónica (e-Fatura da DNRE): XML de cada documento fiscal segundo o XSD oficial, IUD, envio pelo Middleware para autorização logo ao emitir, contingência, importação dos documentos recebidos e conferência do IVA. Tipos comunicados: FT (FTE), FR (FRE), TV (TVE), RC (RCE), NC (NCE), ND (NDE), GE (DTE), GT (DTE).
- Compras, fornecedores e pagamentos; IVA (apuramento e mapas); TEU no REMPE; imobilizado e inventário; salários (Pessoal); reconciliação bancária; estatísticas.
- Exportação do SAF-T (CV), validado com o XSD oficial, e de cópias exatas dos documentos (ZIP); cópias de segurança verificadas, automáticas e externas.

## 2. Ciclos de operação

1. **Venda**: rascunho (alterável) → emissão (número seguinte da série, hash encadeado, lançamento contabilístico, IUD) → envio automático à e-Fatura → autorizado (XML enviado e, quando disponível, o XML assinado ficam guardados) ou pendente/contingência (sem ligação; enviado depois) ou rejeitado (corrigir os dados e reenviar). Depois de emitido o documento não se altera: corrige-se com nota de crédito ou de débito, ou anula-se antes de comunicado e de apurado o IVA.
2. **Nota de crédito com IVA a cliente com NIF**: fica "a aguardar a manifestação do cliente" (art. 8.º, n.º 2); o apuramento do IVA avisa enquanto não houver manifestação.
3. **Compra**: importação dos DFE recebidos (XML original guardado) ou registo manual → registo contabilístico → pagamento. Notas de crédito recebidas pedem a manifestação da empresa na Plataforma Eletrónica.
4. **Contabilidade**: lançamento em rascunho → validação (numeração e hash) → estorno (nunca se apaga um lançamento validado) → apuramentos → fecho do exercício.

## 3. Controlos de acesso e auditoria

- Utilizadores com perfis (administrador, colaborador, só leitura) e permissões por área (ex.: acesso ao Pessoal); palavras-passe com hash; operações fiscais irreversíveis só para o administrador.
- Registo de auditoria (`audit_log`) de todas as operações relevantes, com data, hora e utilizador: emissão, anulação, envio à e-Fatura, validação, estornos, alterações de configuração, cópias e restauros, bloqueios e desbloqueios de integridade.
- Proteção contra edição simultânea (versão do registo) e transações com reserva de escrita.

## 4. Mecanismos de integridade

- **Lançamentos validados**: SHA-256 encadeado (`entries.hash`, `entries.prev_hash`) sobre o lançamento anterior, o número, a data, a descrição, o documento e cada linha (conta, débito, crédito, terceiro, código e base de IVA, descrição).
- **Documentos de venda emitidos**: SHA-256 encadeado por série (`sales_docs.hash`) sobre a data, a hora de emissão, o número, o total, o NIF do cliente, o hash anterior e o resumo das linhas e das liquidações; verificação de saltos na numeração.
- **XML da e-Fatura guardados**: SHA-256 de cada ficheiro (`efatura_files.sha256`); a tabela só aceita linhas novas (gatilhos recusam alterar ou apagar).
- **Falha de integridade** (art. 9.º, n.º 2, c)): a verificação corre antes das escritas (no máximo de hora a hora), ao restaurar uma cópia, ao atualizar o programa e a pedido. Com uma falha, a empresa passa a só leitura (emissão, validação e envio à e-Fatura bloqueados) e abre-se um incidente (`integrity_incidents`). O administrador descarrega o relatório técnico (falhas, hashes guardados e calculados, versão, SHA-256 do ficheiro, auditoria recente) e envia-o ao produtor. O desbloqueio exige o relato técnico do produtor (referência, conclusões e ficheiro opcional); as falhas analisadas ficam aceites e a cadeia continua a ser verificada a partir delas. Uma falha nova volta a bloquear.

## 5. Conservação dos documentos (art. 10.º e 11.º)

- Documentos emitidos: o XML enviado e a resposta da e-Fatura são guardados na autorização; o XML assinado e autorizado é pedido ao Middleware (`GET /v1/dfe/xml/{IUD}`) ou carregado a partir da Plataforma Eletrónica. O botão "Descarregar XML" serve sempre a cópia guardada.
- Documentos recebidos: o XML de cada DFE importado é guardado tal como veio, ligado à compra criada.
- Os dados de cada empresa ficam num só ficheiro SQLite no computador do contribuinte, com cópias de segurança verificadas (manuais, automáticas e num segundo destino) e exportação SAF-T.

## 6. Comunicação à AT (art. 13.º)

A página da configuração da e-Fatura mostra os dados a comunicar na Plataforma Eletrónica (NIF, estabelecimento, LED, programa, produtor, código e versão do software) e avisa quando mudam depois da última comunicação confirmada.

## 7. Dicionário de dados

Valores monetários em centavos de escudo (INTEGER); datas em texto ISO (AAAA-MM-DD, AAAA-MM-DD HH:MM:SS).

### meta

| Coluna | Tipo | Notas |
|---|---|---|
| key | TEXT | obrigatório |
| value | TEXT |  |

### fiscal_years

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| year | INTEGER | obrigatório |
| start_date | TEXT | obrigatório |
| end_date | TEXT | obrigatório |
| locked_until | TEXT | datas <= locked_until não aceitam lançamentos |
| status | TEXT | obrigatório, valores: aberto,fechado |

### accounts

| Coluna | Tipo | Notas |
|---|---|---|
| code | TEXT | obrigatório; código SNCRF, só dígitos |
| name | TEXT | obrigatório |
| parent | TEXT | → accounts |
| class | INTEGER | obrigatório; 1 a 8 |
| level | INTEGER | obrigatório |
| taxonomy | TEXT | reservado para códigos de taxonomia oficiais |
| active | INTEGER | obrigatório |

### third_parties

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| nif | TEXT |  |
| name | TEXT | obrigatório |
| kind | TEXT | obrigatório, valores: C,F,A,O; Cliente, Fornecedor, Ambos, Outro |
| address | TEXT |  |
| city | TEXT |  |
| country | TEXT | obrigatório |
| email | TEXT |  |
| phone | TEXT |  |
| account | TEXT | → accounts; conta corrente por omissão |
| external_id | TEXT | identificador no sistema de origem (importação) |
| related | INTEGER | obrigatório; v19: sócio ou parte relacionada (CSC 72.º, n.º 3, f); 230.º) |
| dpr_type | TEXT | v26: tipologia da DPR das retenções feitas a este fornecedor (B.1…E.3) |

### journals

| Coluna | Tipo | Notas |
|---|---|---|
| code | TEXT | obrigatório |
| name | TEXT | obrigatório |
| kind | TEXT | obrigatório; normal, abertura, apuramento |

### vat_codes

| Coluna | Tipo | Notas |
|---|---|---|
| code | TEXT | obrigatório |
| name | TEXT | obrigatório |
| rate_bp | INTEGER | obrigatório; taxa em pontos base (1500 = 15%) |
| kind | TEXT | obrigatório, valores: liquidado,dedutivel,isento |
| account | TEXT | → accounts |
| active | INTEGER | obrigatório; v13: códigos desativados não aparecem em documentos novos |
| deductible_bp | INTEGER | obrigatório; v13: compras: % do IVA dedutível (0 = não dedutível; o resto vai para o gasto) |
| reverse_charge | INTEGER | obrigatório; v13: compras com autoliquidação (o adquirente liquida e deduz o IVA) |
| valid_from | TEXT | v17: em vigor a partir de (NULL = sem início) |
| valid_to | TEXT | v17: em vigor até (NULL = sem fim); mudar a taxa = fechar este e criar outro |

### entries

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| fiscal_year | INTEGER | obrigatório, → fiscal_years |
| journal | TEXT | obrigatório, → journals |
| number | INTEGER | sequencial por diário e exercício, atribuído na validação |
| date | TEXT | obrigatório |
| description | TEXT | obrigatório |
| document | TEXT |  |
| status | TEXT | obrigatório, valores: rascunho,validado |
| source | TEXT | obrigatório |
| reverses | INTEGER | → entries |
| reversed_by | INTEGER | → entries |
| total_cents | INTEGER | obrigatório |
| created_at | TEXT | obrigatório |
| validated_at | TEXT |  |
| validated_seq | INTEGER | ordem de validação (cadeia de hash) |
| hash | TEXT |  |
| prev_hash | TEXT |  |
| hash_v | INTEGER | obrigatório; v12: versão do cálculo do hash (2 inclui IVA e descrição das linhas) |

### entry_lines

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| entry_id | INTEGER | obrigatório, → entries |
| line_no | INTEGER | obrigatório |
| account | TEXT | obrigatório, → accounts |
| third_party | INTEGER | → third_parties |
| description | TEXT |  |
| debit_cents | INTEGER | obrigatório |
| credit_cents | INTEGER | obrigatório |
| vat_code | TEXT | → vat_codes |
| vat_base_cents | INTEGER |  |
| cost_center | TEXT |  |

### budgets

| Coluna | Tipo | Notas |
|---|---|---|
| account | TEXT | obrigatório, → accounts |
| year | INTEGER | obrigatório |
| month | INTEGER | obrigatório |
| amount_cents | INTEGER | obrigatório; valor esperado com o sinal natural (gastos e rendimentos positivos) |

### audit_log

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| ts | TEXT | obrigatório |
| action | TEXT | obrigatório |
| details | TEXT |  |
| user | TEXT | v11: utilizador que fez a operação (vazio sem acessos configurados) |

### import_log

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| ts | TEXT | obrigatório |
| source | TEXT | obrigatório |
| filename | TEXT |  |
| summary | TEXT |  |
| content | BLOB |  |

### entry_attachments

Documentos anexos aos lançamentos (esquema v2). O conteúdo fica dentro do ficheiro da empresa, para a cópia ser completa.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| entry_id | INTEGER | obrigatório, → entries |
| filename | TEXT | obrigatório |
| mime | TEXT | obrigatório |
| size | INTEGER | obrigatório |
| sha256 | TEXT | obrigatório |
| content | BLOB | obrigatório |
| created_at | TEXT | obrigatório |

### bank_statements

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| account | TEXT | obrigatório, → accounts; conta de depósitos (12x) |
| filename | TEXT |  |
| imported_at | TEXT | obrigatório |
| date_from | TEXT |  |
| date_to | TEXT |  |
| opening_cents | INTEGER | saldo inicial do extrato (indicado ou deduzido da coluna saldo) |
| lines | INTEGER | obrigatório |

### bank_matches

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| account | TEXT | obrigatório |
| created_at | TEXT | obrigatório |
| auto | INTEGER | obrigatório |

### bank_lines

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| statement_id | INTEGER | obrigatório, → bank_statements |
| account | TEXT | obrigatório |
| date | TEXT | obrigatório |
| description | TEXT | obrigatório |
| reference | TEXT |  |
| amount_cents | INTEGER | obrigatório; positivo = entrada no banco, negativo = saída |
| balance_cents | INTEGER | saldo indicado pelo banco após o movimento |
| fingerprint | TEXT | obrigatório; evita importar o mesmo movimento duas vezes |
| match_id | INTEGER | → bank_matches |

### bank_match_ledger

| Coluna | Tipo | Notas |
|---|---|---|
| match_id | INTEGER | obrigatório, → bank_matches |
| entry_line_id | INTEGER | obrigatório, → entry_lines |

### item_families

Vendas e documentos comerciais (esquema v5) ------------------------------------------------------------- Famílias de artigos definidas pelo utilizador (esquema v6), com IVA e conta de rendimentos sugeridos para os artigos novos.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| name | TEXT | obrigatório |
| kind | TEXT | obrigatório, valores: P,S |
| vat_code | TEXT | → vat_codes |
| exemption | TEXT |  |
| account | TEXT | → accounts |
| active | INTEGER | obrigatório |

### items

Artigos (produtos e serviços) escolhidos na emissão dos documentos. Preços sem IVA, em centavos.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| code | TEXT | obrigatório |
| name | TEXT | obrigatório |
| kind | TEXT | obrigatório, valores: P,S; Produto, Serviço |
| unit | TEXT | obrigatório |
| price_cents | INTEGER | obrigatório |
| vat_code | TEXT | → vat_codes |
| exemption | TEXT | motivo de isenção (quando a taxa é 0) |
| account | TEXT | → accounts; conta de rendimentos (71/72) |
| barcode | TEXT |  |
| active | INTEGER | obrigatório |
| created_at | TEXT | obrigatório |
| family_id | INTEGER | → item_families; v6 (acrescentada por ALTER nos ficheiros v5) |

### doc_series

Numeração: último número emitido por tipo de documento e série (a série por omissão é o ano).

| Coluna | Tipo | Notas |
|---|---|---|
| type | TEXT | obrigatório |
| series | TEXT | obrigatório |
| last_number | INTEGER | obrigatório |
| last_date | TEXT |  |
| last_hash | TEXT |  |

### sales_docs

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| type | TEXT | obrigatório; OR, PF, GE, GT, FT, FR, ND, NC, RC |
| series | TEXT |  |
| number | INTEGER | atribuído na emissão, sem saltos |
| doc_no | TEXT | "FT 2026/12" |
| status | TEXT | obrigatório, valores: rascunho,emitido,anulado |
| date | TEXT | obrigatório |
| due_date | TEXT | vencimento (faturas) ou validade (orçamentos) |
| third_party | INTEGER | → third_parties |
| customer_name | TEXT | dados do cliente no momento da emissão |
| customer_nif | TEXT |  |
| customer_address | TEXT |  |
| reference | TEXT | requisição / encomenda do cliente |
| notes | TEXT |  |
| origin_id | INTEGER | → sales_docs; documento de origem (conversão, nota de crédito) |
| payment_method | TEXT |  |
| cash_account | TEXT | v12: conta de caixa/banco escolhida (FR, TV, RC) |
| withholding_cents | INTEGER | obrigatório; v13: retenção na fonte (faturas: total das linhas; recibos: valor retido) |
| cash_cents | INTEGER | v13: recibos: valor efetivamente recebido em CVE (diferença de câmbio) |
| fx_currency | TEXT | v13: moeda alternativa (informativa; o documento é sempre em CVE) |
| fx_rate | TEXT | v13: câmbio (CVE por unidade da moeda) |
| is_advance | INTEGER | obrigatório; v13: fatura(-recibo) de adiantamento |
| delivery_place | TEXT | guias: local de entrega / carga |
| net_cents | INTEGER | obrigatório |
| discount_cents | INTEGER | obrigatório |
| vat_cents | INTEGER | obrigatório |
| total_cents | INTEGER | obrigatório |
| entry_id | INTEGER | → entries; lançamento contabilístico gerado |
| efatura_status | TEXT | e-Fatura: pendente / autorizado / rejeitado / erro / excluido |
| recurring_id | INTEGER | v15: avença que gerou o documento |
| iud | TEXT | e-Fatura (v8): identificador único do DFE (45 caracteres) |
| efatura_message | TEXT | última resposta / erro da e-Fatura |
| efatura_at | TEXT | data/hora da última tentativa |
| efatura_mode | INTEGER | 1 online, 2 offline (contingência) |
| issue_reason | TEXT | NC/ND: motivo de emissão (IssueReasonCode) |
| credit_manifest | TEXT | v23: NC com IVA: manifestação do cliente (pendente / aceite / recusada), art. 8.º, n.º 2 do DL 79/2020 |
| credit_manifest_at | TEXT | v23: data da manifestação |
| hash | TEXT |  |
| prev_hash | TEXT |  |
| hash_v | INTEGER | obrigatório; v12: versão do hash (2 inclui as linhas do documento) |
| cancel_reason | TEXT |  |
| created_at | TEXT | obrigatório |
| issued_at | TEXT |  |
| dpr_type | TEXT | v26: tipologia da DPR da retenção feita pelo cliente (senão a da empresa) |

### sales_doc_lines

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| doc_id | INTEGER | obrigatório, → sales_docs |
| line_no | INTEGER | obrigatório |
| item_id | INTEGER | → items |
| code | TEXT |  |
| description | TEXT | obrigatório |
| qty_milli | INTEGER | obrigatório; quantidade × 1000 (3 casas decimais) |
| unit | TEXT |  |
| price_cents | INTEGER | obrigatório; preço unitário sem IVA |
| discount_bp | INTEGER | obrigatório; desconto em pontos base (1000 = 10%) |
| vat_code | TEXT | → vat_codes |
| vat_rate_bp | INTEGER | obrigatório |
| exemption | TEXT |  |
| account | TEXT | → accounts |
| net_cents | INTEGER | obrigatório |
| vat_cents | INTEGER | obrigatório |
| withholding_bp | INTEGER | obrigatório; v13: taxa de retenção na fonte (IR) da linha |
| line_type | TEXT | obrigatório; v13: N normal; D dedução de adiantamento (subtrai) |
| advance_doc_id | INTEGER | → sales_docs; v13: fatura de adiantamento deduzida nesta linha |

### sales_settlements

Recibos: que faturas / notas de débito cada recibo liquida.

| Coluna | Tipo | Notas |
|---|---|---|
| receipt_id | INTEGER | obrigatório, → sales_docs |
| invoice_id | INTEGER | obrigatório, → sales_docs |
| amount_cents | INTEGER | obrigatório |

### sales_doc_links

Associações livres entre documentos de venda (v10): ex. orçamento ↔ fatura feita à parte, cópia ↔ original. Não altera valores nem a cadeia de integridade; a origem fiscal (notas, recibos, conversões) continua em origin_id.

| Coluna | Tipo | Notas |
|---|---|---|
| a_id | INTEGER | obrigatório, → sales_docs |
| b_id | INTEGER | obrigatório, → sales_docs |
| created_at | TEXT | obrigatório |

### ext_docs

v0.30: documentos de venda e fichas trazidos de outro programa (Vendus), com os valores de origem para comparar.

| Coluna | Tipo | Notas |
|---|---|---|
| source | TEXT | obrigatório; vendus |
| ext_id | TEXT | obrigatório; identificador no programa de origem |
| type | TEXT | obrigatório; tipo no programa de origem (FT, FS, FR, NC, RG…) |
| number | TEXT | obrigatório |
| date | TEXT | obrigatório |
| cancelled | INTEGER | obrigatório |
| gross_cents | INTEGER | obrigatório; valores do programa de origem, sempre positivos (para comparar) |
| net_cents | INTEGER |  |
| unpaid_cents | INTEGER | por receber no programa de origem (NULL = não indicado) |
| doc_id | INTEGER | → sales_docs; documento criado aqui |
| state | TEXT | obrigatório; pendente, importado, erro, ignorado |
| message | TEXT | erro, ou aviso num documento importado |
| seen_at | TEXT | obrigatório |

### ext_refs

| Coluna | Tipo | Notas |
|---|---|---|
| source | TEXT | obrigatório |
| kind | TEXT | obrigatório; cliente, artigo |
| ext_id | TEXT | obrigatório |
| local_id | INTEGER | obrigatório |

### fixed_assets

Imobilizado (v11): fichas dos bens e depreciações/amortizações lançadas por exercício ------------------------

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| code | TEXT | obrigatório; IM0001… |
| description | TEXT | obrigatório |
| category | TEXT | obrigatório; chave de Assets::CATEGORIES |
| account | TEXT | obrigatório, → accounts; 43x (tangível) ou 44x (intangível) |
| acquisition_date | TEXT | obrigatório |
| start_date | TEXT | obrigatório; entrada em funcionamento: início das depreciações |
| cost_cents | INTEGER | obrigatório |
| residual_cents | INTEGER | obrigatório |
| rate_bp | INTEGER | obrigatório; taxa anual (quotas constantes) |
| prior_cents | INTEGER | obrigatório; depreciações acumuladas antes de usar a aplicação |
| prior_year | INTEGER | último exercício incluído em prior_cents |
| third_party | INTEGER | → third_parties |
| supplier_doc | TEXT |  |
| location | TEXT |  |
| notes | TEXT |  |
| status | TEXT | obrigatório, valores: ativo,abatido |
| disposal_date | TEXT |  |
| disposal_value_cents | INTEGER |  |
| disposal_reason | TEXT |  |
| disposal_entry_id | INTEGER | → entries |
| created_at | TEXT | obrigatório |

### fixed_asset_depreciations

| Coluna | Tipo | Notas |
|---|---|---|
| asset_id | INTEGER | obrigatório, → fixed_assets |
| year | INTEGER | obrigatório |
| amount_cents | INTEGER | obrigatório |
| entry_id | INTEGER | → entries |

### purchase_docs

Compras (esquema v7) ------------------------------------------------------------------------------------- Faturas de fornecedores (FC), faturas-recibo / despesas pagas no ato (FP), notas de crédito de fornecedores (NF) e pagamentos (PG). O número interno (FC 2026/1) ordena o registo; supplier_doc é o número no documento do fornecedor.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| type | TEXT | obrigatório, valores: FC,FP,NF,PG |
| series | TEXT |  |
| number | INTEGER |  |
| doc_no | TEXT |  |
| supplier_doc | TEXT |  |
| status | TEXT | obrigatório, valores: rascunho,registado,anulado |
| date | TEXT | obrigatório |
| due_date | TEXT |  |
| third_party | INTEGER | → third_parties |
| origin_id | INTEGER | → purchase_docs |
| payment_method | TEXT |  |
| cash_account | TEXT | v12: conta de caixa/banco escolhida (FP, PG) |
| withholding_cents | INTEGER | obrigatório; v13: retenção na fonte (faturas: das linhas; pagamentos: valor retido) |
| cash_cents | INTEGER | v13: pagamentos: valor efetivamente pago em CVE (diferença de câmbio) |
| fx_currency | TEXT | v13: moeda da fatura do fornecedor |
| fx_rate | TEXT | v13: câmbio usado no registo (CVE por unidade) |
| fx_total_cents | INTEGER | v13: total na moeda de origem (centésimos) |
| notes | TEXT |  |
| net_cents | INTEGER | obrigatório |
| vat_cents | INTEGER | obrigatório |
| total_cents | INTEGER | obrigatório |
| entry_id | INTEGER | → entries |
| cancel_reason | TEXT |  |
| created_at | TEXT | obrigatório |
| registered_at | TEXT |  |
| iud | TEXT | v9: IUD do DFE quando importado da e-Fatura |
| manifest_at | TEXT | v23: nota de crédito recebida: data em que a empresa se manifestou na Plataforma |
| dpr_type | TEXT | v26: tipologia da DPR desta fatura (senão a do fornecedor) |

### purchase_doc_lines

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| doc_id | INTEGER | obrigatório, → purchase_docs |
| line_no | INTEGER | obrigatório |
| item_id | INTEGER | → items |
| description | TEXT | obrigatório |
| qty_milli | INTEGER | obrigatório |
| price_cents | INTEGER | obrigatório |
| discount_bp | INTEGER | obrigatório |
| vat_code | TEXT | → vat_codes |
| vat_rate_bp | INTEGER | obrigatório |
| account | TEXT | obrigatório, → accounts; gasto (6), compras (31) ou investimento (43/44) |
| net_cents | INTEGER | obrigatório |
| vat_cents | INTEGER | obrigatório |
| withholding_bp | INTEGER | obrigatório; v13: taxa de retenção na fonte feita ao fornecedor |

### purchase_settlements

| Coluna | Tipo | Notas |
|---|---|---|
| payment_id | INTEGER | obrigatório, → purchase_docs |
| invoice_id | INTEGER | obrigatório, → purchase_docs |
| amount_cents | INTEGER | obrigatório |

### employees

v13: pessoal (processamento salarial simplificado)

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| name | TEXT | obrigatório |
| nif | TEXT |  |
| inps_number | TEXT |  |
| role | TEXT |  |
| base_cents | INTEGER | obrigatório; vencimento base mensal |
| allowance_cents | INTEGER | obrigatório; subsídios fixos mensais (alimentação, transporte…) |
| allowance_taxable | INTEGER | obrigatório; os subsídios contam para a base do INPS e do IRPS (confirmar com o contabilista) |
| irps_bp | INTEGER | obrigatório; taxa de retenção de IRPS indicada para o trabalhador (modo 'taxa') |
| irps_mode | TEXT | obrigatório, valores: tabela,taxa; v14: fórmula de retenção ou taxa fixa |
| start_date | TEXT |  |
| end_date | TEXT |  |
| iban | TEXT |  |
| email | TEXT | v14: para enviar o recibo |
| active | INTEGER | obrigatório |
| notes | TEXT |  |
| contract_type | TEXT | obrigatório; v18: sem_termo / termo / outro |
| contract_end | TEXT | v18: fim do contrato a termo |
| weekly_hours | INTEGER | v18: horas semanais (vazio = tempo inteiro, 44 h) |
| dpr_type | TEXT | obrigatório; v25: tipologia na DPR (A.1 dependente, A.2 pensionista, A.3 isento, A.4 não residente, A.5 especial) |

### payroll_runs

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| year | INTEGER | obrigatório |
| month | INTEGER | obrigatório |
| date | TEXT | obrigatório; data do processamento (lançamento) |
| status | TEXT | obrigatório, valores: rascunho,lancado |
| inps_employee_bp | INTEGER | obrigatório; taxas usadas (copiadas dos parâmetros no momento) |
| inps_employer_bp | INTEGER | obrigatório |
| entry_id | INTEGER | → entries |
| payment_entry_id | INTEGER | → entries |
| irps_table | TEXT | v14: tabela de retenção de IRPS usada (cópia JSON dos parâmetros) |
| inps_payment_entry_id | INTEGER | → entries; v14: pagamento ao INPS (obrigação do dia 15) |
| irps_payment_entry_id | INTEGER | → entries; v14: entrega do IRPS retido |
| labour | TEXT | v20: horas semanais e acréscimos copiados dos parâmetros (JSON) |
| salary_due_date | TEXT | v20: prazos guardados no lançamento (um feriado alterado depois não os muda) |
| inps_due_date | TEXT |  |
| irps_due_date | TEXT |  |
| historic | INTEGER | obrigatório; v27: 1 = recibos importados de um mês já lançado fora do Pessoal (sem lançamento próprio) |
| created_at | TEXT | obrigatório |

### payroll_lines

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| run_id | INTEGER | obrigatório, → payroll_runs |
| employee_id | INTEGER | obrigatório, → employees |
| base_cents | INTEGER | obrigatório |
| allowance_cents | INTEGER | obrigatório |
| other_cents | INTEGER | obrigatório; outros abonos (horas extra, prémios) |
| absence_cents | INTEGER | obrigatório; faltas (desconto no ilíquido) |
| gross_cents | INTEGER | obrigatório |
| inps_employee_cents | INTEGER | obrigatório |
| irps_cents | INTEGER | obrigatório |
| irps_manual | INTEGER | obrigatório; 1 = IRPS indicado à mão; 0 = pela taxa da ficha |
| other_deductions_cents | INTEGER | obrigatório |
| net_cents | INTEGER | obrigatório |
| inps_employer_cents | INTEGER | obrigatório |
| inps_base_cents | INTEGER | obrigatório; v14: base de incidência do INPS |
| irps_base_cents | INTEGER | obrigatório; v14: base do IRPS do mês |
| irps_separate_base_cents | INTEGER | obrigatório; v14: abonos com retenção autónoma (férias, Natal, prémios) |
| notes | TEXT |  |
| days | INTEGER | v18: dias de contrato no mês (vazio = mês completo) |
| month_days | INTEGER | v18: dias do mês usados na proporção |
| absence_manual_cents | INTEGER | obrigatório; v20: faltas indicadas em valor (as registadas somam-se) |
| hourly_cents | INTEGER | v20: valor-hora usado (art. 210.º) |
| absence_detail | TEXT | v20: JSON das faltas descontadas (para o recibo) |
| separate_detail | TEXT | v25: JSON da retenção autónoma por tipo de abono [{item_id, amount_cents, irps_cents, inps_cents}] |

### payroll_items

v14: tipos de abono com a incidência de INPS e IRPS (a confirmar com o contabilista)

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| code | TEXT | obrigatório |
| name | TEXT | obrigatório |
| inps | INTEGER | obrigatório; conta para a base do INPS |
| irps | INTEGER | obrigatório; conta para a base do IRPS |
| irps_separate | INTEGER | obrigatório; retenção autónoma (não somada ao mês) |
| active | INTEGER | obrigatório |
| sort | INTEGER | obrigatório |
| prorate | INTEGER | obrigatório; v18: proporcional aos dias na admissão e na saída |
| min_base_bp | INTEGER | v18: mínimo legal em % da base (isenção de horário 20%, nocturno 25%) |
| hourly | INTEGER | obrigatório; v20: conta para a retribuição do valor-hora (abonos regulares, art. 199.º) |
| dpr_period | TEXT | v25: linha própria na DPR (13 Natal, 14 prémio de produtividade, 15 férias) |

### employee_items

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| employee_id | INTEGER | obrigatório, → employees |
| item_id | INTEGER | obrigatório, → payroll_items |
| amount_cents | INTEGER | obrigatório |

### payroll_line_items

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| line_id | INTEGER | obrigatório, → payroll_lines |
| item_id | INTEGER | → payroll_items |
| name | TEXT | obrigatório; cópia no momento |
| amount_cents | INTEGER | obrigatório |
| inps | INTEGER | obrigatório |
| irps | INTEGER | obrigatório |
| irps_separate | INTEGER | obrigatório |
| source | TEXT | v20: vazio = indicado à mão; horas_extra / complemento = gerado dos registos |
| minutes | INTEGER | v20: horas extra (minutos), para o recibo |
| hourly_cents | INTEGER | v20: valor-hora usado (art. 210.º) |
| uplift_bp | INTEGER | v20: acréscimo aplicado (arts. 207.º a 209.º) |

### payroll_deductions

v18: descontos de cada linha por tipo (art. 203.º do Código Laboral); a soma fica em payroll_lines.other_deductions_cents

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| line_id | INTEGER | obrigatório, → payroll_lines |
| kind | TEXT | obrigatório; judicial / indemnizacao / multa / servico / adiantamento / outro |
| description | TEXT |  |
| reference | TEXT | adiantamento: documento assinado pelo trabalhador |
| amount_cents | INTEGER | obrigatório |

### sales_recurring

v15: avenças (faturas recorrentes) e lembretes de cobrança

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| name | TEXT | obrigatório; ex.: "Avença de contabilidade" |
| third_party | INTEGER | obrigatório, → third_parties |
| doc_type | TEXT | obrigatório; FT ou FR |
| lines | TEXT | obrigatório; JSON: item_id, description, qty, price, discount, vat_code, exemption, withholding |
| frequency | INTEGER | obrigatório; meses entre faturas: 1, 2, 3, 6, 12 |
| day | INTEGER | obrigatório; dia do mês da fatura (31 = último dia) |
| next_date | TEXT | obrigatório; próxima fatura (início do período faturado) |
| end_date | TEXT | última data a faturar (vazio = sem fim) |
| due_days | INTEGER | prazo de pagamento em dias (vazio = o do tipo de documento) |
| payment_method | TEXT |  |
| notes | TEXT | observações; aceita {mes}, {ano} e {periodo} |
| total_cents | INTEGER | obrigatório; total de cada fatura (com IVA), calculado ao gravar |
| active | INTEGER | obrigatório |
| last_doc_id | INTEGER | → sales_docs |
| created_at | TEXT | obrigatório |

### sales_reminders

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| third_party | INTEGER | obrigatório, → third_parties |
| date | TEXT | obrigatório |
| level | INTEGER | obrigatório; 1 aviso amigável, 2 segundo aviso, 3 último aviso |
| channel | TEXT | obrigatório; email ou carta |
| docs | TEXT | obrigatório; JSON: documentos em atraso nesse dia |
| total_cents | INTEGER | obrigatório |
| user | TEXT |  |
| created_at | TEXT | obrigatório |

### notifications

v16: notificações da empresa. Eventos (ex.: fatura emitida por outro utilizador) e avisos de estado (ex.: faturas vencidas), que se fecham sozinhos (resolved_at) quando o estado deixa de ser verdade. A chave evita repetições.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| key | TEXT | ex.: 'estado:faturas-vencidas'; NULL nos eventos sem repetição |
| kind | TEXT | obrigatório; evento / estado |
| type | TEXT | obrigatório; ex.: venda.emitida, efatura.recebidos, copia.falhou |
| severity | TEXT | obrigatório; info / atencao / urgente |
| title | TEXT | obrigatório |
| body | TEXT |  |
| link | TEXT | rota dentro da empresa, ex.: 'vendas/12' |
| roles | TEXT | perfis que a veem (ex.: 'admin'); NULL = todos |
| actor | TEXT | quem causou o evento (não é notificado) |
| created_at | TEXT | obrigatório |
| updated_at | TEXT | obrigatório |
| resolved_at | TEXT | aviso de estado que deixou de ser verdade |

### notification_states

| Coluna | Tipo | Notas |
|---|---|---|
| notification_id | INTEGER | obrigatório, → notifications |
| user | TEXT | obrigatório; utilizador ('' quando não há utilizadores) |
| read_at | TEXT |  |
| deleted_at | TEXT |  |

### fiscal_rules

v17: regras fiscais com data de vigência (taxas de INPS e IRPC, tabela de retenção de IRPS, salário mínimo). Cada regra vale de valid_from a valid_to (NULL = sem fim); o código pede a regra pela data do documento ou do período. As regras nunca se apagam por uma atualização: um pacote da IDEIA (resources/regras/*.json) só acrescenta regras depois de o contabilista as confirmar (origin = 'pacote:<id>').

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| key | TEXT | obrigatório |
| valid_from | TEXT | obrigatório; 'AAAA-MM-DD' ('0000-01-01' = desde sempre) |
| valid_to | TEXT | último dia (NULL = sem fim) |
| value | TEXT | obrigatório; JSON |
| source | TEXT | fonte legal |
| origin | TEXT | obrigatório |
| created_by | TEXT |  |
| created_at | TEXT | obrigatório |

### partners

v19: sócios e capital (Código das Sociedades Comerciais, arts. 185.º, 237.º; registo simples, não substitui o livro de registo de ações das SA) e aplicação de resultados (arts. 40.º, 41.º, 183.º, 184.º, 252.º, 254.º).

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| name | TEXT | obrigatório |
| nif | TEXT |  |
| third_party | INTEGER | → third_parties; terceiro (marcado como parte relacionada) para os dividendos |
| shares | INTEGER | n.º de ações (SA); NULL numa quota |
| nominal_cents | INTEGER | obrigatório; valor nominal da quota ou do conjunto das ações |
| paid_cents | INTEGER | obrigatório |
| since | TEXT | data de entrada (contrato ou aquisição) |
| until | TEXT | data de saída (NULL = sócio atual) |
| notes | TEXT |  |

### profit_allocations

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| year | INTEGER | obrigatório; exercício cujo resultado se aplica |
| date | TEXT | obrigatório; data da deliberação |
| minutes | TEXT | ata (n.º ou referência) |
| profit_cents | INTEGER | obrigatório |
| losses_cents | INTEGER | obrigatório; prejuízos transitados cobertos |
| legal_reserve_cents | INTEGER | obrigatório |
| other_reserves_cents | INTEGER | obrigatório |
| dividends_cents | INTEGER | obrigatório |
| retained_cents | INTEGER | obrigatório; fica em resultados transitados |
| below_min_reason | TEXT | cláusula ou deliberação para dividendo abaixo do mínimo |
| entry_id | INTEGER | → entries |
| created_at | TEXT | obrigatório |

### holidays

v20: Pessoal, fase B1 (Código Laboral). Feriados oficiais com histórico (nada se apaga: retirar marca removed_at; mudar a data cria um registo novo que substitui o antigo), calendário de trabalho da empresa por versões (vigente_de), feriados em que a empresa trabalha, registo de faltas e de horas extra (ligados à linha do processamento onde entraram).

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| date | TEXT | obrigatório |
| name | TEXT | obrigatório |
| scope | TEXT | obrigatório; nacional / municipal |
| origin | TEXT | obrigatório; manual / sugerido (lista publicada, confirmada pelo utilizador) |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |
| removed_at | TEXT |  |
| removed_by | TEXT |  |
| reason | TEXT | motivo da remoção ou da alteração |
| replaces_id | INTEGER | → holidays; alteração de data: o registo novo aponta para o antigo |

### work_calendar

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| valid_from | TEXT | obrigatório; 0000-01-01 = desde sempre |
| weekdays | TEXT | obrigatório; dias da semana em que a empresa trabalha (1 = segunda … 7 = domingo) |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |

### holiday_work

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| date | TEXT | obrigatório; feriado em que a empresa trabalha (conta como dia útil para faltas e férias) |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |
| removed_at | TEXT |  |
| removed_by | TEXT |  |

### employee_absences

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| employee_id | INTEGER | obrigatório, → employees |
| kind | TEXT | obrigatório; tipo (Payroll::ABSENCE_KINDS) |
| date_from | TEXT | obrigatório |
| date_to | TEXT | obrigatório |
| minutes | INTEGER | ausência de parte do dia (só num dia); vazio = dias completos |
| workdays | INTEGER | obrigatório; dias de trabalho contados (guardados: um feriado alterado depois não os muda) |
| excluded | TEXT | JSON: datas do intervalo que não contaram (descanso, feriado) |
| total_minutes | INTEGER | obrigatório; minutos de trabalho em falta |
| certificate | INTEGER | obrigatório; doença: com atestado ou declaração |
| leave_swap | INTEGER | obrigatório; v21: falta trocada por dias de férias a pedido do trabalhador (art. 191.º): não desconta |
| inps_subsidy_cents | INTEGER | baixa/maternidade: subsídio do INPS indicado (para o complemento) |
| notes | TEXT |  |
| line_id | INTEGER | → payroll_lines; linha do processamento onde entrou |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |

### employee_overtime

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| employee_id | INTEGER | obrigatório, → employees |
| date | TEXT | obrigatório |
| minutes | INTEGER | obrigatório |
| night | INTEGER | obrigatório; feito entre as 22 h e as 6 h (acréscimo nocturno, cumulativo) |
| day_type | TEXT | obrigatório; util / descanso / feriado (guardado no registo) |
| notes | TEXT |  |
| line_id | INTEGER | → payroll_lines |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |

### leave_adjustments

v21: Pessoal, fase B2. Acertos do saldo de férias de cada trabalhador e ano: saldo inicial (antes de usar o programa), dias pagos em dinheiro (art. 54.º) e outros acertos. O direito, o gozado e o transitado são calculados (Leave).

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| employee_id | INTEGER | obrigatório, → employees |
| year | INTEGER | obrigatório |
| kind | TEXT | obrigatório; inicial / gozado / dinheiro / ajuste |
| days | INTEGER | obrigatório; dias úteis (+ acrescenta ao saldo; dinheiro e ajustes negativos tiram) |
| notes | TEXT |  |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |

### month_close

v22: fecho do mês (Pessoal fase C). Marcações manuais da lista de verificação de cada mês; os itens automáticos (vendas, avenças, bancos, salários, INPS e IRPS, IVA) são calculados (MonthClose). Itens livres em meta month_close_custom.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| year | INTEGER | obrigatório |
| month | INTEGER | obrigatório |
| item | TEXT | obrigatório |
| done_by | TEXT |  |
| done_at | TEXT | obrigatório |
| note | TEXT |  |

### efatura_files

v23: DL 79/2020 (regime jurídico da fatura eletrónica). Art. 10.º e 11.º: XML dos documentos emitidos (o enviado e, quando se obtém, o assinado e autorizado) e dos recebidos, conservados sem alterações. Só se acrescentam linhas: os gatilhos recusam alterar ou apagar. O SHA-256 entra na verificação de integridade (Integrity). Sem chaves estrangeiras: o XML recebido fica mesmo que a compra (rascunho) seja apagada.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| direction | TEXT | obrigatório, valores: emitido,recebido |
| kind | TEXT | obrigatório, valores: enviado,assinado,recebido |
| sales_doc_id | INTEGER | documento de venda (emitidos) |
| purchase_doc_id | INTEGER | compra criada a partir do DFE (recebidos) |
| iud | TEXT |  |
| file_name | TEXT |  |
| xml | BLOB | obrigatório; bytes exatamente como foram enviados ou recebidos |
| sha256 | TEXT | obrigatório |
| response | TEXT | resposta da e-Fatura ao envio |
| source | TEXT | obrigatório; envio, middleware, plataforma (carregado pelo utilizador), recebidos |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |

### integrity_incidents

v23: art. 9.º, n.º 2, c): com a integridade quebrada o programa deixa de poder ser usado (só leitura) até haver um relato técnico do produtor. Cada incidente guarda o que falhou, o relatório enviado e o relato que desbloqueou.

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| detected_at | TEXT | obrigatório |
| details | TEXT | obrigatório; JSON: falhas (chave, descrição, registo) |
| report_at | TEXT | último relatório técnico descarregado para enviar ao produtor |
| producer_ref | TEXT | referência do relato técnico do produtor |
| producer_text | TEXT | conclusões do relato |
| producer_file | BLOB |  |
| producer_file_name | TEXT |  |
| resolved_at | TEXT |  |
| resolved_by | TEXT |  |

### dpr_declarations

v25: Declaração Periódica de Rendimentos (DPR) exportada em XML para o Porton di Nos Ilha (especificação DCI V07). Cada exportação fica guardada tal como foi gerada (os ficheiros entregues e os totais).

| Coluna | Tipo | Notas |
|---|---|---|
| id | INTEGER | obrigatório |
| year | INTEGER | obrigatório |
| month | INTEGER | obrigatório |
| dec | INTEGER | obrigatório; 1 no prazo, 2 fora do prazo, 4 substituição |
| issued_on | TEXT | obrigatório; data de emissão (dt_emissao) |
| tax_office | TEXT | obrigatório; código da repartição de finanças (cd_af) |
| g1 | INTEGER | obrigatório; retenções da categoria A (escudos) |
| total | INTEGER | obrigatório; total a pagar (escudos) |
| lines | INTEGER | obrigatório |
| notes | TEXT |  |
| xml_mod | TEXT | obrigatório |
| xml_sal | TEXT | obrigatório; vazio quando a declaração não tem anexo de salários (v26) |
| created_at | TEXT | obrigatório |
| created_by | TEXT |  |
| g2 | INTEGER | obrigatório; v26: categorias B, C, D, D (pessoas coletivas), E e TEU (anexo de fornecedores) |
| g3 | INTEGER | obrigatório |
| g4 | INTEGER | obrigatório |
| g5 | INTEGER | obrigatório |
| g6 | INTEGER | obrigatório |
| g7 | INTEGER | obrigatório |
| for_lines | INTEGER | obrigatório; v26: linhas dos anexos de fornecedores e de clientes |
| cli_lines | INTEGER | obrigatório |
| cli_total | INTEGER | obrigatório; v26: retenções sofridas (anexo de clientes; não entram no total a pagar) |
| xml_for | TEXT |  |
| xml_cli | TEXT |  |
