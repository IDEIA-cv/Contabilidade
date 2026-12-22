// Assistente de arranque (v0.26): os primeiros passos de uma empresa nova, um ecrã de cada vez.
// Cada passo grava logo (pode sair a meio e voltar); o estado vem do servidor (onboarding.status).
import { api } from '../api.js';
import { state, go, cpath, setCrumbs, refreshInfo } from '../main.js';
import { esc, money, toast, formData, fmtDate, toCents } from '../util.js';
import { irpsTableEditor, fiscalFormData, fillPublished } from '../fiscal-form.js';

const TITLES = { empresa: 'Dados da empresa', regime: 'Regime e trabalhadores', fiscal: 'Parâmetros fiscais', inicio: 'Ponto de partida', faturacao: 'Faturação', fim: 'Concluir' };
/** Saldos de abertura sugeridos (contas do plano base SNCRF). */
const OPENING_ROWS = [['111', 'Caixa'], ['121', 'Banco (depósitos à ordem)'], ['211', 'Clientes (o que lhe devem)'], ['221', 'Fornecedores (o que deve)'], ['51', 'Capital'], ['56', 'Resultados transitados']];

/** O ecrã do assistente não volta a abrir sozinho nesta sessão do browser depois de visto (ver dashboard.js). */
export function markSeen(company) { try { sessionStorage.setItem('ideia.arranque.' + company, '1'); } catch { /* sem armazenamento */ } }
export function seen(company) { try { return sessionStorage.getItem('ideia.arranque.' + company) === '1'; } catch { return false; } }

export async function render({ view, query }) {
  setCrumbs('Assistente de arranque');
  markSeen(state.company);
  let st = await api.get('onboarding.status');
  const first = st.steps.find((s) => !st.done[s]) || 'fim';
  let at = st.steps.indexOf(st.steps.includes(query.passo) ? query.passo : first);
  const pub = await api.get('fiscal.published').catch(() => null);

  const draw = () => {
    const step = st.steps[at];
    view.innerHTML = `
      <div class="page-head"><div><h1>Assistente de arranque</h1>
        <p class="muted">Seis passos para começar a trabalhar com ${esc(st.company.name || 'a empresa')}. Cada passo fica gravado: pode sair e voltar mais tarde.</p></div>
        <div class="toolbar"><button type="button" id="wz-later">Fazer mais tarde</button></div></div>
      <nav aria-label="Passos do assistente"><ol class="steps wz-steps onboarding-steps">${st.steps.map((s, i) => `<li class="${i === at ? 'current' : (st.done[s] ? 'done' : '')}">
        <button type="button" class="link-btn" data-goto="${i}" ${i === at ? 'aria-current="step"' : ''}>${st.done[s] && i !== at ? '✓ ' : ''}${i + 1}. ${esc(TITLES[s])}</button></li>`).join('')}</ol></nav>
      <section class="card" id="wz-step" data-step="${step}" aria-labelledby="wz-title"><h2 id="wz-title" tabindex="-1">${at + 1}. ${esc(TITLES[step])}</h2>${STEP[step].html(st, pub)}
        <div class="toolbar wz-nav">${at ? '<button type="button" id="wz-prev">Anterior</button>' : ''}
          ${step === 'fim' ? '' : `<button type="button" id="wz-skip" class="link-btn">Saltar este passo</button><button type="button" class="primary" id="wz-next">Guardar e continuar</button>`}</div></section>`;
    STEP[step].bind?.(view, st, pub, reload);
    view.querySelectorAll('[data-goto]').forEach((b) => { b.onclick = () => { at = Number(b.dataset.goto); draw(); }; });
    view.querySelector('#wz-prev')?.addEventListener('click', () => { at--; draw(); });
    view.querySelector('#wz-skip')?.addEventListener('click', () => { at++; draw(); });
    view.querySelector('#wz-next')?.addEventListener('click', async (ev) => {
      ev.target.disabled = true;
      try {
        const r = await STEP[step].save(view, st);
        if (r) st = r; else st = await api.get('onboarding.status');
        at++;
        draw();
      } catch (err) { toast(err, 'bad'); } finally { ev.target.disabled = false; }
    });
    view.querySelector('#wz-later').onclick = async () => {
      try { await api.post('onboarding.save', { later: 1 }); } catch { /* perfil sem escrita: sai na mesma */ }
      toast('Pode voltar ao assistente no Painel, separador "Notificações".');
      go(cpath('painel'));
    };
    view.querySelector('#wz-title').focus({ preventScroll: true });
  };
  const reload = async () => { st = await api.get('onboarding.status'); draw(); };
  draw();
}

const rate = (v) => (v === null || v === undefined ? '' : String(v / 100).replace('.', ','));

