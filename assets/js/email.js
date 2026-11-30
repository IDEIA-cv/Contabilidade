// Enviar por email sem configurar nada (sem SMTP): o programa guarda o PDF pela impressão do navegador e abre o
// programa de email do computador (mailto:) com destinatário, assunto e mensagem preenchidos. O utilizador só anexa o PDF.
// Usado nos documentos de venda e nos recibos de vencimento.
import { esc, toast, modal } from './util.js';

/** Copia texto para a área de transferência (com alternativa para navegadores antigos). */
export async function copyText(text) {
  try { await navigator.clipboard.writeText(text); return true; } catch { /* alternativa abaixo */ }
  const t = document.createElement('textarea');
  t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
  document.body.appendChild(t); t.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch { ok = false; }
  t.remove();
  return ok;
}

/** Endereço mailto: com destinatário, assunto e mensagem (linhas em CRLF, como pede o RFC 6068). */
export function mailtoHref(to, subject, body) {
  const q = [['subject', subject], ['body', String(body).replace(/\r?\n/g, '\r\n')]]
    .filter(([, v]) => v).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');
  return `mailto:${encodeURIComponent(String(to || '').trim()).replace(/%40/g, '@').replace(/%2C/gi, ',')}${q ? '?' + q : ''}`;
}

/**
 * Janela "Enviar por email": 1. guardar o PDF (openPdf abre a impressão), 2. abrir o email preenchido; ou copiar a mensagem (webmail).
 * @param {{to:string, subject:string, body:string, openPdf:(body:string) => void, missing?:string, placeholder?:string, title?:string, intro?:string, onSent?:() => void, wide?:boolean}} o
 *   missing: HTML (texto fixo, já escapado) mostrado quando não há destinatário na ficha.
 *   intro: HTML (já escapado) mostrado no topo da janela. onSent: chamado quando o email é aberto ou a mensagem copiada.
 *   openPdf recebe a mensagem atual (para documentos que a repetem, como a carta de cobrança).
 */
export function sendByEmail({ to = '', subject, body, openPdf, missing = '', placeholder = 'email@exemplo.cv', title = 'Enviar por email', intro = '', onSent = null, wide = false }) {
  const m = modal({
    title,
    wide,
    body: `${intro}<p class="small muted" style="margin-top:0">Não precisa de configurar nada: o programa prepara a mensagem e abre o seu programa de email (Outlook, Mail, Thunderbird…). Só tem de anexar o PDF.</p>
      <div class="form">
        <label class="wide">Para<input name="to" type="email" multiple value="${esc(to)}" placeholder="${esc(placeholder)}" autocomplete="off"></label>
        ${missing ? `<p class="small muted wide" style="margin:0">${missing}</p>` : ''}
        <label class="wide">Assunto<input name="subject" value="${esc(subject)}"></label>
        <label class="wide">Mensagem<textarea name="body" rows="8">${esc(body)}</textarea></label>
      </div>
      <ol class="steps" style="margin-top:12px">
        <li id="st-pdf"><b>Guarde o PDF.</b> Na janela de impressão escolha <i>Guardar como PDF</i> e guarde-o (por exemplo, nas Transferências).
          <div class="toolbar" style="margin-top:4px"><button class="primary" id="em-pdf">1. Guardar o PDF</button></div></li>
        <li id="st-mail"><b>Abra o email e anexe o PDF.</b> A mensagem abre já preenchida; arraste o PDF para ela ou use o clipe de anexar.
          <div class="toolbar" style="margin-top:4px"><button class="primary" id="em-open">2. Abrir o email</button></div></li>
      </ol>
      <p class="small muted">Usa o email no navegador (Gmail, Outlook.com…)? <button class="link-btn" id="em-copy">Copiar a mensagem</button> e cole-a num email novo.</p>`,
    actions: [{ label: 'Fechar' }],
  });
  const val = (n) => m.el.querySelector(`[name=${n}]`).value;
  m.el.querySelector('[data-close-link]')?.addEventListener('click', () => m.close());
  m.el.querySelector('#em-pdf').onclick = () => { openPdf(val('body')); m.el.querySelector('#st-pdf').classList.add('done'); m.el.querySelector('#em-open').focus(); };
  m.el.querySelector('#em-open').onclick = () => {
    const input = m.el.querySelector('[name=to]');
    if (val('to').trim() && !input.checkValidity()) { toast('O email do destinatário não parece válido. Confirme-o.', 'bad'); input.focus(); return; }
    window.location.href = mailtoHref(val('to'), val('subject'), val('body'));
    m.el.querySelector('#st-mail').classList.add('done');
    onSent?.();
  };
  m.el.querySelector('#em-copy').onclick = async () => {
    const ok = await copyText(`Para: ${val('to')}\nAssunto: ${val('subject')}\n\n${val('body')}`);
    toast(ok ? 'Mensagem copiada. Cole-a num email novo e anexe o PDF.' : 'Não foi possível copiar. Selecione o texto da mensagem e copie-o.', ok ? 'good' : 'bad');
    if (ok) onSent?.();
  };
  return m;
}
