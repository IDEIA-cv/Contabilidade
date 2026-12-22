// Atualizações do programa: versão instalada, versão nova (novidades, nível, prazo), atualizar agora ou ao fechar,
// verificar agora, ligar/desligar a verificação diária, histórico e voltar à versão anterior.
import { api } from '../api.js';
import { setCrumbs } from '../main.js';
import { esc, toast, confirmDialog } from '../util.js';
import { refreshBell, startWaiting } from '../notifications.js';

const LEVEL = {
  normal: ['Melhorias e correções', 'info'], seguranca: ['Correção de segurança', 'warn'],
  fiscal: ['Atualização fiscal', 'warn'], 'fiscal-vencido': ['Atualização fiscal em atraso', 'bad'],
};
const RESULT = { ok: ['Concluída', 'good'], revertida: ['Revertida', 'warn'], falhou: ['Falhou', 'bad'], interrompida: ['Interrompida', 'warn'] };
const STRATEGY = { pasta: 'pacote portátil (a pasta do programa é trocada ao reiniciar)', 'no-local': 'cópia dos ficheiros novos por cima', git: 'cópia de programador (git)', 'dados-dentro': 'dados dentro da pasta do programa' };
const dmy = (d) => (d ? `${d.slice(8, 10)}/${d.slice(5, 7)}/${d.slice(0, 4)}${d.length > 10 ? ' ' + d.slice(11, 16) : ''}` : '—');

