# Cenários de teste: um contabilista, duas empresas, dois regimes

> Plano de cenários do contabilista (REMPE + contabilidade organizada). Testes: `tests/unit/CenariosDoisRegimesTest.php` e `tests/e2e/cenarios-dois-regimes.mjs` (ver [docs/09](09-testes.md)).

**Versão testada:** develop v0.23.0 (esquema v22: REMPE fases 1 e 2; Código das Sociedades fases 1 a 3; Pessoal fases A, B1, B2 e C com mapa anual e fecho do mês). As correções que os testes pediram estão na v0.23.1 (ramo `claude/testes-dois-regimes`).
**Preparado em:** 11/12/2026, revisto no mesmo dia (código e browser, correções, cenários das v0.19 a v0.22). **Executado em 12/12/2026:** 56 cenários (com o B-22 da v0.23); 55 testes no código e 64 verificações no browser, tudo certo depois de 2 correções na plataforma e 8 correções nos cenários (ver "Correções aos cenários" e o relatório `relatorio-testes-dois-regimes.md`).

O papel: sou o contabilista certificado de duas empresas clientes e trabalho as duas **na mesma instalação** do IDEIA Contabilidade.

- **Empresa A, "Loja Morabeza, Unipessoal Lda"**: comércio a retalho e pequenos serviços na Praia, no **REMPE**, categoria **micro**, 2 trabalhadores.
- **Empresa B, "Atlântico Comércio e Serviços, Lda"**: comércio e serviços em São Vicente, em **contabilidade organizada**, regime normal de IVA (15%), capital 1.000.000$00, 3 trabalhadores.

Os nomes, NIF e números são fictícios. Os valores estão em escudos (CVE); "120.000" = 120.000$00.

## Como usar este documento

- Cada cenário tem um **código** (A-xx para a empresa A, B-xx para a B, M-xx para mudança de regime, X-xx para os dois ao mesmo tempo), **passos** e **resultado esperado**. No fim há um quadro para marcar o resultado de cada um.
- Os cenários A e B seguem um **ano de 2026 contado por ordem**: os valores esperados de um cenário dependem dos anteriores. Os cenários marcados **(cópia)** mudam dados de forma que estraga as contas seguintes: fazem-se numa cópia da empresa (Empresa e cópias → cópia → abrir a cópia) ou no fim.
- "Hoje" é 11/12/2026. Os documentos de janeiro a novembro são lançados agora com a data do mês a que respeitam.
- As **taxas** usadas nos valores esperados são as do pacote publicado (a confirmar pelo contabilista): INPS 8,5% trabalhador e 16% entidade; IRPS pela fórmula mensal da Lei 116/IX/2021 (até 80.000: 14% × R − 5.125; até 150.000: 21% × R − 10.725; acima: 25% × R − 16.725; resultado ≤ 0 → 0); IVA 15%; TEU 4% com isenção da micro até 1.000.000$.
- Onde a lei ou a DNRE ainda não confirmaram a regra, o cenário diz **"a confirmar"**: testa-se que o programa faz o que a documentação promete, não que a regra está certa.
- Um cenário **falha** quando o resultado difere do esperado. Se o programa estiver certo e o cenário errado, corrige-se o cenário.

## Como se testa: código e browser

Cada cenário é testado **duas vezes**, de forma independente, e só passa quando passa nas duas.

### 1. No código (PHP)

- Ficheiro novo `tests/unit/CenariosDoisRegimesTest.php` (aproveita os auxiliares novos de `tests/helpers.php` da v0.20 a v0.22), no executor do projeto: `php tests/run.php Cenarios` (só esses) ou `php tests/run.php` (todos, para ver que nada se partiu).
- Cria as duas empresas numa pasta de dados temporária (nunca toca em `data/`), pelas mesmas classes que a API usa (`Companies`, `Sales`, `Purchases`, `Payroll`, `Vat`, `Teu`, `Regime`, `Closing`, `Company`, `Calendar`…), e segue o ano de 2026 pela ordem deste documento.
- Um teste por cenário, com o código no nome (ex.: `A-08 TEU do 2.º trimestre passa o limite`). Confirma ao centavo: linhas de cada lançamento (conta, débito, crédito), totais dos documentos, TEU de cada trimestre e estado, IVA liquidado/dedutível/a pagar, cada linha do processamento de salários, mensagens de recusa (`throws`).
- Os prazos usam a data passada ao código (`Calendar::upcoming(..., today: '2026-12-11')`), para o resultado não depender do dia em que se corre. Onde o código lê a data do relógio (estados do TEU), o teste aceita o estado certo para o dia real e diz qual foi.
- Perfis (X-03) e regras da API testados pela própria `Api` com cada utilizador (403 onde deve).
- XML da e-Fatura e SAF-T validados pelo XSD oficial (`resources/efatura`), como nos testes atuais.
- Os cenários **(cópia)** correm numa terceira empresa criada a partir do estado de A ou B, para não mexer nos valores seguintes.

### 2. No browser (Playwright, como um utilizador)

- Script novo `tests/e2e/cenarios-dois-regimes.mjs`, contra o programa a correr (`php -S 127.0.0.1:8765`), com Chromium.
- Faz os passos **pelo ecrã**, como o contabilista: diálogo "Nova empresa", formulários de vendas, compras, Pessoal, TEU, IVA, Mudar de regime, troca de empresa, menus e Calendário. Não usa a API para criar dados (só para ler e comparar).
- Confirma o que aparece no ecrã (totais, estados, avisos, mensagens de recusa, menus que existem ou não) e, no fim de cada cenário, compara com o mesmo valor esperado lido pela API.
- Falha também com erros na consola, exceções de JavaScript, respostas 5xx da API ou ecrãs que transbordam a 390 px.
- Uma captura por cenário (`A-08-teu-2T.png`, …), guardadas em `contabilidade/testes-contabilista/capturas/`.
- Utilizadores "colab" e "auditor" entram com o seu login para X-03 e B-09.

### Onde e como se corre

- Primeiro na cloud (PHP 8.3 e Chromium já instalados), num ramo `claude/testes-dois-regimes` criado a partir do develop mais recente (v0.22.0). Antes de abrir o PR, junta-se o develop outra vez e corre-se tudo de novo.
- Os dois ficheiros de teste ficam no repositório (PR para o develop), para voltarem a correr nas versões seguintes; se fizer sentido, entram no CI (`servidor.yml`), como o `rempe.mjs`.
- Opcional: a mesma passagem no browser no Mac do Bruno, na instalação do XAMPP, numa pasta de dados à parte.
- Resultado: o quadro do fim preenchido nas duas colunas e um relatório `relatorio-testes-dois-regimes.md` com cada falha (cenário, passo, esperado, obtido, captura).

### Corrigir e atualizar a plataforma com os resultados

Os resultados servem para corrigir o programa. Cada falha é classificada e tratada assim:

| Tipo | Exemplo | O que se faz |
|---|---|---|
| **Erro do programa** | valor errado, lançamento desequilibrado, recusa que não acontece, erro na consola | Corrige-se no código, no mesmo ramo. O teste do cenário passa a ser o teste de regressão. |
| **Falha de usabilidade** | aviso pouco claro, botão difícil de encontrar, ecrã que transborda no telemóvel | Corrige-se no ecrã (o utilizador tem conhecimentos técnicos médios ou baixos). |
| **Pequena lacuna** | um aviso ou validação que a lei pede e falta, sem esquema novo | Acrescenta-se, com teste. |
| **Cenário errado** | o programa está certo e o valor esperado não | Corrige-se o cenário e anota-se no relatório. |
| **Regra por confirmar** | NC no TEU, taxas de retenção, prazo do IVA | Não se muda; fica na lista "a confirmar" para o contabilista ou a DNRE. |
| **Função grande em falta** | Modelo 107, limites em UTA, saída do regime (fases 3 e 4 do plano do REMPE) | Fica registada no plano do REMPE com o que o teste mostrou; não entra nesta correção, salvo pedido do Bruno. |

Ciclo:
1. Correr as duas camadas e preencher o quadro.
2. Corrigir as falhas pela ordem de prioridade (alta primeiro).
3. Depois de cada correção, voltar a correr só os cenários que falharam; no fim, correr tudo outra vez (testes unitários de todo o projeto, `cenarios-dois-regimes.mjs` e os e2e que já existem, como `rempe.mjs`), para ver que nada se partiu.
4. Repetir até todos os cenários passarem nas duas camadas, ou só ficarem os tipos "regra por confirmar" e "função grande em falta".
5. Atualizar a documentação afetada (`docs/26-rempe.md`, `docs/18`, `docs/12`, `docs/14`, `docs/09-testes.md`), subir a versão a partir da que estiver no develop nessa altura (v0.22.1 se forem só correções; a versão menor seguinte se entrar algo novo) e o `versao.json` com o resumo para os utilizadores.
6. Abrir o PR para o develop com o relatório final (o que falhou, o que se corrigiu, o que ficou por confirmar). O merge e a instalação no Mac só com o OK do Bruno.

### O que cada camada vê melhor

| Cenários | Código | Browser |
|---|---|---|
| A-01, A-03, A-05, B-01 a B-06 | lançamentos ao centavo, XML pelo XSD | formulário propõe o código certo, totais e menções na impressão |
| A-07 a A-14 (TEU) | cálculo, estado, estorno da correção | ecrã do TEU, botões Lançar/Pagar/Corrigir, Painel e Calendário |
| A-10, B-08, B-09, B-18, B-19, A-19, X-07 (Pessoal) | cada linha, valor-hora, saldo de férias, 13.º mês, prazos com feriados, importação tudo-ou-nada | assistente, faltas e horas extra, feriados, mapa de férias, importar com pré-visualização, recibos e Excel |
| B-20, B-21, X-06 (Sociedades) | reserva legal, dividendos, lançamento 56 → 551/264, N-1 | ecrã de sócios, pacote de contas e ata impressos |
| A-04, A-02, B-07, M-02, M-03 (recusas) | exceção e mensagem | mensagem no ecrã, nada gravado |
| M-01 a M-05 (regime) | histórico, datas, bloqueios | diálogo com as exclusões, confirmação, desfazer |
| X-01 a X-05 (as duas empresas) | dados separados por ficheiro | menus, notificações e Painel de cada uma ao trocar |
| A-18 (lacunas) | funções inexistentes | o ecrã não mostra opções que não existem |

---

## 0. Preparação (as duas empresas)

### P-01 Criar a empresa A no REMPE
1. Início → Nova empresa. Nome "Loja Morabeza, Unipessoal Lda", NIF 200000011, morada Achada Santo António, Praia.
2. Regime: **REMPE**. Categoria: **Micro empresa**.
3. Abrir a empresa. Em Dados da empresa: forma jurídica Unipessoal, capital 200.000, matrícula 1234/2025, conservatória da Praia.
4. Relatórios → Apuramento do TEU → Dados do REMPE: certidão Pró-Empresa "567/ST/2025", data 15/09/2025. Constituição 01/09/2025. **Sem** redução do início e **sem** incentivo POS (ficam para A-14 e A-11).
5. Parâmetros fiscais: confirmar as regras "por confirmar" dos pacotes (TEU, INPS, IRPS, salário mínimo).

**Esperado**
- O formulário mostra a categoria só quando o regime é REMPE, e a frase "No REMPE as faturas não levam IVA…".
- Existe o código de IVA **TEU** (0%, isento, motivo 20).
- Menu Relatórios tem **Apuramento do TEU**; o Painel mostra "TEU do N.º trimestre" no lugar de "IVA apurado".
- Parâmetros fiscais mostram as chaves `teu_*` e as regras do pacote cv-rempe (desde 27/08/2014).
- O aviso de certidão aceita "567/ST/2025" (formato número/ilha/ano) e lembra os 30 dias úteis para comunicar alterações.

### P-02 Criar a empresa B em contabilidade organizada
1. Nova empresa "Atlântico Comércio e Serviços, Lda", NIF 200000022, Rua de Lisboa, Mindelo. Regime **Contabilidade organizada**.
2. Dados da empresa: forma Lda, capital 1.000.000, realizado 1.000.000, matrícula 987/2018, conservatória de São Vicente, sem órgão de fiscalização.
3. Parâmetros fiscais: confirmar INPS, IRPS, salário mínimo e IRPC (taxa indicada pelo contabilista).
4. Lançamento de abertura a 01/01/2026: D 12 (banco) 1.000.000 / C 51 (capital) 1.000.000.
5. Confirmar o código IVA normal 15% (NOR) e criar: **GAS50** (dedutível 15%, 50% dedutível), **AUTO** (autoliquidação 15%), isenção de exportação (motivo 4).

**Esperado**
- Não aparece o Apuramento do TEU nem as chaves `teu_*` nos Parâmetros fiscais.
- O Painel mostra "IVA apurado".
- As faturas impressas (B-01) levam firma, sede, NIF, capital, matrícula e conservatória.

### P-03 Terceiros, artigos e utilizadores
1. Em A: cliente "Hotel Praia Mar" (NIF 200000101), cliente "Restaurante Kaza" (NIF 200000102), cliente estrangeiro "Lisbon Imports" (sem NIF CV), fornecedor "Distribuidora Ilhas" (NIF 200000201). Artigos: "Café 250 g", "Serviço de entrega".
2. Em B: clientes "Construtora Sodade" (NIF 200000301), "Hotel Baía" (200000302), "Ocean Trading Inc." (EUA, moeda USD); fornecedores "Armazém Central" (200000401), "Shell CV" (combustível), "Software House Ltd" (estrangeiro), trabalhador independente "João Lopes" (200000402).
3. Utilizadores (Empresa e cópias → Utilizadores e acessos): eu como **administrador**; "colab" como **colaborador sem acesso ao Pessoal**; "auditor" como **leitura**.

