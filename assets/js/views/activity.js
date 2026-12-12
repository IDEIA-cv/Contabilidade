// Histórico de atividade: quem fez o quê na empresa (registo de auditoria) e, se pedido, entradas e saídas (registo de acessos).
// O contabilista vê todos e filtra por utilizador; colaborador e só leitura veem só a sua atividade (imposto pelo servidor).
// Usado no ecrã "Histórico de atividade" (rota atividade, também "A minha atividade" no menu do avatar) e, em versão
// compacta, no cartão "Registo de auditoria" de Empresa e cópias.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, money, fmtDate, toast, debounce, pager, bindPager, pageSize } from '../util.js';
import { downloadXlsx } from '../xlsx.js';

/** Eventos do registo de acessos (também usados em Utilizadores e acessos → Registo de acessos). */
export const ACCESS_EVENTS = {
  entrada: 'Entrou', saida: 'Saiu', 'entrada.falhada': 'Tentativa de entrada falhada', 'entrada.recusada': 'Entrada recusada (utilizador desativado)',
  'utilizador.bloqueado': 'Bloqueado por tentativas falhadas', 'acessos.ativados': 'Acessos ativados', 'acessos.desligados': 'Acessos desligados',
  'utilizador.criado': 'Utilizador criado', 'utilizador.alterado': 'Utilizador alterado', 'utilizador.apagado': 'Utilizador apagado', 'palavra_passe.alterada': 'Mudou a sua palavra-passe',
  'termos.aceites': 'Aceitou os termos de utilização', 'atualizacao.continuar': 'Continuou uma atualização interrompida ou com autoteste falhado',
};

export const AREAS = {
  venda: 'Vendas', compra: 'Compras', lancamento: 'Lançamentos', artigo: 'Artigos', terceiro: 'Clientes e fornecedores', avenca: 'Avenças',
  cobranca: 'Cobranças', pessoal: 'Pessoal', imobilizado: 'Imobilizado', inventario: 'Inventário', iva: 'IVA', irpc: 'IRPC', efatura: 'Fatura eletrónica',
  extrato: 'Bancos (extratos)', banco: 'Bancos (conciliação)', conta: 'Plano de contas', exercicio: 'Exercícios', periodo: 'Exercícios (bloqueios)',
  empresa: 'Empresa', copia: 'Cópias de segurança', anexo: 'Anexos', documentos: 'Exportações', parametros: 'Parâmetros fiscais', registo: 'Gravações de rascunhos',
  acessos: 'Entradas e utilizadores', versao: 'Versão do programa',
};

const TABLES = { sales_docs: ['um documento de venda', 'vendas/'], purchase_docs: ['um documento de compra', 'compras/'], entries: ['um rascunho de lançamento', 'lancamento/'], sales_recurring: ['uma avença', 'avencas'] };
const MEANS = { email: 'por email', carta: 'por carta', telefone: 'por telefone' };
const n = (v) => Number(v || 0);
const q = (s) => `"${s}"`;

