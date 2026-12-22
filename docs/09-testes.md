# 9. Testes

## Testes unitários (PHP)

```bash
php tests/run.php
```

- Executor próprio, sem PHPUnit (o projeto não tem dependências). Cada ficheiro `tests/unit/*Test.php` devolve um array `['nome do teste' => function () { … }]` e usa as asserções `same()`, `check()` e `throws()` definidas em `tests/run.php`.
- `php tests/run.php <filtro>` corre só os testes cujo nome contém o filtro.
- Cada execução usa uma pasta de dados temporária (nunca toca em `data/`).
- `tests/helpers.php` → `demoCompany()` cria uma empresa com capital, uma venda com IVA, uma compra com IVA e um recebimento, com valores conhecidos.

| Ficheiro | Cobre |
|----------|-------|
| `MoneyTest.php` | Conversão de formatos de valores e formatação |
| `LedgerTest.php` | Plano de contas, validação, numeração, estorno, cadeia de hash e deteção de adulteração, balancete, balanço equilibrado, DR, IVA, fecho e abertura |
| `AttachmentsBackupTest.php` | Anexos (binário intacto, duplicados, tipos recusados, proteção em validados), migração v1→v2, cópia automática diária |
| `BankTest.php` | Leitura de extratos (cabeçalho do banco, Windows-1252, débito/crédito ou montante), duplicados, conciliação automática e manual, mapa, criação de lançamento, apagar extrato |
| `SalesTest.php` | Artigos, cálculo de linhas (desconto, IVA, isenção), numeração por tipo/série e ordem das datas, lançamento e IVA, recibos parciais, notas de crédito, anulação, conversão, dívidas por antiguidade, extrato de cliente e de fornecedor (contabilidade), famílias de artigos e migração v5→v6, impressão |
| `PurchasesTest.php` | Faturas de fornecedor (validações, lançamento, IVA dedutível, conta sugerida), pagamentos parciais e de várias faturas, nota de crédito, anulação, despesa paga, dívidas por antiguidade, mapa de pagamentos, ficha e extrato, migração v6→v7 |
| `EfaturaTest.php` | IUD e dígito Luhn (exemplo do manual), códigos oficiais de isenção e unidades, configuração, XML de FT, FR, TV, RC, NC, ND, GE e GT validado com o XSD oficial, numeração comum das guias, documentos anteriores à adesão, envio simulado pelo Middleware (autorizado, rejeitado, sem ligação), QR e aviso de contingência na impressão, migração v7→v8 |
| `EfaturaReceivedTest.php` | Leitura dos DFE recebidos, importação de FT, NC (com a fatura de origem) e FR a partir de XML e ZIP, duplicados, recibos e vendas próprias ignorados, fornecedor novo, registo automático, conferência do IVA (incluindo meses antes da adesão), migração v8→v9 |
| `CorrectionsTest.php` | Correções da v0.8: anulação bloqueada (comunicado, IVA apurado, período bloqueado), várias notas de crédito, estorno manual recusado em lançamentos de documentos, IVA por código, hash v2, conta de caixa/banco |
| `GapsTest.php` | Funcionalidades da v0.9: códigos de IVA, IVA não dedutível e parcial, autoliquidação, retenção (compras e XML de vendas), moeda estrangeira, parâmetros fiscais, devolução a cliente, adiantamentos, estimativa de IRPC, salários (incluindo IRPS manual vs. calculado) |
| `PayrollTest.php` | Pessoal v0.10: fórmula de retenção do IRPS (exemplos publicados, limiar, mínimo, continuidade), tabela nos Parâmetros fiscais, tabela vs. taxa fixa vs. manual, tabela copiada e "Atualizar taxas", abonos com incidência e retenção autónoma, obrigações do dia 15 (datas, pagamento, anulação bloqueada), avisos, compatibilidade da v0.9, migração v13→v14, recibos e entrega (IBAN/NIB, email, todos os recibos, CSV das transferências) |
| `DocExportTest.php` | ZIP de vendas (filtro, seleção, HTML, XML da e-Fatura, CSV, limites) e de compras (anexos) |
| `SalesLinksTest.php` | Associar documentos (regras, nos dois sentidos, remover, orçamento faturado no SAF-T), duplicar para outro tipo com associação, apagar rascunho, migração v9→v10 |
| `SaftTest.php` | SAF-T CV C e F validados com o XSD oficial 1.01_01 (orçamento faturado, pró-forma, recibo, pagamento a fornecedor, linha sem artigo, isenção) |
| `ApiAuthTest.php` | Regras da API (POST, cabeçalho, rede local), acessos (ativar, entrada, bloqueio por tentativas, desligar), perfis (colaborador e só leitura travados, contabilista obrigatório), autor no registo de auditoria, ficheiro antigo só com palavra-passe, diagnóstico |
| `AssetsTest.php` | Plano de depreciações (meses do primeiro ano, residual, última quota, depreciações anteriores), lançamento e anulação por exercício e por ordem, abate com venda (ganho/perda, depreciação até ao mês), migração v10→v11 |
| `BusinessStatsTest.php` | Estatísticas a partir dos documentos: vendas por artigo/família/cliente com notas de crédito e margem pelo custo médio, filtros, compras por conta e fornecedor, prazos reais (e nos rácios), imobilizado no painel |
| `InventoryTest.php` | Apuramento do CMVMC: compras → inventário → custo, validações, apuramentos sucessivos, anular o último, fecho exige o apuramento, inventário passa para o ano seguinte |
| `RulesTest.php` | Regras da revisão por módulo: IVA não apurado duas vezes, código de conta, datas de recibos, notas e pagamentos, proteções do imobilizado, regras dos utilizadores |
| `PagingTest.php` | Extrato e diário paginados iguais à versão completa |
| `WarningsTest.php` | Avisos do relatório de testes (v0.11.1): balanço por terceiro e caixa negativa, painel igual à lista de dívidas, crédito de IVA do período anterior, restauro (ficheiro cortado, cadeia quebrada, nome repetido), palavras-passe fracas e registo de acessos |
| `ImportStatsTest.php` | SAF-T (pré-visualização, conflitos, importação com abertura), CSV (erros e tudo-ou-nada), compras por folha (nacionais e estrangeiras, IVA misto, câmbio, repetições), exportação SAF-T, painel, rácios, orçamento, fórmulas |

