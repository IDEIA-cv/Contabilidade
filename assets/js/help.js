// Ajuda contextual: botão "?" ao lado do título dos ecrãs contabilísticos, que abre um painel com
// para que serve o ecrã, os passos habituais e os termos técnicos explicados em linguagem corrente.
// O texto é estático (sem dados do utilizador), por isso não precisa de escape.

export const HELP = {
  lancamentos: {
    title: 'Lançamentos',
    what: 'Lista todos os registos contabilísticos do exercício. Cada lançamento tem pelo menos duas linhas: o total a débito tem de ser igual ao total a crédito (partidas dobradas).',
    steps: [
      'Clique em "Novo lançamento", escolha o diário, a data e a descrição.',
      'Em cada linha indique a conta e o valor a débito ou a crédito. A diferença aparece em baixo e tem de ficar a zero.',
      'Guarde como rascunho se ainda não tem a certeza; valide quando estiver correto.',
      'Um lançamento validado já não se altera. Para corrigir, abra-o e use "Estornar": é criado e validado um lançamento inverso, com a mesma data.',
    ],
    terms: [
      ['Débito / Crédito', 'Os dois lados de cada movimento. Em regra, débito aumenta ativos e gastos; crédito aumenta passivos, capital e rendimentos.'],
      ['Diário', 'Agrupa lançamentos do mesmo tipo (vendas, compras, bancos, operações diversas) e dá-lhes numeração própria.'],
      ['Rascunho', 'Lançamento ainda editável, que não entra nos relatórios.'],
      ['Estorno', 'Lançamento igual ao original com débitos e créditos trocados, que o anula sem apagar o histórico.'],
    ],
  },
  lancamento: {
    title: 'Editor de lançamento',
    what: 'Aqui regista ou consulta um lançamento. Só é possível validar quando o total a débito é igual ao total a crédito.',
    steps: [
      'Escreva o código da conta ou parte do nome e escolha da lista. Só as contas de movimento (sem subcontas) aceitam valores.',
      'Enter na última linha acrescenta outra. Depois de guardar pode juntar o documento de suporte (fatura, recibo) como anexo.',
      'Se a conta tiver IVA (2432 dedutível, 2433 liquidado), confirme o valor do imposto numa linha própria.',
    ],
    terms: [
      ['Conta de movimento', 'Conta do último nível do plano, onde se lançam valores. As contas acima dela só somam.'],
      ['Período bloqueado', 'Meses que o contabilista bloqueou em Exercícios e fecho: não aceitam novos lançamentos.'],
    ],
  },
  contas: {
    title: 'Plano de contas',
    what: 'Lista as contas da contabilidade, organizadas por classes do SNCRF (1 Meios financeiros, 2 Contas a receber e a pagar, 3 Inventários, 4 Investimentos, 5 Capital, 6 Gastos, 7 Rendimentos, 8 Resultados).',
    steps: [
      'Para criar uma subconta, use um código que comece pelo da conta-mãe (ex.: 1211 debaixo de 121).',
      'O código só pode ter algarismos e não pode repetir uma conta existente.',
      'Uma conta que já tem movimentos não pode receber subcontas: crie as subcontas antes de lançar.',
    ],
    terms: [
      ['SNCRF', 'Sistema de Normalização Contabilística e de Relato Financeiro, em vigor em Cabo Verde.'],
      ['Natureza devedora / credora', 'Lado onde a conta costuma ter saldo: ativos e gastos são devedores; passivos, capital e rendimentos são credores.'],
    ],
  },
  terceiros: {
    title: 'Clientes e fornecedores',
    what: 'Ficha de cada entidade com quem a empresa trabalha. O NIF é usado nas faturas, no IVA, no SAF-T e na e-Fatura.',
    steps: [
      'Crie o cliente ou fornecedor com nome e NIF (9 dígitos). O mesmo NIF não pode existir duas vezes.',
      'Abra a ficha para ver o extrato de conta corrente: faturas, pagamentos e saldo.',
    ],
    terms: [
      ['NIF', 'Número de Identificação Fiscal atribuído pela DNRE.'],
      ['Conta corrente', 'Contas 211 (clientes) e 221 (fornecedores): o que lhe devem e o que deve.'],
    ],
  },
  reconciliacao: {
    title: 'Reconciliação bancária',
    what: 'Compara o extrato do banco com os movimentos lançados na conta bancária (12x) e mostra o que falta de cada lado.',
    steps: [
      'Escolha a conta bancária e importe o extrato em CSV (descarregue o modelo se o formato do seu banco não for reconhecido).',
      'Em "Pendentes", o programa propõe pares com o mesmo valor e datas próximas. Confirme cada par.',
      'O que só está no banco (comissões, juros) lança-se com "Criar lançamento" a partir da linha do extrato; o que só está na contabilidade fica à espera do banco.',
      'O "Mapa" mostra o saldo do banco, o da contabilidade e a explicação da diferença.',
    ],
    terms: [
      ['Conciliado', 'Movimento do banco ligado ao lançamento correspondente.'],
      ['Diferença de reconciliação', 'Valor que ainda não está explicado; no fim deve ser zero.'],
    ],
  },
  imobilizado: {
    title: 'Imobilizado',
    what: 'Bens que a empresa usa durante vários anos (equipamentos, viaturas, edifícios, programas). O custo é repartido pelos anos de vida útil através das depreciações (bens físicos) e amortizações (bens intangíveis).',
    steps: [
      'Crie o bem com a data de aquisição, o valor e a categoria. A categoria sugere a conta e a taxa anual; confirme a taxa com o contabilista.',
      'No fim do ano, lance as depreciações do exercício: o programa calcula pelo método das quotas constantes.',
      'Quando vender ou deitar fora um bem, registe o abate: as depreciações acumuladas saem e o ganho (788) ou a perda (688) é lançado.',
    ],
    terms: [
      ['Quotas constantes', 'O mesmo valor de depreciação em cada ano: valor do bem × taxa anual.'],
      ['Valor líquido', 'Valor de aquisição menos depreciações acumuladas.'],
      ['Abate', 'Saída do bem da empresa (venda, perda ou fim de vida).'],
    ],
  },
  'relatorios/balancete': {
    title: 'Balancete',
    what: 'Para cada conta mostra o total a débito, o total a crédito e o saldo, no período escolhido. É o primeiro controlo: os totais de débito e de crédito têm de ser iguais.',
    steps: [
      'Escolha os meses e, se quiser um resumo, o nível (1 = classes, 2 = contas de dois algarismos, …).',
      'Clique numa conta para ver o extrato com todos os movimentos.',
    ],
    terms: [['Saldo devedor / credor', 'Diferença entre débitos e créditos; devedor se os débitos são maiores.']],
  },
  'relatorios/razao': {
    title: 'Extrato de conta (razão)',
    what: 'Todos os movimentos de uma conta, por ordem de data, com o saldo acumulado depois de cada um.',
    steps: ['Escreva o código da conta (ex.: 121 para o banco) e escolha os meses.', 'Clique no número do lançamento para o abrir.'],
    terms: [['Saldo inicial', 'Saldo da conta antes do primeiro mês escolhido (inclui a abertura do exercício).']],
  },
  'relatorios/diario': {
    title: 'Diário',
    what: 'Os lançamentos validados por ordem cronológica, com todas as linhas. É o registo oficial que pode imprimir ou exportar.',
    steps: ['Filtre por diário (vendas, compras, bancos…) e pelos meses.'],
    terms: [],
  },
  'relatorios/balanco': {
    title: 'Balanço',
    what: 'Fotografia da empresa numa data: o que tem (ativo), o que deve (passivo) e o que pertence aos sócios (capital próprio). O ativo é sempre igual ao passivo mais o capital próprio.',
    steps: ['Escolha o mês: o balanço mostra a situação no último dia desse mês.', 'Com anos anteriores por fechar, os saldos deles já estão somados e uma nota diz que anos são.', 'Exporte para Excel ou imprima para o dossiê fiscal.'],
    terms: [
      ['Ativo corrente / não corrente', 'Corrente: dinheiro e o que se converte em dinheiro dentro de um ano. Não corrente: imobilizado e investimentos de longo prazo.'],
      ['Capital próprio', 'Capital realizado, reservas e resultados acumulados, incluindo o resultado do ano.'],
    ],
  },
  'relatorios/dr': {
    title: 'Demonstração dos resultados',
    what: 'Mostra se a empresa ganhou ou perdeu dinheiro no período: rendimentos (classe 7) menos gastos (classe 6), agrupados por natureza.',
    steps: ['Escolha os meses. O resultado líquido deve coincidir com o do balanço na mesma data.'],
    terms: [
      ['CMVMC', 'Custo das mercadorias vendidas e das matérias consumidas. Só fica certo depois do apuramento do inventário (Exercícios e fecho).'],
      ['EBITDA', 'Resultado antes de depreciações, juros e impostos.'],
    ],
  },
  iva: {
    title: 'Apuramento do IVA',
    what: 'Calcula o IVA a pagar ou a recuperar no período: IVA liquidado nas vendas (2433) menos IVA dedutível nas compras (2432), mais regularizações (2434).',
    steps: [
      'Escolha o mês (ou o trimestre) e confira os valores com a declaração periódica.',
      'Clique em "Lançar apuramento": os saldos passam para a conta 2436 (IVA a pagar) ou 2437 (IVA a recuperar).',
      'Cada período só pode ser apurado uma vez. Para refazer, estorne o lançamento do apuramento e lance de novo.',
    ],
    terms: [
      ['IVA liquidado', 'Imposto cobrado aos clientes nas faturas emitidas.'],
      ['IVA dedutível', 'Imposto pago aos fornecedores que pode ser descontado.'],
      ['Crédito de IVA', 'Quando o dedutível é maior que o liquidado: fica a recuperar no período seguinte ou por reembolso.'],
    ],
  },
  teu: {
    title: 'Apuramento do TEU',
    what: 'Calcula o Tributo Especial Unificado das empresas no REMPE: 4% do volume de negócios de cada trimestre, sem deduzir descontos. Substitui o IRPC, o IVA e o INPS da entidade patronal.',
    steps: [
      'Preencha primeiro os "Dados do REMPE": certidão da Pró-Empresa, data de constituição (para a redução dos 2 primeiros anos) e a adesão ao incentivo POS, se for o caso.',
      'Confirme a taxa e as reduções em Empresa e cópias → Parâmetros fiscais (regras publicadas a confirmar).',
      'Depois do fim do trimestre, clique em "Lançar": o TEU vai para a conta 2441 (TEU a pagar). Se faturar ou anular depois, aparece "Valor mudou" e "Corrigir lançamento".',
      'Pague até ao último dia útil de abril, julho, outubro ou janeiro e registe o pagamento em "Pagar".',
    ],
    terms: [
      ['Volume de negócios', 'Vendas e serviços faturados no trimestre, antes de descontos e sem IVA, menos as notas de crédito.'],
      ['Micro isenta', 'Micro empresa com volume de negócios anual até 1.000.000$: não paga TEU, mas entrega em janeiro a declaração anual.'],
      ['Incentivo POS', 'Durante 2 anos, o volume de negócios baixa 25% nos trimestres em que mais de 80% foi recebido por cartão.'],
    ],
  },
  exercicios: {
    title: 'Exercícios e fecho',
    what: 'Gere os anos contabilísticos: abrir, bloquear meses, apurar o inventário, fechar o ano e abrir o seguinte com os saldos transportados.',
    steps: [
      'Ao longo do ano, bloqueie os meses já entregues às Finanças para que ninguém mexa neles.',
      'Antes do fecho: valide os rascunhos, lance as depreciações e faça o apuramento do inventário (a conta 31 tem de ficar a zero).',
      'Feche o exercício: os gastos e rendimentos passam para resultados (811 → 818) e o ano fica bloqueado.',
      'Abra o exercício seguinte: os saldos do balanço são transportados e o resultado passa para resultados transitados (56).',
    ],
    terms: [
      ['Exercício', 'Período contabilístico, normalmente de janeiro a dezembro.'],
      ['Apuramento de resultados', 'Lançamento de fecho que salda as classes 6 e 7 e mostra o lucro ou prejuízo.'],
    ],
  },
  importar: {
    title: 'Importar e exportar',
    what: 'Traz dados de outros programas (SAF-T do Primavera, PHC, Sage, ou folhas CSV/Excel) e exporta o SAF-T para as Finanças.',
    steps: [
      'Escolha o ficheiro: aparece primeiro uma pré-visualização com o que vai ser criado.',
      'Se houver erros, nada é gravado; corrija o ficheiro e tente de novo.',
      'Para importar faturas de fornecedores, escolha o tipo "Compras e despesas" e use o modelo: uma linha por documento, em CVE ou noutra moeda com o câmbio. As que já estiverem registadas são saltadas.',
      'Para exportar o SAF-T, escolha o exercício e o tipo (C contabilidade, F faturação) e valide antes de enviar.',
    ],
    terms: [['SAF-T CV', 'Ficheiro normalizado (XML) com a contabilidade ou a faturação, exigido pela DNRE.']],
  },
  'importar/vendus': {
    title: 'Importar do Vendus',
    img: ['assets/img/ajuda/importar-vendus.png', 'Comparação dos totais dos dois programas, mês a mês (dados fictícios).'],
    what: 'Copia a faturação do Vendus para esta empresa e compara os totais dos dois programas, mês a mês. O programa só lê do Vendus: nunca cria, altera ou anula nada lá.',
    steps: [
      'Use primeiro uma empresa de teste: os documentos importados ficam lançados na contabilidade e não se apagam.',
      'No topo do programa, escolha o exercício (ano) a importar. Se não existir, crie-o em Exercícios e fecho.',
      'Copie a chave da API no Vendus (APPS > API) e cole-a no ecrã. Se for importar mais vezes, marque "Guardar a chave neste computador"; senão, volta a ser pedida quando sair do ecrã.',
      'Carregue em "Ligar ao Vendus" e confirme o nome e o NIF da conta. Depois carregue em "Importar" e deixe o ecrã aberto até acabar.',
      'Comece por janeiro. Se bater certo, importe o resto do ano. Não salte meses: um recibo só se liga a uma fatura que já esteja importada. Para vários anos, comece pelo mais antigo e mude o exercício no topo. Pode repetir: o que já entrou não entra outra vez.',
      'Veja a comparação: a verde o que está igual, a vermelho o que falta ou é diferente, com o motivo de cada documento.',
    ],
    terms: [
      ['O que vem do Vendus', 'Clientes, artigos com a sua categoria (aqui, tipo de artigo), faturas, faturas-recibo, talões, notas de crédito e de débito e recibos, com o número e a data originais e já lançados na contabilidade. Também vêm os orçamentos e as pró-formas, ligados às faturas que deles nasceram; não mexem nas contas e podem converter-se em fatura. Não vêm compras, fornecedores nem guias.'],
      ['Importado com aviso', 'O documento entrou, mas há algo a rever. O mais comum é um recibo de uma fatura anterior ao período importado: fica na conta do cliente, sem fatura.'],
      ['Chave da API', 'Palavra-passe que deixa outro programa ler os seus dados do Vendus. Não a partilhe nem a envie por mensagem. Se a guardar, fica encriptada só neste computador, fora do ficheiro da empresa e das cópias; apaga-se em "Esquecer a chave".'],
      ['Por receber', 'Valor das faturas ainda não pagas. Compare com a data de fim no dia de hoje: um recibo posterior ao período conta no Vendus e aqui ainda não.'],
    ],
  },
  pessoal: {
    title: 'Pessoal',
    what: 'Fichas dos trabalhadores, processamento mensal dos salários (INPS, IRPS, recibos), lançamento na contabilidade e entrega ao Estado do INPS e do IRPS até ao dia 15 do mês seguinte.',
    steps: [
      'Uma vez: em Empresa e cópias → Parâmetros fiscais, carregue em "Preencher com os valores publicados", confirme com o contabilista e guarde (taxas de INPS, tabela de retenção de IRPS e salário mínimo).',
      'Registe cada trabalhador com o vencimento base e os abonos fixos (alimentação, transporte…). Os avisos mostram o que falta (NIF, n.º de INPS) ou vencimentos abaixo do salário mínimo.',
      'Ao longo do mês: registe as ausências e as horas extra em "Faltas e horas extra". Entram sozinhas no processamento, pelo valor-hora (art. 210.º do Código Laboral).',
      'Todos os meses: "Novo processamento", acrescente subsídios ou outros abonos, confira e "Lançar na contabilidade". Uma falta registada depois de lançar entra no mês seguinte como acerto.',
      'Se começar a usar o Pessoal a meio, não processe meses cujos salários já estão na contabilidade: contavam a dobrar. O programa avisa quando encontra salários lançados à mão ou importados nesse mês.',
      'Registe o pagamento dos salários e, até ao dia 15 do mês seguinte, o pagamento do INPS e do IRPS no cartão "Obrigações do dia 15".',
      'Férias: em "Férias e 13.º mês" marque as férias de cada um e veja o saldo e o mapa do ano. Numa empresa que já existia, comece pelo "Saldo inicial" de cada trabalhador (ou importe-o com "Importar").',
      'Em dezembro (se a empresa paga o 13.º mês) e no mês em que alguém sai, use "Propor 13.º mês" e "Propor férias da saída" no processamento em rascunho.',
      'No fim do ano: o "Mapa anual" junta os rendimentos e retenções de cada trabalhador, confere-os com a contabilidade e dá a declaração de cada um para imprimir ou enviar.',
      'Todos os meses, depois de lançar: em "DPR (XML)" exporte a Declaração Periódica de Rendimentos (folha de rosto, anexo de salários e, quando houver retenções, anexos de fornecedores e de clientes) e carregue o ZIP no Porton di Nos Ilha até ao dia 15. Precisa da repartição de finanças nos dados da empresa e do NIF de cada trabalhador.',
    ],
    terms: [
      ['Tabela de retenção', 'Fórmula do IRPS para trabalho dependente: taxa × rendimento mensal − parcela a abater, por escalão.'],
      ['Retenção autónoma', 'Os subsídios de férias e de Natal e os prémios pagam IRPS à parte, cada um pela sua fórmula, sem se somarem ao salário do mês (o que daria um escalão mais alto).'],
      ['DPR', 'Declaração Periódica de Rendimentos: as retenções do mês (salários e, quando houver, fornecedores), entregue em XML no Porton di Nos Ilha. O Natal, o prémio e as férias vão em linhas próprias (períodos 13, 14 e 15).'],
      ['Base de incidência', 'Parte do ilíquido sobre a qual se calcula o INPS ou o IRPS; depende dos abonos que contam para cada um.'],
      ['FOS', 'Folha de remunerações entregue ao INPS com as contribuições de cada trabalhador.'],
      ['Valor-hora', 'Retribuição mensal (base e abonos regulares) × 12 ÷ (52 × horas semanais). Serve para as faltas e as horas extra.'],
      ['Feriados', 'Gravados em Calendário → Feriados e dias de trabalho. Contam para os prazos legais e para os dias de falta; alterar um feriado não muda o que já foi lançado.'],
      ['Saldo de férias', 'Transitado do ano anterior + direito do ano (22 dias úteis, vencidos a 1 de janeiro; regras próprias no ano de admissão) + acertos − gozado − marcado − faltas trocadas − dias pagos em dinheiro. Máximo de 44 dias acumulados (art. 56.º).'],
      ['Trocar por férias', 'A pedido do trabalhador, uma falta que desconta passa a dias de férias e deixa de descontar, até 1/3 das férias do ano (art. 191.º).'],
      ['13.º mês', 'Não é obrigatório. Se a empresa o paga, depende das faltas nos 12 meses: até 3 100%, 4 a 6 75%, 7 a 10 50%, mais de 10 nada; injustificadas contam a dobrar (art. 206.º).'],
    ],
  },
  arranque: {
    title: 'Assistente de arranque',
    what: 'Os primeiros passos de uma empresa nova, um de cada vez: dados que aparecem nos documentos, regime e trabalhadores, parâmetros fiscais, ponto de partida (empresa nova, saldos de abertura ou importação) e faturação.',
    steps: [
      'Abre sozinho depois de criar uma empresa. Pode voltar a ele no Painel, separador "Notificações", em "Primeiros passos", até o concluir.',
      'Cada passo grava ao carregar em "Guardar e continuar". "Saltar este passo" e "Fazer mais tarde" não apagam nada.',
      'Nos parâmetros fiscais, "Preencher com os valores publicados" põe as taxas em vigor (com a fonte). Confirme-as antes de guardar.',
      'Os saldos de abertura ficam num lançamento em rascunho no diário de abertura: o contabilista confere e valida em Lançamentos.',
    ],
    terms: [['Saldos de abertura', 'O que a empresa tinha e devia no primeiro dia do exercício (caixa, bancos, clientes, fornecedores, capital). Os débitos têm de igualar os créditos; a diferença costuma ir para 56 Resultados transitados.'],
      ['Série', 'Numeração própria de cada tipo de documento (ex.: FT 2026/1). Os números seguem sem falhas e não se reutilizam.']],
  },
  'fecho-mes': {
    title: 'Fecho do mês',
    what: 'Lista do que tem de estar feito antes de dar um mês por fechado: vendas emitidas, avenças faturadas, compras do e-Fatura, bancos conciliados, salários pagos, INPS e IRPS entregues e IVA apurado.',
    steps: [
      'Escolha o mês na faixa do topo. Os meses fechados aparecem a verde; nos outros vê quantos itens estão feitos.',
      'O que os dados mostram marca-se sozinho. Siga a ligação de cada item para resolver o que falta.',
      'O que só se sabe fora do programa (por exemplo, as compras do e-Fatura) marca-se à mão, com uma nota. Fica no histórico de atividade.',
      'Em "Itens da empresa" acrescente tarefas próprias que se repetem todos os meses.',
    ],
    terms: [['Mês fechado', 'Todos os itens que se aplicam estão feitos. Não impede lançamentos nesse mês: só o fecho do exercício bloqueia.']],
  },
  painel: {
    title: 'Painel',
    what: 'Resumo da empresa no exercício escolhido: vendas, resultado, dinheiro em caixa e bancos, dívidas de clientes e a fornecedores, e avisos do que está por fazer.',
    steps: [
      'O separador "Resumo" mostra os indicadores, os gráficos e as tabelas.',
      'O separador "Notificações" junta os avisos (primeiros passos, prazos, rascunhos, faturas de avenças por gerar, clientes por lembrar, inventário por apurar), com o número de avisos ao lado do nome. Cada aviso leva diretamente ao ecrã onde se resolve.',
      'Os valores comparam com o mesmo período do ano anterior, quando existe.',
      'Mude o exercício no seletor do topo para ver outro ano.',
      'Vendas do mês: o último mês com movimentos comparado com o mês anterior e com o mesmo mês do ano anterior. Num mês em curso compara só os mesmos dias.',
      'Dívidas vencidas de clientes: o valor em atraso por antiguidade (1 a 30, 31 a 60, 61 a 90 e mais de 90 dias depois do vencimento) e os 3 clientes que mais devem.',
      'Ao lado de cada título, "com IVA" ou "sem IVA" diz o que o valor inclui: vendas e gastos são sem IVA; dívidas e dinheiro em caixa e bancos são com IVA. No REMPE, as compras contam com o IVA, porque não é dedutível.',
    ],
    terms: [
      ['Volume de negócios', 'Vendas e prestações de serviços do período, sem IVA (contas 71 e 72).'],
      ['Meios financeiros líquidos', 'Dinheiro em caixa e nos bancos no fim do período (classe 1). Inclui o que vem dos anos anteriores.'],
    ],
  },
  vendas: {
    title: 'Documentos de venda',
    what: 'Orçamentos, pró-formas, guias, faturas, faturas-recibo, talões, notas de crédito e de débito e recibos. A numeração é automática, por tipo e série, e os documentos que contam para a contabilidade são lançados sozinhos ao emitir.',
    steps: [
      'Carregue em "+ Novo" e escolha o tipo. Escolha o cliente (ou crie-o sem sair da fatura) e acrescente as linhas: escreva parte do nome do artigo e escolha da lista.',
      '"Guardar rascunho" permite continuar mais tarde. "Emitir" atribui o número e torna o documento definitivo: já não se altera nem apaga.',
      'Para corrigir uma fatura emitida, abra-a e use "Nota de crédito". "Anular documento" só é possível enquanto não houver recibos, comunicação à e-Fatura ou IVA apurado.',
      'Quando o cliente paga, abra a fatura e carregue em "Emitir recibo" (pode ser parcial). "Imprimir / PDF" e "Enviar por email" estão no documento.',
      'Um orçamento ou pró-forma converte-se em fatura com "Duplicar" e a escolha do tipo, ficando os dois associados.',
    ],
    terms: [
      ['Fatura-recibo', 'Fatura já paga no momento: não fica em dívida.'],
      ['Nota de crédito', 'Documento que reduz ou anula, no todo ou em parte, uma fatura já emitida (devoluções, descontos, erros).'],
      ['Rascunho', 'Documento ainda sem número, que pode ser alterado ou apagado e não conta para a contabilidade.'],
      ['Série', 'Sequência de numeração (por omissão o ano). Cada tipo de documento tem a sua.'],
    ],
  },
  artigos: {
    title: 'Artigos e tipos de artigo',
    what: 'Produtos e serviços que vende, com preço, IVA e conta de vendas. Os tipos de artigo agrupam-nos e sugerem o IVA e a conta aos artigos novos.',
    steps: [
      'Em "Novo artigo" indique o nome, o preço (sem IVA, ou com IVA e o programa calcula) e o código de IVA. Se for isento, escolha o motivo de isenção.',
      'O código é automático (P0001 para produtos, S0001 para serviços) se o deixar em branco.',
      'Um artigo já usado em documentos não se apaga: fica inativo e deixa de aparecer nas faturas novas.',
    ],
    terms: [['Motivo de isenção', 'Artigo da lei que justifica não cobrar IVA. É obrigatório na fatura e na e-Fatura.']],
  },
  compras: {
    title: 'Faturas de fornecedores',
    what: 'Registo das faturas, notas de crédito e despesas pagas dos fornecedores. Ao registar, o programa faz o lançamento na contabilidade e o IVA dedutível entra no apuramento.',
    steps: [
      'Carregue em "+ Novo" e escolha "Registar fatura de fornecedor". Indique o fornecedor, o número do documento dele e as linhas com a conta de gasto ou de inventário e o IVA.',
      'Para uma despesa paga no momento (ex.: combustível), use "Registar despesa já paga": fica logo saldada.',
      'Quando pagar, abra a fatura e carregue em "Registar pagamento" (ou pague várias de uma vez nas Dívidas a fornecedores).',
      'Para corrigir uma fatura registada, registe a nota de crédito do fornecedor. As faturas que recebe pela e-Fatura podem ser importadas em Fatura eletrónica → Documentos recebidos.',
    ],
    terms: [
      ['IVA dedutível', 'IVA pago nas compras que a empresa pode abater ao IVA que cobra nas vendas.'],
      ['Conta de gasto', 'Conta da classe 6 (ex.: 622 serviços, 624 energia) onde a despesa fica registada.'],
    ],
  },
  'dividas-fornecedores': {
    title: 'Dívidas a fornecedores',
    what: 'Faturas de fornecedores por pagar, por fornecedor e por antiguidade.',
    steps: [
      'Carregue em "Pagar" na linha do fornecedor para escolher as faturas a pagar de uma vez e registar o pagamento.',
      'O Mapa de pagamentos mostra o que já venceu, o que vence esta semana e nos próximos 30 dias, para planear a tesouraria.',
    ],
    terms: [['Antiguidade', 'Dias passados desde a data de vencimento da fatura.']],
  },
  pagamentos: {
    title: 'Mapa de pagamentos',
    what: 'Faturas de fornecedores por pagar ordenadas pela data de vencimento: as vencidas primeiro, depois as que vencem nos próximos dias.',
    steps: ['Use-o para planear a tesouraria: já vencidas, esta semana, próximos 30 dias e mais tarde. "Pagar" abre o registo do pagamento dessa fatura.'],
    terms: [],
  },
  efatura: {
    title: 'Fatura eletrónica (e-Fatura)',
    what: 'Comunicação dos documentos de venda à DNRE através do Middleware da e-Fatura, documentos recebidos de fornecedores e conferência do IVA.',
    steps: [
      'Uma vez: preencha a Configuração (data de adesão, LED, código do software, endereço e chave do Middleware) e carregue em "Testar ligação ao Middleware".',
      'Os documentos emitidos ficam "por comunicar". Carregue em "Enviar todos por comunicar" ou escolha alguns e "Enviar selecionados".',
      'Um documento rejeitado mostra o motivo da DNRE na coluna "Resposta / erro"; depois de resolver o problema, volte a enviá-lo. "Não comunicar" tira da fila os documentos que não devem ir (ex.: anteriores à adesão) e "Repor na fila" volta a pô-los.',
      'Em Documentos recebidos, carregue o XML ou ZIP descarregado da e-Fatura para registar as faturas dos fornecedores sem as escrever.',
    ],
    terms: [
      ['Middleware', 'Programa da DNRE instalado na empresa que assina e envia os documentos à e-Fatura.'],
      ['IUD', 'Identificador único do documento eletrónico, que vai no código QR impresso.'],
      ['Contingência', 'Documento emitido sem ligação à e-Fatura, a comunicar mais tarde.'],
    ],
  },
  estatisticas: {
    title: 'Estatísticas',
    what: 'Rácios financeiros, vendas por artigo e cliente, compras, prazos de pagamento, estrutura de gastos, orçamento, previsão do ano, pessoal (custo, efetivo, absentismo e horas extra) e um relatório de gestão para imprimir.',
    steps: [
      'Escolha o separador no topo. Os valores são do exercício escolhido no seletor do topo.',
      'Em Orçamento, carregue em "Orçamentar conta" para definir os valores por mês e comparar com o real.',
      'O Relatório de gestão junta o essencial numa página: "Imprimir / PDF".',
    ],
    terms: [
      ['Liquidez geral', 'Ativo corrente ÷ passivo corrente. Acima de 1 a empresa tem com que pagar as dívidas de curto prazo.'],
      ['Prazo médio de recebimento', 'Dias que os clientes demoram, em média, a pagar as faturas.'],
      ['Absentismo', 'Horas de ausência (sem contar férias) a dividir pelas horas de trabalho previstas nos meses processados.'],
    ],
  },
  avencas: {
    title: 'Avenças',
    what: 'Faturas que se repetem para o mesmo cliente (mensais, trimestrais, semestrais ou anuais): contratos de serviços, rendas, manutenção. O programa avisa no Painel quando há faturas por gerar.',
    steps: [
      'Crie uma avença por cliente e serviço: linhas, periodicidade e data da próxima fatura. Use {mes}, {ano} ou {periodo} nas descrições para indicar o período faturado.',
      'Quando o Painel avisar, carregue em "Gerar faturas": é criado um documento por cada período em atraso, com a data de hoje.',
      'Os documentos ficam em rascunho. Confira-os e emita-os (todos de uma vez com "Emitir os rascunhos" ou um a um). A emissão é definitiva.',
      'Para parar uma avença, desmarque "Ativa" ou indique a data de fim; os documentos já gerados mantêm-se.',
    ],
    terms: [
      ['Faturação mensal recorrente', 'Soma das avenças ativas convertida para um valor por mês (uma avença trimestral conta um terço).'],
    ],
  },
  dividas: {
    title: 'Dívidas de clientes e lembretes',
    what: 'Faturas emitidas por receber, por cliente e por antiguidade, e lembretes de cobrança aos clientes em atraso.',
    steps: [
      'Carregue em "Lembrete" na linha do cliente: a mensagem já traz as faturas vencidas, os valores e o IBAN da empresa.',
      'O tom sobe com os lembretes já enviados (aviso amigável, segundo aviso, último aviso); pode mudá-lo e alterar o texto.',
      'Envie por email (guarde a carta em PDF e anexe-a) ou imprima a carta e carregue em "Registar carta entregue".',
      'A coluna "Último lembrete" mostra quando cada cliente foi lembrado. O Painel avisa dos clientes sem lembrete há mais de 15 dias.',
    ],
    terms: [['Antiguidade', 'Dias passados desde a data de vencimento da fatura.']],
  },
  empresa: {
    title: 'Empresa e cópias',
    what: 'Dados da empresa que aparecem nos documentos, cópias de segurança, utilizadores e verificação da integridade.',
    steps: [
      'Descarregue uma cópia regularmente e guarde-a fora do computador (disco externo, nuvem).',
      'Se a cópia sair do escritório, use "Cópia encriptada": só abre com a palavra-passe que escolher.',
      'Para mudar de computador, copie a pasta do programa ou abra a cópia em Empresas → "Abrir cópia".',
      'Regime fiscal: use "Mudar de regime" para passar a REMPE (micro e pequenas empresas) ou a contabilidade organizada a partir de uma data. No REMPE as faturas não levam IVA (Tributo Especial Unificado), o IVA das compras vai para o gasto e os salários não calculam o INPS da entidade.',
    ],
    terms: [
      ['Cadeia de integridade', 'Cada lançamento validado guarda uma impressão digital do anterior; uma alteração feita fora do programa é detetada.'],
      ['Cópia encriptada', 'Ficheiro protegido com AES-256: sem a palavra-passe ninguém o consegue ler. Se a esquecer, a cópia não pode ser recuperada.'],
    ],
  },
  empresas: {
    title: 'Empresas',
    what: 'Lista as empresas guardadas nesta pasta do programa. Cada empresa é um ficheiro próprio (.ideia) e os dados ficam no seu computador, sem nuvem.',
    steps: [
      'Clique numa empresa para a abrir. "Nova empresa" cria uma empresa vazia com o plano de contas SNCRF.',
      '"Abrir cópia (.ideia)" recupera uma cópia de segurança ou traz uma empresa de outro computador.',
      'Para levar o programa inteiro para outro computador, copie a pasta onde ele está.',
    ],
    terms: [
      ['Ficheiro .ideia', 'O ficheiro com todos os dados de uma empresa: lançamentos, faturas, pessoal e anexos.'],
    ],
  },
  notificacoes: {
    title: 'Notificações',
    what: 'Avisos do programa e da empresa aberta: prazos, cópias de segurança, atualizações e acontecimentos importantes. O número no sino mostra as que ainda não leu.',
    steps: [
      'Escolha o separador "Empresa" para os avisos da empresa aberta ou "Sistema" para os do programa.',
      'Clique num aviso para ir ao ecrã onde se resolve. "Marcar todas como lidas" limpa o número do sino.',
    ],
    terms: [],
  },
  atualizacoes: {
    title: 'Atualizações',
    what: 'Mostra a versão instalada e se há uma versão nova. Antes de atualizar, o programa faz uma cópia de segurança de todas as empresas.',
    steps: [
      '"Verificar agora" procura uma versão nova (precisa de internet).',
      '"Atualizar agora" instala já; "Atualizar quando fechar o programa" instala no fim do dia.',
      'Se algo correr mal, "Voltar à versão anterior" repõe o programa como estava.',
    ],
    terms: [
      ['Regras fiscais datadas', 'As taxas e tabelas (IVA, IRPS, INPS) mudam por lei; cada versão indica a data das regras que traz.'],
    ],
  },
  socios: {
    title: 'Sócios, capital e lucros',
    what: 'Registo dos sócios e das quotas ou ações, do capital subscrito e realizado, e da aplicação do resultado do exercício (reserva legal, dividendos e resultados transitados).',
    steps: [
      'Registe cada sócio com o NIF e a quota. O sócio passa a existir também em Clientes e fornecedores, como parte relacionada.',
      'Use "Subscrição", "Realização" ou "Incorporação de reservas" para lançar os movimentos de capital.',
      'Depois de fechar o exercício, indique a reserva legal e os dividendos e clique em "Registar a aplicação e lançar".',
    ],
    terms: [
      ['Reserva legal', 'Parte do lucro que a lei obriga a guardar na empresa (conta 551) até atingir o mínimo legal.'],
      ['Capital por realizar', 'Capital que os sócios prometeram entrar mas ainda não pagaram (contas 261 e 262).'],
      ['Dividendos', 'Lucro distribuído aos sócios (conta 264), na proporção das quotas ou ações.'],
    ],
  },
  'prestacao-contas': {
    title: 'Prestação de contas',
    what: 'Prepara o pacote anual: relatório de gestão, Balanço, Demonstração dos resultados e Anexo, com a data e as assinaturas de quem responde pela empresa.',
    steps: [
      'Indique quem assina as contas (gerentes ou administradores) e a qualidade de cada um.',
      'Preencha os textos do relatório e do Anexo. Os números vêm da contabilidade do exercício.',
      'Clique em "Ver o pacote de contas" para imprimir ou guardar em PDF; "Ver a ata" prepara a ata da aprovação.',
    ],
    terms: [
      ['Prazo', 'As contas aprovam-se nos 3 meses seguintes ao fim do exercício.'],
    ],
  },
  atividade: {
    title: 'Histórico de atividade',
    what: 'Registo de quem fez o quê nesta empresa: lançamentos, faturas, alterações de dados, entradas no programa. Não pode ser apagado.',
    steps: [
      'Filtre por utilizador, por tipo de ação ou por datas; "Limpar filtros" volta a mostrar tudo.',
      '"Excel" descarrega a lista filtrada.',
    ],
    terms: [],
  },
  calendario: {
    title: 'Calendário e feriados',
    what: 'Prazos fiscais e laborais dos próximos 45 dias (IVA, salários, INPS, IRPS, dividendos) e o que ficou por fazer. Em "Feriados" define os feriados oficiais e os dias de trabalho da empresa.',
    steps: [
      'Clique numa linha do calendário para ir ao ecrã onde a tarefa se resolve; quando fica feita desaparece.',
      'Em Feriados, use "Preencher com os feriados nacionais sugeridos" e acrescente os feriados municipais.',
      'Os dias de trabalho da empresa contam para as faltas e as férias do Pessoal.',
    ],
    terms: [
      ['Prazo legal', 'Data-limite para pagar ou entregar uma declaração; se calhar num feriado ou fim de semana passa para o dia útil seguinte.'],
    ],
  },
  cliente: {
    title: 'Ficha do cliente ou fornecedor',
    what: 'Conta corrente da entidade: documentos de venda ou compra, pagamentos e o saldo em dívida.',
    steps: [
      'No separador "Por pagar" veja as faturas em aberto e registe o recibo ou o pagamento.',
      '"Enviar lembrete" prepara uma mensagem de cobrança com as faturas vencidas.',
      'No separador "Extrato" escolha as datas e imprima ou exporte para Excel.',
    ],
    terms: [
      ['Saldo', 'Diferença entre o que foi faturado e o que foi pago.'],
    ],
  },
  // v0.28: ecrãs do Pessoal com ajuda própria (antes mostravam a ajuda geral do Pessoal)
  'pessoal/faltas': {
    title: 'Faltas e horas extra',
    what: 'Registe aqui as faltas (justificadas ou não, baixas, licenças) e as horas extra. Entram no processamento do mês com os descontos e acréscimos do Código Laboral.',
    steps: [
      'Escolha o trabalhador, o tipo de ausência e as datas. Para uma ausência de parte do dia indique as horas.',
      'As horas extra registam-se por dia; os dias de descanso e os feriados têm acréscimo próprio.',
      'Uma falta registada depois de lançar o processamento fica em aberto e entra no mês seguinte.',
    ],
    terms: [
      ['Falta justificada', 'Ausência prevista na lei (doença, casamento, luto, provas escolares…). Pode ou não descontar na retribuição, conforme o tipo.'],
      ['Valor-hora', 'Retribuição × 12 ÷ (52 × horas semanais). É a base do desconto das faltas e do pagamento das horas extra.'],
    ],
  },
  'pessoal/ferias': {
    title: 'Férias e 13.º mês',
    what: 'Mostra o direito a férias de cada trabalhador, os dias gozados e o saldo, e propõe o 13.º mês em dezembro.',
    steps: [
      'Marque as férias pelo botão do ecrã ou no registo de faltas (tipo "Férias").',
      'As férias contam em dias de trabalho da empresa: os dias de descanso e os feriados não se descontam.',
      'Indique o saldo inicial de quem já trabalhava antes de usar o programa.',
    ],
    terms: [
      ['Saldo de férias', 'Dias a que o trabalhador tem direito no ano, menos os já gozados.'],
      ['13.º mês', 'Subsídio de Natal, pago em dezembro, proporcional à assiduidade do ano.'],
    ],
  },
  'pessoal/mapa-anual': {
    title: 'Mapa anual de remunerações',
    what: 'Junta, por trabalhador, os rendimentos, os descontos e as retenções de todos os processamentos lançados do ano. Serve para a declaração anual e para conferir a contabilidade.',
    steps: [
      'Escolha o ano no topo. Só entram os processamentos lançados (não os rascunhos).',
      'Confira a última tabela: os totais do mapa devem bater com as contas de salários, INPS e IRPS da contabilidade.',
      'Exporte para Excel se precisar de copiar os valores para outro lado.',
    ],
    terms: [
      ['Retenção na fonte', 'IRPS que a empresa desconta ao trabalhador e entrega às Finanças em nome dele.'],
    ],
  },
  'pessoal/dpr': {
    title: 'DPR em XML',
    what: 'Prepara a Declaração Periódica de Rendimentos do mês: a folha de rosto, o anexo de salários (do processamento lançado), o anexo de fornecedores (retenções que fez nos pagamentos de Compras) e o anexo de clientes (retenções que os clientes lhe fizeram nos recebimentos), em XML, para carregar no portal das Finanças.',
    steps: [
      'Lance primeiro o processamento de salários do mês (se tiver trabalhadores).',
      'Escolha o mês. O ecrã mostra uma linha por trabalhador (e uma por cada subsídio com retenção autónoma), uma linha por pagamento a fornecedor ou recebimento de cliente com retenção, e os totais G1 a G7.',
      'Nos anexos de fornecedores e de clientes, escolha a tipologia de cada linha que diga "por indicar" (ex.: B.1 profissional liberal, C.1 renda). Para não repetir, indique-a na ficha do fornecedor.',
      'Corrija o que aparecer em "Antes de exportar": NIF da empresa ou de um trabalhador inválido (a ligação abre a ficha), repartição de finanças em falta.',
      'Carregue em "Exportar": o programa valida os ficheiros e guarda-os no histórico. Carregue o ZIP no portal.',
      'Se já entregou o mês e precisa de corrigir, exporte outra vez como substituição.',
    ],
    terms: [
      ['DPR', 'Declaração mensal das retenções na fonte (salários, fornecedores e clientes), entregue às Finanças até ao dia 15 do mês seguinte. Aparece no Calendário e nas obrigações do dia 15 até ser exportada.'],
      ['Tipologia', 'Categoria do rendimento de cada retenção a terceiros: B rendimentos profissionais e empresariais, C rendas, D capitais, E ganhos patrimoniais. B.3 e C.3 (TEU) vão para o G7.'],
      ['Retenção autónoma', 'Subsídio de Natal, prémio e subsídio de férias pagos no mesmo mês têm o IRPS calculado em separado e linha própria na DPR.'],
      ['Substituição', 'Nova entrega do mesmo mês, que substitui a anterior quando é preciso corrigir.'],
    ],
  },
  'pessoal/simulador': {
    title: 'Simulador de custo',
    what: 'Calcula quanto custa contratar alguém, a partir do salário líquido que a pessoa vai receber ou do ilíquido. Usa o mesmo cálculo do processamento e não grava nada.',
    steps: [
      'Escolha se parte do líquido ou do ilíquido e escreva o valor.',
      'Veja o INPS do trabalhador e da empresa, o IRPS retido e o custo total por mês e por ano (com 13.º mês).',
    ],
    terms: [
      ['Ilíquido', 'Salário antes dos descontos (também se diz "bruto").'],
      ['Líquido', 'O que o trabalhador recebe depois do INPS e do IRPS.'],
    ],
  },
  'pessoal/importar': {
    title: 'Importar trabalhadores',
    what: 'Traz os trabalhadores e os saldos de férias de uma folha de Excel ou CSV, por exemplo exportada de outro programa.',
    steps: [
      'Descarregue o modelo, preencha uma linha por trabalhador e escolha o ficheiro.',
      'Veja primeiro o que vai acontecer a cada linha. Só grava se não houver erros, e grava tudo de uma vez.',
      'Recibos de meses já lançados: se os salários de meses anteriores já estão na contabilidade, traga os recibos de cada pessoa em "Recibos de meses já lançados". Primeiro crie as fichas dos trabalhadores.',
      'Esses meses ficam como histórico: aparecem nos recibos, no mapa anual e nas declarações, e a contabilidade não muda. Para corrigir um mês, importe-o outra vez ou apague o histórico.',
    ],
    terms: [],
  },
  // temas gerais (sem ecrã próprio): aparecem só na área de Ajuda
  comecar: {
    title: 'Começar a usar o programa',
    what: 'O IDEIA Contabilidade é um programa de contabilidade, faturação e salários para empresas de Cabo Verde. Funciona no seu computador, sem internet e sem instalação: os dados de cada empresa ficam num único ficheiro .ideia, que pode copiar para outro computador.',
    steps: [
      'No Windows, faça duplo clique em "Abrir IDEIA.bat". No Mac, em "Abrir IDEIA.command" (na primeira vez: botão direito → Abrir).',
      'O programa abre no browser. Deixe a janela preta aberta enquanto trabalha e feche-a no fim do dia.',
      'Na lista de empresas, crie uma nova empresa ou use "Abrir cópia (.ideia)" para abrir uma empresa que lhe enviaram.',
      'Numa empresa nova, siga o assistente de arranque: dados da empresa, regime, séries de faturação, trabalhadores e saldos iniciais.',
      'Use o menu à esquerda para ir às áreas do programa. Ao lado de cada título há um botão "?" com a ajuda desse ecrã.',
    ],
    terms: [
      ['Ficheiro .ideia', 'Ficheiro com todos os dados de uma empresa. É a cópia de segurança que deve guardar fora do computador.'],
      ['Exercício', 'Ano contabilístico com que está a trabalhar. Escolhe-se no topo do ecrã.'],
    ],
  },
  'ecra-de-trabalho': {
    title: 'O ecrã de trabalho',
    what: 'Depois de abrir uma empresa, o ecrã tem sempre as mesmas partes.',
    steps: [
      'Menu lateral, à esquerda, com as áreas do programa (Vendas, Compras, Contabilidade, Pessoal…). Cada área abre os seus submenus.',
      'No topo: o nome da empresa, o exercício (ano), os avisos de rascunhos, a pesquisa, o sino das notificações e o seu menu de conta.',
      'Por baixo do topo, os separadores da área onde está, para mudar de ecrã sem voltar ao menu.',
      'Ao lado de cada título há um botão "?" que abre a ajuda desse ecrã.',
      'No rodapé do menu escolhe o tema: claro, escuro ou automático.',
    ],
    terms: [
      ['Rascunho', 'Documento ou lançamento ainda por confirmar. O aviso no topo mostra quantos há.'],
    ],
  },
  pesquisa: {
    title: 'Pesquisar em todo o programa',
    what: 'O botão "Pesquisar" no topo (ou Ctrl+K no Windows, ⌘K no Mac) procura na empresa aberta: documentos de venda e de compra, clientes e fornecedores, artigos, trabalhadores, contas, ecrãs do programa e textos desta ajuda.',
    steps: [
      'Prima Ctrl+K (⌘K no Mac) ou clique em "Pesquisar" no topo.',
      'Escreva parte de um número de documento, de um nome, de um NIF, de um ecrã (ex.: "balancete") ou de uma dúvida (ex.: "estorno").',
      'Escolha o resultado com as setas e Enter, ou com o rato. Esc fecha a pesquisa.',
      'Um valor (ex.: 115 000) procura documentos com esse total.',
    ],
    terms: [],
  },
  'varias-empresas': {
    title: 'Trabalhar com várias empresas',
    what: 'Cada empresa é um ficheiro próprio. Pode ter na mesma instalação empresas de regimes diferentes e mudar entre elas a qualquer momento.',
    steps: [
      'Use o seletor de empresa no topo do menu para passar de uma empresa para outra; "Todas as empresas" volta à lista.',
      'Cada empresa guarda o seu exercício, os seus parâmetros fiscais, as suas séries e os seus documentos.',
      'Pode abrir duas empresas em dois separadores do browser ao mesmo tempo.',
      'No modo servidor, os utilizadores e os perfis valem para todas as empresas da instalação.',
    ],
    terms: [
      ['REMPE', 'Regime das micro e pequenas empresas: faturas sem IVA, paga o TEU por trimestre.'],
      ['Contabilidade organizada', 'Regime normal: faturas com IVA, IVA das compras dedutível, apuramento do IVA e IRPC.'],
      ['Mudança de regime', 'Faz-se em Empresa e cópias, com uma data: os documentos antes dessa data ficam como estavam.'],
    ],
  },
  copias: {
    title: 'Cópias de segurança',
    what: 'Os dados de cada empresa estão num ficheiro .ideia na pasta de dados. Se o computador avariar ou for roubado, só a cópia guardada noutro sítio salva o trabalho.',
    steps: [
      'Em Empresa e cópias, use "Descarregar cópia (.ideia)" e guarde o ficheiro numa pen USB, num disco externo ou no email.',
      'Faça uma cópia pelo menos uma vez por semana e sempre antes de fechar o ano ou de atualizar o programa.',
      'Para recuperar, na lista de empresas use "Abrir cópia (.ideia)" e escolha o ficheiro.',
    ],
    terms: [
      ['Pasta de dados', 'Pasta "dados" ao lado da pasta do programa, onde ficam os ficheiros das empresas.'],
    ],
  },
};