/** Descrição legível de cada operação: [texto, ligação opcional (caminho dentro da empresa)]. */
const DESCRIBE = {
  'versao.desatualizada_confirmada': (d) => [`Continuou com a versão ${d.versao} desatualizada (${(d.temas || []).join(', ').toUpperCase()}; já existe a ${d.nova})`, 'atualizacoes'],
  'venda.emitida': (d) => [`Emitiu ${d.doc} (${money(d.total)})`, `vendas/${d.id}`],
  'venda.anulada': (d) => [`Anulou ${d.doc}${d.motivo ? ` · motivo: ${d.motivo}` : ''}`, `vendas/${d.id}`],
  'venda.associada': (d) => [`Associou ${(d.documentos || []).join(' e ')}`, `vendas/${d.id}`],
  'venda.desassociada': (d) => ['Desfez a associação entre dois documentos de venda', `vendas/${d.id}`],
  'compra.registada': (d) => [`Registou a compra ${d.doc}${d.fornecedor ? ` (doc. do fornecedor ${d.fornecedor})` : ''}, ${money(d.total)}`, `compras/${d.id}`],
  'compra.anulada': (d) => [`Anulou a compra ${d.doc}${d.motivo ? ` · motivo: ${d.motivo}` : ''}`, `compras/${d.id}`],
  'lancamento.validado': (d) => [`Validou o lançamento ${d.journal} n.º ${d.number}`, `lancamento/${d.id}`],
  'lancamento.apagado': () => ['Apagou um rascunho de lançamento'],
  'artigo.guardado': (d) => [`Guardou o artigo ${d.code}`, 'artigos'],
  'terceiro.criado': (d) => [`Criou um cliente ou fornecedor${d.origem ? ` (a partir da ${d.origem})` : ''}`, `terceiro/${d.id}`],
  'avenca.criada': (d) => [`Criou a avença ${q(d.nome)}`, 'avencas'],
  'avenca.alterada': (d) => [`Alterou a avença ${q(d.nome)}`, 'avencas'],
  'avenca.apagada': (d) => [`Apagou a avença ${q(d.nome)}`, 'avencas'],
  'avenca.gerada': (d) => [`Gerou a fatura de ${d.periodo} de uma avença`, `vendas/${d.documento}`],
  'cobranca.lembrete': (d) => [`Enviou um lembrete de cobrança (nível ${d.nivel}, ${MEANS[d.meio] || d.meio}) de ${money(d.total)}`, `cliente/${d.cliente}`],
  'pessoal.trabalhador': (d) => [`Guardou a ficha do trabalhador ${d.nome}`, 'pessoal'],
  'pessoal.abono': () => ['Guardou um abono ou desconto do processamento salarial', 'pessoal'],
  'pessoal.processamento_criado': (d) => [`Criou o processamento salarial de ${d.mes}`, `pessoal/processamento/${d.id}`],
  'pessoal.taxas_atualizadas': (d) => ['Atualizou as taxas de um processamento salarial', `pessoal/processamento/${d.id}`],
  'pessoal.processamento_lancado': (d) => ['Lançou um processamento salarial na contabilidade', `pessoal/processamento/${d.id}`],
  'pessoal.obrigacao_paga': (d) => [`Registou o pagamento de ${String(d.obrigacao || '').toUpperCase()}`, `pessoal/processamento/${d.id}`],
  'imobilizado.criado': (d) => [`Criou o bem ${d.codigo} (${money(d.custo)})`, `imobilizado/${d.id}`],
  'imobilizado.alterado': (d) => [`Alterou o bem ${d.codigo}`, `imobilizado/${d.id}`],
  'imobilizado.apagado': (d) => [`Apagou o bem ${d.codigo}`],
  'imobilizado.abatido': (d) => [`Abateu o bem ${d.codigo} (valor ${money(d.valor)})`, `imobilizado/${d.id}`],
  'imobilizado.depreciacoes': (d) => [`Lançou as depreciações de ${d.ano} (${n(d.bens)} bens, ${money(d.total)})`, `lancamento/${d.lancamento}`],
  'imobilizado.depreciacoes_anuladas': (d) => [`Anulou as depreciações de ${d.ano}`],
  'inventario.apurado': (d) => [`Apurou o inventário e o custo das vendas de ${d.year} (${money(d.cmvmc)})`, `lancamento/${d.entry}`],
  'inventario.anulado': (d) => [`Anulou o apuramento do inventário de ${d.year}`],
  'iva.codigo_criado': (d) => [`Criou o código de IVA ${d.code}`, 'iva/codigos'],
  'iva.codigo_alterado': (d) => [`Alterou o código de IVA ${d.code}`, 'iva/codigos'],
  'irpc.estimativa': (d) => [`Lançou a estimativa de IRPC de ${d.ano} (${money(d.imposto)})`, `lancamento/${d.lancamento}`],
  'efatura.envio': (d) => [`Enviou ${n(d.documentos)} documento(s) para a e-Fatura (${n(d.autorizados)} autorizado(s))`, 'efatura'],
  'efatura.excluir': (d) => [`${d.excluir ? 'Excluiu' : 'Voltou a incluir'} ${String(d.ids || '').split(',').filter(Boolean).length || ''} documento(s) da comunicação à e-Fatura`, 'efatura'],
  'efatura.configuracao': () => ['Alterou a configuração da e-Fatura', 'efatura/configurar'],
  'efatura.recebidos': (d) => [`Importou ${n(d.importados)} fatura(s) recebida(s) do ficheiro ${d.ficheiro}`, 'compras'],
  'efatura.xml_assinado': (d) => [`Guardou o XML assinado do documento ${d.iud || ''} (${d.origem === 'plataforma' ? 'carregado da Plataforma' : 'do Middleware'})`, `vendas/${d.id}`],
  'efatura.comunicacao': () => ['Confirmou a comunicação à DNRE do estabelecimento e do programa', 'efatura/configurar'],
  'venda.manifestacao': (d) => [`Registou a manifestação do cliente na nota ${d.doc}: ${d.estado}`, `vendas/${d.id}`],
  'compra.manifestacao': (d) => [d.data ? `Registou a manifestação na Plataforma da nota ${d.doc}` : `Desfez a manifestação da nota ${d.doc}`, `compras/${d.id}`],
  'integridade.bloqueio': (d) => [`Empresa bloqueada: a verificação de integridade falhou (${n(d.falhas)} falha(s))`, 'empresa?integridade=1'],
  'integridade.relatorio': () => ['Descarregou o relatório técnico de integridade', 'empresa?integridade=1'],
  'integridade.desbloqueio': (d) => [`Desbloqueou a empresa com o relato técnico ${d.relato}`, 'empresa?integridade=1'],
  'extrato.importado': (d) => [`Importou o extrato ${d.ficheiro} (${n(d.movimentos)} movimentos, conta ${d.conta})`, 'reconciliacao'],
  'extrato.apagado': (d) => [`Apagou o extrato ${d.ficheiro} (conta ${d.conta})`, 'reconciliacao'],
  'banco.conciliacao_automatica': (d) => [`Conciliou automaticamente ${n(d.conciliados)} movimento(s) da conta ${d.conta}`, 'reconciliacao'],
  'conta.criada': (d) => [`Criou a conta ${d.code}`, 'contas'],
  'conta.alterada': (d) => [`Alterou a conta ${d.code}`, 'contas'],
  'exercicio.criado': (d) => [`Criou o exercício ${d.year}`, 'exercicios'],
  'exercicio.fechado': (d) => [`Fechou o exercício ${d.year}`, 'exercicios'],
  'periodo.bloqueado': (d) => [`Bloqueou ${d.year} até ${fmtDate(d.until)}`, 'exercicios'],
  'empresa.criada': (d) => [`Criou a empresa ${d.name}`],
  'empresa.alterada': () => ['Alterou os dados da empresa', 'empresa'],
  'empresa.logotipo': () => ['Mudou o logotipo da empresa', 'empresa'],
  'empresa.restaurada': (d) => [`Restaurou a empresa a partir de ${d.from}${d.cadeia_ok === false ? ' (cadeia de lançamentos com avisos)' : ''}`],
  'copia.seguranca': (d) => [`${d.automatica ? 'Cópia de segurança automática' : 'Fez uma cópia de segurança'} (${d.file})`, 'empresa'],
  'copia.encriptada': () => ['Descarregou uma cópia encriptada da empresa'],
  'anexo.adicionado': (d) => [`Anexou ${d.ficheiro} a um lançamento`, `lancamento/${d.lancamento}`],
  'anexo.removido': (d) => [`Removeu o anexo ${d.ficheiro} de um lançamento`, `lancamento/${d.lancamento}`],
  'documentos.exportados': (d) => [`Exportou ${n(d.n)} documento(s) de ${d.tipo} em ZIP`],
  'parametros.fiscais': () => ['Alterou os parâmetros fiscais', 'empresa'],
  'registo.gravado': (d) => { const [what, path] = TABLES[d.tabela] || ['um registo']; return [`Gravou ${what}`, path ? path + (path.endsWith('/') ? d.id : '') : null]; },
};

