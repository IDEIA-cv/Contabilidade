# 3. Arquitetura

## Visão de conjunto

```
Browser (SPA, módulos ES, sem bibliotecas)
   │  fetch JSON  (GET leituras / POST escritas + X-Requested-With: IDEIA)
   ▼
api.php ──► Ideia\Api::handle()  ── guarda (localhost, método, cabeçalho, sessão, permissões)
                │ Route::find(action)  →  src/Routes/<Módulo>Routes.php
                ▼
   Domínio (src/): Ledger, Reports, Vat, Closing, Stats, Saft\*, Import\Csv, Companies
                │ PDO
                ▼
   data/<empresa>.ideia   (SQLite, um ficheiro por empresa)
```

Não há framework nem dependências: PHP 8 com PDO SQLite no servidor e JavaScript nativo no browser. Gráficos em SVG gerado à mão (`assets/js/charts.js`), por isso tudo funciona sem internet.

## Pastas

| Pasta / ficheiro | Conteúdo |
|------------------|----------|
| `index.php` | Página única: barra lateral, barra superior, menu de contexto `#ctx-nav` (submenus da secção atual, desenhado por `main.js` a partir de `NAV`), área `#view`, modal e toasts |
| `api.php` | Ponto de entrada da API (uma linha: `Api::handle()`) |
| `.htaccess` | Apache (v0.12): lista branca — só `index.php`, `api.php` e `assets/` (`.css`, `.js`, `.svg`); pastas e ficheiros com ponto respondem 404; cabeçalhos de segurança. Cada pasta interna tem ainda o seu `.htaccess` |
| `config.sample.php` / `config.php` | Valores por omissão / o que muda nesta instalação (ver [instalação](02-instalacao.md#configuração-configphp)) |
| `src/` | Domínio em PHP, namespace `Ideia\` (autoload PSR-4 em `src/bootstrap.php`) |
| `src/Routes/` | Ações da API, um ficheiro por módulo (v0.26): `SystemRoutes`, `CompanyRoutes`, `SalesRoutes`, `PurchasesRoutes`, `EfaturaRoutes`, `LedgerRoutes`, `BankRoutes`, `ReportsRoutes`, `PayrollRoutes`, `StatsRoutes`, `CorporateRoutes`, `ImportRoutes`; `Route` (tabela e marcas de permissão) e `Request` (parâmetros comuns). Ver [API → Organização do código](06-api.md#organização-do-código-das-ações-v026) |
| `src/Saft/` | `Exporter` e `Importer` do SAF-T |
| `src/Import/` | `Csv` (modelos, leitura, validação), `PurchaseSheet` (compras por folha), `ImportFailed` e `PreviewDone` |
| `database/schema.sql` | Esquema SQLite (ficheiros novos; nos antigos é reaplicado pelas migrações, por isso só usa `IF NOT EXISTS`) |
| `database/sncrf.php` | Plano de contas base |
| `database/efatura-codes.php` | Listas oficiais da e-Fatura (isenções, unidades, países…) convertidas para PHP |
| `resources/efatura/` | Documentação oficial da DNRE, XSD da e-Fatura e do SAF-T CV (usados na validação e nos testes) |
| `assets/js/` | `main.js` (estado, rotas, menu `NAV`, cromado), `api.js`, `util.js`, `charts.js` (barras, ranking, anel), `xlsx.js` (exportação Excel sem bibliotecas), `selection.js` (seleção de documentos e exportação ZIP), `theme.js` (tema, carregado no `<head>`), `usermenu.js` (avatar e menu da conta), `help.js` (ajuda "?" de cada ecrã: texto em `HELP`, chave da rota em `helpKey`), `notifications.js` (sino e termos), `search.js` (pesquisa global, Ctrl+K), `email.js`, `fiscal-form.js`, `bugcatcher.js` (envio de erros do browser) |
| `assets/js/views/` | Um módulo por ecrã (rota → ficheiro): `home` (Empresas), `onboarding` (assistente de arranque), `dashboard` (Painel), `entries` (Lançamentos e editor), `accounts` (Plano de contas), `parties` (Clientes e fornecedores), `bank` (Reconciliação), `reports` (Balancete, Extrato, Diário, Balanço, DR), `vat` (Apuramento e códigos de IVA), `teu` (TEU do REMPE), `stats` (Estatísticas, incluindo Pessoal), `imports` (Importar e exportar), `settings` (Exercícios e fecho, Empresa e cópias, parâmetros fiscais), `month-close` (Fecho do mês), `contas` (Prestação de contas), `socios` (Sócios, capital e lucros), `sales` (Vendas, artigos, dívidas, fichas de cliente/fornecedor), `recurring` (Avenças e lembretes), `purchases` (Compras, dívidas a fornecedores, mapa de pagamentos), `efatura`, `assets` (Imobilizado), `payroll` (Pessoal: trabalhadores, processamentos, simulador) com `attendance` (faltas e horas extra), `leave` (férias e 13.º mês), `payroll-annual` (mapa anual), `payroll-import`, `dpr` (DPR em XML); `calendar` e `holidays` (Calendário e feriados), `activity` (Histórico), `users`, `notifications`, `updates` |
| `assets/css/app.css` | Tema: automático (segue o sistema), claro ou escuro (`data-theme` em `<html>`, guardado em `localStorage` `ideia.theme`); layout, impressão |
| `tools/` | Utilitários de linha de comando: `seed-demo.php` (empresa de demonstração; `--pessoal` junta trabalhadores e 10 meses de salários), `doc-tecnica.php` (documentação técnica por versão, em `docs/tecnica/`), `guias/` (capturas e PDF dos guias técnico e do utilizador), `atualizacoes/` (chave e manifesto assinado das atualizações), `bench.php` (desempenho), `backup.php` (cópias para o cron, v0.12); `tools/portable/` (versão portátil: `router.php` do servidor embutido, lançadores, `build.sh`, que monta também o pacote `-servidor.zip`); `tools/servidor/LEIA-ME.txt` (vai no pacote do servidor) |
| `tests/` | Testes unitários (`run.php`, `helpers.php`, `unit/`), migração de versões antigas (`migracao.sh`, `migracao.php`), testes no browser (`e2e/`: um por área), ferramentas de qualidade (`quality/`: fuzz da API, percurso de ecrãs com axe, casos-limite, cobertura) e `support/` (Middleware simulado, escritor concorrente) |
| `.github/workflows/portatil.yml` | Monta os zips da versão portátil e do servidor (ver [instalação](02-instalacao.md)) |
| `.github/workflows/qualidade.yml` | Em cada push (v0.25): PHPStan, ESLint, testes em PHP 8.0 e 8.4 com cobertura mínima, percurso de ecrãs com axe, XSS e fuzz da API |
| `.github/workflows/servidor.yml` | Em cada pull request e push: testes unitários e e2e atrás de um Apache real, modo local e modo servidor (ver [testes](09-testes.md)) |
| `data/` | Ficheiros das empresas (ignorado pelo Git) |
| `docs/` | Esta documentação |

## Classes do domínio

| Classe | Responsabilidade |
|--------|------------------|
| `Config` | `config.sample.php` (omissão) + `config.php` + variáveis `IDEIA_*` do servidor; `override()` para testes e ferramentas |
| `Server` | Modo (`local`/`servidor`), IP do cliente e HTTPS (com proxy de confiança), regras de login/HTTPS, cabeçalhos de segurança, código de instalação |
| `Revision` | Aviso de conflito de edição: impressão digital do registo e linhas (`rev`), verificada na gravação |
| `Db` | Envolve o PDO: `all/one/value/run/insert`, `transaction()`, `meta()/setMeta()`, `audit()`; cria o esquema num ficheiro novo |
| `Companies` | Lista, cria, abre, cópia (`VACUUM INTO`) e restauro de empresas; valida o identificador |
| `Bank` | Reconciliação bancária: leitura de extratos, conciliação automática e manual, mapa |
| `Attachments` | Documentos anexos aos lançamentos (guardados no ficheiro da empresa) |
| `Onboarding` | Assistente de arranque (v0.26): estado dos 6 passos calculado dos dados, escolhas em `meta.onboarding_*`, saldos de abertura em rascunho no diário ABE |
| `Search` | Pesquisa global (v0.26): terceiros, vendas, compras, artigos, contas, lançamentos e trabalhadores (com acesso ao Pessoal); sem acentos (`ideia_norm` registada no SQLite) e por valor |
| `Money` | Converte texto ↔ centavos (aceita `1.234,56`, `1 234,56`, `1234.56`, `(50)`) e formata |
| `Ledger` | Plano de contas, diários, códigos de IVA, exercícios, terceiros, lançamentos (guardar, validar, estornar), cadeia de hash |
| `Reports` | Saldos por conta folha, balancete, razão, diário, balanço, DR |
| `Vat` | Apuramento do IVA e lançamento de apuramento; códigos de IVA (criar, alterar, desativar) |
| `Closing` | Fecho do exercício e abertura do seguinte; estimativa de IRPC |
| `Sales` | Artigos e documentos de venda (tipos, numeração por série, emissão, recibos, notas, devoluções, adiantamentos, retenção), lançamento automático, dívidas e extratos, cadeia de hash dos documentos — ver [vendas](12-vendas.md) |
| `SalesPrint` | Página A4 imprimível de um documento de venda |
| `Purchases` | Faturas de fornecedores, despesas pagas, notas de crédito e pagamentos, lançamento automático, dívidas e mapa — ver [compras](14-compras.md) |
| `Efatura` / `EfaturaReceived` | e-Fatura: configuração, IUD, XML segundo o XSD, validação, fila e envio pelo Middleware; leitura e importação dos DFE recebidos — ver [e-Fatura](15-efatura.md) |
| `Qr` | Gerador de códigos QR sem dependências (QR da e-Fatura) |
| `Assets` | Imobilizado: fichas, plano de depreciações, lançamento por exercício, abate — ver [imobilizado](16-imobilizado.md) |
| `Inventory` | Inventário periódico e apuramento do CMVMC |
| `BusinessStats` | Estatísticas a partir dos documentos (vendas por artigo/família, compras, prazos reais) |
| `PayrollStats` | Estatísticas do Pessoal (custo, efetivo, função, absentismo, horas extra, quadro de pessoal) a partir dos processamentos lançados |
| `DocExport` | ZIP de documentos de venda ou de compra |
| `Auth` | Utilizadores, perfis, sessão, bloqueio por tentativas — ver [utilizadores](17-utilizadores.md) |
| `System` | Diagnóstico da instalação (extensões do PHP, permissões da pasta de dados…) |
| `FiscalParams` | Parâmetros fiscais (taxas de INPS/IRPC, contas de retenção, câmbio, imposto e salários) guardados em `meta` |
| `Payroll` | Pessoal: trabalhadores, processamento de salários, lançamento, pagamento e recibo de vencimento |
| `Stats` | Painel, rácios, gastos, terceiros, antiguidade de saldos, previsão, orçamento, fórmulas próprias, carteira |
| `Saft\Exporter` / `Saft\Importer` | SAF-T de contabilidade |
| `Import\Csv` | Importação de folhas CSV |
| `Api` | Encaminhamento HTTP → domínio, serialização JSON, descargas e envios de ficheiros |
| `UserError` | Exceção com mensagem para o utilizador (HTTP 400); outras exceções dão HTTP 500 |
| `OutdatedError` / `UpdatingError` | Variantes de `UserError`: versão sem uma regra fiscal em vigor (HTTP 409, pede confirmação) e atualização em curso (HTTP 503, só leituras) |
| `Input` | Leitura uniforme dos dados do browser (ex.: `Input::flag` para interruptores vindos de JSON ou de formulário) |
| `PrintPage` | Barra e único script das páginas para imprimir; o hash do script entra na política de segurança das descargas (`Download`) |
| `Download` | Resposta de ficheiro (em vez de JSON), com a política de segurança própria das páginas HTML |
| `Company` | Dados da empresa e dados legais, menções obrigatórias (firma, capital, matrícula), logótipo, avisos do Código das Sociedades — ver [Código Comercial e Sociedades](25-codigo-comercial-sociedades.md) |
| `Regime` / `Teu` | Regime fiscal com data (organizada ou REMPE) e Tributo Especial Unificado — ver [REMPE](26-rempe.md) |
| `Partners` / `Profits` / `AccountsPack` | Sócios e capital, aplicação de resultados, prestação de contas anual (pacote e ata) |
| `Recurring` / `Reminders` | Avenças (faturas recorrentes) e lembretes de cobrança |
| `Attendance` / `Holidays` / `Leave` | Pessoal: faltas e horas extra, feriados e dias de trabalho, férias e 13.º mês |
| `PayrollAnnual` / `PayrollImport` | Pessoal: mapa anual e declaração de rendimentos; importação de trabalhadores (.xlsx/.csv) |
| `MonthClose` / `Calendar` | Fecho do mês (lista de verificação) e calendário fiscal (prazos do Painel e notificações) |
| `EfaturaFiles` / `Integrity` / `TechDoc` | DL 79/2020: arquivo inalterável dos XML, verificação de integridade (empresa só de leitura quando falha) e documentação técnica por versão — ver [e-Fatura](15-efatura.md) |
| `Notifications` / `Activity` | Sino e notificações (empresa e sistema); histórico de atividade (auditoria e acessos) |
| `Updates` / `Terms` | Atualizador dentro da aplicação (manifesto assinado, cópias, voltar atrás) e termos de utilização — ver [atualizações](22-atualizacoes-e-notificacoes.md) |
| `Crypto` / `ExternalBackup` | Cópias encriptadas e cópia fora do computador (segundo destino e lembrete) |
| `BugCatcher` | Envio de erros ao IdeiaBugCatcher, com fila local e sem dados pessoais — ver [envio de erros](19-envio-de-erros.md) |

As classes de domínio são `final` com métodos estáticos que recebem a ligação `Db` como primeiro argumento. Não guardam estado entre pedidos.

**Proteções na base de dados (esquema v24).** Além da cadeia de hash, gatilhos no próprio ficheiro recusam alterar ou apagar lançamentos validados e documentos de venda emitidos ou anulados (e as suas linhas). Ficam livres só as ligações e estados que mudam depois: estorno, pagamento, estado da e-Fatura, anulação. Os gatilhos voltam a ser criados sempre que o ficheiro abre (`Db::ensureIndexes`), por isso tirá-los fora do programa não chega. `tests/migracao.php` confere que um ficheiro migrado tem o mesmo esquema (tabelas, colunas, índices e gatilhos) que um ficheiro novo.

## Fluxo de um pedido

1. A vista chama `api.get('reports.trial', { year, from, to })`. O `api.js` junta o parâmetro `c` (empresa ativa) e, nos POST, o cabeçalho `X-Requested-With`.
2. `Api::handle()` valida origem (`Server::isLocalRequest`, `allow_remote`), HTTPS no modo servidor (`Server::requiresHttps`) e método, junta parâmetros GET, corpo JSON ou multipart, confirma a sessão (`Auth::loggedIn`, que no modo servidor e para pedidos de outros computadores exige sempre utilizador) e o perfil, e abre a empresa com `Companies::open($c)` (salvo nas ações globais).
3. As gravações de rascunhos (`sales.save`, `purchases.save`, `entries.save`, `recurring.save`) passam por `Revision::save`, que compara o `rev` enviado pelo editor com o registo atual na mesma transação.
4. `Route::find()` encontra a ação no módulo (`src/Routes/`); a função recebe um `Request` (ação, exercício, intervalo de meses), a empresa e os parâmetros, chama o domínio e `Api` devolve `{ "ok": true, "data": … }` ou `{ "ok": false, "error": "…" }`. Um objeto `Download` é enviado como ficheiro.

## Front-end

- **Rotas por hash**: `#/` (empresas) e `#/c/<empresa>/<secção>[/<partes>…][?query]`. `main.js` procura a secção em `ROUTES` e chama `render(ctx)` do módulo com `{ view, section, params, query, state }`: `view` é o elemento onde desenhar, `params` as partes do caminho depois da secção (ex.: `pessoal/processamento/3` → `['processamento', '3']`), `query` os parâmetros depois de `?`.
- Cada encaminhamento desenha numa caixa nova (`.view-box`) dentro de `#view`: se o utilizador mudar de ecrã antes de o anterior acabar de carregar, o ecrã antigo escreve numa caixa que já saiu da página (v0.25).
- **Estado** em `state` (`company`, `year`, `info`). O exercício escolhido fica em `localStorage` por empresa.
- **Cromado**: seletor de empresa e de exercício, emblema de rascunhos, migalhas.
- Gráficos clicáveis levam ao detalhe (lançamentos do mês, extrato da conta), segundo o princípio "do número ao documento".
- **Exportação Excel**: `xlsx.js` converte qualquer tabela num `.xlsx` verdadeiro (OOXML + ZIP sem compressão, CRC32 próprio), com valores numéricos, formato `#,##0.00`, cabeçalhos a negrito e título. Funciona offline e não precisa de extensões do PHP.
- Estilos de impressão escondem a navegação: qualquer relatório imprime-se ou guarda-se em PDF pelo browser.
- Sem passo de compilação: módulos ES carregados diretamente pelo browser. Não use sintaxe que os browsers suportados não tenham (o projeto não tem transpilador).

### Peças reutilizáveis

| Módulo | Exporta |
|---|---|
| `api.js` | `api.get(acao, params)`, `api.post(acao, dados)` (junta a empresa ativa e o cabeçalho `X-Requested-With`; lança `Error` com a mensagem do servidor), `api.href(acao, params)` (ligação para descargas) |
| `main.js` | `state`, `go(caminho)`, `cpath(caminho)` (prefixa `c/<empresa>/`), `setCrumbs(...)`, `refreshInfo()`, `rerender()` |
| `util.js` | `esc` (escapar HTML — use sempre ao interpolar dados), `money`/`toCents` (centavos ↔ texto pt), `fmtDate`, `today`, `toast`, `modal({title, body, actions})`, `confirmDialog`, `formData`, `cashSelect`/`bindCashSelect` (conta de caixa/banco), `pager`/`bindPager`, `tableToCsv`, `MONTHS`, `MONTHS_FULL` |
| `xlsx.js` | `tableToXlsx(tabela, ficheiro, { sheet, title })` |
| `charts.js` | `barChart` (com `format`/`axisFormat` para horas ou pessoas), `hbars`, `pieChart` (gráficos SVG clicáveis) |
| `help.js` | `attachHelp(view, chave)`: botão "?" e painel de ajuda; acrescente a entrada em `HELP` para cada ecrã novo (o `tests/quality/crawl.mjs` lista os ecrãs sem ajuda) |

### Acrescentar um ecrã

1. Crie `assets/js/views/<nome>.js` com `export async function render({ view, params, query, state })`; desenhe com as peças do [design system](33-design-system.md), em `view.innerHTML` (dados sempre por `esc()` ou `money()`) e ligue os eventos depois.
2. Em `main.js`: importe o módulo, acrescente a secção em `ROUTES`, e o item no menu em `NAV` (item simples `{ key, label, href }` ou grupo com `items`; ícone SVG em `ICONS`). Se a secção partilha prefixo com outra, ajuste `navActive`.
3. Botões que só o contabilista pode usar levam o atributo `data-admin` (escondidos para os outros perfis); a verificação real é a marca `Route::ADMIN` da ação no servidor.
4. Texto em português europeu (pt-PT), incluindo mensagens de carregamento ("A carregar…").
5. Mudanças visuais verificam-se à mão no browser (claro e escuro, 390 px de largura); o `tests/e2e/smoke.mjs` percorre todos os ecrãs à procura de erros.

## Convenções do código

- **Dinheiro em centavos** (`int`), percentagens em pontos base (1500 = 15 %); conversão só em `Money` (PHP) e `util.js` (JS). Ver [ADR 0002](adr/0002-dinheiro-em-centavos.md).
- Classes de domínio `final`, métodos estáticos que recebem `Db` primeiro; sem estado entre pedidos.
- Erros para o utilizador: `throw new UserError('…')` em pt-PT (HTTP 400). Outras exceções dão "Erro interno" (HTTP 500).
- Escritas com várias tabelas dentro de `$db->transaction(fn() => …)`; operações relevantes registadas com `$db->audit('modulo.acao', [...])`.
- Documentos e operações que geram lançamentos usam `Ledger::saveEntry(..., 'validate' => true, 'source' => '<origem>')`, guardam o `entry_id` e corrigem-se pela origem (ver [regras](05-regras-contabilisticas.md#lançamentos-gerados-por-outros-módulos)).
- Nada de dependências externas (Composer, npm) em produção: tudo em PHP 8.0 ou mais recente (testado na CI em 8.0 e 8.4) com extensões comuns (pdo_sqlite e fileinfo verificadas pelo diagnóstico em `System`; dom para os XML, zip para os ZIP e curl para o Middleware da e-Fatura) e JS sem bibliotecas.

## Concorrência e transações

- Cada escrita relevante corre em `Db::transaction()`. A validação de lançamentos atribui número e hash dentro da mesma transação.
- As transações começam com `BEGIN IMMEDIATE` (desde a v0.11): com vários utilizadores a gravar ao mesmo tempo, quem chega depois espera até 5 s (`busy_timeout`) em vez de falhar. Com `BEGIN` normal, duas transações que já tinham lido e depois tentavam escrever davam "database is locked" de imediato (40 a 70 % de falhas em 4 processos a emitir faturas). `ConcurrencyTest` verifica 4 processos × 25 faturas sem erros nem números repetidos.
- Edição em simultâneo (v0.12): `Revision` guarda uma impressão digital (`rev`) do registo e das linhas ao abrir e recusa a gravação se mudou entretanto, com o autor e a hora da última gravação (`audit_log` `registo.gravado`). Não muda o esquema.
- `acesso.json` é alterado sob `flock` em `acesso.lock` (v0.12): duas entradas ao mesmo tempo não apagam a alteração uma da outra.
- SQLite em `journal_mode=DELETE` (não WAL) para que a empresa seja sempre **um só ficheiro**, fácil de copiar. Com um utilizador por computador não há perda de desempenho visível.