/**
 * Índice da área de Ajuda (v0.28): os temas por área do programa, pela ordem do menu. Cada tema é [chave da ajuda, ecrã]
 * (o ecrã é o caminho dentro da empresa, ou null para os temas gerais e os que abrem sem empresa: "#/…").
 */
export const HELP_INDEX = [
  { key: 'comecar', label: 'Primeiros passos', topics: [['comecar', null], ['ecra-de-trabalho', null], ['arranque', 'arranque'], ['empresas', '#/'], ['pesquisa', null], ['varias-empresas', null], ['copias', 'empresa']] },
  { key: 'painel', label: 'Painel e calendário', topics: [['painel', 'painel'], ['calendario', 'calendario'], ['notificacoes', 'notificacoes']] },
  { key: 'vendas', label: 'Vendas', topics: [['vendas', 'vendas'], ['dividas', 'dividas'], ['avencas', 'avencas'], ['artigos', 'artigos'], ['cliente', 'terceiros']] },
  { key: 'compras', label: 'Compras', topics: [['compras', 'compras'], ['dividas-fornecedores', 'dividas-fornecedores'], ['pagamentos', 'pagamentos']] },
  { key: 'efatura', label: 'Fatura eletrónica', topics: [['efatura', 'efatura']] },
  { key: 'contabilidade', label: 'Contabilidade', topics: [['lancamentos', 'lancamentos'], ['lancamento', 'lancamento/novo'], ['contas', 'contas'], ['terceiros', 'terceiros'], ['reconciliacao', 'reconciliacao'], ['imobilizado', 'imobilizado'], ['socios', 'socios']] },
  { key: 'pessoal', label: 'Pessoal', topics: [['pessoal', 'pessoal'], ['pessoal/faltas', 'pessoal/faltas'], ['pessoal/ferias', 'pessoal/ferias'], ['pessoal/mapa-anual', 'pessoal/mapa-anual'], ['pessoal/dpr', 'pessoal/dpr'], ['pessoal/simulador', 'pessoal/simulador'], ['pessoal/importar', 'pessoal/importar']] },
  { key: 'relatorios', label: 'Relatórios e impostos', topics: [['relatorios/balancete', 'relatorios/balancete'], ['relatorios/razao', 'relatorios/razao'], ['relatorios/diario', 'relatorios/diario'], ['relatorios/balanco', 'relatorios/balanco'], ['relatorios/dr', 'relatorios/dr'], ['iva', 'iva'], ['teu', 'teu']] },
  { key: 'estatisticas', label: 'Estatísticas', topics: [['estatisticas', 'estatisticas']] },
  { key: 'dados', label: 'Dados e configuração', topics: [['importar', 'importar'], ['importar/vendus', 'importar/vendus'], ['exercicios', 'exercicios'], ['fecho-mes', 'fecho-mes'], ['prestacao-contas', 'prestacao-contas'], ['empresa', 'empresa'], ['atividade', 'atividade'], ['atualizacoes', '#/atualizacoes']] },
];

