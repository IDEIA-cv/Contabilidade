<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
use Ideia\Server;

$v = IDEIA_VERSION;
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
Server::headers();
if (Server::requiresHttps()) {
    // modo servidor por HTTP: não se mostra a aplicação (a palavra-passe seguiria às claras). Sem redirecionamento automático,
    // para não criar um ciclo quando o HTTPS termina num proxy que não foi indicado em IDEIA_TRUSTED_PROXY.
    http_response_code(403);
    $host = preg_replace('/:\d+$/', '', preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))); // HTTPS na porta 443
    $path = htmlspecialchars(strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/', ENT_QUOTES);
    $link = $host !== '' ? '<p><a href="https://' . $host . $path . '">Abrir https://' . $host . $path . '</a></p>' : '';
    echo '<!doctype html><html lang="pt"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>IDEIA Contabilidade</title>'
        . '<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;line-height:1.5"><h1>Ligação insegura</h1>'
        . '<p>Este servidor só aceita ligações cifradas (HTTPS), para que as palavras-passe e os dados das empresas não circulem às claras.</p>'
        . $link . '<p style="color:#555">Se já está em https:// e continua a ver esta página, o HTTPS termina num proxy: o administrador deve indicar o endereço do proxy em IDEIA_TRUSTED_PROXY.</p></body></html>';
    exit;
}
$server = Server::isServer();
?><!doctype html>
<html lang="pt">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>IDEIA Contabilidade</title>
  <link rel="icon" href="assets/img/icon.svg" type="image/svg+xml">
  <link rel="icon" href="assets/img/favicon-32.png" sizes="32x32" type="image/png">
  <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
  <link rel="stylesheet" href="assets/css/app.css?v=<?= $v ?>">
  <script src="assets/js/bugcatcher.js?v=<?= $v ?>"></script>
  <script src="assets/js/theme.js?v=<?= $v ?>"></script>
</head>
<body>
  <div class="app">
    <aside class="sidebar" id="sidebar">
      <a class="brand" href="#/">
        <img src="assets/img/icon.svg" alt="" width="32" height="32">
        <span><b>IDEIA</b> Contabilidade</span>
      </a>
      <div class="company-switch" id="company-switch"></div>
      <nav id="nav"></nav>
      <div class="sidebar-foot"><label class="theme-pick">Tema <select id="theme-select"><option value="auto">Automático</option><option value="light">Claro</option><option value="dark">Escuro</option></select></label>
        v<?= $v ?> · <?= $server ? 'dados guardados no servidor' : 'dados guardados neste computador' ?></div>
    </aside>
    <main class="main">
      <header class="topbar">
        <button class="icon-btn menu-btn" id="menu-btn" aria-label="Menu">☰</button>
        <div class="crumbs" id="crumbs"></div>
        <div class="topbar-search" id="topbar-search"></div>
        <div class="topbar-right" id="topbar-right"></div>
        <!-- lugar reservado ao sino das notificações (à esquerda do avatar) -->
        <div class="topbar-bell" id="topbar-bell" hidden></div>
        <div class="user-menu" id="user-menu"></div>
      </header>
      <nav class="ctx-nav no-print" id="ctx-nav" aria-label="Menu da secção" hidden></nav>
      <section class="content" id="view" tabindex="-1"></section>
    </main>
  </div>
  <div id="modal-root"></div>
  <div id="toasts" aria-live="polite"></div>
  <!-- sem ?v=: os ecrãs importam "../main.js" e um URL diferente criaria uma segunda cópia do módulo (dois routers) -->
  <script type="module" src="assets/js/main.js"></script>
</body>
</html>
