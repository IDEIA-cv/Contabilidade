# 10. Roadmap

## Feito — versão 0.1 (fase 1: núcleo)

Núcleo contabilístico SNCRF, relatórios legais, IVA, fecho/abertura, importação SAF-T e CSV, exportação SAF-T CV, estatísticas, cópias e integridade. Ver [visão geral](01-visao-geral.md).

## Feito — versão 0.2

- Fecho do MVP: documentos anexos aos lançamentos, exportação Excel (.xlsx), cópias automáticas diárias.
- Fase 2 (parte que não depende da DNRE): **reconciliação bancária** com importação de extratos.

## Feito — versão 0.3

- Reforço técnico: índices (esquema v4), paginação, desempenho com 50 000 lançamentos, acessibilidade e ecrãs pequenos.
- **Vendas antecipadas da Fase 2** (decisão de 27/11/2026): artigos; orçamentos, pró-formas, guias, faturas, faturas-recibo, notas de débito e de crédito, recibos; numeração automática por tipo e série; lançamento contabilístico automático; dívidas de clientes e extrato. Ver [12-vendas](12-vendas.md).
- Palavra-passe de acesso opcional, cabeçalhos de segurança, diagnóstico da instalação.
- [Avaliação de qualidade](13-avaliacao-qualidade.md).

## Feito — versão 0.4

- **Compras e dívidas a fornecedores** (pedido de 27/11/2026): faturas de fornecedores, despesas pagas, notas de crédito, pagamentos de uma ou várias faturas, dívidas por antiguidade, mapa de pagamentos e ficha do fornecedor. Ver [14-compras](14-compras.md).
- Tipos de artigo criados pelo utilizador, com entrada própria no menu.

## Feito — versão 0.5

- **Fatura eletrónica** (documentos oficiais recebidos a 27/11/2026): IUD e código QR, XML de todos os tipos validado com o XSD oficial, listas oficiais de isenções e unidades, talão de venda (TVE), NIF obrigatório na fatura-recibo, numeração comum das guias, motivo e origem das notas, impressão com aviso de contingência, menu **Fatura eletrónica** (estado e envio, configuração do Middleware, documentação oficial). Ver [15-efatura](15-efatura.md).

## Feito — versão 0.6