| `RecurringTest.php` | Avenças (datas dos períodos e último dia do mês, textos {mes}/{ano}/{periodo}, validação como numa fatura sem deixar rascunhos, gerar períodos em atraso sem duplicar, emitir, data de fim, erros por avença) e lembretes de cobrança (faturas vencidas, nível que sobe, um registo por dia, carta) |

| `QualityReviewTest.php` | Revisão de qualidade v0.11.2: valores e quantidades demasiado grandes, email e NIF dos terceiros (também ao alterar), exercícios seguidos e data de bloqueio, taxa negativa no imobilizado, processamento só em exercício aberto, CSV protegido contra fórmulas, IVA do painel, erros da API com dados de tipo errado |

| `ConcurrencyTest.php` | 4 processos PHP a emitir faturas ao mesmo tempo no mesmo ficheiro: nenhuma falha, numeração seguida e cadeia de integridade válida |

| `QualidadeProjetoTest.php` | Revisão de qualidade v0.25: páginas para imprimir sem script inline (CSP), listas e anos inválidos recusados pela API, terceiro sem tipo, gatilhos da v24 (e recriados ao abrir), motivo de contingência 0, `Input::flag`, estatísticas do Pessoal |

| `ApiPercursoTest.php` | Todas as ações da API (mais de 270) chamadas dentro do processo dos testes sobre uma empresa com dados: nenhuma responde com erro interno |

| `RoutesTest.php` | Tabela de ações da API (v0.26): marcas válidas, prefixo sempre no mesmo módulo, públicas só as de entrada, `payroll.*` com acesso ao Pessoal, validação do ano e dos meses no `Request`, GET numa escrita e ação desconhecida |
| `UpdatesFluxoTest.php` | Atualizador de ponta a ponta numa instalação descartável (`IDEIA_UPDATE_ROOT`, v0.26): cópia por cima sem tocar em `config.php` nem `data/`, primeiro arranque (autoteste, histórico, notificação, limpeza), voltar atrás com os dados de antes, autoteste falhado e continuar, interrompida e retomar, pacote portátil (ao fechar, troca de `app/`, reverter, falhas registadas), recusas |
| `OnboardingTest.php` | Assistente de arranque (v0.26): passos feitos pelos dados, trabalhadores e REMPE mudam os parâmetros pedidos, ponto de partida, mais tarde e concluir, saldos de abertura (equilíbrio, contas de movimento e de balanço, rascunho ABE substituível, validado bloqueia) |
| `SearchTest.php` | Pesquisa global (v0.26): sem acentos, NIF, código e nome de conta, documentos e valores, `%` e `_` sem efeito de curinga, limite e corte, trabalhadores só com acesso ao Pessoal |

