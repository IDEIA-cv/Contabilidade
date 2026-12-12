# 13. Avaliação de qualidade

## Projeto e módulos até 9,5 (v0.25.0, 12/12/2026)

Pedido do responsável do projeto: avaliar o projeto por categorias e depois cada módulo, atribuir uma nota (0 a 10) e corrigir em iterações até todas as categorias e todos os módulos terem pelo menos 9,5.

**Como foi avaliado.** Base: `develop` com a v0.24.1. Em cada iteração:

- **Testes unitários** (`php tests/run.php`) com cobertura por ficheiro (`tests/quality/coverage.php`, pcov) e em PHP 8.0 e 8.4 na CI.
- **Análise estática:** PHPStan nível 6 com a sintaxe de PHP 8.0 e ESLint 9 no JavaScript.
- **Fuzz da API** (`tests/quality/api-fuzz.php`): as 279 ações × 6 tipos de dados maus × GET e POST (3 348 pedidos).
- **Percurso de ecrãs** (`tests/quality/crawl.mjs`): 66 ecrãs (menu, formulários, fichas e detalhe) com axe-core (WCAG 2 A/AA, tema claro e escuro), transbordo a 390 px, erros na consola, respostas 5xx e ecrãs sem ajuda; o mesmo com uma empresa de nomes maliciosos (XSS).
- **Casos-limite por módulo** (`tests/quality/edge-probe.php`): 81 casos em 13 módulos que têm de ser recusados com mensagem clara.
- **Integridade da base de dados:** `PRAGMA integrity_check`, chaves estrangeiras, colunas de ligação sem índice; migração de 30 versões antigas (`tests/migracao.sh`) com o esquema final igual ao de um ficheiro novo.
- **Desempenho:** `tools/bench.php` com 50 000 lançamentos.
- **Testes no browser:** os 15 percursos e2e (fumo, avenças, qualidade, regras fiscais, Pessoal A/B1/B2/C, sociedades, sócios, prestação de contas, REMPE, cenários dos dois regimes, fatura eletrónica, acesso ao Pessoal).

**Escala** (a mesma da v0.11.2): regras certas, nenhum erro interno, testes, facilidade de uso e acessibilidade. As validações que dependem de terceiros não baixam a nota e ficam na coluna "Validação externa". Ficam de fora os pontos que o responsável deixou para depois (N7, N8, H11, E1, textos do art. 65.º).

### Categorias

| Categoria | Antes | Depois | O que mudou |
|---|---|---|---|
| Arquitetura | 8,5 | 9,5 | Lógica da empresa saiu da API para `Company`; páginas para imprimir com `PrintPage` (um só script); `Input::flag` substitui 14 leituras diferentes de interruptores; documento emitido passa por `Sales::takeIssued()` em vez de uma variável pública; cada ecrã desenha numa caixa própria. Fica: a API é um único `switch` grande (por decisão de manter o projeto sem dependências) |
| Segurança | 9,0 | 9,6 | Páginas para imprimir sem `onclick` nem script livre (a CSP passa a ter só o hash do script); listas e anos absurdos recusados (`Pedido com dados inválidos`, `Ano inválido`); caminho do ficheiro só visível em modo local; percurso XSS sem nada interpretado |
| Integridade da base de dados | 8,5 | 9,7 | Esquema v24: a base de dados recusa alterar ou apagar lançamentos validados e documentos emitidos; 12 índices em chaves estrangeiras; proteções recriadas ao abrir; migração confere tabelas, colunas, índices e gatilhos com um ficheiro novo |
| Testes | 9,0 | 9,6 | 295 → 302 testes; cobertura 86,1% → 89,6% (API 55,8% → 90,4%); CI com PHP 8.0 e 8.4, cobertura mínima 88%, percurso de ecrãs, XSS e fuzz |
| Robustez (sem erros internos) | 8,5 | 9,7 | Fuzz: 1 erro 500 e 29 avisos do PHP → 0; 81 casos-limite sem resultado errado; ecrã lento já não tapa o seguinte; erro fatal por falta de memória registado também em PHP 8.0 |
| Consistência do frontend | 9,0 | 9,5 | 108 estilos inline passaram a classes (192 → 84, os restantes são valores calculados); rótulos de IVA e percentagens pela mesma função; ajuda "?" em todos os ecrãs |
| Acessibilidade | 9,0 | 9,7 | 66 ecrãs com axe sem violações (claro e escuro); tabelas com scroll acessíveis pelo teclado; cabeçalhos de ações com texto para leitores de ecrã; 0 transbordos a 390 px (também com nomes enormes) |
| Código morto | 9,0 | 9,7 | Removidas 2 ações da API sem uso, funções e variáveis sem uso no PHP e no JavaScript (PHPStan e ESLint sem avisos) |
| Análise estática | 8,5 | 9,8 | PHPStan nível 6: ~30 → 0 erros; ESLint: 5 → 0 erros |
| Desempenho | 9,5 | 9,5 | Com 50 000 lançamentos tudo abaixo de 420 ms exceto o SAF-T (1,3 a 1,6 s para um XML de 69 MB, limitado pela escrita do XML) |
| Documentação | 8,5 | 9,6 | Arquitetura com todas as classes, modelo de dados com a v24, API, estatísticas, testes com as ferramentas de qualidade, documentação técnica v0.25.0; guia técnico e guia do utilizador em PDF |
| Portabilidade | 9,5 | 9,7 | O código usava `never` (PHP 8.1) apesar de declarar PHP 8.0: corrigido e testado na CI com PHP 8.0 |

