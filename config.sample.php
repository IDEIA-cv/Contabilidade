<?php
/**
 * Copie para config.php e ajuste. Se config.php não existir, usam-se estes valores.
 */
return [
    // Pasta onde ficam os ficheiros das empresas (.ideia). Deve estar fora de pastas sincronizadas (Drive, Dropbox).
    'data_dir' => __DIR__ . '/data',

    // Pasta das cópias de segurança automáticas.
    'backup_dir' => __DIR__ . '/data/backups',

    // Cópia automática diária ao abrir a empresa (só se houve alterações). Mantém as últimas 14 por empresa.
    'auto_backup' => true,

    // Por segurança a API só responde a pedidos do próprio computador (127.0.0.1 / ::1).
    // Mude para true apenas numa rede local de confiança.
    'allow_remote' => false,

    // Envio de erros para o IdeiaBugCatcher (docs/19-envio-de-erros.md). Os erros ficam numa fila local e só saem
    // quando há internet. false desliga sempre (o utilizador também pode desligar em "Empresa e cópias").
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