**Esperado**
- Os artigos novos de A ficam com o código **TEU** por omissão; os de B com NOR 15%.
- Os terceiros e artigos de uma empresa não aparecem na outra.

---

## 1. Empresa A (REMPE)

### A-01 Faturas do 1.º trimestre sem IVA
1. FT 15/01/2026 a Hotel Praia Mar: 120.000.
2. TV 16/01 consumidor final sem NIF: 15.000.
3. FT 03/03 a Hotel Praia Mar: 230.000.

**Esperado**
- Linhas com o código TEU, IVA 0, motivo de isenção 20 "Tributo Especial Unificado" preenchido sozinho; a impressão mostra a menção do TEU.
- Lançamento: D 211 / C 71x pelo total; **nenhuma linha em 2433**.
- e-Fatura (XML): imposto com TaxTypeCode NA e motivo 20; o documento fica "pendente e-Fatura".

### A-02 Talão acima de 20.000 sem NIF
1. TV 05/02 consumidor final, 25.000, sem nome nem NIF.
2. Repetir com nome "Maria Tavares" e NIF 100000003.

**Esperado:** o 1.º é recusado (a partir de 20.000 o talão pede nome e NIF); o 2.º é emitido.

### A-03 Desconto e nota de crédito
1. FR 20/02 a Restaurante Kaza: 50.000 com desconto de 10% (líquido 45.000), pago em numerário.
2. NC 10/03 sobre a FT de 15/01: 20.000, motivo "devolução de mercadoria danificada".

**Esperado**
- FR: total 45.000, D caixa / C vendas. A NC segue o código TEU da fatura.
- Volume de negócios do 1.º trimestre (para o TEU) = 120.000 + 15.000 + 25.000 + **50.000** (antes do desconto) + 230.000 − 20.000 = **420.000**.

### A-04 Tentar faturar com IVA no REMPE
1. Nova FT a Hotel Praia Mar com uma linha em NOR 15%.
2. Tentar emitir.

**Esperado:** emissão **recusada** com mensagem a explicar que no REMPE a fatura não leva IVA. Rascunho pode ficar guardado; orçamentos e pró-formas com NOR não são verificados.

### A-05 Compras: o IVA vai para o gasto
1. FC 20/01 de Distribuidora Ilhas, n.º fornecedor "FD-2026-031": mercadorias 100.000 + IVA 15.000 (NOR) = 115.000.
2. FP 25/01 material de limpeza 4.000 + IVA 600, paga em numerário.

**Esperado**
- Aviso no formulário de que o IVA não é dedutível no REMPE.
- Lançamento: D 311 **115.000** / C 221 115.000; D 6xx 4.600 / C 111 4.600. **Nada em 2432**.
- A compra não aparece em nenhum apuramento de IVA (não há apuramento de IVA em A).

### A-06 Fatura recebida pela e-Fatura (importação)
1. Fatura eletrónica → Documentos recebidos → importar `exemplos/efatura-recebidos-exemplo.zip`.

**Esperado:** as compras importadas ficam com o IVA somado ao gasto (como em A-05); não há duplicados se se importar o mesmo ZIP duas vezes.

### A-07 TEU do 1.º trimestre: micro isenta (referência provisória)
1. Relatórios → Apuramento do TEU → 2026.

**Esperado**
- 1.º T: volume de negócios 420.000 (vendas 440.000, notas de crédito 20.000).
- Sem vendas em 2025 no programa → referência **provisória** = 2026 até 31/03 = 420.000 ≤ 1.000.000 → **isento**, TEU 0, nota a dizer que é provisório.

### A-08 2.º trimestre: passa o limite da micro
1. FT 10/04 Hotel Praia Mar 300.000; FT 15/05 Hotel 250.000; ND 20/05 sobre a FT de 15/05: 10.000 (portes); FR 12/06 Restaurante Kaza 140.000.
2. Apuramento do TEU.

**Esperado**
- 2.º T: volume de negócios **700.000**; acumulado até 30/06 = 1.120.000 > 1.000.000 → **não isento**.
- TEU = 4% × 700.000 = **28.000**; prazo **31/07/2026** (sexta).
- O 1.º T continua isento (a referência do 1.º T é até 31/03).
- Sem declaração anual da micro isenta para 2026 (o último trimestre no REMPE não está isento).

### A-09 Lançar e pagar o TEU do 2.º trimestre
1. "Lançar" o 2.º T.
2. "Pagar" a 31/07/2026 por banco (conta 121).

**Esperado**
- Lançamento DIV a 30/06/2026: D 681 28.000 / C 2441 "TEU a pagar" 28.000 (conta 2441 criada sozinha).
- Pagamento: D 2441 / C 121 28.000. Estado "pago". Registo de auditoria com as duas ações.

### A-10 Salários sem INPS da entidade
1. Pessoal → Importar: um Excel com as colunas "Funcionário", "Contribuinte", "Salário", "Data de admissão", "IBAN" com "Ana Semedo" (45.000, admitida 01/01/2026) e "Carlos Fortes" (30.000, admitido 01/01/2026). Ver a pré-visualização e gravar. (Os erros da importação testam-se em X-07.)
2. Processar outubro/2026, lançar, pagar salários a 30/10, pagar INPS e IRPS a 16/11 (o dia 15/11 é domingo).

**Esperado**
- A importação reconhece as colunas pelo nome e cria as duas fichas.
- O assistente não pede a taxa da entidade; a taxa da entidade aparece como 0% "incluído no TEU".
- Ana: INPS 3.825; IRPS 14% × 45.000 − 5.125 = 1.175; **líquido 40.000**. Carlos: INPS 2.550; IRPS 0 (fórmula negativa); **líquido 27.450**.
- Lançamento SAL: D 632 75.000 / C 245 6.375 / C 242 1.175 / C 231 67.450. **Sem linha em 635**.
- Pagamento do INPS a 16/11 dentro do prazo (15/11 é domingo, passa para segunda 16/11).

### A-11 3.º trimestre com incentivo POS (mais de 80% por cartão)
1. Dados do REMPE: adesão ao incentivo POS a partir de 01/07/2026.
2. FR 15/07 Restaurante Kaza 200.000 pago com **cartão (CC)**; FR 20/08 160.000 cartão; FT 10/09 Hotel Praia Mar 240.000 e RC 25/09 de 150.000 por cartão (fica 90.000 em dívida).

**Esperado**
- 3.º T: volume de negócios 600.000; recebido por cartão 510.000 = **85%** > 80% → base − 25% = 450.000.
- TEU = 4% × 450.000 = **18.000**; prazo **30/10/2026** (31/10 é sábado).
- Variante: mudar o RC para numerário → cartão 360.000 = 60% → sem redução, TEU 24.000 e nota "só 60% recebido por cartão". Repor no fim.