const STEP = {
  empresa: {
    html: (st) => {
      const c = st.company, l = c.legal;
      const society = ['lda', 'unipessoal', 'sa'].includes(l.legal_form);
      return `<p>Estes dados aparecem nas faturas, recibos e relatórios. O Código das Sociedades Comerciais exige-os em todos os documentos da empresa.</p>
      <div class="form" id="wz-form">
        <label class="wide">Nome da empresa (firma)<input name="name" required value="${esc(c.name || '')}"></label>
        <label>NIF<input name="nif" inputmode="numeric" maxlength="9" value="${esc(c.nif || '')}" placeholder="9 dígitos"></label>
        <label>Forma jurídica<select name="legal_form"><option value="">— escolha —</option>${Object.entries(c.legal_forms).map(([k, v]) => `<option value="${k}" ${k === l.legal_form ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <label class="wide">Sede (morada)<input name="address" value="${esc(c.address || '')}"></label>
        <label>Cidade<input name="city" value="${esc(c.city || '')}" placeholder="Praia"></label>
        <label>Telefone<input name="phone" inputmode="tel" value="${esc(c.phone || '')}"></label>
        <label>Email<input name="email" type="email" value="${esc(c.email || '')}"></label>
        <label>N.º de matrícula<input name="registry_no" value="${esc(l.registry_no)}"></label>
        <label class="soc" ${society ? '' : 'hidden'}>Conservatória do registo comercial<input name="registry_office" value="${esc(l.registry_office)}"></label>
        <label class="soc" ${society ? '' : 'hidden'}>Capital social<input name="capital" class="num" inputmode="decimal" value="${l.capital ? money(l.capital) : ''}"></label>
        <label class="soc" ${society ? '' : 'hidden'}>Capital realizado<input name="capital_paid" class="num" inputmode="decimal" value="${l.capital_paid ? money(l.capital_paid) : ''}"></label>
      </div>
      ${c.missing.length ? `<p class="alert warn small" id="wz-missing">Ainda faltam: ${c.missing.map(esc).join(', ')}.</p>` : ''}`;
    },
    bind: (view) => {
      const sel = view.querySelector('[name=legal_form]');
      sel.onchange = () => view.querySelectorAll('.soc').forEach((x) => { x.hidden = !['lda', 'unipessoal', 'sa'].includes(sel.value); });
    },
    save: async (view) => {
      const data = formData(view.querySelector('#wz-form'));
      if (!['lda', 'unipessoal', 'sa'].includes(data.legal_form)) { delete data.capital; delete data.capital_paid; delete data.registry_office; }
      const r = await api.post('company.update', data);
      if (r.warnings?.length) toast(r.warnings.join(' '));
      await refreshInfo();
      toast('Dados da empresa guardados.', 'good');
      return null;
    },
  },

  regime: {
    html: (st) => {
      const r = st.company.regime;
      return `<p>A empresa está no regime <b>${esc(r.name)}</b>${r.category ? ` (${esc(r.categories?.[r.category] || r.category)})` : ''}${r.since ? `, desde ${fmtDate(r.since)}` : ''}.
        ${st.rempe ? 'As faturas levam o Tributo Especial Unificado (TEU) em vez do IVA e os salários não calculam o INPS da entidade.' : 'As faturas levam IVA (15%) e o IVA das compras é dedutível.'}
        Para mudar de regime (com data), use <a href="#/${cpath('empresa')}">Empresa e cópias</a>.</p>
        <fieldset class="choice"><legend>A empresa vai ter trabalhadores por conta de outrem (salários)?</legend>
          <label class="check"><input type="radio" name="employees" value="sim" ${st.employees === 'sim' ? 'checked' : ''}> Sim: preparar o Pessoal (INPS, IRPS, salário mínimo)</label>
          <label class="check"><input type="radio" name="employees" value="nao" ${st.employees === 'nao' ? 'checked' : ''}> Não, por agora</label></fieldset>`;
    },
    save: async (view) => {
      const v = view.querySelector('[name=employees]:checked')?.value;
      if (!v) throw Object.assign(new Error('Escolha uma das opções.'), { user: true });
      return api.post('onboarding.save', { employees: v });
    },
  },

  fiscal: {
    html: (st, pub) => `<p>Taxas e limites usados nos cálculos. Só ficam gravados os valores que preencher; pode alterá-los depois em Empresa e cópias → Parâmetros fiscais.</p>
      <div class="form" id="wz-form">${st.fiscal.map((f) => {
        if (f.type === 'table') return irpsTableEditor(f.key, f);
        const val = f.value === null ? '' : (f.type === 'rate' ? rate(f.value) : f.type === 'money' ? money(f.value) : String(f.value));
        return `<label>${esc(f.label)}${f.type === 'rate' ? ' (%)' : ''}${f.required ? '' : ' <span class="muted small">(opcional)</span>'}
          <input name="${f.key}" class="num" inputmode="decimal" value="${esc(val)}" placeholder="por definir"></label>`;
      }).join('')}</div>
      ${pub ? `<div class="toolbar"><button type="button" id="wz-fill">Preencher com os valores publicados</button></div><p class="small muted" id="wz-src" hidden>Fonte: ${esc(pub.source || '')}. Confirme antes de guardar.</p>` : ''}`,
    bind: (view, st, pub) => {
      view.querySelector('#wz-fill')?.addEventListener('click', () => { fillPublished(view.querySelector('#wz-form'), pub); view.querySelector('#wz-src').hidden = false; });
    },
    save: async (view) => {
      // só os campos preenchidos: um campo em branco não apaga uma taxa que já exista
      const v = Object.fromEntries(Object.entries(fiscalFormData(view.querySelector('#wz-form'))).filter(([, x]) => String(x).trim() !== ''));
      if (Object.keys(v).length) await api.post('fiscal.save', v);
      return null;
    },
  },

  inicio: {
    html: (st) => {
      const op = st.opening;
      const rows = op ? op.lines.map((l) => [l.account, l.name, l.debit_cents, l.credit_cents]) : OPENING_ROWS.map(([a, n]) => [a, n, 0, 0]);
      return `<p>A empresa começa agora ou já tinha atividade? Os saldos de abertura e a importação servem para os relatórios partirem dos valores certos.</p>
        <fieldset class="choice"><legend>Ponto de partida</legend>${Object.entries(st.starts).map(([k, v]) => `<label class="check"><input type="radio" name="start" value="${k}" ${st.start === k ? 'checked' : ''}> ${esc(v)}</label>`).join('')}</fieldset>
        <div id="wz-saldos" ${st.start === 'saldos' ? '' : 'hidden'}>
          <p class="small muted">Saldos no início do exercício, conta a conta (classes 1 a 5). Fica um lançamento <b>em rascunho</b> no diário de abertura para o contabilista conferir e validar em Lançamentos.${op ? ` Lançamento atual: ${op.status === 'rascunho' ? 'em rascunho' : 'validado'}, de ${fmtDate(op.date)}.` : ''}</p>
          <label>Data da abertura<input type="date" name="date" value="${esc(op?.date || st.opening_date)}"></label>
          <div class="table-wrap"><table class="compact" id="wz-lines"><thead><tr><th>Conta</th><th>Descrição</th><th class="num">Débito</th><th class="num">Crédito</th></tr></thead>
            <tbody>${rows.map(([a, n, d, c], i) => `<tr><td><input name="account" value="${esc(a)}" aria-label="Conta da linha ${i + 1}" class="mono" size="8"></td><td class="small">${esc(n)}</td>
              <td><input name="debit" class="num" inputmode="decimal" aria-label="Débito da linha ${i + 1}" value="${d ? money(d) : ''}"></td>
              <td><input name="credit" class="num" inputmode="decimal" aria-label="Crédito da linha ${i + 1}" value="${c ? money(c) : ''}"></td></tr>`).join('')}</tbody></table></div>
          <div class="toolbar"><button type="button" id="wz-add">Acrescentar linha</button><span class="small" id="wz-diff" aria-live="polite"></span></div></div>
        <div id="wz-importar" ${st.start === 'importar' ? '' : 'hidden'}><p>Importe o SAF-T de contabilidade do programa anterior (Primavera, PHC, Sage…) ou as folhas Excel/CSV com o plano de contas, terceiros e saldos.
          ${st.imported ? `<span class="badge good">${st.imported} importação(ões) feitas</span>` : ''}</p><a class="btn" href="#/${cpath('importar')}">Abrir Importar e exportar</a></div>`;
    },
    bind: (view) => {
      const box = view.querySelector('#wz-saldos');
      view.querySelectorAll('[name=start]').forEach((r) => { r.onchange = () => { box.hidden = r.value !== 'saldos'; view.querySelector('#wz-importar').hidden = r.value !== 'importar'; }; });
      const num = (s) => toCents(s) || 0;
      const diff = () => {
        let d = 0, c = 0;
        box.querySelectorAll('tbody tr').forEach((tr) => { d += num(tr.querySelector('[name=debit]').value); c += num(tr.querySelector('[name=credit]').value); });
        const x = d - c;
        box.querySelector('#wz-diff').innerHTML = x ? `<span class="neg">Diferença: ${money(Math.abs(x))} (${x > 0 ? 'mais débitos' : 'mais créditos'})</span>` : '<span class="pos">Débitos e créditos iguais.</span>';
      };
      box.addEventListener('input', diff);
      box.querySelector('#wz-add').onclick = () => {
        const n = box.querySelectorAll('tbody tr').length + 1;
        box.querySelector('tbody').insertAdjacentHTML('beforeend', `<tr><td><input name="account" class="mono" size="8" aria-label="Conta da linha ${n}"></td><td></td>
          <td><input name="debit" class="num" inputmode="decimal" aria-label="Débito da linha ${n}"></td><td><input name="credit" class="num" inputmode="decimal" aria-label="Crédito da linha ${n}"></td></tr>`);
        box.querySelector('tbody tr:last-child input').focus();
      };
      diff();
    },
    save: async (view) => {
      const start = view.querySelector('[name=start]:checked')?.value;
      if (!start) throw Object.assign(new Error('Escolha o ponto de partida.'), { user: true });
      if (start !== 'saldos') return api.post('onboarding.save', { start });
      const lines = [...view.querySelectorAll('#wz-lines tbody tr')].map((tr) => ({ account: tr.querySelector('[name=account]').value, debit: tr.querySelector('[name=debit]').value, credit: tr.querySelector('[name=credit]').value }));
      const r = await api.post('onboarding.opening', { date: view.querySelector('[name=date]').value, lines });
      toast('Saldos de abertura gravados em rascunho.', 'good');
      return r;
    },
  },

  faturacao: {
    html: (st) => `<p>Cada tipo de documento tem uma série com numeração automática e sem falhas (ex.: FT ${new Date().getFullYear()}/1). As séries novas criam-se sozinhas ao emitir o primeiro documento de cada ano.</p>
      ${st.series.length ? `<div class="table-wrap"><table class="compact"><thead><tr><th>Documento</th><th>Série</th><th class="num">Último número</th></tr></thead>
        <tbody>${st.series.map((s) => `<tr><td>${esc(s.name)}</td><td>${esc(s.series)}</td><td class="num">${esc(s.last_number)}</td></tr>`).join('')}</tbody></table></div>` : ''}
      <h3>O primeiro produto ou serviço ${st.items ? `<span class="badge good">${st.items} registado(s)</span>` : ''}</h3>
      <p class="small muted">Registe o que vende mais vezes; os outros acrescentam-se em Vendas → Artigos ou ao escrever a fatura.</p>
      <div class="form" id="wz-form">
        <label class="wide">Descrição<input name="name" placeholder="Ex.: Consultoria (hora)"></label>
        <label>Tipo<select name="kind"><option value="S">Serviço</option><option value="P">Produto</option></select></label>
        <label>Preço sem ${st.rempe ? 'imposto' : 'IVA'}<input name="price" class="num" inputmode="decimal"></label></div>`,
    save: async (view, st) => {
      const data = formData(view.querySelector('#wz-form'));
      if (data.name.trim()) {
        await api.post('items.save', data);
        toast('Artigo registado.', 'good');
      } else if (!st.items) {
        throw Object.assign(new Error('Indique a descrição do produto ou serviço (ou use "Saltar este passo").'), { user: true });
      }
      return null;
    },
  },

  fim: {
    html: (st) => {
      const todo = st.steps.filter((s) => s !== 'fim' && !st.done[s]);
      return `${todo.length ? `<p>Ficaram por completar: ${todo.map((s) => `<button type="button" class="link-btn" data-goto="${st.steps.indexOf(s)}">${esc(TITLES[s])}</button>`).join(', ')}. Pode concluir na mesma e voltar a eles depois.</p>`
        : '<p class="alert good">Está tudo pronto para começar.</p>'}
        <ul class="steps">${st.steps.filter((s) => s !== 'fim').map((s) => `<li class="${st.done[s] ? 'done' : ''}">${st.done[s] ? '✓ ' : ''}${esc(TITLES[s])}</li>`).join('')}</ul>
        <h3>E agora?</h3>
        <div class="toolbar"><button type="button" class="primary" id="wz-finish" data-to="vendas/novo?type=FT">Concluir e emitir a primeira fatura</button>
          <button type="button" id="wz-finish-panel" data-to="painel">Concluir e ir para o Painel</button></div>
        <p class="small muted">${st.employees === 'sim' ? 'No Pessoal, registe os trabalhadores e faça o primeiro processamento de salários. ' : ''}Os utilizadores e as cópias de segurança configuram-se em Empresa e cópias.</p>`;
    },
    bind: (view) => {
      view.querySelectorAll('[data-to]').forEach((b) => {
        b.onclick = async () => {
          b.disabled = true;
          try { await api.post('onboarding.save', { finish: 1 }); toast('Assistente concluído.', 'good'); go(cpath(b.dataset.to)); } catch (err) { toast(err, 'bad'); b.disabled = false; }
        };
      });
    },
    save: async () => null,
  },
};