export async function render({ view, state }) {
  setCrumbs('Atualizações');
  const admin = !state.auth?.enabled || state.auth?.role === 'admin';
  const s = await api.get('updates.status', { preflight: 1 });
  const m = s.latest;
  const [lvlLabel, lvlKind] = LEVEL[s.level] || LEVEL.normal;

  let latest;
  if (s.available) {
    latest = `<div class="card update-card ${lvlKind}">
        <div class="toolbar"><h2 class="m-0">Versão ${esc(m.versao)}</h2><span class="badge ${lvlKind}">${lvlLabel}</span>
          ${m.publicada ? `<span class="small muted">publicada a ${dmy(m.publicada)}</span>` : ''}</div>
        ${m.resumo ? `<p>${esc(m.resumo)}</p>` : ''}
        ${s.level === 'fiscal' || s.level === 'fiscal-vencido' ? `<div class="alert ${s.expired ? 'bad' : 'warn'}">
            ${s.expired ? `As regras mudaram a ${dmy(m.vigencia)}. Até atualizar, ${esc((s.outdated_topics || []).map((t) => t.toUpperCase()).join(', ') || 'os cálculos fiscais')} podem dar valores errados e o programa pede confirmação antes de emitir ou declarar.`
              : `As regras mudam a ${dmy(m.vigencia)}. Instale antes dessa data.`}</div>` : ''}
        ${m.novidades?.length ? `<h3>Novidades</h3><ul>${m.novidades.map((n) => `<li>${esc(n)}</li>`).join('')}</ul>` : ''}
        <h3>O que acontece ao atualizar</h3>
        <ol class="small">
          <li>As alterações ficam bloqueadas para todos os utilizadores enquanto dura (normalmente menos de um minuto).</li>
          <li>É feita uma cópia verificada de todas as empresas, dos utilizadores e das definições, na pasta <span class="mono">backups/antes-de-${esc(m.versao)}…</span>.</li>
          <li>A versão nova é descarregada e conferida (assinatura e código de verificação). Os seus dados não são alterados pelo pacote.</li>
          <li>O programa reinicia com a versão nova, atualiza as empresas e faz um autoteste. Se algo falhar, pode voltar à versão anterior.</li>
        </ol>
        ${s.problems?.length ? `<div class="alert warn" id="up-problems"><b>Antes de atualizar, resolva:</b><ul>${s.problems.map((p) => `<li>${esc(p)}</li>`).join('')}</ul>
            Depois carregue em "Verificar agora".</div>` : ''}
        ${s.can_update ? `<div class="toolbar">
            <button type="button" class="primary" id="up-now" ${s.problems?.length ? 'disabled' : ''}>Atualizar agora</button>
            ${s.can_defer ? `<button type="button" id="up-later" ${s.problems?.length ? 'disabled' : ''}>Atualizar quando fechar o programa</button>` : ''}</div>`
          : `<div class="alert ${admin ? 'warn' : 'info'}">${esc(s.cannot_update_reason || 'Não é possível atualizar a partir daqui.')}</div>`}
        ${s.pending?.quando === 'ao_fechar' ? `<div class="alert info">A versão ${esc(s.pending.versao)} já está descarregada e vai ser instalada da próxima vez que abrir o programa (janela "Abrir IDEIA").</div>` : ''}
      </div>`;
  } else if (s.waiting_rollout) {
    latest = `<div class="card"><p>Há uma versão nova (${esc(m.versao)}) a ser distribuída por etapas. Fica disponível aqui a partir de ${dmy(m.disponivel_para_todos_em)}.</p></div>`;
  } else {
    latest = `<div class="card"><p><b>Está a usar a versão mais recente.</b> ${s.checked_at ? `Última verificação: ${dmy(s.checked_at)}.` : ''}</p>
      ${s.rules_expired ? `<div class="alert warn">As regras fiscais desta versão foram revistas até ${dmy(s.rules_reviewed_until)} e não foi possível confirmar se há uma versão nova. Verifique a ligação à internet ou peça a versão atual ao fornecedor.</div>` : ''}</div>`;
  }

  view.innerHTML = `<div class="page-head"><h1>Atualizações</h1>
      <p class="muted">Versão instalada: <b>${esc(s.current)}</b> · canal ${s.channel === 'develop' ? 'de testes' : 'estável'} · regras fiscais revistas até ${dmy(s.rules_reviewed_until)}</p></div>
    ${latest}
    ${s.previous && admin ? `<div class="card"><h2>Voltar à versão anterior</h2>
        <p>A versão ${esc(s.previous.version)} foi guardada quando atualizou (${dmy(s.previous.at)}). Ao voltar atrás, os dados regressam à cópia feita antes da atualização;
        o estado atual fica guardado em <span class="mono">backups/depois-de-…</span>, para não se perder o que foi feito entretanto.</p>
        <button type="button" id="up-rollback">Voltar à versão ${esc(s.previous.version)}</button></div>` : ''}
    <div class="card"><h2>Verificação</h2>
      <p class="small muted">O programa verifica no máximo uma vez por dia se há versões novas. Não envia dados das empresas: só pede o ficheiro público com a versão mais recente.
        ${s.tried_at ? `Última tentativa: ${dmy(s.tried_at)}.` : ''} ${s.error ? `<span class="neg">Erro: ${esc(s.error)}</span>` : ''}</p>
      <div class="toolbar"><button type="button" id="up-check">Verificar agora</button>
        ${admin ? `<label class="check"><input type="checkbox" id="up-enabled" ${s.enabled ? 'checked' : ''}> Verificar automaticamente</label>` : ''}</div>
      <p class="small muted">Forma de atualizar nesta instalação: ${esc(STRATEGY[s.strategy] || s.strategy)}.</p></div>
    <div class="card"><h2>Histórico</h2>
      ${s.history?.length ? `<table class="table"><thead><tr><th>Data</th><th>De</th><th>Para</th><th>Resultado</th><th>Por</th><th>Notas</th></tr></thead><tbody>
        ${s.history.map((h) => { const [l, k] = RESULT[h.resultado] || [h.resultado, '']; return `<tr><td>${dmy(h.at)}</td><td>${esc(h.de)}</td><td>${esc(h.para)}</td>
          <td><span class="badge ${k}">${esc(l)}</span></td><td>${esc(h.by || '—')}</td><td class="small">${esc(h.mensagem || '')}</td></tr>`; }).join('')}</tbody></table>`
        : '<p class="muted">Ainda não houve atualizações feitas a partir do programa.</p>'}</div>`;

  const rerender = () => render({ view, state });
  view.querySelector('#up-check').onclick = async (e) => {
    e.target.disabled = true;
    try { await api.get('updates.check', { force: 1 }); await refreshBell(); await rerender(); } catch (err) { toast(err, 'bad'); e.target.disabled = false; }
  };
  view.querySelector('#up-enabled')?.addEventListener('change', async (e) => {
    try { await api.post('updates.settings', { check: e.target.checked }); toast(e.target.checked ? 'Verificação automática ligada.' : 'Verificação automática desligada.'); } catch (err) { toast(err, 'bad'); e.target.checked = !e.target.checked; }
  });
  view.querySelector('#up-now')?.addEventListener('click', async (e) => {
    if (!await confirmDialog('Atualizar agora?', `É instalada a versão ${esc(m.versao)}. Os outros utilizadores verão um aviso e não poderão fazer alterações até terminar.`, 'Atualizar')) return;
    e.target.disabled = true;
    // o ecrã de espera aparece já (as cópias podem demorar); o pedido corre por trás
    startWaiting();
    try {
      await api.post('updates.start', { when: 'agora' });
      startWaiting(); // se o ecrã de espera já tinha fechado (verificações demoradas), volta a abrir até à versão nova
    } catch (err) {
      if (!err.updating && !err.offline) { toast(err, 'bad'); e.target.disabled = false; }
    }
  });
  view.querySelector('#up-later')?.addEventListener('click', async (e) => {
    e.target.disabled = true;
    try { await api.post('updates.start', { when: 'ao_fechar' }); toast('A versão nova fica instalada da próxima vez que abrir o programa.'); await rerender(); } catch (err) { toast(err, 'bad'); e.target.disabled = false; }
  });
  view.querySelector('#up-rollback')?.addEventListener('click', async (e) => {
    if (!await confirmDialog('Voltar à versão anterior?', `O programa volta à versão ${esc(s.previous.version)}. Os dados regressam à cópia feita antes da atualização (o estado atual fica guardado).`, 'Voltar atrás')) return;
    e.target.disabled = true;
    startWaiting();
    try { await api.post('updates.rollback'); startWaiting(); } catch (err) { if (!err.updating && !err.offline) { toast(err, 'bad'); e.target.disabled = false; } }
  });
}