### A-12 TEU em atraso e calendário
1. Lançar o 3.º T sem pagar. Ver o Painel e o Calendário (hoje 11/12/2026).

**Esperado**
- 3.º T "em atraso" (prazo 30/10 passou), a amarelo no Painel.
- INPS e IRPS de novembro (se o processamento de novembro estiver lançado) com prazo 15/12/2026 a azul ("próximos 10 dias").
- 4.º T "em curso" (só aparece por lançar depois de 31/12; prazo 29/01/2027, porque 31/01/2027 é domingo).
- Nada sobre apuramento de IVA nem estimativa de IRPC.

### A-13 Anular uma fatura depois de lançar o TEU
1. Com o 3.º T lançado e por pagar, anular a FR de 20/08 (ou emitir NC de 60.000 sobre ela).
2. Voltar ao TEU. "Corrigir lançamento".
3. Repetir no 2.º T (já pago): emitir NC de 10.000 datada de junho.

**Esperado**
- 3.º T passa a "Valor mudou"; "Corrigir lançamento" estorna o lançamento antigo e lança o novo valor.
- No 2.º T pago: estado "pago, valor mudou" e **não** deixa corrigir (é preciso declaração de substituição, fora do programa).

### A-14 Redução do início de atividade (cópia)
1. Dados do REMPE: ligar a redução do início, constituição 01/09/2025.

**Esperado**
- Micro: −30% nos dois primeiros anos contados da constituição. 2.º T: 28.000 − 8.400 = **19.600**; 3.º T: 18.000 − 5.400 = **12.600**.
- Os trimestres já lançados passam a "Valor mudou".
- Variante: categoria pequena (via mudança de categoria, M-05) → 2.º ano com −20%.

### A-15 Exportação e venda fora do território
1. FT 20/11/2026 a Lisbon Imports: 80.000, motivo 4 (exportação), em vez do código TEU.
2. FT 05/10/2026 a Hotel Praia Mar 100.000 (normal).

**Esperado:** a exportação é aceite (motivo 4, a confirmar com a DNRE) e conta no volume de negócios do 4.º T (180.000 até hoje).

### A-16 Fecho do mês (outubro) na empresa A
1. Importar o extrato bancário de outubro (CSV do modelo) e reconciliar (pagamento do TEU não está em outubro; salários e recebimentos sim).
2. Ver o balancete de outubro e bloquear o período até 31/10/2026.
3. Tentar lançar uma compra com data 15/10.

**Esperado:** reconciliação sem pendentes; a compra de 15/10 é recusada por o período estar bloqueado.

### A-17 Fecho do ano 2026 na empresa A
1. Em janeiro de 2027 (ou simulando com o ano 2026 completo): lançar o 4.º T do TEU, inventário final (contagem 30.000), Exercícios e fecho → fechar 2026, abrir 2027.

**Esperado**
- O ecrã de fecho **não** mostra a estimativa de IRPC.
- 681 (TEU) entra nos gastos da DR; resultado transportado para 56.
- Se o programa não deixar fechar antes de 31/12, registar a mensagem (comportamento esperado).

### A-18 Limites do REMPE e lacunas conhecidas (o que ainda NÃO existe)
Verificar que o programa **não promete** estas funções (fase 3 e 4, por fazer):
- Modelo 107 e anexos de clientes e fornecedores; livro de registo do negócio; fornecedor marcado como REMPE.
- Contagem de trabalhadores em UTA e aviso de saída do regime (2 anos seguidos acima dos limites).
- Aviso de pagamentos em numerário de 20.000$ ou mais (pagar a FC de 115.000 em numerário: **sem aviso** hoje).
- Aviso de comunicar à Pró-Empresa alterações da certidão (só o lembrete na ficha).

### A-19 Sócio único e férias no REMPE (v0.19 a v0.22)
1. Sócios, capital e lucros: sócia única "Joana Morais", quota 200.000 realizada.
2. A sócia paga uma despesa da loja de 12.000 com dinheiro próprio (lançamento com o terceiro da sócia), sem documento escrito.
3. Férias: Ana marca 10 dias em agosto. Saída do Carlos a 30/11/2026, com "Propor férias da saída".
4. Preencher os feriados de 2026 na empresa A.

**Esperado**
- Aviso de "falta documento escrito" nos movimentos com a sócia única (art. 230.º).
- Férias e saída calculadas como em B-19; o abono das férias na saída do Carlos não gera INPS da entidade (REMPE).
- Os feriados de A são só de A (a empresa B não muda).

---

## 2. Empresa B (contabilidade organizada)

### B-01 Faturação de janeiro com IVA
1. FT 10/01/2026 a Construtora Sodade: serviços 200.000 + IVA 30.000 = 230.000.
2. TV 20/01 consumidor final: 16.000 + IVA 2.400 = 18.400, numerário.
3. Imprimir a FT.

**Esperado**
- Lançamento FT: D 211 230.000 / C 72x 200.000 / C 2433 30.000.
- A impressão tem as menções do Código das Sociedades (firma, sede, NIF, capital social, matrícula e conservatória).
- XML e-Fatura válido pelo XSD; IUD e QR se a e-Fatura estiver ativa; estado "pendente e-Fatura".

### B-02 Fatura com retenção na fonte
1. FT 15/01 a Hotel Baía: 100.000 + IVA 15.000, retenção 15% (taxa de teste, a confirmar) = a receber 100.000.
2. RC 14/02 do valor total.

**Esperado**
- XML com segundo imposto IR e `WithholdingTaxTotalAmount` 15.000.
- Recibo: D 12x 100.000 / D 241 15.000 / C 211 115.000.

### B-03 Exportação em moeda estrangeira
1. FT 25/01 a Ocean Trading Inc.: 300.000 (USD 3.000 a 100), motivo 4 (exportação), IVA 0.
2. RC 28/02: valor efetivo 298.000 CVE.

**Esperado:** documento em CVE com USD informativo; no recibo, perda de câmbio de 2.000 em 698.

### B-04 Nota de crédito parcial
1. NC 31/01 sobre a FT de 10/01: 20.000 + IVA 3.000, motivo "desconto comercial".

**Esperado:** D 72x 20.000 / D 2433 3.000 / C 211 23.000; o saldo do cliente passa a 207.000.

### B-05 Compras de janeiro (dedutível, parcial, autoliquidação)
1. FC 12/01 Armazém Central "AC/2026/118": mercadorias 150.000 + IVA 22.500 (NOR).
2. FP 18/01 material de escritório 10.000 + IVA 1.500 (NOR), numerário.
3. FC 22/01 Shell CV: gasóleo da viatura 20.000 + IVA 3.000 com **GAS50**.
4. FC 31/01 Software House Ltd: licença 50.000 com **AUTO** (autoliquidação 7.500).
5. FC 30/01 João Lopes (trabalhador independente): 30.000 isento de IVA, retenção 20% (taxa de teste); pagar 05/02 em numerário.

