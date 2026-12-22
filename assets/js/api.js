// Cliente da API (api.php). Todas as respostas: { ok, data } ou { ok:false, error }.

const BASE = 'api.php';
/** Leituras guardadas por empresa (api.cached): chave "empresa|ação". */
const CACHE = new Map();

async function parse(res) {
  let body;
  try { body = await res.json(); } catch { const e = new Error(`Resposta inválida do servidor (HTTP ${res.status}). Verifique se o PHP está a correr.`); e.server = true; throw e; }
  if (!body.ok) {
    const err = new Error(body.error || 'Erro desconhecido');
    err.server = true; // já tratado (ou registado) no servidor: o browser não o volta a reportar
    if (body.auth) { err.auth = true; window.dispatchEvent(new CustomEvent('ideia:auth')); }
    // atualização em curso: as alterações estão bloqueadas; mostra o ecrã de espera
    if (body.updating) { err.updating = true; window.dispatchEvent(new CustomEvent('ideia:updating')); }
    // versão sem as regras fiscais em vigor: a operação só continua se o utilizador confirmar
    if (body.outdated) err.outdated = true;
    // empresa bloqueada pela verificação de integridade (DL 79/2020, art. 9.º): só leitura
    if (body.locked) { err.locked = true; window.dispatchEvent(new CustomEvent('ideia:locked')); }
    throw err;
  }
  return body.data;
}

// sem resposta do servidor (ex.: a janela "Abrir IDEIA" foi fechada): o browser só diz "Failed to fetch"
const OFFLINE = 'Sem ligação ao programa. Confirme que a janela "Abrir IDEIA" (ou o servidor) continua aberta e recarregue a página.';
function request(input, init) {
  return fetch(input, init).catch(() => { const e = new Error(OFFLINE); e.server = true; e.offline = true; throw e; });
}

function url(action, params = {}) {
  const q = new URLSearchParams({ action });
  for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== null && v !== '') q.set(k, v);
  return `${BASE}?${q}`;
}

export const api = {
  company: null,

  get(action, params = {}) {
    return request(url(action, { c: this.company, ...params })).then(parse);
  },

  post(action, body = {}, params = {}) {
    const send = (extra) => request(url(action, { c: this.company, ...params, ...extra }), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' },
      body: JSON.stringify(body),
    }).then(parse);
    return send({}).catch((err) => confirmOutdated(err).then(() => send({ confirmar_desatualizado: 1 })));
  },

  upload(action, file, fields = {}, params = {}) {
    const fd = new FormData();
    fd.append('file', file);
    for (const [k, v] of Object.entries(fields)) fd.append(k, typeof v === 'object' ? JSON.stringify(v) : v);
    return request(url(action, { c: this.company, ...params }), {
      method: 'POST', headers: { 'X-Requested-With': 'IDEIA' }, body: fd,
    }).then(parse);
  },

  /** Descarrega um ficheiro gerado pela API; um erro (ex.: filtros sem documentos) chega como exceção com a mensagem. */
  download(action, params = {}, fallbackName = 'ficheiro') {
    const get = (extra) => save(request(url(action, { c: this.company, ...params, ...extra })), fallbackName);
    return get({}).catch((err) => confirmOutdated(err).then(() => get({ confirmar_desatualizado: 1 })));
  },

  /** Como download, mas por POST (ex.: dados que não devem ir no endereço, como uma palavra-passe). */
  downloadPost(action, body = {}, fallbackName = 'ficheiro') {
    return save(request(url(action, { c: this.company }), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' },
      body: JSON.stringify(body),
    }), fallbackName);
  },

  /**
   * Leitura guardada no browser, POR EMPRESA (ex.: sales.meta, com as contas de caixa e banco da empresa). Cada empresa tem
   * as suas: ao trocar de empresa no seletor (sem recarregar a página) nunca se usa a resposta guardada de outra empresa.
   */
  cached(action) {
    const key = `${this.company}|${action}`;
    if (!CACHE.has(key)) {
      const p = this.get(action);
      CACHE.set(key, p);
      p.catch(() => { if (CACHE.get(key) === p) CACHE.delete(key); }); // um erro não fica guardado
    }
    return CACHE.get(key);
  },

  /** Esquece uma leitura guardada (todas as empresas), depois de uma alteração que a muda. */
  uncache(action) {
    for (const k of [...CACHE.keys()]) if (k.endsWith(`|${action}`)) CACHE.delete(k);
  },

  /** URL para descarregar ficheiros (SAF-T, cópias, modelos). */
  href(action, params = {}) {
    return url(action, { c: this.company, ...params });
  },
};

/**
 * Versão desatualizada (regras fiscais mudaram): pergunta se quer continuar mesmo assim. Se sim, a promessa resolve e
 * o pedido é repetido com confirmar_desatualizado=1 (fica registado na auditoria); senão, mantém o erro.
 */
async function confirmOutdated(err) {
  if (!err.outdated) throw err;
  const { confirmDialog } = await import('./util.js');
  const ok = await confirmDialog('Continuar com a versão desatualizada?', `${err.message.replace(/[<>&]/g, '')}<br><br><a href="#/atualizacoes">Ver a atualização</a>`, 'Continuar mesmo assim');
  if (!ok) { err.cancelled = true; err.message = 'Operação cancelada: atualize o programa primeiro.'; throw err; }
}

async function save(request, fallbackName) {
  const res = await request;
  if ((res.headers.get('Content-Type') || '').includes('application/json')) return parse(res);
  if (!res.ok) throw Object.assign(new Error(`Erro do servidor (HTTP ${res.status}).`), { server: true });
  const cd = res.headers.get('Content-Disposition') || '';
  const m = cd.match(/filename\*=UTF-8''([^;]+)/) || cd.match(/filename="([^"]+)"/);
  const name = m ? decodeURIComponent(m[1]) : fallbackName;
  const a = document.createElement('a');
  a.href = URL.createObjectURL(await res.blob());
  a.download = name;
  document.body.appendChild(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
  return name;
}
