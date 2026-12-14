# Instalação num servidor (Apache / cPanel / nuvem)

A mesma aplicação funciona de duas formas:

| | **Pasta local (offline)** | **Servidor online** |
|---|---|---|
| Onde corre | No próprio PC/Mac, a partir do pacote portátil ("Abrir IDEIA") ou do XAMPP | Num alojamento com Apache e PHP (cPanel, VPS, nuvem) |
| Modo | `local` (omissão) | `servidor` |
| Palavra-passe | Opcional (sem utilizadores abre diretamente) | Obrigatória para todos; o primeiro contabilista é criado com um código de instalação |
| HTTPS | Não é preciso (só o próprio computador acede) | Obrigatório (HTTP é recusado) |
| Erros | Mostram a mensagem do PHP, para ajudar a resolver | Só uma referência; o pormenor fica no registo do servidor |
| Envio de erros (IdeiaBugCatcher) | Ligado | Desligado, salvo `IDEIA_BUGCATCHER=1` |

Recomenda-se **uma instalação por cliente/gabinete** (um subdomínio e uma pasta de dados para cada um). Os utilizadores são da
instalação e veem todas as empresas dessa instalação.

## Requisitos

- PHP 8.0 ou mais recente (recomendado 8.3), como módulo do Apache ou PHP-FPM.
- Extensões: `pdo_sqlite`, `mbstring`, `zip`, `xmlwriter`, `dom`, `simplexml`, `zlib`, `openssl`, `fileinfo` (no cPanel: "Selecionar versão do PHP").
- Apache com `AllowOverride All` (o normal no cPanel) e, de preferência, `mod_headers` e `mod_rewrite`.
- Certificado HTTPS (Let's Encrypt / AutoSSL).
- `upload_max_filesize` e `post_max_size` de 16M (importação de SAF-T e anexos).

## Instalar (cPanel)

1. **Subdomínio**: crie `contabilidade.empresa.cv` e confirme que o AutoSSL emitiu o certificado (cadeado no browser).
2. **Ficheiros**: descarregue `IDEIA-Contabilidade-<versão>-servidor.zip` (lançamentos no GitHub) e envie o **conteúdo** da pasta
   `contabilidade` para a pasta do subdomínio (ex.: `/home/conta/contabilidade.empresa.cv`).
3. **Pasta de dados fora do site**: no Gestor de Ficheiros crie `/home/conta/ideia-dados` (permissões 700; o PHP do cPanel corre
   com o utilizador da conta, por isso já pode escrever).
4. **Configuração**: na pasta do site crie `config.php` só com o que muda:

   ```php
   <?php return ['mode' => 'servidor', 'data_dir' => '/home/conta/ideia-dados'];
   ```

   O `config.php` não vem nos pacotes, por isso as atualizações não o apagam. Se a pasta de dados se chamar `ideia-dados` e estiver
   **ao lado** da pasta do site, basta `['mode' => 'servidor']`.
5. **Primeiro contabilista**: abra `https://contabilidade.empresa.cv`. Aparece "Criar o primeiro contabilista". O código de instalação
   está no ficheiro `ideia-dados/codigo-instalacao.txt` (criado quando a página abre). Depois de usado, o ficheiro é apagado.
   Os restantes utilizadores criam-se em **Empresa e cópias → Utilizadores e acessos**.
6. **Diagnóstico**: na página **Empresas** o contabilista vê o que falta (HTTPS, extensões, `display_errors`, pasta de dados dentro do
   site, ficheiros internos acessíveis, última cópia descarregada).
7. **Cópias**: configure o cron (ver abaixo) e descarregue de vez em quando uma cópia de cada empresa.

## Variáveis de ambiente (alternativa ao config.php)

Num VPS, Docker ou VirtualHost próprio pode configurar tudo pelo servidor; estas variáveis ganham ao `config.php`.

| Variável | Exemplo | Efeito |
|---|---|---|
| `IDEIA_MODE` | `servidor` | Liga o modo servidor |
| `IDEIA_DATA_DIR` | `/srv/ideia-dados` | Pasta das empresas (fora da pasta pública) |
| `IDEIA_BACKUP_DIR` | `/srv/ideia-copias` | Cópias automáticas (omissão: `<dados>/backups`) |
| `IDEIA_SETUP_CODE` | `um-codigo-longo` | Código para o primeiro contabilista (em vez do ficheiro gerado) |
| `IDEIA_TRUSTED_PROXY` | `127.0.0.1` | IP do proxy à frente do PHP (nginx, Cloudflare Tunnel): passa a confiar em `X-Forwarded-For` / `X-Forwarded-Proto` |
| `IDEIA_ALLOW_REMOTE` | `1` | Só modo local: aceitar outros computadores da rede (exige utilizadores) |
| `IDEIA_BUGCATCHER` | `1` | Envio de erros no modo servidor |

```apache
<VirtualHost *:443>
    ServerName contabilidade.empresa.cv
    DocumentRoot /var/www/contabilidade
    SetEnv IDEIA_MODE servidor
    SetEnv IDEIA_DATA_DIR /srv/ideia-dados
    <Directory /var/www/contabilidade>
        AllowOverride All
        Require all granted
    </Directory>
    # SSLEngine on, certificados (certbot --apache)
</VirtualHost>
```

Com PHP-FPM as variáveis podem ir no pool: `env[IDEIA_MODE] = servidor`.

## O que fica fechado

O `.htaccess` da raiz só deixa abrir `index.php`, `api.php` e os ficheiros de `assets/` (`.css`, `.js`, `.svg`). Tudo o resto
(`data/`, `src/`, `docs/`, `tools/`, `tests/`, `config.php`, `.git`, `README.md`...) responde 403/404, e cada pasta interna tem o seu
próprio `.htaccess` como segunda barreira. Sem listagens de pastas. Cabeçalhos: CSP, `X-Frame-Options`, `nosniff`, `Referrer-Policy`
e, em HTTPS no modo servidor, `Strict-Transport-Security`.

### nginx

O nginx não lê `.htaccess`. Regras equivalentes (testadas com nginx 1.24 e PHP-FPM 8.3):

```nginx
root /var/www/contabilidade;
index index.php;
location ~ /\.                     { return 404; }
location ~ ^/(data|src|database|tests|tools|docs|resources)(/|$) { return 404; }
location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_param IDEIA_MODE servidor; fastcgi_param IDEIA_DATA_DIR /srv/ideia-dados; fastcgi_pass unix:/run/php/php8.3-fpm.sock; }
location = /api.php   { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/api.php;   fastcgi_param IDEIA_MODE servidor; fastcgi_param IDEIA_DATA_DIR /srv/ideia-dados; fastcgi_pass unix:/run/php/php8.3-fpm.sock; }
location ~ ^/assets/.+\.(css|js|svg|png|pdf)$ { try_files $uri =404; }
location / { return 404; }
location = / { rewrite ^ /index.php last; }   # não use try_files aqui: serviria o código do index.php
```

## Cópias de segurança (cron)

```sh
# todos os dias às 02:30: cópia de cada empresa, guarda 30
30 2 * * * /usr/local/bin/php /home/conta/contabilidade.empresa.cv/tools/backup.php --dados=/home/conta/ideia-dados --destino=/home/conta/copias-ideia --manter=30
```

- `--cifrar` cifra as cópias com a palavra-passe da variável `IDEIA_BACKUP_PASSWORD` (ponha-a no início da linha do cron).
- `--externa` diz que o destino é copiado para fora do servidor (disco remoto, rclone): o aviso de cópia externa desaparece.
- No cron as variáveis `SetEnv` não existem: indique sempre `--dados`.
- Num VPS, ponha a linha no cron do utilizador do servidor web (`sudo crontab -u www-data -e`), não no do root: o script recusa
  correr como root, porque o SQLite criaria ficheiros que o site depois não conseguiria escrever. No cPanel o cron já é da conta.
- O comando termina com erro se alguma empresa falhar, e o cron envia o aviso por email.

As cópias descarregadas no browser ("Empresa e cópias" → Descarregar cópia) também contam como cópia fora do servidor.

## Atualizar

1. Descarregue uma cópia de cada empresa (ou confirme a do cron dessa noite).
2. Envie os ficheiros do novo pacote por cima dos antigos, **sem apagar o `config.php`**. A pasta de dados está fora do site e não é tocada.
3. Ao abrir cada empresa, as migrações do esquema são aplicadas automaticamente.

## Edição em simultâneo

Cada documento de venda, compra, lançamento e avença é gravado com a "revisão" que a pessoa abriu. Se outra pessoa (ou outro
separador) gravou entretanto, a gravação é recusada com "Este documento foi alterado por X às HH:MM… recarregue a página". Nada é
gravado por cima. A base de dados usa transações `BEGIN IMMEDIATE`, por isso várias pessoas a gravar ao mesmo tempo esperam a vez
em vez de falharem.

## Problemas comuns

| Sintoma | Causa e solução |
|---|---|
| "Ligação insegura" com o endereço já em https:// | O HTTPS termina num proxy (Cloudflare, nginx). Indique o IP do proxy em `IDEIA_TRUSTED_PROXY` (ou `trusted_proxies` no `config.php`). |
| "A pasta de dados do servidor não tem permissão de escrita" | Dê permissão de escrita ao utilizador do PHP na pasta de dados. A referência do erro está no registo de erros do servidor. |
| Diagnóstico: "Ficheiros internos acessíveis" | O Apache não lê o `.htaccess` (`AllowOverride None`) ou é nginx sem as regras acima. Corrija antes de guardar dados reais. |
| Erro 500 em todas as páginas logo depois de copiar os ficheiros | O alojamento não deixa o `.htaccess` usar `Options` ou `Require` (AllowOverride limitado). Peça `AllowOverride All` ou, em último caso, apague a linha `Options -Indexes` e confirme no diagnóstico que nada fica exposto. |
| Perdeu a palavra-passe do único contabilista | No Gestor de Ficheiros apague `ideia-dados/acesso.json` e abra o site: volta a pedir o primeiro contabilista (novo código em `codigo-instalacao.txt`). |
| "Erro interno. Indique ao administrador a referência ABCD1234" | Procure `ref ABCD1234` no registo de erros do PHP (cPanel → Métricas → Erros). |

## Pasta local (offline)

Nada muda para quem usa o programa no próprio computador: descompacte o pacote portátil, abra "Abrir IDEIA" (ver
[instalação](02-instalacao.md)). O lançador portátil só aceita o próprio computador. Para usar na rede do escritório com o XAMPP,
ligue `allow_remote` (ou `IDEIA_ALLOW_REMOTE=1`): quem entra de outro computador tem sempre de ter utilizador e palavra-passe, e os
utilizadores só se criam no computador da instalação.
