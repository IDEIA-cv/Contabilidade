// Importar a faturação do Vendus pela API (só leitura) e comparar os totais dos dois programas.
import { api } from '../api.js';
import { state, cpath, setCrumbs, refreshInfo } from '../main.js';
import { invalidateRefs } from './entries.js';
import { esc, money, toast, fmtDate, today, MONTHS_FULL } from '../util.js';

const BATCH = 10;
const pause = (s) => new Promise((r) => { setTimeout(r, s * 1000); });

export async function render({ view }) {
  setCrumbs('Importar e exportar', 'Vendus');
  const y = String(state.year);
  const now = today();
  view.innerHTML = `
    <div class="page-head"><div><h1>Importar do Vendus</h1><p class="muted">Traz a faturação do Vendus e compara os totais dos dois programas. Só lê do Vendus: nada é criado, alterado ou anulado lá, e nada é enviado à e-Fatura.</p></div>
      <div class="toolbar no-print"><a class="btn" href="#/${cpath('importar')}">Voltar a Importar</a><a class="btn" href="#/${cpath('ajuda/importar/vendus')}">Ver o guia</a></div></div>
    <div class="card" data-admin><h2>1. Ligar e importar</h2>
      <form id="vd-form" autocomplete="off"><div class="form">
        <label class="wide">Chave da API do Vendus (no Vendus: APPS > API)<input type="password" id="vd-key" autocomplete="off" spellcheck="false" required></label>
        <div class="wide" id="vd-keep" hidden></div>
        <label>De<input type="date" id="vd-from" value="${y}-01-01" min="${y}-01-01" max="${y}-12-31" required></label>
        <label>Até<input type="date" id="vd-to" value="${now.startsWith(y) ? now : `${y}-12-31`}" min="${y}-01-01" max="${y}-12-31" required></label></div>
        <p class="small muted">Comece por janeiro e avance por ordem: um recibo só se liga a uma fatura que já esteja importada.</p>
        <div class="toolbar mt-10"><button class="primary" id="vd-connect">Ligar ao Vendus</button><button type="button" id="vd-stop" hidden>Parar</button></div></form>
      <div id="vd-out" class="mt-12" aria-live="polite"></div></div>
    <div class="card"><h2>2. Comparação</h2><div class="toolbar no-print"><button type="button" id="vd-compare">Atualizar comparação</button></div><div id="vd-cmp" class="mt-12"></div></div>`;

  const $ = (s) => view.querySelector(s);
  const out = $('#vd-out');
  const alive = () => document.body.contains(out);
  const period = () => ({ from: $('#vd-from').value, to: $('#vd-to').value });
  let stop = false;

  /** Pedido ao Vendus: quando ele pede para esperar (limite de pedidos), espera e repete. */
  const ask = async (action, body, say) => {
    for (;;) {
      const r = await api.post(action, { key: $('#vd-key').value.trim(), ...body });
      if (!r.wait || r.done) return r;
      say(`O Vendus pediu uma pausa. Continua dentro de ${r.wait} segundos…`);
      await pause(r.wait);
      if (stop || !alive()) throw new Error('Importação interrompida. Pode continuar mais tarde: o que já entrou fica.');
    }
  };
  const say = (html) => { out.innerHTML = `<div class="loading">${html}</div>`; };
  const fail = (err) => { window.IdeiaBug?.notify(err); out.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`; };

  const compare = async () => {
    const box = $('#vd-cmp');
    try {
      box.innerHTML = comparison(await api.get('vendus.compare', period()));
    } catch (err) { window.IdeiaBug?.notify(err); box.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`; }
  };
  $('#vd-compare').onclick = compare;

  /** Chave guardada neste computador: o ecrã só sabe se há uma, nunca a recebe. */
  let kept = false;
  const showKey = (k) => {
    kept = k.saved;
    const box = $('#vd-keep');
    const input = $('#vd-key');
    box.hidden = !k.available;
    input.required = !k.saved;
    input.placeholder = k.saved ? 'Chave guardada neste computador' : '';
    if (!k.available) return;
    box.innerHTML = k.saved
      ? `<p class="small muted">A usar a chave guardada em ${fmtDate(k.saved_at.slice(0, 10))}. Para a trocar, cole a nova no campo. <button type="button" class="link-btn" id="vd-forget">Esquecer a chave</button></p>`
      : `<label class="check"><input type="checkbox" id="vd-remember"> Guardar a chave neste computador</label>
        <p class="small muted">Fica encriptada e fora do ficheiro da empresa e das cópias. Não a guarde num computador partilhado. Sem esta opção, volta a ser pedida quando sair do ecrã.</p>`;
    if (k.saved) $('#vd-forget').onclick = async () => {
      try { input.value = ''; showKey(await api.post('vendus.forget', {})); toast('A chave foi apagada deste computador.', 'good'); input.focus(); } catch (err) { fail(err); }
    };
  };

  const run = async () => {
    const buttons = view.querySelectorAll('#vd-connect, #vd-run');
    buttons.forEach((b) => { b.disabled = true; });
    $('#vd-stop').hidden = false;
    stop = false;
    try {
      say('A ler clientes e artigos…');
      const m = await ask('vendus.masters', {}, say);
      say('A ler a lista de documentos…');
      const l = await ask('vendus.listing', period(), say);
      let todo = l.todo;
      const total = todo.length;
      let bad = 0;
      while (todo.length && !stop && alive()) {
        const n = total - todo.length;
        say(`A importar documentos: ${n} de ${total}… <progress max="${total}" value="${n}"></progress>`);
        const r = await ask('vendus.import', { ids: todo.slice(0, BATCH) }, say);
        bad += r.done.filter((d) => !d.ok).length;
        todo = [...r.left, ...todo.slice(BATCH)];
        if (r.wait && todo.length) { say(`O Vendus pediu uma pausa. Continua dentro de ${r.wait} segundos…`); await pause(r.wait); }
      }
      if (!alive()) return;
      invalidateRefs();
      await refreshInfo();
      const list = (items, t) => (items.length ? `<details class="mt-8"><summary>${t} (${items.length})</summary><ul class="small">${items.map((w) => `<li>${esc(w)}</li>`).join('')}</ul></details>` : '');
      out.innerHTML = `<div class="alert ${bad || todo.length ? 'warn' : 'good'}">${todo.length ? `Parado: faltam ${todo.length} documento(s). Carregue em Importar para continuar.`
        : `${total - bad} documento(s) importado(s)${bad ? `, ${bad} com erro (ver em baixo)` : ''}.`}
        Clientes novos: ${m.clients.new}. Artigos novos: ${m.items.new}.${m.items.categorised ? ` Artigos que receberam a categoria do Vendus: ${m.items.categorised}.` : ''}</div>
        ${l.gone.length ? `<div class="alert warn small">Já não aparecem no Vendus: ${l.gone.map(esc).join(', ')}.</div>` : ''}
        ${list(m.warnings, 'Clientes e artigos a rever')}
        <div class="toolbar mt-10"><button type="button" class="primary" id="vd-run">Importar outra vez</button></div>`;
      $('#vd-run').onclick = run;
      await compare();
    } catch (err) { if (alive()) { fail(err); await compare(); } } finally {
      if (alive()) { $('#vd-stop').hidden = true; $('#vd-connect').disabled = false; }
    }
  };
  $('#vd-stop').onclick = () => { stop = true; toast('A parar depois deste grupo de documentos…'); };

  $('#vd-form').onsubmit = async (e) => {
    e.preventDefault();
    const btn = $('#vd-connect');
    btn.disabled = true;
    say('A ligar ao Vendus…');
    try {
      const a = await ask('vendus.connect', { remember: kept || !!$('#vd-remember')?.checked }, say);
      if (a.key.saved) $('#vd-key').value = '';
      showKey(a.key);
      const p = period();
      out.innerHTML = `<p>Ligado à conta <b>${esc(a.company || 'sem nome')}</b>${a.nif ? ` · NIF ${esc(a.nif)}` : ''}.</p>
        ${a.same_nif ? '' : `<div class="alert bad">O NIF desta empresa (${esc(a.own_nif || 'por preencher')}) não é o da conta do Vendus. Confirme que está na empresa certa.</div>`}
        ${a.own_docs ? `<div class="alert warn">Esta empresa já tem ${a.own_docs} documento(s) de venda feitos aqui. Se forem as mesmas vendas do Vendus, ficam a contar a dobrar: use uma empresa de teste.</div>` : ''}
        <p class="muted small">Os documentos importados ficam lançados na contabilidade e não se apagam.</p>
        <div class="toolbar mt-10"><button type="button" class="${a.same_nif ? 'primary' : ''}" id="vd-run">Importar de ${fmtDate(p.from)} a ${fmtDate(p.to)}</button></div>`;
      const go = $('#vd-run');
      go.onclick = run;
      const sync = () => { const q = period(); if (q.from && q.to && document.body.contains(go)) go.textContent = `Importar de ${fmtDate(q.from)} a ${fmtDate(q.to)}`; };
      $('#vd-from').onchange = sync;
      $('#vd-to').onchange = sync;
    } catch (err) { fail(err); }
    btn.disabled = false;
  };
  if (state.auth?.role === 'admin' || !state.auth?.role) await api.get('vendus.key').then(showKey).catch((err) => window.IdeiaBug?.notify(err));
  await compare();
}