| `ServerModeTest.php` | Modo servidor (v0.12): variáveis `IDEIA_*` acima do `config.php`, rede local exige utilizadores e não ativa acessos, HTTPS obrigatório, primeiro contabilista com código, acessos que não se desligam, erro interno só com referência, diagnóstico do servidor, proxy de confiança, conflito de edição em vendas e lançamentos |

Estado atual: **321 testes, todos a passar** (v0.26.0). `src/Updates.php` passou de 47% para 86% das linhas executadas com `UpdatesFluxoTest` (`tests/quality/coverage.php`).

Simular uma alteração feita fora do programa (cadeia de integridade, bloqueio do DL 79/2020): use `outsideEdit($db, $sql, $params)` de `tests/helpers.php`, que retira os gatilhos da v24 só durante essa escrita.

## Revisão de qualidade (v0.25)

Ferramentas em `tests/quality/` e na CI `.github/workflows/qualidade.yml` (corre em cada push):

| Ferramenta | O que faz |
|------------|-----------|
| `phpstan.neon.dist` | PHPStan nível 6, sintaxe de PHP 8.0: 0 erros (`php phpstan.phar analyse`) |
| `eslint.config.mjs` | ESLint 9 no JavaScript do browser e nos testes: 0 erros (`npx eslint assets/js tests/e2e tests/quality`) |
| `coverage.php [mínimo]` | Testes unitários com cobertura por ficheiro (extensão pcov); a CI exige 88% |
| `api-fuzz.php <base> <empresa> <registo>` | Cada ação da API × 6 tipos de dados maus (vazios, inexistentes, tipos errados, listas, enormes, caracteres de controlo) em GET e POST; falha com 5xx, resposta não JSON ou avisos do PHP |
| `crawl.mjs` | Percorre todos os ecrãs (menu, formulários e fichas): axe-core (WCAG 2 A/AA e boas práticas, tema claro e escuro), transbordo a 390 px, erros na consola e 5xx, ecrãs sem ajuda "?"; com `XSS=1` usa uma empresa com nomes maliciosos (`xss-prepare.php`) e falha se algum for interpretado |
| `edge-probe.php` | 81 casos-limite em 13 módulos (datas impossíveis, valores negativos, duplicados, exercício fechado…): cada um tem de ser recusado com uma mensagem clara |

A CI corre os testes unitários em PHP 8.0 (versão mínima) e 8.4.

## Teste no browser (Playwright)

```bash
php -S 127.0.0.1:8765 &                      # com config.php a apontar para uma pasta de dados de teste
php tools/seed-demo.php /pasta/de/teste      # empresa de demonstração
node tests/e2e/smoke.mjs                     # BASE e COMPANY configuráveis por variáveis de ambiente
```

O teste percorre **todos os ecrãs** (30, incluindo os códigos de IVA e o Pessoal da v0.9, o menu e-Fatura com verificação do XML pelo XSD e descarga do manual), cria uma empresa nova, faz e valida um lançamento, anexa-lhe um PDF importa um extrato bancário, cria o lançamento da comissão a partir do extrato e confirma diferença zero na reconciliação, e exporta o balancete para Excel (verifica que o ficheiro é um XLSX). Falha se houver erros na consola do browser, exceções de JavaScript, respostas 5xx da API ou alertas de erro no ecrã. Guarda capturas em `tests/e2e/output/` (ignorado pelo Git).

`node tests/e2e/payroll.mjs` (mesma configuração, empresa de demonstração acabada de criar) testa o Pessoal de ponta a ponta: preencher os Parâmetros fiscais com os valores publicados, trabalhadores com abonos e avisos, processamento com IRPS pela tabela, subsídio de férias com retenção autónoma, IRPS manual, FOS e mapa em Excel, lançamento, pagamento dos salários, do INPS e do IRPS, envio do recibo por email, todos os recibos, transferências (CSV e Excel), cartão das obrigações, recibo e ajuda.

