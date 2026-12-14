# Empresas REMPE e em contabilidade organizada na mesma instalação (v0.27.1)

Pergunta (14/12/2026): ter no mesmo programa uma empresa no REMPE e outra em contabilidade organizada pode gerar conflitos?

## Como o programa separa as empresas

- Cada empresa é um ficheiro `.ideia` (SQLite) próprio. Cada pedido à API leva a empresa (`c=`) e abre só esse ficheiro; o servidor não guarda "empresa atual" nem na sessão nem em ficheiros partilhados. O regime, o histórico do regime, os parâmetros fiscais, o TEU, a integridade e os dados do Pessoal estão dentro do ficheiro da empresa.
- Partilhados entre empresas: os utilizadores e perfis (modo servidor), os termos, as notificações gerais e as atualizações. Nenhum destes depende do regime.
- No browser, cada separador tem a sua empresa (`api.company`). O exercício escolhido fica guardado por empresa (`ideia.year.<empresa>`).

## O que estava errado (corrigido na v0.27.1)

Os testes anteriores ([27](27-cenarios-contabilista.md)) abriam cada ecrã com a página recarregada. Trocando de empresa no seletor do topo, como o utilizador faz, apareceram dados de uma empresa na outra, porque alguns ecrãs guardavam leituras no browser sem dizer de que empresa eram:

| Cenário | Erro | Correção |
|---|---|---|
| C-03 | A fatura-recibo de B oferecia as contas de caixa e banco de A (e não as de B) | `api.cached()`: leituras guardadas por empresa (`sales.meta`, `purchases.meta`, `assets.meta`) |
| C-04 | A fatura de fornecedor de B oferecia as contas de gasto e os códigos de IVA de A | idem |
| C-06 | Documentos selecionados nas Vendas de A continuavam selecionados nas Vendas de B ("Exportar 2 em ZIP" com ids de A) | a seleção fica presa à empresa |
| — | Uma conta nova no Plano de contas só aparecia nas vendas, compras e imobilizado depois de recarregar | o Plano de contas esquece essas leituras ao gravar |
| C-07 | O ecrã do TEU (pelo endereço ou pela pesquisa) abria em B como se B estivesse no REMPE, com a ficha do REMPE editável | aviso "não está no REMPE" com ligação ao IVA |
| C-07 | O Apuramento do IVA de A (REMPE) não dizia que a empresa não liquida nem deduz IVA | aviso com a data de entrada no REMPE e ligação ao TEU |
| C-U5 | Em B era possível registar a declaração anual do TEU e gravar os dados do REMPE | `Teu::declare` e `Teu::saveFicha` recusam empresas que não estiveram no REMPE |
| C-U10 | O assistente de arranque exigia a taxa do INPS da entidade a uma empresa REMPE (o Pessoal não a exige) | no REMPE fica à mostra mas não é obrigatória |
| C-U8 | A DPR de uma empresa REMPE não dizia nada do regime | aviso: INPS da entidade no TEU; na micro, a Portaria 6/2015 só obriga à entrega eletrónica as pequenas |

## Cenários (todos certos na v0.27.1)

No browser (`tests/e2e/empresas-juntas.mjs`), sempre trocando de empresa no seletor, sem recarregar:

- C-01 Menu: o TEU aparece em A, sai ao passar para B e volta ao regressar a A.
- C-02 Fatura nova: TEU por omissão em A, taxa normal em B.
- C-03 Contas de caixa e banco da fatura-recibo de cada empresa.
- C-04 Contas e códigos de IVA da fatura de fornecedor de cada empresa.
- C-05 Imobilizado nas duas seguidas.
- C-06 Seleção de documentos não passa de A para B.
- C-07 Ecrãs do TEU e do IVA em cada empresa.
- C-08 Pesquisa global só devolve dados da empresa aberta.
- C-09 Dois separadores, um em cada empresa, a gravar ao mesmo tempo: cada documento fica na sua.
- C-10 SAF-T: cada ficheiro com o NIF da sua empresa; código TEU só em A.
- C-11 Parâmetros do TEU só em A.
- C-12 Avenças nas duas seguidas.
- C-13 Exercício de cada empresa.
- C-14 INPS da entidade 0% em A e 16% em B (parte do trabalhador e IRPS iguais); DPR com o NIF de cada uma.
- C-15 Modo servidor: contabilista em A e colaborador sem Pessoal em B ao mesmo tempo; menus certos para cada um e um documento gravado em cada empresa ao mesmo tempo.
- C-16 O colaborador troca para A: vê o TEU, continua sem Pessoal (também recusado pela API); lançar TEU em B é recusado.
- C-17 Assistente de arranque de uma empresa REMPE nova (criada com B aberta, e trocando para B a meio): texto do regime, parâmetros do TEU sem IRPC, "preço sem imposto", artigo com TEU, primeira fatura com TEU; o artigo não aparece em B.

Fatura eletrónica (`tests/e2e/fatura-eletronica-rempe.mjs`, as duas empresas no mesmo Middleware de teste):

- C-18 FT emitida no ecrã da empresa REMPE: autorizada logo; XML com motivo 20 e `TaxTypeCode="NA"`, NIF de A, válido no XSD.
- C-19 Logo a seguir, na B (troca no seletor): FT com IVA 15% autorizada, NIF de B, IUD diferente.
- C-20 NC da FT REMPE (herda TEU, autorizada, sem esperar a manifestação do cliente porque não tem IVA) e ND (TEU por omissão, autorizada); XML válidos.
- C-21 Contingência: sem Middleware a FT fica emitida e pendente; a B continua a emitir; com o Middleware de volta, enviar → autorizada.

No CI, o modo servidor (HTTPS, Apache) corre C-15/C-16 depois de `server.mjs` com `SERVER_ONLY=1`.

No código (`tests/unit/EmpresasJuntasTest.php`), com as duas empresas usadas em alternância no mesmo processo:

- C-U1 Vendas alternadas: código de IVA, numeração e lançamentos de cada uma; IVA recusado em A e motivo 20 recusado em B.
- C-U2 A mesma compra ao mesmo fornecedor: em A o IVA vai para o gasto, em B deduz.
- C-U3 INPS da entidade e DPR.
- C-U4 Prazos do Calendário (sem IVA em A, sem TEU em B) e regras fiscais visíveis.
- C-U5 TEU em B: lançar, declarar e gravar a ficha recusados.
- C-U6 Pesquisa, SAF-T e saída de A do REMPE sem mexer em B.
- C-U7 Integridade: A bloqueada não bloqueia B.
- C-U8 DPR de uma empresa REMPE: IRPS e INPS do trabalhador iguais aos da B, sem INPS da entidade, XML válido, aviso da micro e da pequena.
- C-U9 Mudança de regime a 16/05 (a meio do 2.º trimestre): IVA de maio só com os documentos até 15/05, TEU do trimestre só a partir de 16/05, compras depois de 16/05 sem dedução, salários de abril com 16% e de maio com 0% da entidade, DPR de maio.
- C-U10 Assistente de arranque: parâmetros de cada regime.

## Por decidir

- Salários do mês em que a empresa entra no REMPE (C-U9): o INPS da entidade segue o regime do **último dia do mês** (entrada a 16/05 → maio inteiro a 0%). A alternativa é proporcional aos dias. Fica como está até a regra ser confirmada com o INPS.

## Sem conflito (verificado)

Regime, TEU, IVA, INPS da entidade, Calendário, avisos, e-Fatura, integridade, DPR, SAF-T e parâmetros fiscais são sempre lidos do ficheiro da empresa do pedido. Utilizadores e perfis valem para todas as empresas (um colaborador sem Pessoal fica sem Pessoal em todas). Não há perfis por empresa: um utilizador vê todas as empresas da instalação.