- **SAF-T CV 1.01_01** validado com o XSD oficial, nos tipos C (contabilidade) e F (com artigos, orçamentos, pró-formas e pagamentos). Ver [07](07-importacao-exportacao.md#3-exportação-saf-t-cv-saftexporter).
- **Documentos recebidos da e-Fatura**: importação dos XML ou ZIP descarregados da Plataforma Eletrónica para as compras (esquema v9).
- **Conferência do IVA**: e-Fatura contra contabilidade, por mês. Ver [15-efatura](15-efatura.md).

## Feito — versão 0.7

- **Utilizadores com perfis** (contabilista, colaborador, só leitura) e autor no registo de auditoria. Ver [17-utilizadores](17-utilizadores.md).
- **Imobilizado**: fichas dos bens, depreciações por quotas constantes lançadas por exercício, abate e venda, mapa de depreciações (esquema v11). Ver [16-imobilizado](16-imobilizado.md).
- Exportação em ZIP de documentos de venda e de compra, tema claro/escuro/automático, notas de crédito e recibos a partir da lista, associar e duplicar documentos, "Emitir recibo".

- **Estatísticas a partir dos documentos**: vendas por artigo, família e cliente com margem, compras por fornecedor e conta, prazos reais de recebimento e pagamento (também nos rácios PMR/PMP), imobilizado no painel.
- **Inventário periódico**: apuramento do custo das mercadorias vendidas (31 → 32/33 → 611/612) com o inventário contado; o fecho exige-o. Relatório de gestão e carteira usam os dados da faturação.
- **Versão portátil**: copiar a pasta e abrir com "Abrir IDEIA" (Windows, Mac, Linux), PHP incluído, sem XAMPP. Zips gerados pelo GitHub Actions. Ver [02-instalacao](02-instalacao.md).
- Paginação em vendas, compras, clientes e fornecedores e artigos, com escolha de linhas por página (25/50/100/200, guardada no browser); a exportação Excel leva todas as linhas do filtro.
- Menu lateral por secções (Vendas, Compras, Fatura eletrónica, Contabilidade, Relatórios, Estatísticas, Dados) com ícone e submenus que abrem e fecham; a secção do ecrã atual abre sozinha e as que o utilizador abre ficam guardadas no browser.
- Menu de contexto no topo de todos os ecrãs: os submenus da secção atual em separadores, com o ecrã aberto realçado (substitui os separadores próprios das Estatísticas e da e-Fatura); no telemóvel desliza na horizontal.

## Feito — versão 0.8

Correções do relatório de testes funcionais de 28/11/2026 (ver [BUG_REPORT_2026-11-28_testes-funcionais](BUG_REPORT_2026-11-28_testes-funcionais.md)):

- Documentos de venda comunicados à DNRE, com o IVA do mês apurado ou em período bloqueado já não se anulam: corrigem-se com nota de crédito (o mesmo nas compras para IVA apurado e período bloqueado).
- Várias notas de crédito sobre a mesma fatura, com o rascunho a trazer só o que falta creditar e o limite verificado na emissão.
- Estorno manual recusado em lançamentos gerados por documentos e operações; o ecrã indica onde corrigir.
- Mapa do IVA por código: as operações isentas mostram IVA zero.
- Hash v2 (esquema v12): lançamentos protegem também o código/base de IVA e a descrição das linhas; documentos de venda protegem as linhas.
- Conta de caixa/banco escolhida em cada recebimento e pagamento, com contas por omissão em Empresa e cópias.
- Vendas e artigos só aceitam contas de rendimentos (classe 7).

## Feito — versão 0.9

Lacunas do relatório de testes funcionais (ver [fiscalidade e pessoal](18-fiscalidade-e-pessoal.md) e [BUG_REPORT_2026-11-28_lacunas-v0.9](BUG_REPORT_2026-11-28_lacunas-v0.9.md)):

- Códigos de IVA configuráveis, IVA não dedutível / parcialmente dedutível e autoliquidação.
- Retenção na fonte em vendas (e-Fatura IR) e compras; moeda estrangeira informativa com diferenças de câmbio.
- Faturas de adiantamento e dedução na fatura final; devolução de saldo a favor do cliente (DC).
- Parâmetros fiscais (taxas em branco, contas configuráveis).
- Módulo Pessoal: trabalhadores, processamento simplificado de salários, lançamento, pagamento, recibo e mapa INPS/IRPS.
- Estimativa de IRPC antes do fecho.

## Feito — versão 0.10 (Pessoal)

Ver [plano e regras](20-pessoal-v0.10-plano.md) e [fiscalidade e pessoal](18-fiscalidade-e-pessoal.md). Esquema v14.
- IRPS pela tabela de retenção (fórmula taxa × R − parcela a abater, editável nos Parâmetros fiscais, copiada para cada processamento, "Atualizar taxas"); taxa fixa por trabalhador como alternativa.
- Tipos de abono com incidência de INPS e IRPS e retenção autónoma (subsídios de férias e de Natal, prémios); abonos fixos na ficha e abonos do mês.
- Obrigações do dia 15 (INPS e IRPS) com data-limite, estado e pagamento ligado (D 245 / D 242); folha de remunerações (FOS) de apoio em Excel.
- Avisos: vencimento abaixo do salário mínimo, NIF e n.º de INPS em falta.
- Botão "Preencher com os valores publicados" nos Parâmetros fiscais (nunca grava sozinho).
- Recibos e entrega: recibo por email (como nas vendas, sem SMTP), todos os recibos num só PDF, ficheiro das transferências bancárias (CSV/Excel), email e IBAN/NIB verificado na ficha.

## Feito — versão 0.11 (avenças e cobranças)

Esquema v15. Ver [vendas](12-vendas.md#avenças-faturas-recorrentes-v011).
- Avenças (faturas recorrentes mensais a anuais) geradas em rascunho, sem duplicar, com emissão em lote e aviso no Painel.
- Lembretes de cobrança aos clientes em atraso em três tons, por email (sem SMTP) ou carta impressa, com registo e aviso no Painel.

## Feito — versão 0.11.2 (revisão de qualidade)

Todos os módulos avaliados e corrigidos até 9,5. Ver [13-avaliacao-qualidade](13-avaliacao-qualidade.md).

## Feito — versão 0.12 (servidor online)

- Modo servidor (`IDEIA_MODE=servidor` ou `config.php`): HTTPS e utilizadores obrigatórios, primeiro contabilista com código de instalação, erros sem pormenores internos, `ping` reduzido, envio de erros desligado por omissão.
- `.htaccess` na raiz com lista branca (só `index.php`, `api.php`, `assets/`), cabeçalhos de segurança e HSTS.
- Configuração por variáveis de ambiente do servidor; `config.php` mínimo por cima de `config.sample.php`.
- Rede local: quem entra de outro computador tem sempre de ter utilizador; sessões separadas por instalação.
- Diagnóstico do servidor (HTTPS, extensões, `display_errors`, pasta de dados no site, ficheiros internos expostos, última cópia fora do servidor).
- Aviso de conflito de edição em vendas, compras, lançamentos e avenças.
- `tools/backup.php` para o cron; pacote `-servidor.zip`; testes em cada PR com Apache real (`.github/workflows/servidor.yml`). Guia: [21-servidor](21-servidor.md).

## Feito — versão 0.12.1 (avatar e a minha conta)

- Avatar de quem entrou no canto superior direito, com menu: a minha conta (detalhes, nome, palavra-passe), utilizadores e acessos, registo de acessos, sair. Espaço reservado à esquerda para o sino de notificações. Ver [docs/17](17-utilizadores.md).
- Aviso do Painel sobre uso partilhado atualizado: conflitos de edição avisados (v0.12) e texto próprio no modo servidor.

## Feito — versão 0.12.2 (histórico de atividade)

- Histórico de atividade por utilizador: filtros (utilizador, área, período, pesquisa), descrições legíveis com ligação, entradas e saídas, Excel. "A minha atividade" no menu do avatar; colaborador e só leitura veem só a sua. Cartão de auditoria de Empresa e cópias com os mesmos filtros. Ver [docs/17](17-utilizadores.md).

## Feito — versão 0.13 (atualizações, notificações e cópias)

- Sino de notificações (empresa e sistema), painel lateral, vista com histórico e filtros; esquema v16.
- Atualizações dentro da aplicação: manifesto assinado (ECDSA), níveis normal/segurança/fiscal, aviso e confirmação quando as regras fiscais mudaram, bloqueio de escritas durante a atualização, cópia verificada de tudo antes, autoteste, voltar à versão anterior; o lançador portátil troca a pasta `app/`.
- Cópia de cada empresa antes de qualquer mudança de esquema; segundo destino das cópias (pen, disco, nuvem) e aviso da última cópia fora do computador.
- Termos de utilização aceites pelo administrador; licença AGPL-3.0 (bibliotecas e-Fatura/SAF-T em Apache-2.0) e CLA. Ver [docs/22](22-atualizacoes-e-notificacoes.md).

## Feito — versão 0.14 (regras fiscais com data)

- Taxas legais com data de vigência (esquema v17): histórico por taxa, salários pela regra do mês processado, IRPC pela de 31/12; pacotes de regras publicados confirmados pelo contabilista; aviso no sino.
- Códigos de IVA com vigência e "Nova taxa a partir de…"; documentos de cada lado da data com o código certo; SAF-T com versão escolhida pelo período.
- CI: as empresas criadas pelas últimas 10 versões abrem e migram sem perder dados (`tests/migracao.sh`). Ver [docs/18](18-fiscalidade-e-pessoal.md#regras-com-data-de-vigência-v014).

## Feito — versão 0.14.2 (Pessoal e Código Laboral, fase 0)

Ver a [análise do Código Laboral](23-codigo-laboral-analise.md) (DL 5/2007, DL 1/2016 e Lei 32/X/2023) e o [plano da fase 2 do Pessoal](24-pessoal-fase2-plano.md).
- Permissão **Acesso ao Pessoal** por utilizador (o administrador tem sempre); sem ela o menu, o ecrã e as ações `payroll.*` ficam fechados (403) e as notificações do Pessoal não aparecem.
- Prazo dos salários no último dia útil do mês (art. 200.º): nova obrigação "Salários líquidos" no cartão de pagamentos e no aviso do sino.
- Aviso de categoria profissional em falta (art. 213.º); "Função" passa a "Categoria profissional".
- Teste que garante que o envio de erros não leva o nome do trabalhador (art. 47.º).

## Feito — versão 0.15.0 (Pessoal e Código Laboral, fase A)

Pontos 4, 5, 8 e 9 do [plano da fase 2 do Pessoal](24-pessoal-fase2-plano.md) (esquema v18). Ver [docs/18](18-fiscalidade-e-pessoal.md#fase-a-do-código-laboral-v015-esquema-v18).
- Vencimento e abonos proporcionais na admissão e saída a meio do mês; descontos por tipo com o limite de 1/3 (art. 203.º); abonos com mínimo legal; contrato a termo e tempo parcial na ficha.
- Calendário de prazos (salários, INPS, IRPS, processamento do mês, IVA por apurar) no Painel e num ecrã próprio.
- Assistente de configuração do Pessoal e simulador "quanto custa contratar".
- Próximo no Pessoal: fase B1 (calendário da empresa, feriados com histórico, faltas e horas extra).

## Feito — versão 0.16.0 (Código Comercial e das Sociedades, fase 1)

Fase 1 da [análise do Código Comercial e do Código das Sociedades Comerciais](25-codigo-comercial-sociedades.md) (pontos 1, 2, 3, 4, 7, 14, 19 e 29), sem mudar o esquema (v18).
- Dados legais da empresa (forma jurídica, capital social e realizado, matrícula, conservatória, estabelecimento, "em liquidação") e um bloco de identificação único (`Company::identityText`) em faturas e todos os documentos de venda, extratos, cartas e emails de cobrança, recibos de vencimento, emails e relatórios impressos (art. 169.º do CSC; art. 15.º do CC).
- Avisos: menções em falta, firma que não bate com a forma jurídica (arts. 174.º, 229.º, 236.º), capital próprio abaixo de metade do capital social (art. 43.º), revisão legal de contas obrigatória (art. 222.º) e SA sem órgão de fiscalização (art. 239.º).
- Contas anuais no Calendário: aprovar até 31/03 e depositar na conservatória; registo das datas em Exercícios e fecho.
- Limites do CSC como regras com data (pacote `cv-sociedades-2019`, por confirmar pelo contabilista); novo tipo de parâmetro "número inteiro".
- Próximo: fase 2 (feita na v0.19.0).

## Feito — versão 0.17.0 (REMPE, fase 1: faturar certo)

Fase 1 do plano do REMPE ([docs/26](26-rempe.md)), sem mudar o esquema (v18).
- Regime fiscal com data (`src/Regime.php`): mudar de regime a partir de uma data, com verificação dos documentos já emitidos e desfazer.
- No REMPE: faturas sem IVA com o motivo 20 "Tributo Especial Unificado" (bloqueio na emissão e na e-Fatura), código TEU proposto, IVA das compras para o gasto, salários sem INPS da entidade, sem aviso de IVA, sem IRPC e sem indicador de IVA no Painel.
- Próximo: v0.18.0, cálculo, lançamento e prazos do TEU.

## Feito — versão 0.18.0 (REMPE, fase 2: TEU)

Fase 2 do plano do REMPE ([docs/26](26-rempe.md)), sem mudar o esquema (v18).
- `src/Teu.php`: TEU por trimestre (volume de negócios antes de descontos, notas de crédito, incentivo POS, reduções do início de atividade, micro isenta pelo ano anterior), lançamento 681/2441 com correção por estorno, pagamento.
- Ecrã "Apuramento do TEU" com os dados do REMPE (certidão, constituição, POS) e a declaração anual da micro isenta; prazos no Calendário; "TEU do trimestre" no Painel.
- Pacote de regras `cv-rempe` (taxa, isenção, reduções, POS), só visível a empresas REMPE.
- Próximo: mapa do Modelo 107, livros e fornecedores REMPE.

## Feito — versão 0.19.0 (Código das Sociedades, fase 2: capital, reservas e lucros)

Fase 2 da [análise do CC e do CSC](25-codigo-comercial-sociedades.md) (pontos 6, 8, 9, 10, 11, 12, 13 e 28), esquema v19.
- `src/Partners.php`: tabela `partners` (sócios com quota ou ações, realizado, entrada e saída), cada sócio ligado a um terceiro marcado como parte relacionada (`third_parties.related`); avisos dos arts. 176.º, 185.º, 228.º, 237.º e 238.º; capital pela contabilidade (51; 261 + 262) e operações de capital (subscrição, realização, incorporação de reservas) que atualizam os dados legais; movimentos com partes relacionadas e "falta documento escrito" na unipessoal (art. 230.º).
- `src/Profits.php`: aplicação de resultados (`profit_allocations`) depois de fechar N e abrir N+1: prejuízos transitados (41.º), reserva legal (184.º, 254.º), limite do art. 40.º, dividendo mínimo (183.º, 252.º) com a cláusula ou deliberação quando fica abaixo; lançamento 56 → 551 / 552 / 264 por sócio; anular por estorno.
- Dividendos por pagar no Calendário e na notificação (30 dias, regra `dividend_due_days`).
- Plano de contas: 253, 262, 263, 265 (migração só acrescenta, a confirmar com o contabilista).
- Pacote `cv-sociedades-2019` com mais 9 regras (frações da reserva legal, dividendo mínimo e prazo, quota e ação mínimas, diferimento das entradas).
- Ecrã "Sócios, capital e lucros" (Contabilidade, só para sociedades) e a marca "sócio ou parte relacionada" na ficha do terceiro.
- Próximo: fase 3 (Balanço com N-1, pacote de contas com Anexo, relatório de gestão legal, ata).

## Próximo — validação (antes de qualquer cliente real)

| Tarefa | Porquê |
|--------|--------|
| Rever plano de contas, balanço e DR com contabilista certificado (OPACC) | Os mapeamentos são uma primeira versão |
| Validar a exportação SAF-T no SAFTPRO (saft.efatura.cv) | O ficheiro já cumpre o XSD 1.01_01; falta a validação de negócio da DNRE |
| Recolher SAF-T reais e anonimizados do Primavera, PHC, Sage e exportações do Vendus | Os testes usam um ficheiro sintético |
| Rever os termos de utilização e a licença com um jurista (decidido: AGPL-3.0 na aplicação, Apache-2.0 nas bibliotecas de e-Fatura e SAF-T) | Necessário antes de divulgar |
| Gerar as chaves de assinatura das atualizações e o ambiente "assinatura" no GitHub ([docs/22](22-atualizacoes-e-notificacoes.md)) | Sem elas, nenhuma instalação recebe atualizações |
| Piloto com 2 ou 3 gabinetes de contabilidade | Validar fluxos reais |
| Homologação da e-Fatura com conta de teste e Middleware instalado | Confirmar a resposta do serviço e o fluxo completo de envio |

## Fase 2 — e-Fatura e faturação (depende da DNRE)

A geração dos DFE e o envio pelo Middleware existem desde a v0.5. Falta a homologação com credenciais de teste e o resto da fase:


- Descarga automática dos DFE recebidos (`GET /v1/dfe` pelo Middleware), em vez de importar o ficheiro descarregado à mão.
- Requer: documentação técnica e credenciais de teste da DNRE; certificado digital.

## Fase 3 — produto

- Versão portátil feita (v0.7): pasta com PHP incluído e lançador "Abrir IDEIA", sem instalação. Falta assinar os binários (Windows SmartScreen, macOS Gatekeeper) para não aparecer o aviso na primeira abertura.
- Cópias `.ideia` encriptadas (AES-256-GCM) feitas na v0.9.1. O ficheiro de trabalho continua em claro (ver [13-avaliacao-qualidade](13-avaliacao-qualidade.md)).
- Migrações de esquema automáticas e testadas.
- Módulos: centros de custo (campo `cost_center` já existe), declarações (Modelo 1B, IUR/IRPC) com exportação, tabelas de retenção de IRPS.
- Resolvidos na v0.11.1 (relatório de testes): A7, N4/H4, N5, D3, N10, N11 e N6 (ver [BUG_REPORT_2026-11-29_avisos](BUG_REPORT_2026-11-29_avisos.md)). Ainda abertos: descrição dos motivos do art.º 65.º do CIVA nas notas de crédito (precisa do texto legal), juros de mora numa ND com conta própria (N8), nota de crédito sobre despesa paga (N7), fatura na venda de imobilizado (H11), ficha do bem a partir da fatura (E1), dígito de controlo do NIF (sem algoritmo oficial conhecido).
- Sincronização opcional de cópias para uma pasta na cloud escolhida pelo utilizador.

## Melhorias técnicas conhecidas

- PMP mostra valores baixos quando os fornecedores estão todos pagos (correto, mas a aproximação CMVMC+FSE deve ser revista).
- "Financiamentos obtidos" (25) está todo no passivo não corrente; separar curto e longo prazo.
- Tabelas largas em ecrãs pequenos (ex.: IVA por terceiro) deslocam-se na horizontal; considerar vista compacta.

## Feito — versão 0.20.0 (Pessoal e Código Laboral, fase B1: feriados, faltas e horas extra)

Fase B1 e ponto 1 do [plano da fase 2 do Pessoal](24-pessoal-fase2-plano.md), esquema v20. Ver [docs/18](18-fiscalidade-e-pessoal.md#fase-b1-do-código-laboral-v020-esquema-v20-feriados-faltas-e-horas-extra).
- Feriados com histórico (nada se apaga; consulta numa data passada) e lista sugerida gravada só a pedido; calendário de trabalho da empresa por versões e feriados em que a empresa trabalha.
- Prazos legais (salários, INPS, IRPS) com os feriados gravados, guardados no lançamento.
- Registo de faltas (art. 186.º, licenças parentais), baixa com os 3 dias pagos e o complemento (art. 211.º), horas extra com o tipo de dia do calendário e os acréscimos (arts. 207.º a 209.º); tudo pelo valor-hora do art. 210.º e com os avisos dos limites.
- Acerto no mês seguinte para registos de um mês já lançado; recalcular só os registos em aberto quando um feriado muda.
- Assistente do Pessoal com os passos "Horário e acréscimos" e "Feriados".
- Próximo no Pessoal: fase B2 (saldo de férias e 13.º mês).

## Feito — versão 0.21.0 (Código Comercial e das Sociedades, fase 3: prestação de contas)

Fase 3 da [análise do CC e do CSC](25-codigo-comercial-sociedades.md) (pontos 15, 16, 17, 18 e 20), sem mudar o esquema.
- Balanço com a coluna do exercício anterior (`reports.balance` devolve `previous`).
- `src/AccountsPack.php`: gerência ou administração (`company_managers`, com cargo, datas e ligação opcional ao trabalhador), textos do Anexo e do relatório de gestão por ano (`contas_textos`), estado do que falta.
- Pacote de contas para imprimir (`contas.print`): capa, Balanço e DR com N-1, Anexo (identificação, referencial, políticas, imobilizado 41–45, inventários, Estado, capital próprio e aplicação do ano anterior, pessoal médio e remuneração dos órgãos sociais, partes relacionadas, notas de texto), relatório de gestão com os pontos do art. 72.º (ou "relatório da atividade" no empresário individual), local, data e assinaturas, com a razão de quem não assina; "Rascunho" enquanto o ano não estiver fechado.
- Modelo de ata (`contas.minutes`): aprovação das contas e da aplicação de resultados, ou decisão do sócio único (art. 230.º).
- Ecrã "Prestação de contas" (Dados e configuração e "Preparar" em Exercícios). O antigo relatório de gestão chama-se agora "Relatório de atividade (indicadores)".
- Modelo das notas do Anexo a validar com contabilista certificado.
- Próximo: fase 4 (arquivo do ano, revisão legal de contas nas Lda, subcontas a confirmar).

## Feito — versão 0.22.0 (Pessoal e Código Laboral, fase B2: férias, 13.º mês e importação)

Fase B2 e pontos 2 e 7 do [plano da fase 2 do Pessoal](24-pessoal-fase2-plano.md), esquema v21. Ver [docs/18](18-fiscalidade-e-pessoal.md#fase-b2-do-código-laboral-v022-esquema-v21-férias-13º-mês-e-importação).
- Saldo de férias por trabalhador e ano (arts. 52.º a 56.º): direito com as regras do ano de admissão e dos contratos curtos, transitado, gozado, marcado, acertos, faltas trocadas por férias (art. 191.º), dias em dinheiro (art. 54.º) e dias devolvidos por doença (art. 61.º), com avisos.
- Ecrã "Férias e 13.º mês" com o mapa de férias do ano, Excel e impressão.
- 13.º mês proposto no processamento pela assiduidade (art. 206.º) e férias da saída propostas no último processamento (art. 62.º).
- Importar trabalhadores e saldos de férias de Excel ou CSV, com correspondência de colunas guardada e pré-visualização.
- Próximo no Pessoal: fase C (mapa anual por trabalhador e fecho do mês).

## Feito — versão 0.23.0 (Pessoal fase C: mapa anual e fecho do mês)

Fase C e pontos 3 e 6 do [plano da fase 2 do Pessoal](24-pessoal-fase2-plano.md), esquema v22. Ver [docs/18](18-fiscalidade-e-pessoal.md#fase-c-v023-esquema-v22-mapa-anual-e-fecho-do-mês).
- Mapa anual por trabalhador e mês (só lançados), conferido com as contas 242, 245 e 231 do diário SAL; Excel com uma folha por trabalhador; declaração de rendimentos e retenções para imprimir ou enviar.
- Fecho do mês com marcação automática (vendas, avenças, bancos, salários, INPS e IRPS, IVA), à mão com nota e itens da empresa.
- Próximo no Pessoal: fase D (horário por trabalhador), quando for pedida; validação das regras com o contabilista.

## Feito — versão 0.23.1 (testes do contabilista com duas empresas)

- 56 cenários de um contabilista com uma empresa no REMPE e outra em contabilidade organizada, testados no código (`CenariosDoisRegimesTest`) e no browser (`cenarios-dois-regimes.mjs`). Ver [docs/09](09-testes.md).
- Correções: fatura com o motivo 20 recusada depois de sair do REMPE; nota de débito com o cliente da fatura; a data de hoje no browser passa a ser a de Cabo Verde (antes UTC: entre as 23h e a meia-noite a fatura nova vinha com data futura e era recusada).
- Por decidir: fechar o exercício antes de 31/12 (hoje é aceite); APIs de gravação que substituem todos os campos (ficha do TEU, compras).

## Feito — versão 0.24.0 (regime jurídico da fatura eletrónica, DL 79/2020)

- Os 6 pontos da análise do DL 79/2020, com o esquema v23. Ver [e-Fatura](15-efatura.md#regime-jurídico-da-fatura-eletrónica-dl-792020-v024).
- XML enviados, assinados e recebidos guardados sem alterações (art. 10.º e 11.º); empresa só de leitura com a integridade quebrada até ao relato técnico do produtor (art. 9.º); envio à e-Fatura ao emitir (art. 7.º); manifestação das notas de crédito (art. 8.º); documentação técnica por versão em `docs/tecnica/` (art. 9.º); dados a comunicar à DNRE (art. 13.º).
- A confirmar na homologação: o caminho do XML assinado no Middleware (`/v1/dfe/xml/{IUD}`). Fica para quando um cliente precisar: vários estabelecimentos com séries próprias.

## Feito — versão 0.24.1 (submenus do Pessoal)

- O Pessoal deixa de ser uma entrada única no menu lateral: tem submenus (Trabalhadores e salários, Faltas e horas extra, Férias e 13.º mês, Mapa anual, Simulador de custo, Importar trabalhadores) e o menu de contexto no topo aparece em todos os seus ecrãs, incluindo o processamento de um mês. Os botões que levavam a esses ecrãs saíram da página do Pessoal.

## Feito — versão 0.25.0 (avaliação de qualidade do projeto e dos módulos, estatísticas do Pessoal)

- Avaliação em 12 categorias e por módulo, com correções até todas ficarem em 9,5 ou mais. Relatório em [Avaliação de qualidade](13-avaliacao-qualidade.md#projeto-e-módulos-até-95-v0250-12122026).
- Esquema v24: a base de dados recusa alterar ou apagar lançamentos validados e documentos emitidos; índices nas chaves estrangeiras.
- Estatísticas → Pessoal: custo com pessoal, efetivo, custo por função, absentismo, horas extra e quadro de pessoal.
- Ajuda "?" em todos os ecrãs; páginas para imprimir sem script inline; dados de tipo errado recusados pela API; um ecrã que demora a carregar já não tapa o ecrã seguinte.
- Corrigido: o motivo de contingência "Outro motivo" (0) ia para a e-Fatura como 4; terceiro criado sem tipo dava erro interno.
- CI de qualidade (PHPStan, ESLint, PHP 8.0 e 8.4, cobertura, percurso de ecrãs com axe, XSS e fuzz da API).

## Feito — versão 0.26.0 (assistente de arranque, pesquisa global e manutenção)

- Assistente de arranque: abre depois de criar uma empresa e guia em 6 passos (dados da empresa, regime e trabalhadores, parâmetros fiscais com os valores publicados, ponto de partida com saldos de abertura em rascunho ou importação, séries e primeiro artigo, concluir). Volta-se a ele no Painel enquanto não estiver concluído.
- Pesquisa global na barra do topo e com Ctrl+K (⌘K no Mac): clientes e fornecedores, documentos de venda e compra, artigos, contas, lançamentos, trabalhadores (com acesso ao Pessoal) e ecrãs; sem acentos e também por valor.
- Manutenção: a API (um `switch` de mais de 1000 linhas) foi dividida em `src/Routes/`, um ficheiro por módulo, com as permissões marcadas junto de cada ação (ver [API](06-api.md#organização-do-código-das-ações-v026)); sem mudança de comportamento (286 ações, fuzz e percurso sem falhas).
- Atualizações: testes de ponta a ponta numa instalação descartável (cobertura de 47% para 86%); a cópia antes de atualizar passa a dizer que um ficheiro está estragado em vez de falar de uma gravação demorada.

## Feito — versão 0.30.0 (importação do Vendus)

- Clientes, artigos, faturas, faturas-recibo, talões, notas de crédito e recibos do Vendus pela API (só leitura), com números, datas e IUD originais e sem envio à e-Fatura; comparação mês a mês e das faturas por receber. Ver [31](31-importacao-vendus.md).
- Próximo: faturas de fornecedores e saldos iniciais dos clientes.

## Feito — versão 0.31.0 (chave do Vendus e guia no programa)

- Opção para guardar a chave da API do Vendus neste computador, encriptada e fora do ficheiro da empresa e das cópias; guia da importação na Ajuda. Ver [31](31-importacao-vendus.md#chave-guardada-neste-computador).

## Próximo — telemóvel

- Proposta (por decidir): aplicação web instalável (PWA) a partir do modo servidor ou da rede local, com ecrãs de consulta e faturação rápida pensados para o telemóvel. Uma app nativa só faz sentido depois, se houver procura.

## Feito — versão 0.32.0 (compras por folha)

- Importar faturas de fornecedores e despesas de uma folha Excel/CSV, nacionais e estrangeiras: IVA misto, moeda e câmbio, pagamento, fornecedores criados e repetidas saltadas. Ver [07](07-importacao-exportacao.md#compras-e-despesas-importpurchasesheet-v032).

## Feito — versão 0.33.0 (orçamentos e pró-formas do Vendus)

- A importação do Vendus traz também os orçamentos e as faturas pró-forma, associados às faturas, sem mexer nas contas; numa empresa já importada, repetir a importação acrescenta só os que faltam. Ver [31](31-importacao-vendus.md#o-que-entra).

## Feito — versão 0.34.0 (categorias dos artigos do Vendus)

- **Categorias do Vendus** (pedido de 22/12/2026): passam a tipos de artigo, também nos artigos já importados. Ver [31](31-importacao-vendus.md).

## Feito — versão 0.35.0 (Balanço com anos por fechar)

- **Balanço** (pedido de 23/12/2026): soma os anos anteriores ainda sem abertura, como o Painel, com uma nota a dizer quais. Vale também para as contas anuais e o seu Anexo, o aviso de perda de metade do capital e o limite dos lucros a distribuir.

## Feito — versão 0.35.1 (Balanço depois do apuramento do IVA)

- **Balanço**: depois do apuramento do IVA, o ativo e o passivo do Estado ficavam ambos inflacionados pelo IVA já apurado, por as contas 24 se separarem por cliente e fornecedor. Passam a contar só por conta.

## Feito — versão 0.36.0 (salários que já estão na contabilidade)

- **Pessoal** (pedido de 23/12/2026): o processamento de um mês que já tem salários na contabilidade, lançados à mão ou importados, mostra um aviso com os lançamentos encontrados, e a confirmação de "Lançar" repete-o. Não impede o lançamento. Ver [18](18-fiscalidade-e-pessoal.md).

## Feito — versão 0.36.1 (ficheiros temporários no XAMPP do Mac)

- **Ficheiros temporários** (`src/TempFile.php`): no Apache do XAMPP do Mac, a pasta temporária do PHP pode não aceitar escrita. A importação de trabalhadores em Excel, os ZIP (DPR, documentos, e-Fatura e recebidos) e as cópias encriptadas falhavam. Passam a usar, nesse caso, a pasta `temp` dentro da pasta de dados, e o ficheiro é apagado logo a seguir.

## Feito — versão 0.37.0 (recibos de meses já lançados)

- **Pessoal** (pedido de 23/12/2026): importar os recibos por trabalhador de meses cujos salários já estão na contabilidade. Ficam como histórico, para os recibos, o mapa anual e as declarações, sem criar nem alterar lançamentos. Ver [18](18-fiscalidade-e-pessoal.md).

## Feito — versão 0.37.1 (Fecho do mês com recibos importados)

- **Fecho do mês**: nos meses de histórico do Pessoal, os salários e a entrega do INPS e do IRPS apareciam como feitos sem o programa saber se estavam pagos. Passam a pedir confirmação à mão.
