# Envio de erros (IdeiaBugCatcher)

Quando algo corre mal, o erro técnico é enviado para o [IdeiaBugCatcher](https://bug.ideia.cv), o sistema interno da ideiacv
que agrupa os erros e avisa a equipa por e-mail. A aplicação continua a funcionar **sem internet**: os erros ficam numa fila
local e só saem quando há ligação.

## Como funciona

| Passo | Onde |
|---|---|
| Erros PHP: avisos, exceções não apanhadas e erros fatais (handlers globais) | `src/BugCatcher.php`, `register()` em `src/bootstrap.php` |
| Erros internos da API (HTTP 500), com a ação como contexto (`POST sales.save`) | `Api::handle()` |
| Erros apanhados em `catch` onde a aplicação continua (cópia automática, carteira, e-Fatura, exportação ZIP, importação CSV) | `BugCatcher::notify($e)` (chega como `warning`/`info`) |
| Erros do browser: `window.onerror`, promessas rejeitadas, falha ao carregar scripts, erros mostrados ao utilizador | `assets/js/bugcatcher.js` (script clássico, carregado antes dos módulos), `toast(err, 'bad')`, `window.IdeiaBug.notify(err)` |
| Problema descrito pelo utilizador (Ajuda → Contacto, v0.28) | `bugs.feedback` → `BugCatcher::feedback()`: classe `ComunicadoPeloUtilizador`, `info`, texto ocultado com `scrub()` como as mensagens de erro; só com o envio ligado |
| Fila local | `<pasta de dados>/erros/fila.jsonl` (máx. 200 eventos, 10 novos por pedido, repetidos ignorados) |
| Envio | `bugs.flush`, chamado pelo browser 8 s depois de abrir, a cada 15 min e quando a ligação volta. Lotes de 50 para `POST {endpoint}/api/v1/events`, timeout de 3 s. Sem ligação ou com HTTP 401/429/5xx fica tudo na fila. |

Os avisos ao utilizador (`UserError` no PHP, erros com `user: true` ou devolvidos pelo servidor no browser) **não** são erros
da aplicação e não são enviados.

## O que é enviado (e o que não é)

Enviado: classe e mensagem do erro, stack trace (caminhos relativos à aplicação, sem argumentos das funções, 3 linhas de
código-fonte dos ficheiros da aplicação), contexto (ação da API ou ecrã, ex.: `JS #/c/:empresa/vendas/:id`), versão da
aplicação e do PHP, sistema operativo, se é a versão portátil, o browser e um identificador aleatório da instalação.

Não enviado: nome, NIF ou ficheiro da empresa, montantes, documentos, lançamentos, corpo dos pedidos, utilizadores. Nas
mensagens são ocultados textos entre aspas (`'…'`), números com 4 ou mais algarismos (`[n]`), e-mails (`[email]`), ficheiros
`.ideia` e caminhos com a pasta pessoal ou a pasta de dados.

## Ligar e desligar

Em **Empresa e cópias → Envio de erros** o administrador liga ou desliga o envio, vê os erros por enviar ("Ver o que vai ser
enviado"), envia logo ou manda um erro de teste. Desligar apaga a fila. Em `config.php`, `'bugcatcher_enabled' => false`
desliga sempre.

No modo servidor (v0.12, [21-servidor](21-servidor.md)) o envio vem desligado, salvo `IDEIA_BUGCATCHER=1` ou
`'bugcatcher_enabled' => true` no `config.php`, porque os erros podem levar nomes de clientes. Mesmo ligado, `bugs.report` e
`bugs.flush` só aceitam pedidos com sessão iniciada (no modo local continuam abertos, para registar erros do ecrã de entrada).

## Chave do projeto

A chave de ingestão do projeto está no código (`BugCatcher::DEFAULT_KEY`). É pública por decisão do Bruno (2026-11-29):
só permite **enviar** erros para este projeto, não dá acesso a ler nada. Se for abusada (eventos falsos), cria-se outra
no painel, revoga-se a antiga e muda-se a constante.

Ordem de leitura (a primeira que existir):

1. variável de ambiente `IDEIABUGCATCHER_API_KEY` (e `IDEIABUGCATCHER_ENDPOINT`, `IDEIABUGCATCHER_RELEASE_STAGE`);
2. `config.php` → `bugcatcher_key` (`''` tira a chave: os erros ficam só no computador);
3. `bugcatcher.json` na raiz da aplicação (`{"key": "…", "endpoint": "…", "stage": "…"}`), ignorado pelo git;
4. `BugCatcher::DEFAULT_KEY`.

Ambiente (`release_stage`): o pacote portátil do `develop` chega como `staging` e o de `main`/tags como `production`
(`tools/portable/build.sh` escreve o `stage` no `bugcatcher.json`). Uma cópia do repositório (com `.git`) chega como
`development`. Noutra instalação de testes, ponha `'bugcatcher_stage' => 'development'` no `config.php` para não gerar
e-mails à equipa.

## Testes

`php tests/run.php BugCatcher`: fila e dados ocultados, `UserError` ignorado, desligar, envio com/sem chave e sem internet,
lotes de 50, ações da API (erro 500 e erro do browser) e handlers globais num processo à parte (aviso, exceção, `Error`,
falta de memória; em PHP 8.0 o erro por falta de memória fica só no registo de erros do PHP, porque o PHP já não deixa correr o registo depois de esgotar a memória).