**Esperado**
- Gasóleo: 1.500 em 2432 e 21.500 no gasto. Software: dívida ao fornecedor 50.000; 7.500 em 2432 (débito) e 7.500 em 2433 (crédito, com base 50.000).
- Pagamento a João Lopes: D 221 30.000 / C 111 24.000 / C 242 6.000.

### B-06 Apuramento do IVA de janeiro
1. IVA → apuramento 01/2026. Conferir com o mapa por código. Lançar.

**Esperado**
- Liquidado: 30.000 + 15.000 + 2.400 − 3.000 + 7.500 = **51.900**.
- Dedutível: 22.500 + 1.500 + 1.500 + 7.500 = **33.000**.
- **IVA a pagar 18.900**. Depois de lançado, o aviso "meses com IVA por apurar" deixa de mostrar janeiro.
- A conferência do IVA (e-Fatura) mostra as faturas recebidas vs registadas.

### B-07 Anular uma compra depois do apuramento
1. Tentar anular a FC de Armazém Central (janeiro já apurado).

**Esperado:** recusado; o programa indica que se registe a nota de crédito do fornecedor (NF), que entra no mês da NF.

### B-08 Salários de janeiro com INPS da entidade
1. Trabalhadores: "Pedro Lima" 120.000; "Sónia Rocha" 60.000; "Rui Graça" 17.000 (salário mínimo), todos admitidos antes de 2026.
2. Processar janeiro, lançar, pagar salários a 30/01 (31/01 é sábado), INPS e IRPS a 16/02 (15/02 é domingo).

**Esperado**
| | INPS 8,5% | INPS entidade 16% | IRPS | Líquido |
|---|---|---|---|---|
| Pedro 120.000 | 10.200 | 19.200 | 21% × 120.000 − 10.725 = 14.475 | 95.325 |
| Sónia 60.000 | 5.100 | 9.600 | 14% × 60.000 − 5.125 = 3.275 | 51.625 |
| Rui 17.000 | 1.445 | 2.720 | 0 | 15.555 |
| **Total** | **16.745** | **31.520** | **17.750** | **162.505** |

- Lançamento SAL: D 632 197.000 / D 635 31.520 / C 245 48.265 / C 242 17.750 / C 231 162.505.
- Recibos de vencimento com os dados da empresa (firma, NIF, capital); FOS e transferências bancárias em Excel.

### B-09 Pessoal: casos do Código Laboral
1. Admitir "Lara Fonseca" a 16/03/2026, 17.000. Processar março.
2. Em abril, à Sónia: subsídio de férias 60.000 (retenção autónoma) e desconto judicial (penhora) de 25.000.
3. Ficha do Rui: contrato a termo até 31/12/2026; 22 horas semanais.
4. (v0.20) Preencher os feriados de 2026 (lista sugerida). Em maio, Pessoal → Faltas e horas extra: à Sónia, 4 horas extra na terça 12/05 e 1 falta injustificada a 14/05; ao Pedro, baixa por doença com atestado de 18 a 20/05 (3 dias úteis).
5. (v0.20) Uma hora extra da Sónia na sexta 01/05 (feriado): 2 horas.
6. (v0.20, empresa A) Em novembro, ao Carlos: 2 horas extra num dia útil; confirmar que a hora extra não gera INPS da entidade no REMPE.

**Esperado**
- Lara em março: 16 de 31 dias → base **8.774,19**, linha "Admitido a 16/03 · 16 de 31 dias".
- Sónia: IRPS do subsídio calculado à parte; aviso porque a penhora passa 1/3 da base (20.000).
- Rui: aviso do fim do contrato a partir de 01/12/2026; em tempo parcial, o salário mínimo do aviso = 17.000 × 22 ÷ 44 = 8.500 (17.000 não gera aviso).
- O utilizador "colab" (sem acesso ao Pessoal) não vê o menu Pessoal nem os salários no Calendário.
- Valor-hora da Sónia = 60.000 × 12 ÷ (52 × 44) = **314,69**. 4 h em dia útil com 35% = **1.699,33**; 2 h no feriado com 100% = **1.258,76** (o tipo de dia vem do calendário). Recibo com "4h00 × 314,69 + 35%".
- Falta injustificada: 1 dia = 44 ÷ 5 = 8 h 48 min → desconto = 528 min × 314,69 ÷ 60 = **2.769,27**.
- Baixa do Pedro: os 3 primeiros dias são pagos pela empresa (sem desconto); aviso se faltar o subsídio do INPS para o complemento.
- Arredondamento confirmado no código da v0.22: valor-hora ao centavo primeiro, depois minutos × valor-hora ÷ 60 × (1 + acréscimo).

### B-10 Adiantamento de cliente
1. FT de adiantamento 05/02 a Construtora Sodade: 50.000 + IVA 7.500.
2. FT final 20/03: 200.000 + IVA 30.000, com "Deduzir adiantamento" de 50.000.
3. Tentar anular a fatura de adiantamento.

**Esperado:** adiantamento na 218 com IVA na emissão; a final fica 150.000 + IVA 22.500; a anulação do adiantamento é recusada.

### B-11 Avenças e lembretes de cobrança
1. Avença mensal a Hotel Baía: manutenção 25.000 + IVA, dia 1, desde 01/02/2026.
2. Gerar as faturas em falta até hoje; emitir.
3. Ver dívidas de clientes e lembretes.

**Esperado:** 11 faturas (fev. a dez.) com o período no texto; as vencidas aparecem nos lembretes de cobrança.

### B-12 Imobilizado
1. Viatura ligeira comprada 01/02/2026: 2.400.000 + IVA (FC), vida útil 4 anos.
2. Processar as depreciações de 2026.

**Esperado:** registo no imobilizado; depreciação anual 600.000; em 2026 ≈ **550.000** se o cálculo for por meses (11 meses), a confirmar o método. A viatura ligeira: confirmar com o contabilista se o IVA é dedutível (cenário de verificação).

### B-13 Reconciliação bancária e fecho de mês (janeiro)
1. Importar o extrato de janeiro (CSV), reconciliação automática, resolver pendentes (comissão bancária de 350 criada a partir da linha do extrato).
2. Bloquear o período até 31/01/2026.

**Esperado:** sem pendentes; lançamento criado para a comissão; não se consegue lançar nem anular nada em janeiro.

### B-14 Mudança de taxa do IVA (cópia)
1. Códigos de IVA → NOR → "Nova taxa a partir de" 01/01/2027, 16%.
2. Emitir uma FT com data 05/01/2027 e uma NC sobre a FT de 10/01/2026.

**Esperado:** NOR acaba a 31/12/2026, novo código a 16% desde 01/01/2027; a FT de 2027 usa 16%; a NC fica com os 15% da fatura original; documentos já emitidos não mudam.

### B-15 Prazos e calendário em 11/12/2026
1. Painel e Calendário.