const plain = (d) => (d && typeof d === 'object' ? Object.entries(d).map(([k, v]) => `${k.replace(/_/g, ' ')}: ${v === true ? 'sim' : v === false ? 'não' : typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · ') : '');

/** [operação, descrição, ligação] de uma linha do histórico. */
export function describe(r) {
  const d = r.details || {};
  if (r.source === 'acessos') {
    const ev = r.action.replace(/^acessos\./, '');
    const extra = [plain(d), r.ip ? `IP ${r.ip}` : ''].filter(Boolean).join(' · ');
    return [AREAS.acessos, (ACCESS_EVENTS[ev] || ev) + (extra ? ` (${extra})` : ''), null];
  }
  const area = AREAS[r.action.split('.')[0]] || r.action;
  try {
    const fn = DESCRIBE[r.action];
    if (fn) { const [text, link] = fn(d); return [area, text, link && !/undefined|null/.test(link) ? link : null]; }
  } catch { /* pormenores antigos noutro formato: mostra-os como estão */ }
  return [area, `${r.action}${plain(d) ? ' · ' + plain(d) : ''}`, null];
}

const fmtTs = (ts) => `${ts.slice(8, 10)}/${ts.slice(5, 7)}/${ts.slice(0, 4)} ${ts.slice(11, 16)}`;
const userLabel = (u) => (u ? esc(u) : '<span class="muted" title="Operação feita antes de ativar os utilizadores">—</span>');

/**
 * Desenha o histórico em `el`. opts: { compact (cartão de Empresa e cópias: sem exportação), user, mine, access }.
 */
export async function activityPanel(el, opts = {}) {
  const f = { user: opts.mine ? '' : (opts.user || ''), area: '', from: '', to: '', q: '', access: opts.access ? 1 : '', offset: 0, limit: opts.compact ? 25 : pageSize() };
  const uid = opts.compact ? 'aud' : 'act';
  let firstPaint = true;

  const load = async () => {
    const res = await api.get('activity.list', { user: f.user, area: f.area, from: f.from, to: f.to, q: f.q, access: f.access, mine: opts.mine ? 1 : '', page: Math.floor(f.offset / f.limit) + 1, limit: f.limit });
    if (firstPaint) paintForm(res);
    firstPaint = false;
    paintList(res);
  };

  const paintForm = (res) => {
    const areas = [...new Set([...res.areas, 'acessos'])];
    el.innerHTML = `
      <form class="form" id="${uid}-f" role="search" aria-label="Filtros do histórico">
        ${res.admin && !opts.mine ? `<label>Utilizador<select name="user"><option value="">Todos</option>${res.users.map((u) => `<option ${u === f.user ? 'selected' : ''}>${esc(u)}</option>`).join('')}<option value="-" ${f.user === '-' ? 'selected' : ''}>Sem utilizador (antes dos acessos)</option></select></label>` : `<p class="muted small wide" style="margin:0">Mostra só a atividade de <b>${esc(res.me || 'quem usa este computador')}</b>.</p>`}
        <label>Área<select name="area"><option value="">Todas</option>${areas.map((a) => `<option value="${esc(a)}" ${a === f.area ? 'selected' : ''}>${esc(AREAS[a] || a)}</option>`).join('')}</select></label>
        <label>De<input type="date" name="from" value="${esc(f.from)}"></label>
        <label>Até<input type="date" name="to" value="${esc(f.to)}"></label>
        <label>Pesquisar<input type="search" name="q" value="${esc(f.q)}" placeholder="N.º de documento, conta, nome…"></label>
        <label class="check"><input type="checkbox" name="access" ${f.access ? 'checked' : ''}> Incluir entradas e saídas</label>
      </form>
      <div class="toolbar" style="margin-top:10px;justify-content:space-between"><span class="muted small" id="${uid}-count" aria-live="polite"></span>
        <span class="toolbar"><button type="button" id="${uid}-clear" hidden>Limpar filtros</button>${opts.compact ? `<a class="btn" href="#/${cpath('atividade')}">Abrir o histórico completo</a>` : `<button type="button" id="${uid}-xlsx">Excel</button>`}</span></div>
      <div id="${uid}-list"></div>`;
    const form = el.querySelector(`#${uid}-f`);
    form.onsubmit = (e) => e.preventDefault();
    const apply = () => {
      const g = (k) => form.querySelector(`[name=${k}]`);
      Object.assign(f, { user: g('user')?.value ?? f.user, area: g('area').value, from: g('from').value, to: g('to').value, q: g('q').value.trim(), access: g('access').checked ? 1 : '', offset: 0 });
      load().catch((err) => toast(err, 'bad'));
    };
    form.querySelectorAll('select, input[type=date], input[type=checkbox]').forEach((x) => { x.onchange = apply; });
    form.querySelector('[name=q]').oninput = debounce(apply, 400);
    el.querySelector(`#${uid}-clear`).onclick = () => {
      form.reset(); form.querySelectorAll('select').forEach((s) => { s.value = ''; }); form.querySelectorAll('input:not([type=checkbox])').forEach((i) => { i.value = ''; });
      form.querySelector('[name=access]').checked = Boolean(opts.access); apply();
    };
    el.querySelector(`#${uid}-xlsx`)?.addEventListener('click', async () => {
      try {
        const all = await api.get('activity.list', { ...f, mine: opts.mine ? 1 : '', limit: 'all' });
        const rows = [['Data e hora', 'Utilizador', 'Área', 'Operação'].map((text) => ({ text, bold: true })),
          ...all.rows.map((r) => { const [area, text] = describe(r); return [{ text: fmtTs(r.ts) }, { text: r.user || '' }, { text: area }, { text }]; })];
        downloadXlsx(rows, `historico-atividade-${state.company}.xlsx`, { sheet: 'Atividade', title: `Histórico de atividade · ${state.info?.name || ''}${f.user ? ' · ' + f.user : ''}` });
      } catch (err) { toast(err, 'bad'); }
    });
  };

  const paintList = (res) => {
    const filtered = Boolean(f.area || f.from || f.to || f.q || (f.user && !opts.mine) || Boolean(f.access) !== Boolean(opts.access));
    el.querySelector(`#${uid}-clear`).hidden = !filtered;
    el.querySelector(`#${uid}-count`).textContent = `${res.total} registo(s)`;
    const list = el.querySelector(`#${uid}-list`);
    list.innerHTML = `${pager(res.total, f.offset, f.limit, 'registos')}
      <div class="table-wrap"${opts.compact ? ' style="max-height:420px;overflow:auto"' : ''} tabindex="0" role="region" aria-label="Histórico de atividade"><table class="activity">
        <thead><tr><th>Data e hora</th><th>Utilizador</th><th>Área</th><th>O que foi feito</th></tr></thead><tbody>
        ${res.rows.map((r) => { const [area, text, link] = describe(r); return `<tr><td class="small" style="white-space:nowrap">${esc(fmtTs(r.ts))}</td><td>${userLabel(r.user)}</td><td class="small">${esc(area)}</td>
          <td>${link ? `<a href="#/${cpath(link)}">${esc(text)}</a>` : esc(text)}</td></tr>`; }).join('')
          || `<tr><td colspan="4" class="empty">${filtered ? 'Nenhum registo com estes filtros.' : 'Ainda não há atividade registada.'}</td></tr>`}
        </tbody></table></div>${pager(res.total, f.offset, f.limit, 'registos', { sizes: !opts.compact, bottom: true })}`;
    bindPager(list, (off, size) => { f.offset = off; if (size) { f.limit = size; f.offset = 0; } load().catch((err) => toast(err, 'bad')); });
  };

  await load();
}

export async function render({ view, query }) {
  const mine = query.mine === '1' || document.body.dataset.role !== 'admin';
  const title = mine ? 'A minha atividade' : 'Histórico de atividade';
  setCrumbs(title);
  view.innerHTML = `<div class="page-head"><div><h1>${title}</h1>
      <p class="muted">${mine ? 'O que fez nesta empresa, do mais recente para o mais antigo.' : 'Quem fez o quê nesta empresa, do mais recente para o mais antigo. Escolha um utilizador para ver só a atividade dele.'}
      As operações ficam registadas automaticamente e não podem ser apagadas.</p></div></div>
    <div class="card" id="act"><div class="loading">A carregar…</div></div>`;
  await activityPanel(view.querySelector('#act'), { mine, user: query.user || '', access: query.access === '1' });
}
