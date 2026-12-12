// Formulário dos Parâmetros fiscais (taxas, tabela de retenção de IRPS), usado em Empresa e cópias e no assistente do Pessoal.
import { esc, formData, money } from './util.js';

/** Editor da tabela de retenção de IRPS: escalões (até, taxa, parcela a abater) e mínimo de retenção. */
export function irpsTableEditor(k, p) {
  const b = p.value?.brackets || [];
  const row = (x = {}, n) => `<tr data-irps-row><td><input data-f="upto" class="num" style="width:100%;box-sizing:border-box" inputmode="decimal" aria-label="Escalão ${n + 1}: até" placeholder="${n === 2 ? 'sem limite' : ''}" value="${x.upto_cents ? money(x.upto_cents) : ''}"></td>
    <td><input data-f="rate" class="num" style="width:100%;box-sizing:border-box" inputmode="decimal" aria-label="Escalão ${n + 1}: taxa %" value="${x.rate_bp !== undefined ? String(x.rate_bp / 100).replace('.', ',') : ''}"></td>
    <td><input data-f="deduct" class="num" style="width:100%;box-sizing:border-box" inputmode="decimal" aria-label="Escalão ${n + 1}: parcela a abater" value="${x.deduct_cents !== undefined ? money(x.deduct_cents) : ''}"></td></tr>`;
  const n = Math.max(3, b.length);
  return `<div class="wide" data-table="${k}"><span>${esc(p.label)}</span>
    <table style="width:100%;table-layout:fixed"><thead><tr><th class="num">Rendimento mensal até</th><th class="num">Taxa (%)</th><th class="num">Parcela a abater</th></tr></thead>
    <tbody>${Array.from({ length: n }, (_, i) => row(b[i], i)).join('')}</tbody></table>
    <label>Mínimo de retenção<input data-f="min" class="num" inputmode="decimal" value="${p.value ? money(p.value.min_cents) : ''}" placeholder="por definir"></label>
    <span class="small muted">Retenção = taxa × rendimento − parcela a abater. O último escalão fica sem limite. Tudo em branco = sem tabela.</span></div>`;
}

/** Dados do formulário dos parâmetros, com a tabela de IRPS em JSON. */
export function fiscalFormData(form) {
  const out = formData(form);
  form.querySelectorAll('[data-table]').forEach((t) => {
    const brackets = [...t.querySelectorAll('[data-irps-row]')].map((tr) => ({ upto: tr.querySelector('[data-f=upto]').value, rate: tr.querySelector('[data-f=rate]').value, deduct: tr.querySelector('[data-f=deduct]').value }));
    const min = t.querySelector('[data-f=min]').value;
    const empty = !min.trim() && brackets.every((x) => !x.upto.trim() && !x.rate.trim() && !x.deduct.trim());
    out[t.dataset.table] = empty ? '' : JSON.stringify({ brackets, min });
  });
  return out;
}

/** Preenche os campos em branco com os valores publicados (não grava: o utilizador revê e guarda). */
export function fillPublished(form, pub) {
  const fill = (name, v) => { const i = form.querySelector(`[name="${name}"]`); if (i && !i.value.trim() && v !== undefined && v !== null) { i.value = v; i.classList.add('filled'); } };
  if (pub.inps_employee_bp !== undefined) fill('inps_employee_bp', String(pub.inps_employee_bp / 100).replace('.', ','));
  if (pub.inps_employer_bp !== undefined) fill('inps_employer_bp', String(pub.inps_employer_bp / 100).replace('.', ','));
  if (pub.min_wage_cents !== undefined) fill('min_wage_cents', money(pub.min_wage_cents));
  // v0.16: limites do Código das Sociedades Comerciais
  ['audit_turnover_cents', 'legal_reserve_min_lda_cents', 'legal_reserve_min_sa_cents'].forEach((k) => { if (pub[k] !== undefined) fill(k, money(pub[k])); });
  if (pub.audit_employees !== undefined) fill('audit_employees', String(pub.audit_employees));
  // v0.19: reserva legal, dividendos e entradas de capital
  ['legal_reserve_capital_bp', 'legal_reserve_profit_bp', 'dividend_min_bp', 'deferral_max_lda_bp', 'deferral_max_sa_bp'].forEach((k) => { if (pub[k] !== undefined) fill(k, String(pub[k] / 100).replace('.', ',')); });
  ['quota_min_cents', 'share_min_cents'].forEach((k) => { if (pub[k] !== undefined) fill(k, money(pub[k])); });
  ['dividend_due_days', 'deferral_years_lda'].forEach((k) => { if (pub[k] !== undefined) fill(k, String(pub[k])); });
  // v0.18: TEU (REMPE); os campos só existem nas empresas que estão ou estiveram no REMPE
  ['teu_rate_bp', 'teu_start_reduction_bp', 'teu_start_reduction_y2_small_bp', 'teu_pos_base_reduction_bp', 'teu_pos_min_share_bp'].forEach((k) => { if (pub[k] !== undefined) fill(k, String(pub[k] / 100).replace('.', ',')); });
  if (pub.teu_micro_exempt_cents !== undefined) fill('teu_micro_exempt_cents', money(pub.teu_micro_exempt_cents));
  // v0.20: Código Laboral (horas semanais e acréscimos das horas extra)
  ['overtime_bp', 'overtime_rest_bp', 'night_bp'].forEach((k) => { if (pub[k] !== undefined) fill(k, String(pub[k] / 100).replace('.', ',')); });
  if (pub.work_week_hours !== undefined) fill('work_week_hours', String(pub.work_week_hours));
  ['leave_days', 'leave_max_days'].forEach((k) => { if (pub[k] !== undefined) fill(k, String(pub[k])); });
  const rows = form.querySelectorAll('[data-irps-row]');
  if (pub.irps_table && rows.length && ![...rows].some((tr) => [...tr.querySelectorAll('input')].some((i) => i.value.trim()))) {
    pub.irps_table.brackets.forEach((b, n) => {
      const tr = rows[n];
      if (!tr) return;
      tr.querySelector('[data-f=upto]').value = b.upto_cents === null ? '' : money(b.upto_cents);
      tr.querySelector('[data-f=rate]').value = String(b.rate_bp / 100).replace('.', ',');
      tr.querySelector('[data-f=deduct]').value = money(b.deduct_cents);
    });
    form.querySelector('[data-f=min]').value = money(pub.irps_table.min_cents);
  }
}
