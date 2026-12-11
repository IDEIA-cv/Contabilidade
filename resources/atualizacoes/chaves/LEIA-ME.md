# Chaves públicas das atualizações

Cada ficheiro `*.pem` desta pasta é uma chave pública aceite para verificar o manifesto de versões (`Updates::publicKeys`).
Devem existir duas: a principal e a de reserva. Gerar com `php tools/atualizacoes/gerar-chave.php <nome> <pasta segura>`.
A chave privada nunca entra no repositório. Ver [docs/22](../../../docs/22-atualizacoes-e-notificacoes.md).