### Módulos

| Módulo | Antes | Depois | Encontrado e corrigido | Validação externa |
|---|---|---|---|---|
| Lançamentos e diário | 9,3 | 9,7 | Validados protegidos na base de dados; diário transbordava a 390 px com nomes longos | Contabilista OPACC |
| Plano de contas | 9,5 | 9,6 | — | |
| Clientes e fornecedores | 8,8 | 9,6 | Terceiro sem tipo dava erro interno; ficha sem ajuda | |
| Vendas | 9,3 | 9,6 | Emitidos protegidos na base de dados; impressão sem script livre | Homologação e-Fatura |
| Avenças e lembretes | 9,5 | 9,6 | Carta de cobrança sem script livre | |
| Compras | 9,5 | 9,6 | Rótulos de IVA uniformes | Ficheiros reais de fornecedores |
| Fatura eletrónica | 8,9 | 9,6 | Motivo de contingência "Outro motivo" (0) ia como 4; 2 ações sem uso removidas | Homologação DNRE |
| Reconciliação bancária | 9,2 | 9,6 | Transbordo a 390 px com nomes longos | Extratos reais dos bancos |
| Imobilizado | 9,5 | 9,6 | — | |
| Pessoal | 9,2 | 9,7 | Recibos, mapa anual e declaração sem script livre; interruptores lidos da mesma forma; estatísticas novas | Contabilista OPACC |
| Relatórios | 9,3 | 9,6 | Pacote de contas sem script livre; diário a 390 px | |
| IVA | 9,5 | 9,6 | — | |
| TEU / REMPE | 9,5 | 9,6 | — | |
| Sócios e prestação de contas | 9,0 | 9,6 | Sem ajuda; mensagem de quota negativa pouco clara | |
| Importação e exportação | 9,4 | 9,6 | — | XSD do SAF-T da DNRE; ficheiros Primavera/PHC |
| Exercícios e fecho do mês | 9,5 | 9,6 | — | |
| Empresa e cópias | 9,0 | 9,6 | Tabela com cabeçalho vazio (acessibilidade); lógica na API; caminho exposto em servidor | |
| Utilizadores e segurança | 9,5 | 9,6 | — | |
| Painel e estatísticas | 9,0 | 9,7 | Região com scroll sem acesso pelo teclado; transbordo em Vendas a 390 px; faltavam as estatísticas do Pessoal | |
| Notificações e atualizações | 8,9 | 9,5 | Sem ajuda; ações da API sem teste dentro do processo | Assinatura do pacote |
| Envio de erros | 9,2 | 9,6 | Erro fatal por falta de memória perdia-se em PHP 8.0 | |
| Portátil | 9,4 | 9,6 | Lançador com `never` (PHP 8.1) | Assinatura dos executáveis |
| Calendário e feriados | 9,1 | 9,6 | Sem ajuda; dia da semana inválido com mensagem errada | |
| Interface e navegação | 9,0 | 9,6 | Ecrã antigo podia tapar o novo ao mudar depressa; estilos inline | |

