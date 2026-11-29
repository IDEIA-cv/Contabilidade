// Captura de erros do browser para o IdeiaBugCatcher (script clássico, carregado antes dos módulos para apanhar
// também erros de carregamento). Os erros vão para o servidor local (api.php?action=bugs.report), que os guarda
// numa fila no computador; a fila só é enviada quando há internet (bugs.flush). Funciona sem internet.
// Não envia dados contabilísticos: só mensagem, stack trace e o ecrã (com o identificador da empresa e números ocultados).
(function () {
  'use strict';
  var MAX = 20;          // erros reportados por carregamento da página
  var sent = 0;
  var seen = {};

  function route() {
    // "#/c/<empresa>/vendas/123?x=1" → "#/c/:empresa/vendas/:id"
    var h = (location.hash || '#/').split('?')[0].split('/');
    if (h[1] === 'c' && h[2]) h[2] = ':empresa';
    for (var i = 3; i < h.length; i++) if (/\d/.test(h[i])) h[i] = ':id';
    return h.join('/');
  }

  function parseStack(stack) {
    var out = [];
    String(stack || '').split('\n').forEach(function (l) {
      // Chrome/Edge: "    at fn (http://127.0.0.1:8765/assets/js/x.js:10:5)"; Firefox/Safari: "fn@http://…/x.js:10:5"
      var m = l.match(/at (?:(.+?) \()?(.+?):(\d+):(\d+)\)?\s*$/) || l.match(/^(.*?)@(.+?):(\d+):(\d+)\s*$/);
      if (m) out.push({ method: m[1] || '', file: m[2], line: +m[3], column: +m[4] });
    });
    return out.slice(0, 30);
  }

  function report(err, extra) {
    try {
      if (!err || err.auth || err.server || err.user || sent >= MAX) return; // recusas do servidor (já registadas lá) e avisos ao utilizador não são erros da aplicação
      var e = err instanceof Error || (err && typeof err.message === 'string') ? err : new Error(typeof err === 'string' ? err : safeString(err));
      var stack = parseStack(e.stack);
      if (!stack.length && extra && extra.file) stack = [{ file: extra.file, line: extra.line || 0, column: extra.column || 0, method: '' }];
      var key = (e.name || '') + '|' + e.message + '|' + (stack[0] ? stack[0].file + ':' + stack[0].line : '');
      if (seen[key]) return;
      seen[key] = true;
      sent++;
      fetch('api.php?action=bugs.report', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' },
        body: JSON.stringify({ class: e.name || 'Error', message: String(e.message || ''), stack: stack, route: route() }),
        keepalive: true,
      }).catch(function () { /* servidor local parado: não há nada a fazer */ });
    } catch (_) { /* reportar nunca pode partir a aplicação */ }
  }

  function safeString(v) {
    try { return typeof v === 'object' ? JSON.stringify(v).slice(0, 500) : String(v); } catch (_) { return String(v); }
  }

  window.addEventListener('error', function (ev) {
    if (ev.error) return report(ev.error);
    if (ev.message) return report(new Error(ev.message), { file: ev.filename, line: ev.lineno, column: ev.colno });
    // erro ao carregar um recurso (script/folha de estilo)
    var t = ev.target;
    if (t && t !== window && (t.src || t.href)) report({ name: 'ResourceError', message: 'Falha ao carregar ' + String(t.src || t.href).replace(location.origin + '/', ''), stack: '' });
  }, true);

  window.addEventListener('unhandledrejection', function (ev) { report(ev.reason); });

  // Envia a fila quando há internet: pouco depois de abrir, a cada 15 minutos e quando a ligação volta.
  function flush() {
    if (navigator.onLine === false) return;
    fetch('api.php?action=bugs.flush', { method: 'POST', headers: { 'X-Requested-With': 'IDEIA' } }).catch(function () {});
  }
  setTimeout(flush, 8000);
  setInterval(flush, 15 * 60 * 1000);
  window.addEventListener('online', flush);

  /** Para os módulos: window.IdeiaBug.notify(err) num catch que mostra o erro mas quer que ele seja registado. */
  window.IdeiaBug = { notify: report, flush: flush };
})();