`node tests/e2e/payroll-access.mjs` (v0.14.2, numa instalação sem utilizadores, depois do teste do Pessoal) testa o acesso ao Pessoal por utilizador: liga os acessos, colaborador sem acesso não vê o menu nem a API (403), o administrador dá o acesso, desliga os acessos no fim; e o cartão de pagamentos com o prazo dos salários e a categoria profissional na ficha.

`node tests/e2e/payroll-fase-a.mjs` (v0.15, depois dos outros testes do Pessoal: apaga as taxas no início) testa o assistente dos parâmetros (abre sozinho, valores publicados, guardar, "Fazer mais tarde"), a admissão a meio do mês (metade da base), os descontos por tipo com o aviso de 1/3, o calendário no Painel (salários em atraso que saem ao pagar) e o simulador nos dois sentidos com Excel; os ecrãs novos sem transbordar a 390 px e, se o `axe-core` estiver instalado, sem erros de acessibilidade (claro e escuro). Os testes unitários da fase A estão em `tests/unit/PessoalFaseATest.php`.

`node tests/e2e/payroll-fase-b1.mjs` (v0.20, depois de `payroll-fase-a.mjs`; precisa do exercício 2025 sem processamento em dezembro) testa os passos 4 e 5 do assistente (acréscimos publicados, feriados sugeridos), o ecrã de feriados (preencher 2025, acrescentar um municipal, retirar com motivo e histórico), o registo de faltas, baixa e horas extra pelo ecrã, o processamento de dezembro com os valores calculados à mão (valor-hora 461,54; 2 dias de falta 8 123,10; 3 h no Natal 2 769,24; complemento 5 432,64), o recibo com o detalhe, o prazo guardado no lançamento e uma falta registada depois de lançar (fica em aberto). No fim anula, apaga e desativa o que criou. Os testes unitários estão em `tests/unit/PessoalFaseB1Test.php` (Páscoa, histórico dos feriados com consulta numa data passada, prazos com e sem feriados, semana de segunda a sábado e feriado trabalhado, faltas, doença, licenças, nocturno, acerto, avisos, recalcular só os registos em aberto, migração v20).

`node tests/e2e/payroll-fase-b2.mjs` (v0.22, depois de `payroll-fase-b1.mjs`; precisa do exercício 2025 sem processamento em dezembro) testa o ecrã Férias e 13.º mês (direito de 22 dias, marcar férias, saldo inicial, mapa, Excel), a troca de uma falta por férias no ecrã das faltas (saldo 18), o 13.º mês proposto em dezembro (2 faltas injustificadas contam 4 → 75% = 66 000,00), as férias da saída (18 vencidas + 22 proporcionais × 4 061,55 = 162 462,00) e a importação de um CSV (primeiro com um NIF errado, que não deixa gravar). No fim apaga e desativa o que criou. Os testes unitários estão em `tests/unit/PessoalFaseB2Test.php` (direito no ano de admissão e nos contratos curtos, saldo com transitado e máximo, saída, troca até 1/3, dinheiro, doença nas férias, escalões do 13.º mês, propostas no processamento, importação de CSV e de .xlsx com 50 trabalhadores em menos de 5 s, migração v21).

`node tests/e2e/payroll-fase-c.mjs` (v0.23, depois de `payroll-fase-b2.mjs`; precisa do exercício 2025 sem processamentos de janeiro a março) lança 3 processamentos, abre o mapa anual (180 000,00 de ilíquido, conferência a bater, salários à mão da demonstração à parte), descarrega o Excel e confere que tem resumo, por mês e uma folha por trabalhador, abre a declaração e a janela de email, e no fecho do mês confere salários e INPS/IRPS de fevereiro, marca as compras do e-Fatura à mão com nota e acrescenta um item da empresa. No fim desfaz tudo. Os testes unitários estão em `tests/unit/PessoalFaseCTest.php` (12 meses lançados com 2 trabalhadores, totais iguais aos processamentos, anulado com estorno, lançamento à mão à parte, lançamento do Pessoal mexido = diferença, declaração, itens automáticos de salários, INPS/IRPS, IVA, vendas, avenças e bancos, marcação à mão e itens da empresa).

`node tests/e2e/sociedades.mjs` (v0.16) testa os dados legais da empresa (forma, capital, matrícula, conservatória), o aviso da firma, as menções obrigatórias na fatura iguais às do `company.info`, o registo das contas anuais em Exercícios e o depósito no calendário, e as regras do Código das Sociedades pendentes nos Parâmetros fiscais; sem transbordar a 390 px. Os testes unitários estão em `tests/unit/SociedadesTest.php`.