/** Área do índice onde está um tema (para "Outros temas de …"). */
export function helpGroup(key) { return HELP_INDEX.find((g) => g.topics.some(([k]) => k === key)) || null; }
/** Ecrã de um tema: caminho dentro da empresa, "#/…" para os que abrem sem empresa, ou null. */
export function helpScreen(key) {
  for (const g of HELP_INDEX) for (const [k, s] of g.topics) if (k === key) return s;
  return null;
}

/** Texto sem acentos e em minúsculas, para comparar pesquisas ("lancamento" encontra "Lançamento"). */
export const normText = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim();

/** Todos os termos explicados na ajuda, por ordem alfabética, cada um com o tema onde aparece (repetidos ficam uma vez). */
export function glossary() {
  const seen = new Map();
  for (const [key, h] of Object.entries(HELP)) {
    for (const [term, def] of h.terms) {
      const n = normText(term);
      if (!seen.has(n)) seen.set(n, { term, def, key, title: h.title });
    }
  }
  return [...seen.values()].sort((a, b) => a.term.localeCompare(b.term, 'pt'));
}

/**
 * Procura nos textos da ajuda. Todas as palavras têm de aparecer no tema; o título conta mais do que os termos, e estes
 * mais do que o resto. Devolve [{ key, title, snippet, score }] do mais ao menos relevante.
 */