### Estatísticas do Pessoal

A área de Estatísticas não tinha nada do Pessoal (só a conta 63 dentro de "Estrutura de gastos"). Foi acrescentado o separador **Pessoal** (ver [Estatísticas](08-estatisticas.md#pessoal-statspayroll-ideiapayrollstats-v025)). A demonstração pode ser criada com `php tools/seed-demo.php <pasta> --pessoal` para ter 8 trabalhadores e 10 meses processados.

### Limites conhecidos

- `Updates.php` tem 47% das linhas cobertas pelos testes unitários: o resto (descarregar e trocar a versão) é testado no browser por `tests/e2e/update.mjs`.
- A API continua num único ficheiro com um `switch` por ação.
- `tests/e2e/payroll.mjs` precisa de uma empresa de demonstração acabada de criar (corre antes dos outros testes do Pessoal).

## Modo servidor (v0.12.0, 11/12/2026)

Implementação do plano "Versão para servidor online" e revisão à procura de falhas. Verificado com Apache 2.4 + PHP 8.3 real
(subpasta em modo local; raiz em modo servidor com HTTPS) e nginx 1.24 + PHP-FPM 8.3.

| Área | Nota | Verificação |
|---|---|---|
| Pastas e ficheiros expostos | 9,5 | 22 caminhos internos fechados (Apache e nginx), sem listagens; aviso no diagnóstico quando o `.htaccess` não é lido (testado com `AllowOverride None`) |
| HTTPS e cabeçalhos | 9,5 | HTTP recusado sem ciclo de redirecionamento; CSP, `nosniff`, `X-Frame-Options`, `Referrer-Policy`, HSTS; sem `X-Powered-By` |
| Acessos | 9,5 | Primeiro contabilista com código; acessos não se desligam no servidor; rede local exige utilizadores; sessões separadas por instalação; bloqueio em `acesso.json` |
| Erros e informação exposta | 9,5 | Erro interno só com referência; `ping` sem versões nem pastas; envio de erros desligado e fechado a anónimos |
| Edição em simultâneo | 9,5 | Conflito avisado em vendas, compras, lançamentos e avenças (teste com dois separadores); sem mudança de esquema |
| Cópias | 9,5 | `tools/backup.php` (cifradas, retenção, recusa root), aviso de cópia fora do servidor |
| Modo local (sem regressões) | 9,5 | 136 testes unitários, 4 e2e no `php -S` e no Apache, 72 ecrãs com axe sem erros, 197 ações sem erro 500 (local e servidor com sessão) |

Falhas encontradas na revisão e corrigidas antes do PR: código de instalação não era criado quando o primeiro pedido vinha sem código;
regra nginx com `try_files` servia o código do `index.php`; sessões partilhadas entre duas instalações no mesmo servidor; envio de
erros aberto a visitantes anónimos; atualizar substituía o `.htaccess` com as variáveis (passou a `config.php` mínimo); `backup_dir`
antigo dentro do site; cron como root deixaria ficheiros do SQLite sem permissão para o site; sonda de ficheiros expostos enchia a
consola no modo local (passou a só servidor).

## Revisão por módulo até 9,5 (v0.11.2, 11/12/2026)

Pedido do responsável do projeto: avaliar todos os módulos, corrigir cada falha ou melhoria encontrada e repetir até cada módulo ter pelo menos 9,5.

**Como foi avaliado.** Cada iteração repete as mesmas verificações:

- **Testes existentes:** 122 unitários e os três testes no browser (fumo, Pessoal, avenças).
- **Ecrãs:** um percurso automático por 71 ecrãs (todos os menus, fichas, documentos e separadores). Em cada um: auditoria axe (WCAG 2.1 A/AA e boas práticas) nos temas claro e escuro, largura de 390 px, erros na consola e respostas 5xx.
- **API:** as 197 ações recebem 6 pedidos com dados vazios, inexistentes, com tipos errados e com listas no lugar de valores. Uma resposta 500 ou um aviso do PHP conta como falha.
- **Regras:** uma sonda com 131 casos-limite por módulo (quantidades, valores, datas, duplicados, períodos bloqueados, exercícios fechados).
- **Injeção de código:** uma empresa com HTML e JavaScript em todos os campos de texto, vista em 71 ecrãs e em 8 impressões (fatura, recibos, extratos, lembrete, recibos de vencimento).
- **Desempenho:** a mesma medição de sempre com 50 000 lançamentos.
- **Pacote portátil:** arranque numa pasta com espaços e confirmação de que só servem `index.php`, `api.php` e `assets/`.

**Escala.** A nota junta quatro critérios: regras certas, robustez (nunca um erro interno), testes, e facilidade de uso e acessibilidade. Mudou uma coisa em relação às revisões anteriores. A validação por entidades externas (DNRE, OPACC, ficheiros reais de bancos e de outros programas) já não baixa a nota, porque não depende do projeto. Fica numa coluna à parte, para não se perder.

| Módulo | Iteração 1 | Iteração 2 | Iteração 3 | Encontrado e corrigido | Validação externa pendente |
|---|---|---|---|---|---|
| Lançamentos e integridade | 9 | **9,5** | **9,5** | Um valor com mais de 15 algarismos dava erro interno. Agora é recusado com mensagem. As duas barras de paginação tinham o mesmo nome para os leitores de ecrã | — |
| Plano de contas | 9 | **9,5** | **9,5** | Coluna de ações sem nome para os leitores de ecrã | Mapeamentos com contabilista (OPACC) |
| Clientes e fornecedores | 8 | **9,5** | **9,5** | Email inválido aceite. Ao alterar um terceiro podia ficar com o NIF de outro, o que duplicava o terceiro. Alterar um terceiro inexistente dava erro interno. NIF cabo-verdiano com letras passa a ser recusado | Dígito de controlo do NIF (sem regra oficial publicada) |
| Vendas | 8,5 | **9,5** | **9,5** | Uma quantidade gigante dava erro interno: é recusada, tal como uma linha de valor impossível. Faltava a ajuda (?) nos documentos de venda e nos artigos. A coluna de seleção não tinha nome | — |
| Avenças e lembretes | 9 | **9,5** | **9,5** | Um pedido feito à mão com a data numa lista, em vez de texto, dava erro interno no lembrete. Coluna de ações sem nome | — |
| Compras | 8,5 | **9,5** | **9,5** | Faltava a ajuda nas faturas de fornecedores, nas dívidas a fornecedores e no mapa de pagamentos. Colunas sem nome | — |
| Fatura eletrónica | 9 | **9,5** | **9,5** | Faltava a ajuda no ecrã da e-Fatura. Coluna sem nome | Homologação com a DNRE (credenciais de teste e Middleware) |
| Reconciliação bancária | 9 | **9,5** | **9,5** | Colunas de seleção sem nome. Um pedido feito à mão com a data inicial numa lista dava erro interno | Extratos reais de mais bancos |
| Imobilizado | 9 | **9,5** | **9,5** | Uma taxa negativa era trocada em silêncio pela taxa da categoria. Agora é recusada (em branco continua a usar a da categoria) | Taxas confirmadas por contabilista |
| Pessoal | 8,5 | **9,5** | **9,5** | Era possível criar o processamento num ano sem exercício ou num exercício fechado. Só falhava depois, ao lançar. O CSV das transferências não protegia nomes começados por `=`, que o Excel lê como fórmula. Seis colunas sem nome | Tabela de IRPS confirmada por contabilista |
| Relatórios | 9 | **9,5** | **9,5** | Meses invertidos (de setembro a março) eram aceites e davam um relatório vazio. Barras de paginação com o mesmo nome | Balanço e DR com contabilista (OPACC) |
| Apuramento do IVA | 9 | **9,5** | **9,5** | Coluna sem nome. O cálculo do IVA no painel ficou mais leve (ver Painel) | — |
| Importação e exportação | 9 | **9,5** | **9,5** | O CSV do ZIP de documentos não protegia textos começados por `=`, `+`, `-` ou `@` (fórmulas no Excel). Agora levam um apóstrofo; os números ficam iguais | SAF-T reais do Primavera, PHC e Sage |
| Exercícios e fecho | 8 | **9,5** | **9,5** | Aceitava o exercício 1800 e anos não seguidos (2027 sem 2026), o que deixava os saldos de abertura sem origem. A importação de SAF-T continua a poder trazer um ano isolado. Aceitava a data de bloqueio 31/02. Um pedido com tipos errados no inventário dava erro interno | — |
| Empresa, cópias e restauro | 9,5 | **9,5** | **9,5** | Sem falhas (ficheiro que não é empresa, nome com `../`, restauro) | — |
| Utilizadores e segurança | 8,5 | 9 | **9,5** | **No XAMPP, `tools/bench.php`, `tools/seed-demo.php` e `tests/run.php` podiam ser chamados pelo browser.** Com o Apache aberto à rede, qualquer pessoa na rede podia criar uma empresa de 30 MB ou correr os testes. Agora há `.htaccess` nas pastas internas e os scripts recusam correr fora da linha de comandos. Os pedidos com tipos errados davam erro interno com o caminho dos ficheiros; agora dão "Pedido com dados inválidos". *Iteração 2:* listas no endereço (`x[]=`) ainda geravam avisos do PHP; agora são recusadas. Sem injeção de código em nenhum ecrã nem impressão | — |
| Interface geral | 8,5 | 9 | **9,5** | 29 colunas de ações ou de seleção sem nome (axe). Nos diálogos o Tab saía para a página de trás; agora fica no diálogo e, ao fechar, o foco volta ao botão que o abriu. Com a janela "Abrir IDEIA" fechada, o erro era "Failed to fetch"; agora diz em português o que fazer. *Iteração 2:* uma ligação em texto pequeno sem sublinhado (só a cor a distinguia). Resultado: 0 violações em 71 ecrãs, nos dois temas, e nenhum deslocamento horizontal a 390 px | — |
| Painel e estatísticas | 8,5 | **9,5** | **9,5** | Painel com 50 000 lançamentos: de 629 ms para 383 ms (o IVA do painel já não calcula os mapas por código e por terceiro). A Previsão deslocava a página na horizontal no telemóvel (108 px). Um mês 0 no pedido dava erro interno. Faltava a ajuda no Painel e nas Estatísticas | — |
| Envio de erros | 9,5 | **9,5** | **9,5** | Sem falhas. Os pedidos com dados de tipo errado ficam registados como aviso, para não esconder um erro do próprio programa | — |
| Pacote portátil | 9,5 | **9,5** | **9,5** | Sem falhas: arranca numa pasta com espaços e o router fecha `data/`, `src/`, `tests/`, `tools/` e `config.php` | Assinatura dos binários (aviso na primeira abertura) |

**Resultado: todos os módulos com 9,5** (iteração 1: média 8,9 e mínimo 8; iteração 3: mínimo 9,5). Em números:

| Verificação | Iteração 1 | Iteração 3 |
|---|---|---|
| Ações da API com erro interno | 9 de 197 | 0 |
| Casos-limite com resultado errado | 11 de 131 | 0 |
| Violações axe (claro + escuro) | 37 ecrãs com 1 regra cada | 0 em 71 ecrãs |
| Ecrãs com deslocamento a 390 px | 1 | 0 |
| Ecrãs com ajuda (?) | 18 | 26 |
| Testes unitários | 122 | 130 |
| Testes no browser | 3 | 4 (novo `quality.mjs`) |

**O que não chega aos 10.** Faltam as validações externas da última coluna. Também ficam por fazer os pontos que o responsável decidiu adiar a 29/11/2026: N7, N8, H11, E1 e a descrição dos motivos do art.º 65.º ([BUG_REPORT_2026-11-29_avisos](BUG_REPORT_2026-11-29_avisos.md)).

## Pendentes da revisão v0.7 corrigidos (v0.9.1, 29/11/2026)

Dos pontos da coluna "O que falta para subir", dois dependiam só do projeto e foram feitos. Os restantes precisam de entidades externas (DNRE, OPACC, ficheiros reais de bancos e de outros programas) e continuam em aberto.

| Módulo | Antes | Agora | O que foi feito |
|---|---|---|---|
| Interface geral | 8,5 | **9** | **Ajuda contextual (?)** ao lado do título de 16 ecrãs contabilísticos: lançamentos, editor de lançamento, plano de contas, clientes e fornecedores, reconciliação bancária, imobilizado, os cinco relatórios, apuramento do IVA, exercícios e fecho, importação e exportação, empresa e cópias. O painel explica para que serve o ecrã, os passos habituais e os termos técnicos (débito, estorno, CMVMC, IVA dedutível…) em linguagem corrente. Lembra-se de ficar aberto por ecrã, fecha com ✕ e é acessível pelo teclado e por leitores de ecrã (`aria-expanded`). Textos conferidos com o código (contas 2436/2437 do IVA, 688/788 do abate, estorno com a mesma data). |
| Utilizadores e segurança | 8,5 | **9** | **Cópia encriptada** em Empresa e cópias: AES-256-GCM com chave PBKDF2-SHA256 (200 000 iterações) da palavra-passe escolhida (mínimo 8 caracteres). A palavra-passe vai no corpo do pedido, nunca no endereço. A cópia em claro é temporária e apagada logo a seguir. "Abrir cópia" reconhece o ficheiro encriptado e pede a palavra-passe; palavra-passe errada ou ficheiro alterado são recusados (a cifra é autenticada). Também disponível ao perfil só leitura. O botão "Guardar cópia na pasta de cópias", que o perfil só leitura via mas o servidor recusava, passou a estar escondido para esse perfil. |
| Apuramento do IVA | 8,5 | **8,5** | As duas tabelas do apuramento passam a ser acessíveis pelo teclado (axe: `scrollable-region-focusable`). |

**Porque não se encripta o ficheiro de trabalho.** O ficheiro `.ideia` em uso continua em claro: encriptá-lo exigiria o SQLCipher, que não existe no PHP portátil, ou desencriptá-lo a cada abertura, com risco de perder dados se o computador se desligar a meio. A proteção do ficheiro de trabalho é a do próprio computador (sessão do Windows/macOS, BitLocker/FileVault). O risco real, a cópia que sai do escritório, fica coberto pela cópia encriptada.

**Testes.** 93 unitários (novo `CryptoTest.php`: cifra e decifra, palavra-passe errada, ficheiro e cabeçalho alterados, restauro só com a palavra-passe certa, a cópia encriptada não conta como cópia automática do dia). O teste no browser abre a ajuda em 7 ecrãs e descarrega uma cópia encriptada e volta a abri-la como empresa nova. Auditoria axe (WCAG A/AA) com o painel de ajuda aberto em 11 ecrãs e no diálogo da cópia, nos temas claro e escuro: 0 violações. Sem deslocamento horizontal a 390 px.

## Revisão por módulo (v0.7, 27/11/2026)

Pedido do responsável do projeto: um relatório de qualidade por secção/módulo, com correções e testes até cada módulo ter pelo menos 8 (escala 0–10).

**Como foi avaliado.** Leitura do código e dos testes de cada módulo e uma sonda com 65 casos-limite (datas, valores, duplicados, ordem, perfis). Também um teste de injeção de HTML/JavaScript: nomes, moradas, descrições e notas com código malicioso, em 40 ecrãs e na impressão. Por fim, o teste no browser e a auditoria de acessibilidade (axe, WCAG A/AA) em 35 páginas, mais a verificação a 390 px. A nota junta funcionalidade, correção, testes e facilidade de uso.

| Módulo | Inicial | Final | Encontrado e corrigido | O que falta para subir |
|---|---|---|---|---|
| Lançamentos e integridade | 9 | **9** | Nada a corrigir: exercício fechado, período bloqueado, datas inválidas, estorno duplo, valores negativos e diário inexistente são recusados | — |
| Plano de contas | 7 | **8,5** | Um código com letras (ex.: `62A`) era limpo para `62`. Uma conta nova com código já existente mudava em silêncio o nome dessa conta. Agora é recusado, com mensagem. Novo teste | — |
| Clientes e fornecedores | 8 | **8** | NIF com 9 dígitos e duplicados já validados | Validar o dígito de controlo do NIF quando a DNRE publicar a regra |
| Vendas | 8 | **8,5** | Um recibo e uma nota de crédito ou de débito podiam ter data anterior à da fatura. Agora é recusado. Novo teste | — |
| Compras | 7,5 | **8,5** | Um pagamento e uma nota de crédito de fornecedor podiam ter data anterior à da fatura. Agora é recusado. Novo teste | — |
| Fatura eletrónica | 8 | **8** | Sem falhas na sonda | Homologação com a DNRE (credenciais de teste e Middleware) |
| Reconciliação bancária | 8 | **8** | Sem falhas na sonda | Extratos reais de mais bancos cabo-verdianos |
| Imobilizado | 7,5 | **8,5** | Duas tabelas sem acesso pelo teclado (acessibilidade). Testes das proteções: apagar, alterar valores, lançar duas vezes, ordem dos exercícios, abate repetido. 1 000 bens: lista em 10 ms, lançamento em 50 ms | Taxas confirmadas por contabilista certificado |
| Relatórios | 8 | **8** | Sem falhas na sonda | Validação do balanço e da DR por contabilista certificado (OPACC) |
| Apuramento do IVA | 6,5 | **8,5** | **O mesmo período podia ser apurado duas vezes**, o que duplicava o lançamento. Agora é recusado e o ecrã mostra "já apurado", com ligação ao lançamento. Para refazer, estorna-se o lançamento. Meses invertidos também são recusados. Novo teste | — |
| Importação e exportação | 8,5 | **8,5** | Sem falhas na sonda | SAF-T reais do Primavera, PHC e Sage |
| Exercícios e fecho | 8,5 | **8,5** | Fecho com rascunhos, fecho repetido e abertura repetida já recusados | — |
| Empresa, cópias e restauro | 8,5 | **8,5** | Sem falhas na sonda | — |
| Utilizadores e segurança | 7 | **8,5** (9 na v0.9.1) | O servidor já recusava, mas o colaborador e o só leitura viam botões que davam erro. Agora o ecrã esconde as ações que o perfil não pode fazer e mostra o aviso "Só leitura". A injeção de código não passou em nenhum dos 40 ecrãs. Um pedido JSON vazio (ex.: sair) dava erro e foi corrigido. Novo teste das regras dos utilizadores | Encriptação opcional do ficheiro `.ideia` |
| Interface geral | 7,5 | **8,5** (9 na v0.9.1) | Ao abrir uma empresa por ligação direta, dois carregamentos seguidos podiam dar erro num relatório. Agora esperam pelo mesmo carregamento. 0 violações de acessibilidade em 35 páginas e nenhuma página com deslocamento horizontal a 390 px | Ajuda contextual (?) nos ecrãs contabilísticos |
| Painel e estatísticas | 8 | **8** | Sem falhas na sonda | — |

**Resultado: todos os módulos com 8 ou mais (média 8,4).** Testes: 66 unitários (antes 61, com o novo `RulesTest.php`) e o teste no browser (agora também verifica o que cada perfil vê). Ficam abaixo de 9 os módulos que dependem de validação externa (DNRE, OPACC, ficheiros reais), indicados na última coluna.

---

## Avaliação anterior (v0.3, 27/11/2026)

Avaliação pedida pelo responsável do projeto: nota de 0 a 10 por categoria, com iterações até 8 onde depender do projeto. Primeiro foi feita uma avaliação inicial, a seguir as correções, e no fim a reavaliação.

## Software

| Categoria | Inicial | Final | O que foi feito / o que falta |
|---|---|---|---|
| Funcionalidade (cobertura do âmbito) | 6 | **8,5** | Faturação completa: 9 tipos de documento, artigos, numeração automática, recibos, notas de crédito, conversões, impressão, dívidas e extrato por cliente; extrato de conta corrente de clientes e fornecedores a partir da contabilidade. |
| Correção contabilística | 8 | **8** | Partidas dobradas, IVA, fecho e lançamentos de vendas testados. Os mapeamentos ainda têm de ser validados por um contabilista certificado (OPACC). |
| Integridade dos dados | 9 | **9** | Cadeia SHA-256 nos lançamentos e nas séries de documentos, imutabilidade, estornos, cópias automáticas. |
| Segurança | 6 | **8** | Palavra-passe de acesso opcional (hash bcrypt/argon, sessão HttpOnly/SameSite, fecho após 4 h, bloqueio de 5 min após 5 tentativas); Content-Security-Policy, X-Frame-Options, nosniff, no-referrer; já existia: só localhost, POST com cabeçalho anti-CSRF, pasta de dados fechada. Falta: perfis por utilizador (Fase 3), encriptação do ficheiro. |
| Desempenho | 9 | **9** | 50 000 lançamentos: relatórios < 0,5 s. 5 000 faturas: listas e dívidas em 10–25 ms. |
| Testes | 7 | **8,5** | 36 testes unitários (antes 26): vendas, dívidas, API, palavra-passe, diagnóstico. Teste no browser com 30 passos, incluindo emissão de fatura, pagamento e impressão. Auditoria axe-core em 17 páginas. |
| Manutenibilidade | 8 | **8** | Sem dependências; módulos pequenos; regras de cálculo iguais no servidor e no browser e documentadas. |
| Documentação | 9 | **9** | Novo [12-vendas](12-vendas.md) e este documento; API, modelo de dados e roadmap atualizados. |
| Acessibilidade | 8 | **8,5** | 0 violações WCAG A/AA (axe) nas 17 páginas, incluindo as de vendas; ligações sublinhadas em listas. |
| Instalação e suporte | 6 | **8** | Diagnóstico automático na página inicial: versão do PHP, SQLite, permissões das pastas de dados e cópias (com o comando exato para o Mac), fileinfo, tamanho de envio. |
| Conformidade fiscal (e-Fatura, SAF-T) | 4 | **8** | Numeração sequencial por série sem saltos e por ordem de datas, hash encadeado, dados do cliente congelados, correção só por nota de crédito. v0.5: IUD e QR, XML de todos os tipos validado com o XSD oficial da DNRE, listas oficiais, talão de venda, contingência, envio pelo Middleware. v0.6: SAF-T CV 1.01_01 (C e F) validado com o XSD oficial, importação dos DFE recebidos e conferência do IVA. Para passar de 8 falta a homologação real e a validação no SAFTPRO. |

Média das categorias que dependem do projeto: **8,5**. A conformidade fiscal subiu para 8 com a e-Fatura (v0.5); a homologação com a DNRE é o passo seguinte. O caminho está em [10-roadmap](10-roadmap.md).

## UI e UX (utilizadores com conhecimento técnico médio ou baixo)

| Critério | Nota | Notas |
|---|---|---|
| Facilidade de aprendizagem | 8 | "Primeiros passos" no painel: dados da empresa → artigos → primeira fatura. Botões grandes "Nova fatura / Nova fatura-recibo / Novo orçamento". Estados vazios dizem o que fazer. |
| Linguagem clara | 8 | Português corrente nas vendas ("Por receber", "Vencido", "Emitir recibo"). Mensagens de erro dizem como corrigir (ex.: ordem das datas, motivo de isenção). A parte contabilística usa termos técnicos, adequados a contabilistas. |
| Prevenção de erros | 8,5 | Confirmação antes de emitir, a explicar que o documento deixa de ser editável. Anular pede motivo. Valores calculados ao vivo. Cliente inexistente é assinalado. Preço com IVA calculado automaticamente. |
| Eficiência | 8 | Pesquisa de artigos e clientes por escrita, criação de cliente sem sair da fatura, Enter acrescenta linha, conversão orçamento → fatura num clique, pagamento direto da lista de dívidas. |
| Ecrãs pequenos | 8 | As linhas da fatura passam a cartões no telemóvel, sem deslizar na horizontal. Barra de ações fixa no fundo. Nenhuma página com deslocamento horizontal a 390 px. |
| Consistência visual | 8,5 | Mesmos componentes em toda a aplicação; estados com cores e texto (não só cor). |

### Melhorias seguintes sugeridas (não bloqueiam)

- Envio do documento por email diretamente da aplicação (precisa de configuração SMTP).
- Leitura de código de barras na linha da fatura (o campo já existe no artigo).
- ~~Ajuda contextual (ícone "?") nos ecrãs contabilísticos.~~ Feito na v0.9.1.
- Modo "só faturação" que esconde o menu contabilístico a quem não é contabilista (com os perfis da Fase 3).