**Esperado**
- Salários de dezembro até 31/12 (quinta); INPS e IRPS de novembro até 15/12 (terça, a azul).
- Meses com IVA movimentado sem apuramento (fev. a nov., se não apurados), **sem data-limite** (prazo da declaração por confirmar).
- Contas anuais de 2025 (se houver exercício fechado) no grupo "Contas anuais".
- Nada sobre TEU.

### B-16 Fecho do ano 2026 e Código das Sociedades
1. Inventário final 60.000 (CMVMC), depreciações, estimativa de IRPC (acréscimos 21.500 de gastos não aceites, a título de teste), lançar o IRPC.
2. Fechar 2026, abrir 2027, registar aprovação e depósito das contas.
3. (cópia) Lançar um prejuízo para que o capital próprio fique abaixo de 500.000 e fechar → aviso de perda de metade do capital.
4. (cópia) Parâmetros fiscais: mudar `audit_employees` para 2 → aviso de revisão legal de contas.

**Esperado**
- CMVMC = existência inicial + compras − 60.000; o fecho exige a 31 a zero.
- IRPC = taxa × (resultado antes de impostos + 21.500), D 812 / C 241, uma vez por exercício.
- 2027 abre com o resultado em 56; aviso de perda de metade do capital e de revisão legal nas cópias.
- A aplicação de resultados e a prestação de contas testam-se em B-20 e B-21.

### B-17 SAF-T e documentos recebidos
1. Exportar SAF-T (C) de janeiro e (F) de 2026; validar pelo XSD no programa.
2. Importar documentos recebidos da e-Fatura (o ZIP de exemplo).

**Esperado:** ficheiros válidos; as compras importadas entram com IVA dedutível (ao contrário de A-06).

### B-18 Feriados e prazos (v0.20)
1. Calendário → Feriados e dias de trabalho: "Preencher" 2026. Acrescentar um feriado municipal a 15/12/2026 (teste).
2. Ver o prazo do INPS e do IRPS de novembro no Calendário.
3. Com uma falta da Lara registada a 15/12 (aberta), retirar o feriado municipal com motivo.
4. Marcar 01/05/2026 como "a empresa trabalha".

**Esperado**
- A lista sugerida tem 9 feriados fixos, Sexta-feira Santa (03/04/2026) e Quarta-feira de Cinzas (18/02/2026); nada fica gravado antes de "Preencher".
- Com o feriado a 15/12, o prazo de INPS/IRPS de novembro passa para **16/12/2026**. Num mês já lançado o prazo guardado no lançamento não muda.
- Ao retirar o feriado: o registo fica no histórico com o motivo, e o programa pergunta se recalcula a falta da Lara.
- 01/05 trabalhado: as horas extra da Sónia nesse dia continuam com o acréscimo de feriado (100%).
- Na empresa A, o prazo do TEU usa o mesmo calendário (29/01/2027 não muda; 20/01 é feriado, mas não é dia de prazo).

### B-19 Férias e 13.º mês (v0.22)
1. Pessoal → Férias e 13.º mês, ano 2026. Acerto "Saldo inicial" de 3 dias para o Pedro (de 2025).
2. Marcar férias: Pedro 10 dias úteis de 03/08 a 14/08; Sónia 25 dias úteis.
3. Trocar por férias a falta injustificada da Sónia de 14/05, se o processamento de maio ainda estiver em rascunho. Repetir com faltas que passem 1/3 das férias do ano.
4. Baixa do Pedro com atestado de 6 dias úteis durante as férias.
5. Dezembro: "Propor 13.º mês" para a Sónia e para a Lara (só para quem o paga).
6. Saída do Rui a 31/12/2026 (fim do contrato a termo): no processamento de dezembro, "Propor férias da saída".

**Esperado**
- Direito: 22 dias úteis (Pedro, Sónia, Rui); **Lara**, admitida no 1.º semestre: 7 dias, vencidos a 16/09/2026.
- Pedro: saldo = 3 + 22 − 10 = 15, depois +6 devolvidos pela baixa nas férias (art. 61.º) = **21**. Sónia: aviso de férias acima do saldo.
- Troca: a falta deixa de descontar e tira 1 dia ao saldo; acima de 1/3 (7 dias) é recusada.
- 13.º mês: Sónia com 1 falta injustificada (conta a dobrar = 2) → **100%** da base (60.000). Valor editável.
- Saída do Rui (sem férias gozadas em 2026): abono "Férias pagas na cessação" = 22 vencidos por gozar + 22 proporcionais (22 × 12 ÷ 12) = **44 dias** × valor de um dia. Rui a 22 h: valor-hora 17.000 × 12 ÷ (52 × 22) = 178,32; dia = 22 ÷ 5 = 4 h 24 min → ≈ 784,61; total ≈ **34.522,8** (ao centavo pelo código). Regra **a confirmar** com o contabilista.
- Excel e impressão do mapa de férias.

### B-20 Sócios, capital e lucros (v0.19)
1. Contabilidade → Sócios, capital e lucros: sócios "Maria Évora" (quota 600.000) e "José Delgado" (400.000), ambos realizados.
2. Comparar o capital com a contabilidade (51 = 1.000.000).
3. Suprimento: José empresta 300.000 à empresa a 01/06/2026 (lançamento com o terceiro do sócio).
4. Depois de fechar 2026 e abrir 2027 (B-16): aplicar o resultado de 2026 com dividendos.
5. Pagar os dividendos fora do prazo de 30 dias.

**Esperado**
- Percentagens 60% e 40%; os sócios ficam como terceiros "sócio ou parte relacionada"; aviso se uma quota ficar abaixo de 100$.
- O capital da contabilidade bate com os dados legais.
- O suprimento aparece nos movimentos com partes relacionadas.
- Reserva legal: 1/20 do lucro até atingir 1/5 do capital (200.000); dividendo mínimo de metade do distribuível (ou a cláusula/deliberação se ficar abaixo); não deixa distribuir acima do art. 40.º. Lançamento 56 → 551 / 264 por sócio (60/40).
- Dividendos por pagar no Calendário com prazo de 30 dias; em atraso depois disso. Anular a aplicação faz estorno.

### B-21 Prestação de contas de 2026 (v0.21)
1. Dados e configuração → Prestação de contas (ou "Preparar" em Exercícios): registar a gerência (Maria, gerente desde 2018, ligada ao trabalhador se for o caso), textos do Anexo e do relatório de gestão.
2. Abrir o pacote de contas antes e depois de fechar 2026. Abrir o modelo de ata.

**Esperado**
- Balanço e DR com a coluna 2025 (vazia ou com a abertura, porque a empresa começa em 2026 no programa).
- Anexo com identificação, imobilizado (viatura de B-12), inventários, Estado (IVA e IRPC), capital e aplicação do ano anterior, pessoal médio (4), remuneração dos órgãos sociais, partes relacionadas (suprimento do José).
- Relatório de gestão com os pontos do art. 72.º; "Rascunho" enquanto 2026 não estiver fechado; assinaturas dos gerentes.
- Ata com a aprovação das contas e da aplicação de resultados de B-20; o prazo das contas no Calendário até ao registo do depósito.