export function searchHelp(q, limit = 20) {
  const words = normText(q).split(' ').filter((w) => w.length >= 2);
  if (!words.length) return [];
  const out = [];
  for (const [key, h] of Object.entries(HELP)) {
    const title = normText(h.title);
    const terms = h.terms.map(([t, d]) => [normText(t), normText(d), t, d]);
    const body = [h.what, ...h.steps].map((t) => [normText(t), t]);
    const all = [title, ...terms.flatMap(([t, d]) => [t, d]), ...body.map(([n]) => n)].join(' ');
    if (!words.every((w) => all.includes(w))) continue;
    let score = 0;
    for (const w of words) {
      if (title.includes(w)) score += 10;
      if (terms.some(([t]) => t.includes(w))) score += 5;
      if (terms.some(([, d]) => d.includes(w))) score += 2;
      score += body.filter(([n]) => n.includes(w)).length;
    }
    // frase que mostra porque o tema apareceu: o termo que corresponde, ou a primeira frase com a palavra
    const hits = (t) => words.filter((w) => t.includes(w)).length;
    const best = (list, f) => list.reduce((a, x) => (hits(f(x)) > (a ? hits(f(a)) : 0) ? x : a), null);
    const term = best(terms, ([t, d]) => t + ' ' + d);
    const line = best(body, ([n]) => n);
    const snippet = term ? `${term[2]}: ${term[3]}` : line ? line[1] : h.what;
    out.push({ key, title: h.title, snippet, score });
  }
  return out.sort((a, b) => b.score - a.score || a.title.localeCompare(b.title, 'pt')).slice(0, limit);
}