function comparison(c) {
  if (!c.read) return '<p class="muted">Ainda não há documentos do Vendus neste período.</p>';
  const cell = (v, own) => (v === own ? `<td class="num">${money(own)}</td>` : `<td class="num bad"><b>${money(own)}</b><div class="small">Vendus ${money(v)}<br>diferença ${money(own - v)}</div></td>`);
  const row = (r, label, tag = 'td') => `<tr${tag === 'th' ? ' class="total"' : ''}><${tag} scope="row">${label}</${tag}>
    <td class="num${r.v_n === r.n ? '' : ' bad'}">${r.n === r.v_n ? r.n : `<b>${r.n}</b><div class="small">Vendus ${r.v_n}</div>`}</td>
    ${cell(r.v_net, r.net)}${cell(r.v_vat, r.vat)}${cell(r.v_total, r.total)}${cell(r.v_rec, r.rec)}
    <td>${r.l_net === r.net && r.l_vat === r.vat ? '<span class="badge good">igual</span>' : `<span class="badge warn">vendas ${money(r.l_net)} · IVA ${money(r.l_vat)}</span>`}</td></tr>`;
  const docs = (rows, title, cls) => (rows.length ? `<details class="mt-12" ${cls === 'bad' ? 'open' : ''}><summary><b>${title}</b> (${rows.length})</summary><div class="table-wrap" tabindex="0" role="region" aria-label="${title}"><table>
    <thead><tr><th>Documento</th><th>Data</th><th class="num">Total</th><th>Motivo</th></tr></thead><tbody>${rows.map((r) => `<tr><td>${r.doc_id ? `<a href="#/${cpath('vendas/' + r.doc_id)}">${esc(r.number)}</a>` : esc(r.number)}</td>
    <td>${fmtDate(r.date)}</td><td class="num">${money(r.gross_cents)}</td><td class="small">${esc(r.message || 'Ainda por importar')}</td></tr>`).join('')}</tbody></table></div></details>` : '');
  const d = c.debt;
  return `<div class="alert ${c.sales_ok ? 'good' : 'bad'}">${c.sales_ok ? 'As vendas, o IVA e os recebimentos são iguais nos dois programas.' : 'Há diferenças entre os dois programas: veja as células a vermelho e as listas em baixo.'}</div>
    <div class="table-wrap" tabindex="0" role="region" aria-label="Comparação por mês"><table id="vd-table"><thead><tr><th>Mês</th><th class="num">Documentos</th><th class="num">Sem IVA</th><th class="num">IVA</th><th class="num">Total</th><th class="num">Recibos</th><th>Contabilidade</th></tr></thead>
      <tbody>${c.rows.map((r) => row(r, MONTHS_FULL[r.month - 1])).join('')}${row(c.totals, 'Total', 'th')}</tbody></table></div>
    <p class="small muted">Faturas, faturas-recibo, talões e notas de débito, menos notas de crédito; sem os anulados. Lido do Vendus em ${esc(c.read_at)}.${c.quotes.length ? ` Também importados, sem contar nos valores: ${c.quotes.map((i) => `${i.n} ${i.type === 'OT' ? 'orçamento(s)' : 'pró-forma(s)'}`).join(' e ')}.` : ''}${c.ignored.length ? ` Não importados, por não mexerem nas contas: ${c.ignored.map((i) => `${i.n} ${esc(i.type)}`).join(', ')}.` : ''}</p>
    <h3 class="mt-12">Por receber</h3>
    <div class="alert ${c.debt_ok ? 'good' : 'warn'}">Vendus ${money(d.v)} · aqui ${money(d.own)}${d.unknown ? ` · ${d.unknown} fatura(s) sem este valor no Vendus` : ''}</div>
    ${d.diffs.length ? `<div class="table-wrap" tabindex="0" role="region" aria-label="Faturas com valor por receber diferente"><table><thead><tr><th>Fatura</th><th>Data</th><th>Cliente</th><th class="num">Vendus</th><th class="num">Aqui</th></tr></thead><tbody>
      ${d.diffs.map((r) => `<tr><td><a href="#/${cpath('vendas/' + r.doc_id)}">${esc(r.number)}</a></td><td>${fmtDate(r.date)}</td><td>${esc(r.customer || '')}</td><td class="num">${money(r.v)}</td><td class="num">${money(r.own)}</td></tr>`).join('')}</tbody></table></div>${d.more ? `<p class="small muted">E mais ${d.more}.</p>` : ''}` : ''}
    ${docs(c.missing, 'Documentos que faltam aqui', 'bad')}
    ${docs(c.diffs.map((r) => ({ ...r, message: `Aqui ${money(r.total_cents)}` })), 'Documentos com valor ou estado diferente', 'bad')}
    ${docs(c.warnings, 'Importados com aviso', '')}`;
}