### B-22 Mapa anual do Pessoal e fecho do mês (v0.23)
1. Pessoal → Mapa anual de 2026 (depois de lançar janeiro a novembro em B-08, B-09 e B-19).
2. Abrir a declaração de rendimentos e retenções do Pedro.
3. Dados e configuração → Fecho do mês: janeiro em B e outubro em A.

**Esperado**
- Mapa com os 3 trabalhadores e os meses lançados; líquido = ilíquido − INPS − IRPS − outros descontos; a conferência com as contas 245, 242 e 231 do diário SAL dá diferença 0.
- Declaração com o nome e o NIF do Pedro.
- Fecho do mês: em B o IVA de janeiro aparece "Feito" (apurado em B-06); em A o IVA "Não se aplica" (REMPE) e os salários de outubro "Feito" (A-10).

---

## 3. Mudança de regime

### M-01 A sai do REMPE a 01/01/2027
1. Dados da empresa A → "Mudar de regime" → Contabilidade organizada desde 01/01/2027.
2. FT 05/01/2027 com código TEU; depois com NOR 15%.
3. Processar salários de janeiro/2027.
4. Ver TEU e IVA.

**Esperado**
- Histórico de regimes com as duas linhas; auditoria `empresa.regime`.
- FT de 2027 com motivo 20 **recusada**; com NOR aceite.
- Salários de janeiro/2027 com INPS da entidade 16% (Ana: 7.200; Carlos: 4.800).
- TEU: o 4.º T/2026 continua por lançar com prazo 29/01/2027; 2027 fora do REMPE.
- Aparece o apuramento de IVA para 2027; IRPC estimado só sobre 2027.
- **Lacuna conhecida:** o programa não obriga a ficar 5 anos em contabilidade organizada nem avisa (v0.20).

### M-02 Desfazer a saída depois de faturar
1. Com a FT de 05/01/2027 (IVA 15%) emitida, "Desfazer última mudança".

**Esperado:** recusado, porque há uma fatura emitida desde 01/01/2027 que não está de acordo com o REMPE.

### M-03 B entra no REMPE com faturas já emitidas (cópia)
1. Na cópia de B: mudar para REMPE desde 01/03/2026.

**Esperado:** o diálogo mostra as exclusões do art. 2.º, n.º 2, pede confirmação e a categoria; a mudança é **recusada** porque há faturas com IVA emitidas desde 01/03/2026.

### M-04 B entra no REMPE numa data sem documentos (cópia)
1. Na cópia de B: REMPE desde 01/01/2027, categoria pequena.
2. FT 10/01/2027 com NOR → recusada; com TEU → aceite. Salários de janeiro/2027 sem INPS da entidade.
3. Desfazer a mudança antes de emitir; depois de emitir.

**Esperado:** o Apuramento do TEU aparece; IVA de 2026 continua normal; desfazer só funciona sem documentos de 2027 em TEU.

### M-05 Mudar de categoria (micro → pequena)
1. Em A (cópia): REMPE categoria pequena desde 01/07/2026.

**Esperado:** a isenção da micro deixa de se aplicar ao 3.º T; mudar com a mesma categoria e data recusado ("já está em…"); data anterior à última mudança recusada.

---

## 4. Os dois regimes na mesma instalação

### X-01 Trocar de empresa
1. Abrir A, emitir um documento; trocar para B sem fechar o browser; voltar a A.

**Esperado:** cada empresa com os seus menus (TEU só em A), códigos de IVA, parâmetros (`teu_*` só em A), numeração e notificações; nada se mistura.

### X-02 Notificações e Painel lado a lado
**Esperado:** A mostra TEU por lançar/pagar e INPS sem parte da entidade; B mostra IVA por apurar, contas anuais e INPS com entidade. O sino de cada empresa só traz os seus avisos.

### X-03 Perfis
1. Entrar como "auditor" (leitura) e "colab" em cada empresa.

**Esperado:** leitura vê relatórios e não grava; "colab" emite vendas mas não lança TEU, IVA nem muda o regime (só o administrador); nenhum dos dois vê o Pessoal.

### X-04 Cópias e envio
1. Cópia cifrada de cada empresa; abrir a cópia de A noutro nome.
2. Enviar uma fatura de A por email (PDF + mailto).

**Esperado:** a cópia de A mantém o regime REMPE, o histórico e o estado do TEU; o PDF mostra a menção do TEU.

### X-05 Estatísticas e relatórios
**Esperado:** balancete, balanço e DR corretos nas duas; em A sem 2432/2433 e com 681; em B com IVA. Mapa de dívidas de clientes coerente com A-11 (Hotel Praia Mar deve 90.000) e B-04.

### X-06 Prestação de contas e lucros numa empresa REMPE
1. Na empresa A (sociedade unipessoal no REMPE): fechar 2026, aplicar o resultado, abrir o pacote de contas e a ata.

**Esperado**
- O programa deixa fazer (a empresa continua a ser uma sociedade): decisão do sócio único em vez de ata de assembleia; o TEU (681 / 2441) aparece no Anexo na parte do Estado; nada de IVA nem IRPC.
- **A confirmar**: se o REMPE dispensa ou simplifica a prestação de contas e o depósito (a Lei 70/VIII/2014 prevê contabilidade simplificada). Se dispensar, é uma lacuna a registar no plano do REMPE.

### X-07 Importar trabalhadores com erros
1. Em B: importar um .csv com 4 linhas: uma sem nome, uma com NIF inválido, uma com o NIF do Pedro (a mudar só o IBAN) e uma nova; colunas com nomes diferentes ("Nome completo", "NIF", "Vencimento").
2. Escolher as colunas à mão e gravar. Importar outra vez o mesmo ficheiro.
3. Entrar como "colab" e tentar importar.

**Esperado**
- Pré-visualização com os erros por linha e nada gravado enquanto houver erros (tudo ou nada).
- Depois de corrigir: o Pedro só muda o IBAN; a escolha das colunas fica guardada; os saldos de férias importados substituem os da importação anterior.
- "colab" não vê Importar (só administrador).

---

## 5. Registo de resultados