/** Chave da ajuda para o ecrã atual (ex.: "relatorios/balanco"). */
export function helpKey(section, params = []) {
  if (section === 'relatorios') return 'relatorios/' + (params[0] || 'balancete');
  if (section === 'pessoal' && Object.prototype.hasOwnProperty.call(HELP, 'pessoal/' + params[0])) return 'pessoal/' + params[0];
  if (section === 'importar' && params[0] === 'vendus') return 'importar/vendus';
  if (section === 'terceiro') return 'cliente';
  return section;
}

export function hasHelp(key) { return Object.prototype.hasOwnProperty.call(HELP, key); }

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

/** Endereço da área de Ajuda (dentro da empresa aberta, para o menu continuar o mesmo), com um tema opcional. */
export function helpHref(key = '') {
  const c = (typeof location !== 'undefined' ? location.hash : '').match(/^#\/c\/([^/?]+)/);
  const topic = key ? '/' + key.split('/').map(encodeURIComponent).join('/') : '';
  return (c ? `#/c/${c[1]}/ajuda` : '#/ajuda') + topic;
}

/** Acrescenta o botão "?" ao primeiro título do ecrã e o painel de ajuda (fechado). */
export function attachHelp(view, key) {
  const h = HELP[key];
  const h1 = view.querySelector('.page-head h1');
  if (!h || !h1 || view.querySelector('.help-btn')) return;
  const id = 'help-' + key.replace(/[^a-z]/g, '-');
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'help-btn no-print';
  btn.setAttribute('aria-expanded', 'false');
  btn.setAttribute('aria-controls', id);
  btn.setAttribute('aria-label', 'Ajuda: ' + h.title);
  btn.title = 'O que é isto?';
  btn.textContent = '?';
  h1.appendChild(btn);
  const panel = document.createElement('section');
  panel.className = 'card help-panel no-print';
  panel.id = id;
  panel.hidden = true;
  panel.setAttribute('aria-label', 'Ajuda: ' + h.title);
  panel.innerHTML = `<div class="help-head"><h2>Ajuda · ${h.title}</h2><button type="button" class="icon-btn help-close" aria-label="Fechar a ajuda">✕</button></div>
    <p>${h.what}</p>
    ${h.steps.length ? `<h3>Como fazer</h3><ol>${h.steps.map((s) => `<li>${s}</li>`).join('')}</ol>` : ''}
    ${h.terms.length ? `<h3>Termos</h3><dl>${h.terms.map(([t, d]) => `<dt>${t}</dt><dd>${d}</dd>`).join('')}</dl>` : ''}
    <p class="help-more small"><a href="${helpHref(key)}">Ver toda a ajuda</a> · ${isMac ? '⌘K' : 'Ctrl+K'} pesquisa também na ajuda</p>`;
  view.querySelector('.page-head').after(panel);
  const set = (open) => {
    panel.hidden = !open;
    btn.setAttribute('aria-expanded', String(open));
    try { localStorage.setItem('ideia.help.' + key, open ? '1' : ''); } catch { /* sem armazenamento */ }
  };
  btn.onclick = () => set(panel.hidden);
  panel.querySelector('.help-close').onclick = () => { set(false); btn.focus(); };
  let remembered = false;
  try { remembered = localStorage.getItem('ideia.help.' + key) === '1'; } catch { /* sem armazenamento */ }
  if (remembered) set(true);
}
