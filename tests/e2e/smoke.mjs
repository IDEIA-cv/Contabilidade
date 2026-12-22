// Teste de fumo no browser (Playwright): percorre todos os ecrãs, cria uma empresa e um lançamento, e falha se houver erros na consola.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/smoke.mjs
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync, readFileSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1360, height: 900 } });
const errors = [];
let expect400 = false; // recusas esperadas (teste de perfis)
page.on('console', (m) => { if (m.type() === 'error' && !(expect400 && m.text().includes('status of 400'))) errors.push(`[console] ${m.text()} ${m.location()?.url || ''} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

async function visit(hash, name, waitFor = '.content h1') {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 10000 });
  await page.waitForLoadState('networkidle');
  const alert = await page.$('.content .alert.bad');
  if (alert) errors.push(`[${name}] ${await alert.innerText()}`);
  await page.screenshot({ path: `${OUT}${name}.png`, fullPage: true });
  console.log('ok', name);
}

const c = `c/${COMPANY}`;
await visit('', '01-empresas');
await visit(`${c}/painel`, '02-painel', '.kpi');
// separadores do Painel: abre no Resumo; as Notificações trocam sem recarregar, com o rato ou as setas, e ficam no endereço
if (!(await page.isVisible('#pp-resumo .kpi')) || await page.isVisible('#pp-notificacoes')) errors.push('[painel] devia abrir no separador Resumo');
// Resumo com menos informação: ficam as vendas do mês e as dívidas vencidas; orçamentos e prazos médios estão escondidos
if (!(await page.isVisible('#pn-month')) || !(await page.isVisible('#pn-overdue')) || await page.$('#pn-quotes, #pn-terms')) errors.push('[painel] cartões do Resumo errados');
// "com IVA" / "sem IVA" em cada cartão (a empresa de demonstração está no regime normal)
const vat = await page.$$eval('#pp-resumo [data-vat]', (els) => Object.fromEntries(els.map((e) => [e.dataset.vat, e.textContent])));
for (const [text, keys] of [['sem IVA', ['vn', 'mb', 'ebitda', 'rl', 'sold', 'month', 'flow', 'costs', 'top', 'assets']], ['com IVA', ['mfl', 'debts', 'overdue']]]) {
  for (const k of keys) if (vat[k] !== text) errors.push(`[painel] cartão ${k}: "${vat[k]}" em vez de "${text}"`);
}
await page.click('#pt-notificacoes');
if (await page.isVisible('#pp-resumo') || !(await page.isVisible('#pp-notificacoes')) || !page.url().endsWith('painel?tab=notificacoes')) errors.push('[painel] separador Notificações não abriu');
const notices = () => page.locator('#pp-notificacoes > .alert, #pp-notificacoes > .card').count();
if (Number(await page.innerText('#pt-count')) !== await notices()) errors.push('[painel] número de avisos errado no separador');
await page.keyboard.press('ArrowLeft');
if (!(await page.isVisible('#pp-resumo')) || page.url().includes('tab=')) errors.push('[painel] a seta não voltou ao Resumo');
await page.goBack();
await page.waitForSelector('#pp-notificacoes', { state: 'visible' });
if (await page.isVisible('#pp-resumo')) errors.push('[painel] "Voltar" não regressou ao separador anterior');
// aviso do uso por várias pessoas: visível na primeira vez, fecha e não volta depois de recarregar
if (!(await page.isVisible('#shared-notice')) || !(await page.innerText('#shared-notice')).includes('pasta partilhada')) errors.push('[painel] aviso de uso partilhado em falta');
await page.click('#shared-notice-ok');
if (Number((await page.textContent('#pt-count')) || 0) !== await notices()) errors.push('[painel] número de avisos não desceu ao fechar o aviso');
await page.reload();
await page.waitForSelector('#pp-notificacoes', { state: 'visible' });
if (await page.isVisible('#shared-notice')) errors.push('[painel] o aviso de uso partilhado voltou depois de fechado');
await visit(`${c}/lancamentos`, '03-lancamentos', 'tbody#rows tr');
await visit(`${c}/contas`, '04-contas');
await visit(`${c}/terceiros`, '05-terceiros');
for (const r of ['balancete', 'razao?account=121', 'diario', 'balanco', 'dr']) await visit(`${c}/relatorios/${r}`, `06-relatorio-${r.split('?')[0]}`);
await visit(`${c}/iva?from=1&to=3`, '07-iva');
for (const t of ['racios', 'vendas', 'compras', 'prazos', 'vendas?from=11&to=12&family=0', 'gastos', 'terceiros', 'orcamento', 'previsao', 'indicadores', 'relatorio']) await visit(`${c}/estatisticas/${t}`, `08-stats-${t.split("?")[0]}${t.includes("?") ? "-filtro" : ""}`);
for (const t of ['pendentes', 'conciliados', 'mapa', 'extratos']) await visit(`${c}/reconciliacao?account=121&tab=${t}`, `09-reconciliacao-${t}`, '#tab .card, #tab .alert, #tab .kpis');
await visit(`${c}/importar`, '09-importar');
await visit(`${c}/exercicios`, '10-exercicios');
await visit(`${c}/empresa`, '11-empresa', '#audit table.activity');
// histórico de atividade: filtro por área e descrições legíveis com ligação
await visit(`${c}/atividade`, '11-historico-atividade', 'table.activity');
await page.selectOption('#act-f [name=area]', 'venda');
await page.waitForFunction(() => /Emitiu|Anulou|Associou|Gravou|Desfez/.test(document.querySelector('table.activity tbody')?.innerText || ''));
if (!(await page.$('table.activity tbody a[href*="/vendas/"]'))) errors.push('[atividade] operações de venda sem ligação ao documento');
console.log('ok', 'histórico de atividade filtrado por área');

// fluxo: criar empresa nova e um lançamento validado
await page.goto(`${BASE}/#/`);
await page.click('#create');
const name = 'Teste E2E ' + Date.now();
await page.fill('.modal [name=name]', name);
await page.fill('.modal [name=nif]', '123456789');
await page.click('.modal button.primary');
await page.waitForSelector('#wz-step'); // empresa nova: abre o assistente de arranque
await page.goto(page.url().replace('/arranque', '/lancamento/novo'));
await page.waitForSelector('#lines tr');
await page.fill('#head [name=description]', 'Realização de capital (teste)');
const rows = await page.$$('#lines tr');
await rows[0].$eval('[name=account]', (i, v) => { i.value = v; i.dispatchEvent(new Event('input')); }, '121');
await (await rows[0].$('[name=debit]')).fill('50.000,00');
await rows[1].$eval('[name=account]', (i, v) => { i.value = v; i.dispatchEvent(new Event('input')); }, '51');
await (await rows[1].$('[name=credit]')).fill('50.000,00');
await page.screenshot({ path: `${OUT}12-editor.png`, fullPage: true });
await page.click('#validate');
const t = page.locator('.toast.good', { hasText: 'Lançamento validado' });
await t.waitFor({ timeout: 10000 });
console.log('ok', '12-lancamento-validado:', await t.innerText());
const cNew = page.url().split('#/')[1].split('/lancamento')[0];

// anexar um documento ao lançamento validado
await visit(`${cNew}/lancamentos`, '13-lancamentos-nova', 'tbody#rows tr[data-id]');
await page.click('tbody#rows tr[data-id]');
await page.waitForSelector('#att-file', { state: 'attached' });
await page.setInputFiles('#att-file', { name: 'fatura-teste.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 teste e2e') });
await page.waitForSelector('#att-list a[target=_blank]');
console.log('ok', '14-anexo:', await page.innerText('#att-list a[target=_blank]'));
await page.screenshot({ path: `${OUT}14-anexo.png`, fullPage: true });

// compras por folha: pré-visualização com totais, importação e a mesma folha outra vez (tudo saltado)
await visit(`${cNew}/importar`, '16-importar-compras');
await page.selectOption('#csv-type', 'compras');
if (await page.isVisible('#csv-year-wrap')) errors.push('[importar] exercício dos saldos visível nas compras');
const folha = `tipo;data;documento;fornecedor;nif;pais;total;iva;moeda;cambio\nfatura;${new Date().toLocaleDateString('pt-PT')};FT 1;Gráfica Inventada;234567891;;1.150,00;150,00;;\nfatura-recibo;${new Date().toLocaleDateString('pt-PT')};INV-1;Cloud Example;;US;10,00;;USD;101,5\n`;
await page.setInputFiles('#csv-file', { name: 'compras.csv', mimeType: 'text/csv', buffer: Buffer.from(folha) });
for (const [btn, want] of [['#csv-preview', 'A importar: 2, total 2 165,00'], ['#csv-import', 'Importação concluída: 2'], ['#csv-import', 'saltadas: 2']]) {
  await page.click(btn);
  try { await page.waitForFunction((t) => (document.querySelector('#csv-out .alert')?.innerText || '').replace(/[\u00a0\u202f.]/g, ' ').includes(t), want, { timeout: 8000 }); } catch { errors.push(`[importar compras] esperava "${want}": ${await page.innerText('#csv-out')}`); }
}
await page.screenshot({ path: `${OUT}16-importar-compras.png`, fullPage: true });
console.log('ok', '16-importar-compras');

// reconciliação: importar extrato, conciliação automática do depósito e lançamento da comissão
await visit(`${cNew}/reconciliacao?account=121`, '17-reconciliacao-vazia', '#tab .alert');
await page.click('#import');
const today = new Date();
const d = (n) => { const x = new Date(today); x.setDate(x.getDate() + n); return x.toLocaleDateString('pt-PT'); };
const extrato = `Data;Descritivo;Débito;Crédito;Saldo\n${d(0)};Depósito capital;;50.000,00;50.000,00\n${d(0)};Comissão;150,00;;49.850,00\n`;
await page.setInputFiles('#bank-file', { name: 'extrato.csv', mimeType: 'text/csv', buffer: Buffer.from(extrato) });
await page.waitForSelector('#bank-prev .alert.good');
await page.click('.modal button.primary');
await page.waitForSelector('#tb-bank input[data-bank]');
await page.check('#tb-bank input[data-bank]');
await page.click('#create');
await page.fill('.modal [name=counterpart]', '698');
await page.click('.modal button.primary');
await page.waitForSelector('.toast.good >> text=conciliado');
await page.waitForSelector('#tb-bank .empty');
const diff = await page.innerText('.kpi:nth-child(4) .value');
if (diff.trim() !== '0,00') errors.push(`[reconciliação] diferença por explicar ${diff}`);
await page.screenshot({ path: `${OUT}17-reconciliacao.png`, fullPage: true });
console.log('ok', '17-reconciliacao: diferença', diff);

// exportar o balancete para Excel
await visit(`${cNew}/relatorios/balancete`, '15-balancete-nova', '#out table');
const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#xlsx')]);
const xlsxPath = `${OUT}balancete.xlsx`;
await dl.saveAs(xlsxPath);
const head = readFileSync(xlsxPath).subarray(0, 2).toString();
if (head !== 'PK') errors.push('[xlsx] ficheiro exportado não é um ZIP/XLSX');
console.log('ok', '16-excel:', dl.suggestedFilename());

// vendas: ecrãs da empresa de demonstração
await visit(`${c}/vendas`, '18-vendas', 'table#list tbody tr[data-id]');
// exportar em ZIP: dois documentos selecionados, depois todos os filtrados
{
  const boxes = await page.$$('table#list [data-sel]');
  await boxes[0].check();
  await boxes[1].check();
  await page.waitForSelector('#sel-zip >> text=Exportar 2 em ZIP');
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#sel-zip')]);
  if (!/^documentos_vendas_.*\.zip$/.test(dl.suggestedFilename())) errors.push('[zip] nome: ' + dl.suggestedFilename());
  const buf = readFileSync(await dl.path());
  if (buf.subarray(0, 2).toString() !== 'PK') errors.push('[zip] ficheiro não é ZIP');
  await page.screenshot({ path: `${OUT}18-vendas-selecao.png`, fullPage: false });
  console.log('ok', '18-vendas-zip', dl.suggestedFilename(), buf.length, 'bytes');
  await page.click('#sel-clear');
  await page.click('#sel-zip');
  await page.waitForSelector('.modal button.primary');
  const [dl2] = await Promise.all([page.waitForEvent('download'), page.click('.modal button.primary')]);
  if (!dl2.suggestedFilename().endsWith('.zip')) errors.push('[zip] filtrados');
}
// tema escuro escolhido à mão, e de volta a automático
await page.selectOption('#theme-select', 'dark');
if ((await page.getAttribute('html', 'data-theme')) !== 'dark') errors.push('[tema] escuro não aplicado');
await page.reload();
await page.waitForSelector('table#list');
if ((await page.getAttribute('html', 'data-theme')) !== 'dark') errors.push('[tema] não ficou guardado');
await page.screenshot({ path: `${OUT}18-vendas-tema-escuro.png`, fullPage: false });
await page.selectOption('#theme-select', 'auto');
await visit(`${c}/vendas?pay=aberto`, '18-vendas-por-receber', 'table#list');
await visit(`${c}/artigos`, '19-artigos', '#rows tr[data-id]');
await visit(`${c}/dividas`, '19-dividas', 'table#debtors tbody tr');
await visit(`${c}/avencas`, '19-avencas', 'table#t-rec tbody tr');
await visit(`${c}/cliente/1`, '19-cliente', '#t-open');
await visit(`${c}/terceiro/6?tab=extrato`, '19-fornecedor-extrato', '#t-st tbody tr');

// compras: lista, dívidas a fornecedores, mapa de pagamentos, ficha do fornecedor, registo e pagamento
await visit(`${c}/compras`, '19-compras', 'table#list tbody tr[data-id]');
await visit(`${c}/dividas-fornecedores`, '19-dividas-fornecedores', 'table#creditors tbody tr');
await visit(`${c}/pagamentos`, '19-mapa-pagamentos', 'table#sched');
await visit(`${c}/terceiro/6`, '19-fornecedor-faturas', '#t-open');
await visit(`${c}/compras/novo?type=FC`, '19-compra-nova', '#lines tr');
await page.fill('[name=supplier]', await page.$eval('#dl-sups option', (o) => o.value));
await page.dispatchEvent('[name=supplier]', 'change');
await page.fill('[name=supplier_doc]', 'E2E-' + Date.now());
await page.fill('[name=date]', '2025-12-01');
await page.fill('#lines tr [name=description]', 'Compra de teste');
await page.fill('#lines tr [name=account]', '6268 — Outros serviços');
await page.fill('#lines tr [name=price]', '1.000,00');
await page.click('#register');
await page.click('.modal button.primary');
await page.waitForSelector('#pay');
await page.click('#pay');
await page.fill('.modal [name=date]', '2025-12-02');
await page.click('.modal button.primary');
await page.waitForSelector('.badge.good >> text=Pago');
await page.screenshot({ path: `${OUT}19-compra-paga.png`, fullPage: true });
console.log('ok', '19-compra-registada-e-paga');
// e-Fatura: fila (verificação com o XSD), configuração e documentação oficial
await visit(`${c}/efatura?status=`, '20-efatura', '#ef-docs tbody tr[data-id]');
await page.click('[data-check]');
await page.waitForSelector('#out .alert');
if (!(await page.innerText('#out')).includes('cumpre o XSD')) errors.push('[efatura] XML não cumpre o XSD: ' + (await page.innerText('#out')));
// documentos recebidos: ZIP com uma FT de um fornecedor conhecido e uma FR de um fornecedor novo
await visit(`${c}/efatura/recebidos`, '20-efatura-recebidos', '#rec-file');
await page.setInputFiles('#rec-file', new URL('./fixtures/efatura-recebidos.zip', import.meta.url).pathname);
await page.check('#rec-register');
await page.click('#rec-preview');
await page.waitForSelector('#rec-import');
{
  const txt = await page.innerText('#rec-out');
  if (txt.includes('2 a importar')) {
    await page.click('#rec-import');
    await page.waitForSelector('#rec-out .alert.good');
  } else if (!txt.includes('2 já existem')) errors.push('[recebidos] pré-visualização: ' + txt); // já importados numa execução anterior
}
await page.screenshot({ path: `${OUT}20-efatura-recebidos-importados.png`, fullPage: true });
console.log('ok', '20-efatura-recebidos-importados');
await visit(`${c}/efatura/conferencia`, '20-efatura-conferencia', '#conf tbody tr');
await visit(`${c}/efatura/configurar`, '20-efatura-config', '#cfg [name=led]');
await visit(`${c}/efatura/documentacao`, '20-efatura-docs', '.steps');
{
  const href = await page.$eval('.doc-list a[href*="efatura.doc"]', (a) => a.href);
  const r = await page.request.get(href);
  if (r.status() !== 200 || !(r.headers()['content-type'] || '').includes('pdf')) errors.push('[efatura] manual não descarrega');
}
await visit(`${c}/cliente/1?tab=extrato&from=2025-01-01&to=2025-12-31`, '19-cliente-extrato', '#t-st');
{
  const [pop] = await Promise.all([page.waitForEvent('popup'), page.click('#print-st')]);
  await pop.waitForLoadState();
  if (!(await pop.innerText('body')).includes('Extrato de conta corrente')) errors.push('[extrato] impressão sem título');
  await pop.screenshot({ path: `${OUT}19-extrato-impressao.png`, fullPage: true });
  await pop.close();
}

// vendas na empresa nova: artigo, cliente, fatura emitida, pagamento e impressão
await visit(`${cNew}/artigos`, '20-artigos-nova', '#rows');
await page.click('#fams');
await page.fill('.modal [name=name]', 'Serviços de teste');
await page.selectOption('.modal #fam-form [name=kind]', 'S');
await page.click('#fam-save');
await page.waitForSelector('#fam-rows >> text=Serviços de teste');
await page.click('.modal footer button');
await page.waitForSelector('#family >> text=Serviços de teste', { state: 'attached' });
await page.click('#new');
await page.selectOption('.modal [name=family_id]', { label: 'Serviços de teste' });
await page.fill('.modal [name=name]', 'Serviço de teste');
await page.selectOption('.modal [name=kind]', 'S');
await page.fill('.modal [name=price_vat]', '1.150,00');
await page.click('.modal button.primary');
await page.waitForSelector('#rows tr[data-id]');
await visit(`${cNew}/vendas/novo?type=FT`, '21-fatura-nova', '#lines tr');
await page.click('#new-cust');
await page.fill('.modal [name=name]', 'Cliente Teste E2E');
await page.fill('.modal [name=nif]', '299999999');
await page.click('.modal button.primary');
await page.waitForSelector('.toast.good >> text=Cliente guardado');
await page.fill('#lines tr [name=item]', 'S0001 — Serviço de teste');
await page.dispatchEvent('#lines tr [name=item]', 'change');
await page.fill('#lines tr [name=qty]', '2');
await page.dispatchEvent('#lines tr [name=qty]', 'input');
const total = (await page.innerText('#totals .grand td.num')).trim();
if (total !== '2 300,00 ECV') errors.push(`[fatura] total calculado ${total}`);
await page.click('#issue');
await page.click('.modal button.primary');
await page.waitForSelector('.page-head h1 >> text=FT ');
await page.screenshot({ path: `${OUT}22-fatura-emitida.png`, fullPage: true });
console.log('ok', '22-fatura-emitida', await page.innerText('.page-head h1'));
await page.click('#pay');
await page.click('.modal button.primary');
await page.waitForSelector('.badge.good >> text=Pago');
const [popup] = await Promise.all([page.waitForEvent('popup'), page.click('#print')]);
await popup.waitForLoadState();
const printed = await popup.innerText('body');
if (!printed.includes('Cliente Teste E2E') || !printed.includes('2 300,00')) errors.push('[impressão] documento sem cliente ou total');
await popup.screenshot({ path: `${OUT}23-fatura-impressao.png`, fullPage: true });
await popup.close();
console.log('ok', '23-impressao');

// associar documentos, duplicar com associação, nota de crédito e recibo a partir da lista
{
  const ftUrl = page.url();
  await page.click('#copy');
  await page.selectOption('.modal [name=type]', 'OR');
  if (!(await page.isChecked('.modal [name=link]'))) errors.push('[duplicar] outro tipo devia propor associar');
  await page.click('.modal button.primary');
  await page.waitForSelector('#issue');
  await page.click('#issue');
  await page.click('.modal button.primary');
  await page.waitForSelector('#related');
  if (!(await page.innerText('#related')).includes('FT ')) errors.push('[duplicar] orçamento sem a fatura associada');
  await page.goto(ftUrl);
  await page.waitForSelector('#related [data-unlink]');
  await page.click('#related [data-unlink]'); // desfaz a associação ao orçamento e volta a fazê-la pela pesquisa
  await page.waitForFunction(() => !document.querySelector('#related [data-unlink]'));
  await page.click('#link');
  await page.waitForSelector('.modal [data-pick]');
  await page.screenshot({ path: `${OUT}24-associar-escolher.png`, fullPage: false });
  await page.click('.modal [data-pick]');
  await page.waitForSelector('#related [data-unlink]');
  await page.screenshot({ path: `${OUT}24-documentos-relacionados.png`, fullPage: true });
  console.log('ok', '24-documentos-relacionados');

  await visit(`${c}/vendas`, '25-vendas-lista', '[data-from=NC]');
  await page.click('[data-from=NC]');
  await page.waitForSelector('.modal [data-pick]');
  await page.screenshot({ path: `${OUT}25-nota-credito-escolher.png`, fullPage: false });
  await page.click('.modal [data-pick]');
  await page.waitForSelector('.page-head h1 >> text=Nota de crédito');
  console.log('ok', '25-nota-credito-rascunho');
  await visit(`${c}/vendas`, '25-vendas-lista', '[data-from=RC]');
  await page.click('[data-from=RC]');
  await page.waitForSelector('.modal [data-pick]');
  await page.click('.modal [data-pick]');
  await page.waitForSelector('.modal [name=amount], .modal [name=date]');
  await page.screenshot({ path: `${OUT}26-recibo-pagamento.png`, fullPage: false });
  console.log('ok', '26-recibo-da-lista');
}

// v0.9: códigos de IVA e pessoal (só abrir: a lógica está coberta por tests/unit/GapsTest.php)
await visit(`${c}/iva/codigos`, '29-iva-codigos', 'table tbody tr');
await visit(`${c}/pessoal`, '30-pessoal', '#new-emp');

// imobilizado: criar um bem, ver a ficha, lançar e anular as depreciações do exercício
{
  await visit(`${c}/imobilizado`, '27-imobilizado', '#new');
  await page.click('#new');
  await page.waitForSelector('#f [name=description]');
  await page.fill('#f [name=description]', 'Portátil de teste E2E ' + Date.now());
  await page.selectOption('#f [name=category]', 'informatica');
  await page.fill('#f [name=acquisition_date]', `${await page.evaluate(() => document.querySelector('#year-select')?.value || new Date().getFullYear())}-03-15`);
  await page.fill('#f [name=cost]', '120.000,00');
  await page.screenshot({ path: `${OUT}27-imobilizado-novo.png`, fullPage: true });
  await page.click('#save');
  await page.waitForSelector('#dispose');
  await page.screenshot({ path: `${OUT}27-imobilizado-ficha.png`, fullPage: true });
  console.log('ok', '27-imobilizado-ficha');
  await visit(`${c}/imobilizado`, '27-imobilizado', '#post, #unpost');
  if (await page.$('#post')) {
    await page.click('#post');
    await page.waitForSelector('.modal button.primary');
    await page.click('.modal button.primary');
    await page.waitForSelector('#unpost');
    await page.screenshot({ path: `${OUT}27-imobilizado-lancado.png`, fullPage: true });
    console.log('ok', '27-imobilizado-lancado');
  }
  await page.click('#unpost');
  await page.waitForSelector('.modal button.danger');
  await page.click('.modal button.danger');
  await page.waitForSelector('#post');
  console.log('ok', '27-imobilizado-anulado');
}

// utilizadores: ativar acessos, criar um colaborador, entrar como colaborador (sem acesso a ações do contabilista), desligar no fim
{
  const st = await page.evaluate(async () => (await fetch('api.php?action=auth.status')).json());
  if (!(st.data ?? st).enabled) {
    await visit(`${c}/empresa`, '28-acessos', '#setup-go');
    await page.fill('#access [name=username]', 'admin');
    await page.fill('#access [name=name]', 'Contabilista E2E');
    await page.fill('#access [name=password]', 'segredo1');
    await page.fill('#access [name=password2]', 'segredo1');
    await page.click('#setup-go');
    await page.waitForSelector('#u-new');
    await page.click('#u-new');
    await page.fill('.modal [name=username]', 'rui');
    await page.fill('.modal [name=name]', 'Rui Colaborador');
    await page.selectOption('.modal [name=role]', 'colaborador');
    await page.fill('.modal [name=password]', 'segredo2');
    await page.click('.modal button.primary');
    await page.waitForSelector('[data-edit=rui]');
    await page.screenshot({ path: `${OUT}28-utilizadores.png`, fullPage: true });
    console.log('ok', '28-utilizadores');
    // colaborador não pode lançar depreciações (reservado ao contabilista)
    expect400 = true;
    const denied = await page.evaluate(async (co) => {
      await fetch('api.php?action=auth.logout', { method: 'POST', headers: { 'X-Requested-With': 'IDEIA' } });
      await fetch('api.php?action=auth.login', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify({ username: 'rui', password: 'segredo2' }) });
      const r = await fetch(`api.php?action=accounts.save&c=${co}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify({ code: '9999', name: 'x' }) });
      return (await r.json()).error || 'sem erro';
    }, COMPANY);
    expect400 = false;
    if (!/contabilista/.test(denied)) errors.push(`[utilizadores] colaborador não foi travado numa ação de contabilista: ${denied}`);
    // colaborador (sessão de rui): não vê "Nova conta" nem "Fechar exercício", mas vê "Novo bem"
    await visit(`${c}/contas`, '28-colaborador-contas', '.content h1');
    if (await page.isVisible('#new')) errors.push('[utilizadores] colaborador vê "Nova conta"');
    await visit(`${c}/imobilizado`, '28-colaborador-imobilizado', '.content h1');
    if (!(await page.isVisible('#new'))) errors.push('[utilizadores] colaborador não vê "Novo bem"');
    if (await page.isVisible('#post')) errors.push('[utilizadores] colaborador vê "Lançar depreciações"');
    // só leitura: nenhum botão de alteração visível
    await page.evaluate(async () => {
      const h = { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' };
      await fetch('api.php?action=auth.logout', { method: 'POST', headers: h });
      await fetch('api.php?action=auth.login', { method: 'POST', headers: h, body: JSON.stringify({ username: 'admin', password: 'segredo1' }) });
      await fetch('api.php?action=auth.user_save', { method: 'POST', headers: h, body: JSON.stringify({ username: 'ana', name: 'Ana Consulta', role: 'leitura', password: 'segredo3' }) });
      await fetch('api.php?action=auth.logout', { method: 'POST', headers: h });
      await fetch('api.php?action=auth.login', { method: 'POST', headers: h, body: JSON.stringify({ username: 'ana', password: 'segredo3' }) });
    });
    for (const [p, n] of [['vendas', 'vendas'], ['vendas/1', 'venda'], ['lancamentos', 'lancamentos'], ['imobilizado/1', 'bem']]) {
      await visit(`${c}/${p}`, `28-leitura-${n}`, '.content h1');
      const vis = await page.$$eval('.content button.primary:not(.ro-ok), .content button.danger', (bs) => bs.filter((b) => b.offsetParent).map((b) => b.textContent.trim()));
      if (vis.length) errors.push(`[utilizadores] só leitura vê botões de alteração em ${p}: ${vis.join(', ')}`);
    }
    if (!(await page.isVisible('.topbar >> text=Só leitura'))) errors.push('[utilizadores] falta o aviso "Só leitura"');
    await page.evaluate(async () => {
      await fetch('api.php?action=auth.logout', { method: 'POST', headers: { 'X-Requested-With': 'IDEIA' } });
      await fetch('api.php?action=auth.login', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify({ username: 'admin', password: 'segredo1' }) });
    });
    await visit(`${c}/empresa`, '28-acessos', '#acc-off');
    await page.click('#acc-off');
    await page.fill('.modal [name=password]', 'segredo1');
    await page.click('.modal button.danger');
    await page.waitForSelector('#setup-go');
    console.log('ok', '28-acessos-desligados');
  }
}

// ajuda contextual (?) e cópia encriptada: descarregar com palavra-passe e abrir de novo como empresa nova
{
  await visit(`${c}/relatorios/balanco`, '29-ajuda-fechada', '.help-btn');
  await page.click('.help-btn');
  await page.waitForSelector('.help-panel:not([hidden])');
  if (!(await page.innerText('.help-panel')).includes('ativo')) errors.push('[ajuda] painel do balanço sem o texto esperado');
  await page.screenshot({ path: `${OUT}29-ajuda-balanco.png`, fullPage: false });
  for (const p of ['lancamentos', 'contas', 'iva', 'exercicios', 'reconciliacao?account=121', 'imobilizado',
    // v0.11.2: ajuda também nos ecrãs de faturação e gestão
    'painel', 'vendas', 'vendas/novo?type=FT', 'artigos', 'compras', 'dividas-fornecedores', 'pagamentos', 'efatura', 'estatisticas/racios']) {
    await visit(`${c}/${p}`, '29-ajuda-' + p.split('?')[0].replace('/', '-'), '.help-btn');
  }
  await page.click('.help-btn');
  await page.click('.help-close');
  if (await page.isVisible('.help-panel')) errors.push('[ajuda] o painel não fechou');
  console.log('ok', '29-ajuda-contextual');

  await visit(`${c}/empresa`, '30-empresa', '#backup-enc');
  await page.click('#backup-enc');
  await page.fill('.modal [name=password]', 'cofre-e2e-1');
  await page.fill('.modal [name=password2]', 'cofre-e2e-1');
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('.modal button.primary')]);
  const encPath = `${OUT}copia-encriptada.ideia`;
  await dl.saveAs(encPath);
  if (readFileSync(encPath).subarray(0, 8).toString() !== 'IDEIAENC') errors.push('[cópia encriptada] o ficheiro não está encriptado');
  await page.goto(`${BASE}/#/`);
  await page.click('#restore');
  await page.setInputFiles('.modal input[type=file]', encPath);
  await page.waitForSelector('.modal #enc-pw:not([hidden])');
  await page.fill('.modal [name=password]', 'cofre-e2e-1');
  await page.screenshot({ path: `${OUT}30-abrir-copia-encriptada.png`, fullPage: false });
  await page.click('.modal button.primary');
  await page.waitForSelector('.kpi');
  console.log('ok', '30-copia-encriptada');
}

await browser.close();
if (errors.length) {
  console.error('\nERROS:\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nSem erros na consola.');
