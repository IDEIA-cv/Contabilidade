<?php
/**
 * Valores por omissão. Para mudar algum, crie config.php só com o que muda, por exemplo:
 *     <?php return ['mode' => 'servidor', 'data_dir' => '/home/conta/ideia-dados'];
 * config.php não vem nos pacotes, por isso uma atualização não o apaga. As variáveis de ambiente IDEIA_* do servidor
 * (SetEnv) ganham a ambos: ver src/Config.php e docs/21-servidor.md.
 */
return [
    // local: programa no próprio computador (abre sem palavra-passe enquanto não criar utilizadores).
    // servidor: instalação num servidor na internet: utilizadores, palavra-passe e HTTPS obrigatórios (docs/21-servidor.md).
    'mode' => 'local',

    // Pasta onde ficam os ficheiros das empresas (.ideia). Deve estar fora de pastas sincronizadas (Drive, Dropbox).
    'data_dir' => __DIR__ . '/data',

    // Pasta das cópias de segurança automáticas.
    'backup_dir' => __DIR__ . '/data/backups',

    // Cópia automática diária ao abrir a empresa (só se houve alterações). Mantém as últimas 14 por empresa.
    'auto_backup' => true,

    // Por segurança a API só responde a pedidos do próprio computador (127.0.0.1 / ::1).
    // Mude para true apenas numa rede local de confiança: quem entra de outro computador tem de ter utilizador e palavra-passe.
    // No modo servidor é sempre true.
    'allow_remote' => false,

    // Proxy à frente do PHP (ex.: nginx, Cloudflare Tunnel): IPs em que se confia para X-Forwarded-For / X-Forwarded-Proto.
    'trusted_proxies' => [],

    // Modo servidor: código para criar o primeiro contabilista. Vazio = é gerado em <pasta de dados>/codigo-instalacao.txt.
    'setup_code' => '',

    // Envio de erros para o IdeiaBugCatcher (docs/19-envio-de-erros.md). Os erros ficam numa fila local e só saem
    // quando há internet. false desliga sempre (o utilizador também pode desligar em "Empresa e cópias").
    // No modo servidor vem desligado, salvo se config.php o ligar ou IDEIA_BUGCATCHER=1.
    'bugcatcher_enabled' => true,
    // Chave do projeto: por omissão usa-se a chave pública do IDEIA Contabilidade (src/BugCatcher.php, DEFAULT_KEY).
    // '' tira a chave (os erros ficam só neste computador).
    // 'bugcatcher_key' => '',
    // 'bugcatcher_endpoint' => 'https://bug.ideia.cv',
    // 'bugcatcher_stage' => 'production',

    // Moeda e país por omissão.
    'currency' => 'CVE',
    'country'  => 'CV',
];
