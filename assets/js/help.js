// Ajuda contextual: botão "?" ao lado do título dos ecrãs contabilísticos, que abre um painel com
// para que serve o ecrã, os passos habituais e os termos técnicos explicados em linguagem corrente.
// O texto é estático (sem dados do utilizador), por isso não precisa de escape.

const HELP = {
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
    steps: ['Escolha o mês: o balanço mostra a situação no último dia desse mês.', 'Exporte para Excel ou imprima para o dossiê fiscal.'],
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
      'Para exportar o SAF-T, escolha o exercício e o tipo (C contabilidade, F faturação) e valide antes de enviar.',
    ],
    terms: [['SAF-T CV', 'Ficheiro normalizado (XML) com a contabilidade ou a faturação, exigido pela DNRE.']],
  },
  pessoal: {
    title: 'Pessoal',
    what: 'Fichas dos trabalhadores, processamento mensal dos salários (INPS, IRPS, recibos), lançamento na contabilidade e entrega ao Estado do INPS e do IRPS até ao dia 15 do mês seguinte.',
    steps: [
      'Uma vez: em Empresa e cópias → Parâmetros fiscais, carregue em "Preencher com os valores publicados", confirme com o contabilista e guarde (taxas de INPS, tabela de retenção de IRPS e salário mínimo).',
      'Registe cada trabalhador com o vencimento base e os abonos fixos (alimentação, transporte…). Os avisos mostram o que falta (NIF, n.º de INPS) ou vencimentos abaixo do salário mínimo.',
      'Todos os meses: "Novo processamento", acrescente horas extra, subsídios ou faltas, confira e "Lançar na contabilidade".',
      'Registe o pagamento dos salários e, até ao dia 15 do mês seguinte, o pagamento do INPS e do IRPS no cartão "Obrigações do dia 15".',
    ],
    terms: [
      ['Tabela de retenção', 'Fórmula do IRPS para trabalho dependente: taxa × rendimento mensal − parcela a abater, por escalão.'],
      ['Retenção autónoma', 'Os subsídios de férias e de Natal e os prémios pagam IRPS à parte, sem se somarem ao salário do mês (o que daria um escalão mais alto).'],
      ['Base de incidência', 'Parte do ilíquido sobre a qual se calcula o INPS ou o IRPS; depende dos abonos que contam para cada um.'],
      ['FOS', 'Folha de remunerações entregue ao INPS com as contribuições de cada trabalhador.'],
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
    ],
    terms: [
      ['Cadeia de integridade', 'Cada lançamento validado guarda uma impressão digital do anterior; uma alteração feita fora do programa é detetada.'],
      ['Cópia encriptada', 'Ficheiro protegido com AES-256: sem a palavra-passe ninguém o consegue ler. Se a esquecer, a cópia não pode ser recuperada.'],
    ],
  },
};

/** Chave da ajuda para o ecrã atual (ex.: "relatorios/balanco"). */
export function helpKey(section, params = []) {
  if (section === 'relatorios') return 'relatorios/' + (params[0] || 'balancete');
  return section;
}

export function hasHelp(key) { return Object.prototype.hasOwnProperty.call(HELP, key); }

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
    ${h.terms.length ? `<h3>Termos</h3><dl>${h.terms.map(([t, d]) => `<dt>${t}</dt><dd>${d}</dd>`).join('')}</dl>` : ''}`;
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