| Código | Área | Prioridade | Código (PHP) | Browser | Notas |
|---|---|---|---|---|---|
| P-01 | Preparação A (REMPE) | alta | passou | passou |  |
| P-02 | Preparação B (organizada) | alta | passou | passou |  |
| P-03 | Terceiros, artigos, utilizadores | média | passou | só código (terceiros pela API) |  |
| A-01 | Faturas sem IVA | alta | passou | passou |  |
| A-02 | Talão ≥ 20.000 | média | passou | passou |  |
| A-03 | Desconto e NC | alta | passou | ecrã com os dados |  |
| A-04 | Bloqueio de IVA no REMPE | alta | passou | passou |  |
| A-05 | Compras: IVA no gasto | alta | passou | passou |  |
| A-06 | e-Fatura recebidos | média | passou | ecrã (importar exige ficheiro) | cenário corrigido: fornecedor novo fica em rascunho |
| A-07 | TEU 1.º T micro isenta | alta | passou | passou |  |
| A-08 | TEU 2.º T passa o limite | alta | passou | passou | falha corrigida: a ND pedia o cliente (v0.23.1) |
| A-09 | Lançar e pagar TEU | alta | passou | passou |  |
| A-10 | Salários sem INPS entidade | alta | passou | passou |  |
| A-11 | Incentivo POS | média | passou | passou |  |
| A-12 | TEU em atraso, calendário | alta | passou | passou |  |
| A-13 | Anular depois do TEU | alta | passou | só código | cenário corrigido: a NC de junho antes da de setembro |
| A-14 | Redução do início | média | passou | só código (cópia) |  |
| A-15 | Exportação no REMPE | média | passou | só código |  |
| A-16 | Fecho do mês A | média | passou | ecrã com os dados | + fecho do mês v0.23 |
| A-17 | Fecho do ano A | média | passou | ecrã com os dados |  |
| A-18 | Lacunas conhecidas | baixa | passou | não se aplica (lacunas) |  |
| A-19 | Sócio único e férias no REMPE | média | passou | ecrã com os dados | cenário corrigido: Ana tem 7 dias (admitida em 2026) |
| B-01 | Faturação com IVA | alta | passou | passou |  |
| B-02 | Retenção na fonte | média | passou | ecrã com os dados |  |
| B-03 | Moeda estrangeira | média | passou | passou (API + ecrã) |  |
| B-04 | NC parcial | alta | passou | ecrã com os dados |  |
| B-05 | Compras: dedutível, parcial, autoliquidação | alta | passou | ecrã com os dados |  |
| B-06 | Apuramento do IVA | alta | passou | passou |  |
| B-07 | Anular compra apurada | média | passou | só código |  |
| B-08 | Salários com INPS entidade | alta | passou | passou |  |
| B-09 | Código Laboral | média | passou | ecrã com os dados |  |
| B-10 | Adiantamento | média | passou | passou (API + ecrã) |  |
| B-11 | Avenças e cobranças | baixa | passou | ecrã com os dados |  |
| B-12 | Imobilizado | média | passou | ecrã com os dados |  |
| B-13 | Reconciliação e fecho de mês | média | passou | ecrã com os dados |  |
| B-14 | Nova taxa de IVA | baixa | passou | só código (cópia) | cenário corrigido: datas em 2026 |
| B-15 | Prazos e calendário | alta | passou | ecrã com os dados |  |
| B-16 | Fecho do ano e Sociedades | alta | passou | ecrã com os dados | aviso da revisão legal só depois de 31/12 |
| B-17 | SAF-T e recebidos | média | passou | ecrã com os dados | teste em código acrescentado |
| B-18 | Feriados e prazos | alta | passou | passou |  |
| B-19 | Férias e 13.º mês | alta | passou | passou |  |
| B-20 | Sócios, capital e lucros | alta | passou | passou |  |
| B-21 | Prestação de contas | alta | passou | passou |  |
| B-22 | Mapa anual e fecho do mês (v0.23) | alta | passou | passou |  |
| M-01 | Saída do REMPE | alta | passou | passou | falha corrigida: motivo 20 aceite depois de sair do REMPE (v0.23.1) |
| M-02 | Desfazer com faturas | alta | passou | passou |  |
| M-03 | Entrada recusada | alta | passou | passou |  |
| M-04 | Entrada sem documentos | média | passou | só código (cópia) | cenário corrigido: data a partir de amanhã |
| M-05 | Mudar de categoria | média | passou | só código (cópia) |  |
| X-01 | Trocar de empresa | alta | passou | passou |  |
| X-02 | Notificações lado a lado | média | passou | ecrã com os dados |  |
| X-03 | Perfis | média | passou | só código (perfis no e2e payroll-access) |  |
| X-04 | Cópias e email | baixa | passou | ecrã com os dados |  |
| X-05 | Relatórios | alta | passou | ecrã com os dados |  |
| X-06 | Contas e lucros no REMPE | média | passou | ecrã com os dados |  |
| X-07 | Importar trabalhadores | média | passou | ecrã com os dados |  |


## Correções aos cenários feitas pelos testes (12/12/2026)

Os testes mostraram que estes cenários pediam algo que o programa (com razão) não faz; o texto acima vale com estas correções:

- **A-06**: um fornecedor novo sem conta de gastos habitual fica em **rascunho**; o contabilista escolhe a conta e regista. Só depois se vê o IVA no gasto.
- **A-13**: as notas de crédito numeram-se por ordem de data: a de junho tem de ser emitida antes da de setembro.
- **A-16**: com o período bloqueado até 31/10, a compra de 15/10 é recusada; a lista do fecho do mês (v0.23) mostra o IVA "Não se aplica" e os salários de outubro "Feito".
- **A-19**: a Ana foi admitida em 2026: tem 7 dias de férias depois de 6 meses (art. 52.º), não 22; com 10 dias marcados o saldo fica em −3 (com aviso). O lançamento da sócia vai para 10/11 porque outubro está bloqueado (A-16).
- **B-14, M-01, M-04**: não se emitem documentos fiscais com data futura, por isso as datas passam para dentro de 2026: nova taxa de IVA a 01/04/2026 (antes dos documentos de abril), saída de A do REMPE a 01/12/2026, entrada de B no REMPE a partir de amanhã.
- **B-16**: o aviso da revisão legal de contas (art. 222.º, n.º 2) só aparece depois de acabado o exercício (usa o último ano terminado).
- **B-17**: dois documentos recebidos com data de 20/11/2026 (janeiro está bloqueado pelo B-13).
- **X-03**: os perfis só se aplicam com os acessos ligados e senhas fortes (a senha não pode conter o nome do utilizador).

## A confirmar fora do programa (não contam como falha)

- Notas de crédito a abater ao volume de negócios do TEU e motivos aceites nas exportações de uma empresa REMPE (DNRE).
- Entrega da parte do trabalhador no INPS numa empresa REMPE (mensal ou trimestral).
- Taxas de retenção usadas nos testes (15% e 20%), dedutibilidade do IVA da viatura ligeira, método das depreciações, taxa de IRPC.
- Prazo da declaração periódica de IVA; feriados além de sábado, domingo e 15 de agosto.
- Incidência de INPS/IRPS do complemento de baixa e das férias pagas na saída; regra de cálculo das férias na saída; licenças parentais no 13.º mês.
- Prestação de contas e depósito numa empresa REMPE.
- Envio real à e-Fatura (sem conta de homologação, os testes ficam em "pendente e-Fatura" e XML validado).