`node tests/e2e/socios.mjs` (v0.19, depois de `sociedades.mjs`) confirma as regras do CSC, regista sócios (percentagens, aviso da quota mínima), compara o capital da contabilidade com os dados legais e usa-o, aplica o resultado de 2024 da demonstração (reserva legal, dividendos por sócio ou nenhum enquanto a reserva não estiver preenchida, dividendos no Calendário), verifica a marca de parte relacionada na ficha do terceiro e o ecrã a 390 px. Os testes unitários estão em `tests/unit/SociosTest.php`.

`node tests/e2e/prestacao-contas.mjs` (v0.21, depois de `socios.mjs`) verifica a coluna N-1 do Balanço, regista a gerência, escreve os textos, abre o pacote de contas e a ata, o link "Preparar" em Exercícios e o ecrã a 390 px. Os testes unitários estão em `tests/unit/PrestacaoContasTest.php`.

`node tests/e2e/rempe.mjs` (v0.17) cria uma empresa no REMPE pelo diálogo, verifica que a fatura propõe o código TEU com o motivo 20, o total sem IVA e a impressão com "Tributo Especial Unificado", os avisos nas compras e no Pessoal, a ausência da estimativa de IRPC, a mudança de regime (com a confirmação das exclusões) e o desfazer, e os ecrãs a 390 px. Os testes unitários estão em `tests/unit/RempeTest.php`. Na v0.18 o mesmo script abre o ecrã do TEU, grava os dados do REMPE, lança e paga o TEU do trimestre; `tests/unit/TeuTest.php` cobre o cálculo (descontos, notas de crédito, POS, reduções do início, micro isenta com o ano anterior), a correção com estorno, os prazos (sábados, 4.º trimestre em janeiro), o Calendário e o Painel.

`node tests/e2e/recurring.mjs` testa as avenças e os lembretes: criar uma avença com fim, aviso no Painel, gerar os rascunhos de dois meses com data escolhida, emitir os rascunhos, lembrete a partir das dívidas de clientes (mudar o tom, carta em PDF, registar a carta), lembrete na ficha do cliente e ecrã de telemóvel.

`node tests/e2e/quality.mjs` (v0.11.2) testa o diálogo pelo teclado (o Tab não sai do diálogo, Escape fecha e o foco volta ao botão que o abriu), a mensagem em português quando o servidor não responde e a ajuda nos ecrãs de faturação.

`node tests/e2e/fiscal-rules.mjs` (v0.14) testa as regras fiscais por data: INPS com nova taxa a partir de 01/01/2026 (histórico de/até, API pela data, apagar devolve o período à regra anterior) e "Nova taxa…" nos códigos de IVA (o código antigo acaba na véspera; fatura depois da data com o código antigo recusada, com o novo aceite). Corre depois do `quality.mjs` no CI.

Requer Node.js e o pacote `playwright` com Chromium disponível.
`node tests/e2e/fatura-eletronica.mjs` (v0.24.0) faz o DL 79/2020 de ponta a ponta com um Middleware de teste que o próprio teste arranca (`tests/support/fake-middleware.php`, porta `MW_PORT`, 8799): envio ao emitir ligado por omissão, dados a comunicar à DNRE e confirmação, fatura emitida no ecrã e autorizada logo, XML enviado e assinado guardados e servidos por "Descarregar XML", nota de crédito à espera da manifestação do cliente (aviso no apuramento do IVA) e aceitação, XML recebido guardado igual ao original, documentação técnica, dados alterados fora do programa (linha de um lançamento mudada pelo PHP, `PHP_AS` diz como, ex. `sudo -u www-data php`) com a escrita seguinte recusada, faixa de bloqueio e botões escondidos, relatório técnico, desbloqueio com o relato e histórico, e ecrãs a 390 px. Os mesmos pontos no código: `php tests/run.php FaturaEletronica` (10 testes).

