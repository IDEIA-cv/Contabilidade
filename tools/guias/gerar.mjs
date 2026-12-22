// Gera os dois guias em PDF: o guia do utilizador (com capturas de ecrã de todos os módulos) e o guia técnico para
// programadores (a partir de docs/). Só para quem prepara uma versão: precisa do Playwright e do pacote "marked".
//
//   node tools/guias/capturas.mjs                       # capturas (ver o início desse ficheiro)
//   CAPTURAS=/tmp/guia-capturas OUT=/tmp/guias node tools/guias/gerar.mjs
//   LOGO=/caminho/logotipo.svg (ou .png) troca o logotipo da IDEIA, Lda usado na capa e no rodapé.
import { createRequire } from 'node:module';
import { readFileSync, existsSync, mkdirSync, readdirSync } from 'node:fs';
import { join, dirname, extname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const { marked } = require('marked');
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const CAPTURAS = process.env.CAPTURAS || '/tmp/guia-capturas';
const OUT = process.env.OUT || '/tmp/guias';
const LOGO = process.env.LOGO || join(ROOT, 'assets/img/logotipo.svg'); // logotipo oficial (marca escolhida a 14/12/2026)
const VERSION = /IDEIA_VERSION', '([^']+)'/.exec(readFileSync(join(ROOT, 'src/bootstrap.php'), 'utf8'))[1];
const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
const now = new Date();
const DATE = `${MONTHS[now.getMonth()]} de ${now.getFullYear()}`;
mkdirSync(OUT, { recursive: true });
const { HELP } = await import(pathToFileURL(join(ROOT, 'assets/js/help.js')).href);

const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const dataUri = (file) => {
  const ext = extname(file).slice(1).toLowerCase();
  const mime = { svg: 'image/svg+xml', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg' }[ext];
  return `data:${mime};base64,${readFileSync(file).toString('base64')}`;
};
const logo = dataUri(LOGO);

const CSS = `
@page { size: A4; margin: 22mm 18mm 20mm; }
* { box-sizing: border-box; }
body { font-family: Inter, 'Helvetica Neue', Arial, sans-serif; color: #1d2733; font-size: 10.2pt; line-height: 1.55; margin: 0; }
h1, h2, h3, h4 { color: #13202e; line-height: 1.25; font-weight: 650; }
h1 { font-size: 21pt; margin: 0 0 6mm; padding-top: 2mm; letter-spacing: -0.2pt; }
h2 { font-size: 14pt; margin: 9mm 0 3mm; }
h3 { font-size: 11.5pt; margin: 6mm 0 2mm; }
h4 { font-size: 10.5pt; margin: 4mm 0 1.5mm; }
p { margin: 0 0 2.6mm; }
a { color: #0b5cab; text-decoration: none; }
code { font-family: 'DejaVu Sans Mono', Menlo, monospace; font-size: 8.6pt; background: #f2f5f8; padding: 0.3mm 1mm; border-radius: 2px; }
pre { background: #f5f7fa; border: 1px solid #e3e8ee; border-radius: 4px; padding: 3mm; font-size: 8.4pt; white-space: pre-wrap; word-break: break-word; }
pre code { background: none; padding: 0; }
table { border-collapse: collapse; width: 100%; margin: 2mm 0 4mm; font-size: 8.8pt; page-break-inside: auto; }
tr { page-break-inside: avoid; }
th, td { text-align: left; vertical-align: top; padding: 1.6mm 2mm; border-bottom: 1px solid #e3e8ee; }
th { font-weight: 600; color: #4a5866; background: #f5f7fa; }
td code { word-break: break-word; }
td:first-child code { white-space: nowrap; word-break: normal; }
blockquote { margin: 3mm 0; padding: 2mm 4mm; border-left: 3px solid #0b5cab; background: #f5f8fc; color: #3b4855; }
ul, ol { margin: 0 0 3mm; padding-left: 6mm; }
li { margin-bottom: 1mm; }
hr { border: 0; border-top: 1px solid #e3e8ee; margin: 6mm 0; }
.cover { height: 250mm; display: flex; flex-direction: column; justify-content: space-between; page-break-after: always; }
.cover img.logo { width: 70mm; }
.cover .title { margin-top: 55mm; }
.cover .kicker { font-size: 10pt; letter-spacing: 2pt; text-transform: uppercase; color: #0b5cab; font-weight: 600; margin-bottom: 4mm; }
.cover h1 { font-size: 32pt; margin: 0 0 4mm; }
.cover .sub { font-size: 13pt; color: #4a5866; max-width: 140mm; }
.cover .meta { border-top: 1px solid #e3e8ee; padding-top: 4mm; color: #5b6b7c; font-size: 9.5pt; display: flex; justify-content: space-between; }
.toc { page-break-after: always; }
.toc h1 { margin-bottom: 4mm; }
.toc ol { list-style: none; padding: 0; columns: 1; }
.toc li { display: flex; gap: 3mm; padding: 1.3mm 0; border-bottom: 1px dotted #d5dce3; font-size: 10pt; }
.toc li span.n { color: #0b5cab; width: 8mm; font-weight: 600; }
.toc li.sub { padding-left: 11mm; font-size: 9pt; color: #4a5866; border-bottom: 0; padding-top: 0.4mm; padding-bottom: 0.4mm; }
.chapter { page-break-before: always; }
.chapter > .num { color: #0b5cab; font-weight: 600; font-size: 10pt; letter-spacing: 1.5pt; text-transform: uppercase; margin-bottom: 1mm; }
figure { margin: 3mm 0 5mm; page-break-inside: avoid; }
figure img { width: 100%; border: 1px solid #dfe5eb; border-radius: 4px; display: block; }
figcaption { font-size: 8.6pt; color: #5b6b7c; margin-top: 1.5mm; }
.what { font-size: 10.6pt; color: #24313f; }
.steps { counter-reset: s; list-style: none; padding-left: 0; }
.steps li { counter-increment: s; position: relative; padding-left: 8mm; }
.steps li::before { content: counter(s); position: absolute; left: 0; top: 0.2mm; width: 5mm; height: 5mm; border-radius: 50%; background: #0b5cab; color: #fff; font-size: 7.5pt; font-weight: 600; text-align: center; line-height: 5mm; }
dl.terms { display: grid; grid-template-columns: 42mm 1fr; gap: 1.5mm 4mm; margin: 2mm 0 4mm; font-size: 9.2pt; }
dl.terms dt { font-weight: 600; color: #13202e; }
dl.terms dd { margin: 0; color: #3b4855; }
.tip { background: #f5f8fc; border: 1px solid #dbe6f3; border-radius: 4px; padding: 2.5mm 3.5mm; margin: 3mm 0; font-size: 9.4pt; }
.section { page-break-inside: auto; }
.keep { page-break-inside: avoid; }
`;

const footer = (name) => `<div style="width:100%;font-family:Inter,Arial,sans-serif;font-size:7pt;color:#7a8794;padding:0 18mm;display:flex;justify-content:space-between;align-items:center">
  <span style="display:flex;align-items:center;gap:6px"><img src="${logo}" style="height:12px"> IDEIA, Lda · www.ideia.cv</span>
  <span>${esc(name)} · v${VERSION}</span><span class="pageNumber"></span></div>`;

async function pdf(html, file, name) {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  await page.setContent(html, { waitUntil: 'load' });
  await page.pdf({ path: join(OUT, file), format: 'A4', printBackground: true, displayHeaderFooter: true, headerTemplate: '<div></div>', footerTemplate: footer(name), margin: { top: '20mm', bottom: '18mm', left: '18mm', right: '18mm' } });
  await browser.close();
  console.log('PDF:', join(OUT, file));
}

const cover = (kicker, title, sub) => `<section class="cover"><div><img class="logo" src="${logo}" alt="IDEIA, Lda"></div>
  <div class="title"><div class="kicker">${esc(kicker)}</div><h1>${esc(title)}</h1><div class="sub">${esc(sub)}</div></div>
  <div class="meta"><span>IDEIA Contabilidade · versão ${VERSION}</span><span>${DATE}</span><span>IDEIA, Lda · www.ideia.cv</span></div></section>`;

const toc = (chapters) => `<section class="toc"><h1>Índice</h1><ol>${chapters.map((c, i) => `<li><span class="n">${i + 1}</span><a href="#${c.id}">${esc(c.title)}</a></li>${(c.subs || []).map((s) => `<li class="sub">${esc(s)}</li>`).join('')}`).join('')}</ol></section>`;

// ------------------------------------------------------------------ guia do utilizador
const shot = (file, caption) => {
  const f = join(CAPTURAS, file + '.jpg');
  if (!existsSync(f)) { console.warn('captura em falta:', file); return ''; }
  return `<figure><img src="${dataUri(f)}" alt="${esc(caption)}"><figcaption>${esc(caption)}</figcaption></figure>`;
};
const helpBlock = (key, { title, skipWhat = false } = {}) => {
  const h = HELP[key];
  if (!h) throw new Error('Sem ajuda para ' + key);
  return `${title === false ? '' : `<h3>${esc(title || h.title)}</h3>`}${skipWhat ? '' : `<p class="what">${esc(h.what)}</p>`}
    ${h.steps.length ? `<h4>Como fazer</h4><ol class="steps">${h.steps.map((s) => `<li>${esc(s)}</li>`).join('')}</ol>` : ''}
    ${h.terms.length ? `<h4>Termos</h4><dl class="terms">${h.terms.map(([t, d]) => `<dt>${esc(t)}</dt><dd>${esc(d)}</dd>`).join('')}</dl>` : ''}`;
};
const own = (title, what, steps = [], terms = []) => `<h3>${esc(title)}</h3><p class="what">${esc(what)}</p>
  ${steps.length ? `<h4>Como fazer</h4><ol class="steps">${steps.map((s) => `<li>${esc(s)}</li>`).join('')}</ol>` : ''}
  ${terms.length ? `<h4>Termos</h4><dl class="terms">${terms.map(([t, d]) => `<dt>${esc(t)}</dt><dd>${esc(d)}</dd>`).join('')}</dl>` : ''}`;
const tip = (t) => `<div class="tip">${esc(t)}</div>`;

const USER = [
  { id: 'comecar', title: 'Começar', intro: 'O IDEIA Contabilidade é um programa de contabilidade, faturação e salários para empresas de Cabo Verde (SNCRF). Funciona no seu computador, sem internet e sem instalação: os dados de cada empresa ficam num único ficheiro .ideia, que pode copiar para outro computador.', body: [
    own('Abrir o programa', 'Na versão portátil não é preciso instalar nada: descompacte a pasta onde quiser (disco, pen USB) e abra-a.', [
      'No Windows, faça duplo clique em "Abrir IDEIA.bat". No Mac, em "Abrir IDEIA.command" (na primeira vez: botão direito → Abrir).',
      'O programa abre no browser, no endereço do próprio computador. Deixe a janela preta aberta enquanto trabalha; feche-a no fim do dia.',
      'Na primeira utilização leia e aceite os termos de utilização.',
    ]),
    shot('empresas', 'Lista de empresas: abrir, criar uma nova ou abrir uma cópia (.ideia).'),
    helpBlock('empresas', { skipWhat: true }),
    own('O ecrã de trabalho', 'Depois de abrir uma empresa, o ecrã tem sempre as mesmas partes.', [
      'Menu lateral, à esquerda, com as áreas do programa (Vendas, Compras, Contabilidade, Pessoal…). Cada área abre os seus submenus.',
      'No topo: o nome da empresa, o exercício (ano) com que está a trabalhar, os avisos de rascunhos, o sino das notificações e o seu menu de conta.',
      'Por baixo do topo, os separadores da área onde está, para mudar de ecrã sem voltar ao menu.',
      'Ao lado de cada título há um botão "?" que abre a ajuda desse ecrã: para que serve, os passos habituais e os termos explicados.',
      'No rodapé do menu escolhe o tema: claro, escuro ou automático.',
    ]),
    shot('ajuda', 'A ajuda "?" aberta no ecrã de Lançamentos.'),
    tip('Todas as tabelas têm exportação para Excel e quase todos os relatórios se imprimem ou guardam em PDF a partir do próprio browser.'),
  ] },
  { id: 'arranque', title: 'Primeiros passos numa empresa nova', body: [
    shot('arranque', 'Assistente de arranque de uma empresa nova no REMPE: seis passos, do registo à primeira fatura.'),
    helpBlock('arranque'),
    tip('O assistente abre sozinho numa empresa nova. "Fazer mais tarde" leva ao Painel, que mostra um botão para voltar a ele até o concluir.'),
  ] },
  { id: 'pesquisa', title: 'Pesquisa e várias empresas', subs: ['Pesquisar em todo o programa', 'Trabalhar com várias empresas', 'Empresas no REMPE e em contabilidade organizada'], body: [
    shot('pesquisa', 'Pesquisa global (Ctrl+K, ou ⌘K no Mac): documentos, clientes, artigos, contas e ecrãs.'),
    own('Pesquisar em todo o programa', 'O botão de pesquisa no topo (ou Ctrl+K no Windows, ⌘K no Mac) procura na empresa aberta: documentos de venda e de compra, clientes e fornecedores, artigos, trabalhadores, contas e também os ecrãs do programa.', [
      'Prima Ctrl+K (⌘K no Mac) ou clique em "Pesquisar" no topo.',
      'Escreva parte de um número de documento, de um nome, de um NIF ou de um ecrã (ex.: "balancete").',
      'Escolha o resultado com as setas e Enter, ou com o rato. Esc fecha a pesquisa.',
    ]),
    own('Trabalhar com várias empresas', 'Cada empresa é um ficheiro próprio. Pode ter na mesma instalação empresas de regimes diferentes e mudar entre elas a qualquer momento.', [
      'Use o seletor de empresa no topo para passar de uma empresa para outra; "Todas as empresas" volta à lista.',
      'Cada empresa guarda o seu exercício, os seus parâmetros fiscais, as suas séries e os seus documentos. Ao mudar de empresa, os formulários mostram só as contas, os códigos de IVA e os clientes da empresa aberta.',
      'Pode abrir duas empresas em dois separadores do browser ao mesmo tempo.',
      'No modo servidor, os utilizadores e os perfis valem para todas as empresas da instalação: um colaborador sem acesso ao Pessoal fica sem ele em todas.',
    ]),
    shot('menu-rempe', 'Empresa no REMPE: o menu mostra o Apuramento do TEU, que não aparece numa empresa em contabilidade organizada.'),
    own('Empresas no REMPE e em contabilidade organizada', 'O regime de cada empresa (com a data desde quando vale) decide o que o programa faz nessa empresa.', [], [
      ['REMPE', 'Faturas sem IVA, com o motivo 20 (Tributo Especial Unificado); o IVA das compras vai para o gasto; salários sem INPS da entidade; Apuramento do TEU no menu.'],
      ['Contabilidade organizada', 'Faturas com IVA, IVA das compras dedutível, INPS da entidade, Apuramento do IVA e estimativa do IRPC.'],
      ['Mudança de regime', 'Em Empresa e cópias, com uma data: os documentos antes dessa data ficam como estavam, os seguintes seguem o regime novo.'],
    ]),
  ] },
  { id: 'painel', title: 'Painel', body: [shot('painel', 'Painel com os indicadores do ano, os gráficos e os prazos.'), helpBlock('painel')] },
  { id: 'vendas', title: 'Vendas', subs: ['Documentos de venda', 'Emitir um documento', 'Dívidas de clientes', 'Avenças', 'Artigos', 'Ficha do cliente'], body: [
    shot('vendas', 'Documentos de venda com filtros, totais e exportação.'), helpBlock('vendas'),
    shot('venda-nova', 'Nova fatura: cliente, artigos, IVA e total.'),
    shot('venda-detalhe', 'Fatura emitida: imprimir, enviar por email, recibo, nota de crédito e estado na e-Fatura.'),
    shot('dividas', 'Dívidas de clientes por antiguidade.'), helpBlock('dividas'),
    shot('avencas', 'Avenças: faturação periódica e lembretes de cobrança.'), helpBlock('avencas'),
    shot('artigos', 'Artigos (produtos e serviços) com preço, IVA e conta.'), helpBlock('artigos'),
    shot('cliente', 'Ficha de um cliente: por pagar, movimentos e documentos.'), helpBlock('cliente'),
  ] },
  { id: 'compras', title: 'Compras', subs: ['Faturas de fornecedores', 'Registar uma compra', 'Dívidas a fornecedores', 'Mapa de pagamentos'], body: [
    shot('compras', 'Faturas de fornecedores e despesas.'), helpBlock('compras'),
    shot('compra-nova', 'Registar uma fatura de fornecedor.'),
    shot('compra-detalhe', 'Fatura de fornecedor registada, com o pagamento e o lançamento.'),
    shot('dividas-fornecedores', 'Dívidas a fornecedores por antiguidade.'), helpBlock('dividas-fornecedores'),
    shot('pagamentos', 'Mapa de pagamentos por data de vencimento.'), helpBlock('pagamentos'),
  ] },
  { id: 'efatura', title: 'Fatura eletrónica (e-Fatura)', body: [
    shot('efatura', 'Estado e envio dos documentos à e-Fatura.'), helpBlock('efatura'),
    shot('efatura-recebidos', 'Importar os documentos que os fornecedores comunicaram à e-Fatura.'),
    shot('efatura-configurar', 'Configuração: dados da empresa, certificado e ligação ao Middleware da DNRE.'),
    tip('Enquanto a ligação à DNRE não estiver configurada, as faturas ficam "pendentes" e podem ser enviadas mais tarde, sem perder a numeração.'),
  ] },
  { id: 'contabilidade', title: 'Contabilidade', subs: ['Lançamentos', 'Plano de contas', 'Clientes e fornecedores', 'Reconciliação bancária', 'Imobilizado', 'Sócios, capital e lucros'], body: [
    shot('lancamentos', 'Lista de lançamentos do exercício.'), helpBlock('lancamentos'),
    shot('lancamento-novo', 'Editor de lançamento: débito e crédito têm de ficar iguais.'), helpBlock('lancamento'),
    shot('contas', 'Plano de contas SNCRF.'), helpBlock('contas'),
    shot('terceiros', 'Clientes e fornecedores.'), helpBlock('terceiros'),
    shot('reconciliacao', 'Reconciliação bancária: extrato do banco ao lado da contabilidade.'), helpBlock('reconciliacao'),
    shot('imobilizado', 'Imobilizado: bens e depreciações do exercício.'), helpBlock('imobilizado'),
    shot('socios', 'Sócios, capital e aplicação de resultados.'), helpBlock('socios'),
  ] },
  { id: 'pessoal', title: 'Pessoal', subs: ['Trabalhadores e salários', 'Processamento do mês', 'Faltas e horas extra', 'Férias e 13.º mês', 'Mapa anual', 'DPR (XML)', 'Simulador de custo'], body: [
    shot('pessoal', 'Trabalhadores, processamentos do ano e obrigações (salários, INPS, IRPS).'), helpBlock('pessoal'),
    shot('trabalhador', 'Ficha do trabalhador: dados, vencimento, abonos e modo de IRPS.'),
    shot('processamento', 'Processamento de um mês: ilíquido, descontos e líquido por trabalhador.'),
    shot('faltas', 'Faltas e horas extra registadas, com o efeito no processamento.'),
    own('Faltas e horas extra', 'Registe aqui as faltas (justificadas ou não, baixas, licenças) e as horas extra. Entram no processamento do mês com os descontos e acréscimos do Código Laboral.', [
      'Escolha o trabalhador, o tipo de ausência e as datas. Para uma ausência de parte do dia indique as horas.',
      'As horas extra registam-se por dia; os dias de descanso e os feriados têm acréscimo próprio.',
      'Uma falta registada depois de lançar o processamento fica em aberto e entra no mês seguinte.',
    ]),
    shot('ferias', 'Férias e 13.º mês: direito, gozado e saldo de cada trabalhador.'),
    own('Férias e 13.º mês', 'Mostra o direito a férias de cada trabalhador, os dias gozados e o saldo, e propõe o 13.º mês em dezembro.', [
      'Marque as férias pelo botão do ecrã ou no registo de faltas (tipo "Férias").',
      'Indique o saldo inicial de quem já trabalhava antes de usar o programa.',
    ]),
    shot('mapa-anual', 'Mapa anual de remunerações, com a conferência com a contabilidade.'),
    shot('dpr', 'DPR do mês: folha de rosto e anexo de salários, avisos e exportação em XML.'),
    own('DPR em XML', 'Prepara a Declaração Periódica de Rendimentos do mês a partir do processamento lançado: a folha de rosto e o anexo de salários, em XML, para carregar no portal Porton di Nos Ilha.', [
      'Lance primeiro o processamento de salários do mês.',
      'Em Pessoal → DPR (XML), escolha o mês. O ecrã mostra uma linha por trabalhador (e uma por cada subsídio com retenção autónoma) e o total G1.',
      'Corrija o que aparecer em "Antes de exportar": NIF da empresa ou de um trabalhador inválido (a ligação abre a ficha), repartição de finanças em falta.',
      'Carregue em "Exportar": o programa valida os ficheiros e guarda-os no histórico. Carregue o ZIP no portal.',
      'Se já entregou o mês e precisa de corrigir, exporte outra vez como substituição.',
    ], [
      ['Avisos de NIF', 'Um NIF com menos de 9 algarismos, que não comece por 1 a 5 ou repetido noutra ficha fica assinalado na ficha, na lista de trabalhadores e na DPR. Não impede de gravar a ficha; um NIF inválido impede de exportar a DPR até ser corrigido.'],
      ['Retenção autónoma', 'Subsídio de Natal, prémio e subsídio de férias pagos no mesmo mês têm o IRPS calculado em separado, cada um pela sua fórmula, e linha própria na DPR.'],
      ['REMPE', 'A DPR declara o IRPS e o INPS do trabalhador; o INPS da entidade está incluído no TEU.'],
    ]),
    shot('simulador', 'Simulador: quanto custa contratar, a partir do líquido ou do ilíquido.'),
  ] },
  { id: 'relatorios', title: 'Relatórios, IVA e TEU', subs: ['Balancete', 'Extrato de conta', 'Balanço', 'Demonstração dos resultados', 'Apuramento do IVA'], body: [
    shot('balancete', 'Balancete do exercício.'), helpBlock('relatorios/balancete'),
    shot('razao', 'Extrato de uma conta (razão).'), helpBlock('relatorios/razao'),
    shot('balanco', 'Balanço com o ano anterior.'), helpBlock('relatorios/balanco'),
    shot('dr', 'Demonstração dos resultados por naturezas.'), helpBlock('relatorios/dr'),
    shot('iva', 'Apuramento do IVA do período.'), helpBlock('iva'),
    shot('teu', 'Apuramento do TEU por trimestre numa empresa no REMPE.'),
    helpBlock('teu'),
    tip('O apuramento do TEU só aparece no menu das empresas que estão ou estiveram no REMPE. Numa empresa no REMPE, o Apuramento do IVA avisa que as vendas não levam IVA.'),
  ] },
  { id: 'estatisticas', title: 'Estatísticas', subs: ['Rácios', 'Vendas e artigos', 'Pessoal', 'Orçamento e previsão'], body: [
    helpBlock('estatisticas'),
    shot('racios', 'Rácios financeiros.'),
    shot('estat-vendas', 'Vendas por mês, por artigo e por cliente.'),
    shot('estat-pessoal', 'Estatísticas do Pessoal: custo, efetivo, função, absentismo e horas extra.'),
    own('Estatísticas do Pessoal', 'Junta o que os processamentos de salários lançados dizem sobre o pessoal da empresa.', [
      'Custo com pessoal é o ilíquido mais o INPS pago pela empresa; compara-se com o ano anterior.',
      'Efetivo médio é a média de pessoas processadas por mês; o peso nas vendas divide o custo pelas vendas do ano.',
      'Absentismo são as horas de ausência (sem férias) a dividir pelas horas de trabalho previstas.',
      'O resumo mensal exporta-se para Excel; a nota no fim confere o total com a conta 63 da contabilidade.',
    ]),
    shot('orcamento', 'Orçamento contra o real.'),
    shot('previsao', 'Previsão do fecho do ano.'),
  ] },
  { id: 'dados', title: 'Dados e configuração', subs: ['Importar e exportar', 'Importar do Vendus', 'Exercícios e fecho', 'Fecho do mês', 'Prestação de contas', 'Códigos de IVA', 'Empresa e cópias', 'Histórico de atividade'], body: [
    shot('importar', 'Importar o histórico (SAF-T, Excel) e exportar o SAF-T CV.'), helpBlock('importar'),
    shot('importar-vendus', 'Importar do Vendus: os totais dos dois programas, mês a mês (dados fictícios).'), helpBlock('importar/vendus'),
    shot('exercicios', 'Exercícios: bloquear períodos, fechar e abrir o seguinte.'), helpBlock('exercicios'),
    shot('fecho-mes', 'Fecho do mês: o que falta fazer em cada mês.'), helpBlock('fecho-mes'),
    shot('prestacao-contas', 'Prestação de contas: quem assina, textos, pacote e ata.'), helpBlock('prestacao-contas'),
    shot('codigos-iva', 'Códigos de IVA.'),
    shot('empresa', 'Empresa e cópias: dados, parâmetros fiscais, cópias, utilizadores e integridade.'), helpBlock('empresa'),
    shot('atividade', 'Histórico de atividade: quem fez o quê.'), helpBlock('atividade'),
  ] },
  { id: 'calendario', title: 'Calendário, notificações e atualizações', body: [
    shot('calendario', 'Calendário de prazos dos próximos 45 dias.'), helpBlock('calendario'),
    shot('feriados', 'Feriados oficiais e dias de trabalho da empresa.'),
    shot('notificacoes', 'Notificações da empresa e do programa.'), helpBlock('notificacoes'),
    shot('atualizacoes', 'Atualizações do programa.'), helpBlock('atualizacoes'),
  ] },
  { id: 'faq', title: 'Perguntas frequentes', body: [
    own('Enganei-me num lançamento validado. Como corrijo?', 'Um lançamento validado não se altera nem se apaga: abra-o e use "Estornar". O programa cria o lançamento inverso e pode fazer o certo a seguir. O histórico fica completo, como a lei exige.'),
    own('Emiti uma fatura errada.', 'Uma fatura emitida não se altera. Emita uma nota de crédito a partir dela (total ou parcial) e, se for o caso, uma fatura nova. Uma fatura ainda não comunicada à DNRE pode ser anulada.'),
    own('Como mudo de computador?', 'Em "Empresa e cópias" descarregue uma cópia (.ideia) e abra-a no outro computador em Empresas → "Abrir cópia". Também pode copiar a pasta inteira do programa.'),
    own('Uso o Vendus. Tenho de escrever tudo outra vez?', 'Não. Em "Importar e exportar" → "Vendus" o programa copia os clientes, os artigos, as faturas, as notas de crédito e os recibos, e mostra mês a mês se os totais são iguais. Só lê do Vendus: não altera nada lá.'),
    own('Onde estão os meus dados?', 'Na pasta "dados" do programa, um ficheiro por empresa. Faça cópias regularmente para fora do computador; a cópia encriptada só abre com a palavra-passe que escolher.'),
    own('O programa precisa de internet?', 'Não. A internet só é usada para comunicar as faturas à e-Fatura, procurar atualizações e enviar relatórios de erro (se estiver ligado).'),
  ] },
];

function userGuide() {
  const chapters = USER.map((c, i) => `<section class="chapter" id="${c.id}"><div class="num">Capítulo ${i + 1}</div><h1>${esc(c.title)}</h1>${c.intro ? `<p class="what">${esc(c.intro)}</p>` : ''}${c.body.join('\n')}</section>`).join('\n');
  return `<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>Guia do utilizador</title><style>${CSS}</style></head><body>
    ${cover('Guia do utilizador', 'IDEIA Contabilidade', 'Contabilidade, faturação e salários para empresas de Cabo Verde. Todos os módulos, passo a passo, com imagens do programa.')}
    ${toc(USER)}${chapters}</body></html>`;
}

// ------------------------------------------------------------------ guia técnico
const TECH = [
  ['Introdução e como contribuir', ['docs/README.md', 'CONTRIBUTING.md']],
  ['Visão geral', ['docs/01-visao-geral.md']],
  ['Instalação e configuração', ['docs/02-instalacao.md']],
  ['Arquitetura', ['docs/03-arquitetura.md']],
  ['Modelo de dados', ['docs/04-modelo-de-dados.md']],
  ['Regras contabilísticas', ['docs/05-regras-contabilisticas.md']],
  ['API', ['docs/06-api.md']],
  ['Importação e exportação', ['docs/07-importacao-exportacao.md']],
  ['Importação do Vendus', ['docs/31-importacao-vendus.md']],
  ['Estatísticas', ['docs/08-estatisticas.md']],
  ['Testes e qualidade', ['docs/09-testes.md']],
  ['Vendas', ['docs/12-vendas.md']],
  ['Compras', ['docs/14-compras.md']],
  ['Fatura eletrónica', ['docs/15-efatura.md']],
  ['Reconciliação bancária', ['docs/11-reconciliacao-bancaria.md']],
  ['Imobilizado', ['docs/16-imobilizado.md']],
  ['Fiscalidade e pessoal', ['docs/18-fiscalidade-e-pessoal.md']],
  ['Utilizadores e perfis', ['docs/17-utilizadores.md']],
  ['Envio de erros', ['docs/19-envio-de-erros.md']],
  ['Servidor online', ['docs/21-servidor.md']],
  ['Atualizações e notificações', ['docs/22-atualizacoes-e-notificacoes.md']],
  ['Código Comercial e das Sociedades', ['docs/25-codigo-comercial-sociedades.md']],
  ['REMPE', ['docs/26-rempe.md']],
  ['DPR — Declaração Periódica de Rendimentos', ['docs/28-dpr.md']],
  ['Empresas REMPE e organizada juntas', ['docs/29-empresas-juntas.md']],
  ['Cenários do contabilista', ['docs/27-cenarios-contabilista.md']],
  ['Decisões de arquitetura (ADR)', readdirSync(join(ROOT, 'docs/adr')).filter((f) => f.endsWith('.md')).sort().map((f) => 'docs/adr/' + f)],
  ['Avaliação de qualidade', ['docs/13-avaliacao-qualidade.md']],
  ['Roadmap', ['docs/10-roadmap.md']],
  ['Anexo: documentação técnica da versão', [`docs/tecnica/documentacao-tecnica-v${VERSION}.md`]],
];

const slug = (t) => t.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
function techGuide() {
  const fileChapter = {};
  TECH.forEach(([, files], i) => files.forEach((f) => { fileChapter[f.split('/').pop()] = 'cap-' + (i + 1); }));
  const chapters = TECH.map(([title, files], i) => {
    const html = files.map((f) => {
      let md = readFileSync(join(ROOT, f), 'utf8');
      md = md.replace(/^# .*\n/, (m) => (files.length > 1 ? m.replace('# ', '## ') : ''));
      let out = marked.parse(md, { gfm: true });
      out = out.replace(/<h([2-4])>(.*?)<\/h\1>/g, (m, n, t) => `<h${n} id="${slug(t.replace(/<[^>]+>/g, ''))}">${t}</h${n}>`);
      out = out.replace(/src="(?!https?:|data:)([^"]+)"/g, (m, img) => `src="${dataUri(join(ROOT, dirname(f), img))}"`);
      // ligações entre documentos: para o capítulo (ou a secção) dentro do PDF; o resto fica como texto
      out = out.replace(/href="([^"#]*?)(#[^"]*)?"/g, (m, file, anchor) => {
        if (/^https?:/.test(file)) return m;
        const ch = fileChapter[file.split('/').pop()];
        if (ch) return `href="${anchor ? '#' + slug(decodeURIComponent(anchor.slice(1))) : '#' + ch}"`;
        return anchor && !file ? `href="#${slug(decodeURIComponent(anchor.slice(1)))}"` : 'href="#"';
      });
      return out;
    }).join('\n<hr>\n');
    return `<section class="chapter" id="cap-${i + 1}"><div class="num">Capítulo ${i + 1}</div><h1>${esc(title)}</h1>${html}</section>`;
  }).join('\n');
  return `<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>Guia técnico</title><style>${CSS}</style></head><body>
    ${cover('Guia técnico para programadores', 'IDEIA Contabilidade', 'Arquitetura, modelo de dados, regras contabilísticas, API, módulos, testes, instalação e operação: tudo o que é preciso para conhecer e continuar a plataforma.')}
    ${toc(TECH.map(([title], i) => ({ id: 'cap-' + (i + 1), title })))}${chapters}</body></html>`;
}

await pdf(userGuide(), `IDEIA-Contabilidade-Guia-do-utilizador-v${VERSION}.pdf`, 'Guia do utilizador');
await pdf(techGuide(), `IDEIA-Contabilidade-Guia-tecnico-v${VERSION}.pdf`, 'Guia técnico');
