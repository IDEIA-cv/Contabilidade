# Documentação técnica — IDEIA Contabilidade

Software de contabilidade open-source para empresas de Cabo Verde, que funciona **no computador do utilizador** (PC ou Mac, sem cloud) ou, desde a v0.12, num servidor próprio ([21](21-servidor.md)), com a base de dados num único ficheiro portátil por empresa.

Esta pasta reúne toda a documentação técnica. Leia pela ordem abaixo se está a chegar ao projeto.

> **Em destaque (v0.30):** a [importação do Vendus](31-importacao-vendus.md) traz a faturação pela API e compara os totais dos dois programas mês a mês. Para publicidade, use os [textos de divulgação](32-divulgacao-vendus.md).

**Vai programar?** Comece pelo [guia de contribuição](../CONTRIBUTING.md): instalação para desenvolvimento, regras do projeto e onde estão os guias para acrescentar ações, ecrãs, migrações e módulos.

| # | Documento | Para quem |
|---|-----------|-----------|
| 1 | [Visão geral](01-visao-geral.md) | Todos: o que o sistema faz e o estado atual |
| 2 | [Instalação e configuração](02-instalacao.md) | Quem instala (XAMPP Mac/Windows, servidor PHP) |
| 3 | [Arquitetura](03-arquitetura.md) | Programadores: camadas, pastas, fluxo de um pedido |
| 4 | [Modelo de dados](04-modelo-de-dados.md) | Programadores: tabelas, vista, invariantes |
| 5 | [Regras contabilísticas](05-regras-contabilisticas.md) | Programadores e contabilistas: lançamentos, integridade, relatórios, IVA, fecho |
| 6 | [API](06-api.md) | Programadores: todas as ações de `api.php` |
| 7 | [Importação e exportação](07-importacao-exportacao.md) | SAF-T (Primavera, PHC, Sage, Vendus…), CSV/Excel, exportação SAF-T CV |
| 8 | [Estatísticas](08-estatisticas.md) | Painel, rácios, previsão, orçamento, indicadores próprios |
| 9 | [Testes](09-testes.md) | Como correr os testes unitários e o teste no browser |
| 10 | [Roadmap](10-roadmap.md) | Próximas fases (e-Fatura, multiutilizador, empacotamento) |
| 11 | [Reconciliação bancária](11-reconciliacao-bancaria.md) | Importação de extratos, conciliação e mapa |
| 12 | [Vendas e documentos comerciais](12-vendas.md) | Faturas, orçamentos, guias, recibos, numeração, dívidas de clientes |
| 14 | [Compras e dívidas a fornecedores](14-compras.md) | Faturas de fornecedores, pagamentos, dívidas a fornecedores, mapa de pagamentos |
| 15 | [Fatura eletrónica](15-efatura.md) | Regras da e-Fatura (DNRE), IUD, XML, contingência, Middleware e menu e-Fatura |
| 16 | [Imobilizado](16-imobilizado.md) | Fichas dos bens, depreciações, abate e venda, mapa |
| 17 | [Utilizadores e perfis](17-utilizadores.md) | Acessos, perfis contabilista/colaborador/só leitura, autor na auditoria |
| 18 | [Fiscalidade e pessoal](18-fiscalidade-e-pessoal.md) | Códigos de IVA, retenção, câmbio, adiantamentos, devoluções, salários, estimativa de IRPC, parâmetros fiscais |
| 19 | [Envio de erros](19-envio-de-erros.md) | IdeiaBugCatcher: fila local, envio quando há internet, o que é (e não é) enviado, chave no pacote portátil |
| 21 | [Servidor online](21-servidor.md) | Instalar em Apache/cPanel ou na nuvem: modo servidor, HTTPS, pasta de dados, primeiro contabilista, cópias por cron, nginx |
| 22 | [Atualizações e notificações](22-atualizacoes-e-notificacoes.md) | Sino de notificações, atualizações assinadas dentro da app (cópias, bloqueio, autoteste, voltar atrás), cópias fora do computador, termos e licença |
| 25 | [Código Comercial e das Sociedades](25-codigo-comercial-sociedades.md) | Análise do DL 1/2019 e do DL 2/2019 face ao programa, por prioridade e artigo; fase 1 feita na v0.16, fase 2 (sócios, capital, aplicação de resultados) na v0.19, fase 3 (prestação de contas) na v0.21 |
| 26 | [REMPE](26-rempe.md) | Micro e pequenas empresas (Lei 70/VIII/2014): regime com data, faturas sem IVA, compras sem dedução, INPS da entidade no TEU (v0.17) e o que falta |
| 27 | [Cenários do contabilista](27-cenarios-contabilista.md) | Uma empresa no REMPE e outra em contabilidade organizada: 56 cenários com valores esperados, testados no código e no browser (v0.23.1) |
| 29 | [Empresas REMPE e organizada juntas](29-empresas-juntas.md) | Duas empresas de regimes diferentes abertas ao mesmo tempo: troca no seletor, separadores, vários utilizadores; o que se corrigiu (v0.27.1) |
| 30 | [Área de Ajuda](30-ajuda.md) | Índice, pesquisa, glossário, guia em PDF e "Comunicar um problema"; onde estão os textos e como acrescentar um tema (v0.28) |
| 31 | [Importação do Vendus](31-importacao-vendus.md) | Faturação do Vendus pela API (só leitura) e comparação dos totais mês a mês (v0.30) |
| 32 | [Divulgação: vir do Vendus](32-divulgacao-vendus.md) | Argumentos, textos prontos, imagem e o que não se deve dizer na publicidade da importação do Vendus |
| 33 | [Design system](33-design-system.md) | Quem cria ou muda ecrãs: cores, letra, componentes, texto da interface, lista de verificação e [galeria](design-system/index.html) |
| 28 | [DPR — Declaração Periódica de Rendimentos](28-dpr.md) | Exportação em XML da folha de rosto e do anexo de salários para o Porton di Nos Ilha; retenção autónoma por subsídio (v0.27) |
| 13 | [Avaliação de qualidade](13-avaliacao-qualidade.md) | Notas por categoria (software e UI/UX) e próximos passos |
| — | [Decisões de arquitetura (ADR)](adr/) | Porque se escolheu cada solução |

## Decisões registadas

- [ADR 0001 — PHP + SQLite servido pelo htdocs (em vez de Tauri na fase 1)](adr/0001-php-sqlite-htdocs.md)
- [ADR 0002 — Valores monetários em centavos inteiros](adr/0002-dinheiro-em-centavos.md)
- [ADR 0003 — Lançamentos imutáveis e cadeia de integridade SHA-256](adr/0003-imutabilidade-e-cadeia-hash.md)
- [ADR 0004 — Um ficheiro `.ideia` por empresa](adr/0004-um-ficheiro-por-empresa.md)

## Convenções

- Código em inglês (nomes de classes e funções); interface, mensagens e documentação em português.
- Valores em ECV, guardados em centavos (`*_cents`). Datas ISO `AAAA-MM-DD`.
- Nada de dependências externas: PHP 8.0+ com PDO SQLite e JavaScript nativo (módulos ES), para funcionar offline.