`node tests/e2e/empresas-juntas.mjs` (v0.27.1, depois do anterior, ou cria ele as duas empresas) usa as mesmas duas empresas AO MESMO TEMPO, trocando de empresa no seletor do topo sem recarregar a página (o anterior recarrega em cada ecrã e por isso não via dados de uma empresa guardados no browser): menus, IVA/TEU por omissão, contas de caixa e banco, contas das compras, seleção de documentos, ecrãs do TEU e do IVA, pesquisa, dois separadores a gravar ao mesmo tempo, SAF-T, parâmetros fiscais, INPS da entidade e DPR. Com `SERVER_BASE` (a mesma pasta de dados servida com `IDEIA_MODE=servidor` e `IDEIA_SETUP_CODE=…`, passado em `SETUP_CODE`) junta dois utilizadores ao mesmo tempo, o contabilista em A e um colaborador sem Pessoal em B. Termina com o assistente de arranque de uma empresa REMPE nova (C-17). Com `SERVER_ONLY=1` corre só a parte do servidor (é assim no CI, depois de `server.mjs`, com `ADMIN_USER`/`ADMIN_PW`). `node tests/e2e/fatura-eletronica-rempe.mjs` liga as duas empresas ao mesmo Middleware de teste: FT, NC e ND no REMPE com o motivo 20, FT com IVA na outra, contingência e reenvio (C-18 a C-21). Plano em [29-empresas-juntas.md](29-empresas-juntas.md); no código: `php tests/run.php EmpresasJuntas` (10 testes).

`node tests/e2e/cenarios-dois-regimes.mjs` (v0.23.1, numa instalação onde ainda não existem as duas empresas) é o contabilista com duas empresas na mesma instalação: cria pelo diálogo a "Loja Morabeza, Unipessoal Lda" (REMPE, micro) e a "Atlântico Comércio e Serviços, Lda" (contabilidade organizada) e faz pelo ecrã os passos do [plano de cenários](27-cenarios-contabilista.md): fatura sem IVA com o motivo 20 e impressão, talão acima de 20 000 sem NIF recusado, IVA recusado no REMPE, avisos nas compras, TEU dos três trimestres (isenta, 28 000,00, 18 000,00 com o POS), lançar e pagar o TEU, Painel e Calendário, salários sem INPS da entidade, fatura com IVA e impressão com a matrícula em B, apuramento do IVA de janeiro (51 900 / 33 000 / 18 900) e lançamento, salários de B, feriados, férias, sócios, prestação de contas, saída do REMPE pelo diálogo (fatura com o motivo 20 recusada depois), desfazer, entrada de B no REMPE recusada, mapa anual e fecho do mês, e mais 20 ecrãs com os dados dos restantes cenários. Os documentos de fundo entram pela API. Capturas em `tests/e2e/output/cenarios/` (`OUT` muda a pasta). Os mesmos cenários estão no código em `tests/unit/CenariosDoisRegimesTest.php` (`php tests/run.php Cenarios`, 55 testes, um por cenário, com os valores ao cêntimo; os "(cópia)" correm numa cópia da empresa).

## Desempenho

`php tools/bench.php [n] [pasta]` cria uma empresa com *n* lançamentos (por omissão 50 000) e mede as operações principais. Referência (50 000 lançamentos, 125 000 linhas, ficheiro de 30 MB, portátil comum):

| Operação | Tempo |
|---|---|
| Criar e validar 50 000 lançamentos | 7,8 s (0,16 ms cada) |
| Lista de lançamentos, balancete, balanço, DR, IVA | 26–160 ms |
| Extrato de conta (ano) | 125–190 ms |
| Painel / carteira de empresas | 0,5 s |
| Verificar cadeia de integridade | 0,3 s (resultado guardado em `meta.chain_check`) |
| Exportar SAF-T | 1,2 s |

As listas grandes são paginadas no servidor: lançamentos (100 por página), razão (500 linhas, saldo acumulado contínuo entre páginas) e diário (200 lançamentos). As exportações Excel/CSV trazem sempre o conjunto completo.

## Acessibilidade e ecrãs pequenos

Auditoria com axe-core (WCAG 2 A/AA) em 13 páginas: 0 violações. Em 390 px de largura nenhuma página tem deslocamento horizontal; tabelas largas deslizam dentro do seu contentor. Há foco visível (`:focus-visible`), rótulos em todos os campos e ligações sublinhadas em texto.

## Apache real e modo servidor (v0.12)

O workflow `.github/workflows/servidor.yml` corre em cada pull request e push: testes unitários, depois instala Apache + PHP (módulo),
monta dois sites (modo local numa subpasta, modo servidor com HTTPS e certificado de teste) e corre `smoke`, `recurring` e `quality`
no modo local e `tests/e2e/server.mjs` no modo servidor: 22 caminhos internos fechados, cabeçalhos de segurança, HTTP recusado,
API fechada sem sessão, `ping` reduzido, primeiro contabilista com código de instalação, conflito de edição com dois separadores e
sair/entrar. Para correr à mão:

```bash
BASE=https://<ip>:8443 HTTP_BASE=http://<ip>:8081 CODE=$(cat <dados>/codigo-instalacao.txt) NODE_TLS_REJECT_UNAUTHORIZED=0 node tests/e2e/server.mjs
```

`node tests/e2e/arranque.mjs` (v0.26) cria uma empresa pelo diálogo e faz o assistente de arranque inteiro: dados de uma Lda com capital, trabalhadores, parâmetros com os valores publicados, saldos de abertura (diferença mostrada, desequilíbrio recusado, depois rascunho com 3 linhas), primeiro artigo, voltar a um passo, 390 px, concluir (o Painel deixa de mostrar o botão) e "Fazer mais tarde" noutra empresa (o Painel mostra o botão para voltar).

`node tests/e2e/vendus.mjs` (v0.30, arranca o seu próprio programa e uma API do Vendus fingida) testa a importação do Vendus: chave errada, pausa pelo limite de pedidos, documento que não bate, comparação, chave não guardada no browser, guardar e esquecer a chave neste computador e nenhum pedido de escrita.

`node tests/e2e/pesquisa.mjs` (v0.26, empresa de demonstração) testa a pesquisa global: sem empresa não há botão nem atalho; Ctrl+K, grupos, "atlantico" encontra "Atlântico", realce, setas e Enter abrem o documento, ecrã do menu, conta pelo código, valor, nada encontrado, Esc devolve o foco, axe no diálogo e telemóvel (só o ícone, barra sem transbordar).

`node tests/e2e/ajuda.mjs` (v0.28, empresa de demonstração; servidor com `IDEIA_BUGCATCHER=1` para testar o envio) testa a área de Ajuda: entrada no menu sem e com empresa, índice, pesquisa sem acentos com realce e Enter, tema com "Ir para o ecrã", ajuda própria da DPR e "Ver toda a ajuda" no painel "?", F1, grupo "Ajuda" no Ctrl+K, menu do avatar, glossário com filtro, guia em PDF (HTTP 200), versão, "Comunicar um problema", imprimir tudo, tema desconhecido, axe e telemóvel a 390 px. No código: `php tests/run.php BugCatcher` (envio do problema com o texto ocultado).

## Atualizações e migrações (v0.13)

- `node tests/e2e/update.mjs`: ciclo completo de atualização no pacote portátil (versão atual → +1 assinada com chave de teste), com dados iguais, cópia conferida, bloqueio de escritas e voltar atrás. Linux em cada PR, Windows no pacote portátil.
- `tests/migracao.sh 10`: empresas criadas por cada uma das últimas 10 versões, abertas com a atual (precisa do histórico completo do git).
- Ver [22-atualizacoes-e-notificacoes](22-atualizacoes-e-notificacoes.md).

## Antes de cada push

1. `php -l` nos ficheiros alterados (ou `find src -name '*.php' -exec php -l {} \;`).
2. `php tests/run.php`.
3. `node tests/e2e/smoke.mjs` se mexeu na interface ou na API.

## Guias em PDF

O guia do utilizador (com uma captura de cada ecrã) e o guia técnico (a partir desta pasta `docs/`) geram-se em cada versão:

```bash
php tools/seed-demo.php /tmp/guia --aceitar-termos --pessoal
IDEIA_DATA_DIR=/tmp/guia php -S 127.0.0.1:8766 &
BASE=http://127.0.0.1:8766 OUT=/tmp/guia-capturas node tools/guias/capturas.mjs
OUT=/tmp/guia-capturas node tools/guias/capturas-vendus.mjs   # importação do Vendus, com dados fictícios
CAPTURAS=/tmp/guia-capturas OUT=/tmp/guias node tools/guias/gerar.mjs
```

Precisa do Playwright e do pacote `marked` (só para gerar os guias). Os textos do guia do utilizador vêm da ajuda "?" de cada ecrã (`assets/js/help.js`), por isso mudar a ajuda atualiza também o guia. `LOGO=/caminho/logotipo.svg` troca o logotipo (por omissão o oficial, `assets/img/logotipo.svg`).

