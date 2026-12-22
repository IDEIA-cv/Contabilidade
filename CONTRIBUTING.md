# Contribuir para o IDEIA Contabilidade

Guia curto para quem vai continuar o desenvolvimento. A documentação técnica completa está em [`docs/`](docs/README.md).

## Primeiros passos

1. PHP 8.0 ou mais recente (a CI testa 8.0 e 8.4) com `pdo_sqlite`, `fileinfo`, `dom`, `zip` (e `curl` para a e-Fatura). Sem Composer nem npm em produção.
2. `IDEIA_DATA_DIR=/tmp/ideia-dev php -S 127.0.0.1:8765 tools/portable/router.php` e abra http://127.0.0.1:8765/ (ou ver [instalação](docs/02-instalacao.md)).
3. `php tools/seed-demo.php /tmp/ideia-dev` cria uma empresa de demonstração.
4. `php tests/run.php` corre os testes (cada execução usa uma pasta temporária; nunca toca em `data/`).

Leia por esta ordem: [arquitetura](docs/03-arquitetura.md) (pastas, classes, front-end, convenções), [modelo de dados](docs/04-modelo-de-dados.md), [regras contabilísticas](docs/05-regras-contabilisticas.md) (imutabilidade, cadeia de hash, lançamentos gerados por módulos), [API](docs/06-api.md) (permissões) e os [ADR](docs/adr/).

## Guias de extensão

| Quero… | Onde |
|---|---|
| Acrescentar uma ação da API | [06-api.md → Acrescentar uma ação](docs/06-api.md#acrescentar-uma-ação) (uma linha no ficheiro do módulo em `src/Routes/`) |
| Acrescentar um módulo da API | [06-api.md → Organização do código das ações](docs/06-api.md#organização-do-código-das-ações-v026) (`src/Routes/<Nome>Routes.php` + `Route::MODULES`) |
| Testar o atualizador sem tocar no programa | `IDEIA_UPDATE_ROOT` (só na linha de comandos) — ver `tests/unit/UpdatesFluxoTest.php` |
| Acrescentar um ecrã ou item de menu | [03-arquitetura.md → Acrescentar um ecrã](docs/03-arquitetura.md#acrescentar-um-ecrã) |
| Desenhar um ecrã (cores, componentes, texto) | [33-design-system.md](docs/33-design-system.md) e a galeria `docs/design-system/index.html` |
| Mudar o esquema da base de dados | [04-modelo-de-dados.md → Acrescentar uma migração](docs/04-modelo-de-dados.md#acrescentar-uma-migração) |
| Criar um módulo que gera lançamentos | [05-regras-contabilisticas.md → Lançamentos gerados por outros módulos](docs/05-regras-contabilisticas.md#lançamentos-gerados-por-outros-módulos) |
| Mudar o que a cadeia de integridade protege | [05-regras-contabilisticas.md → Integridade](docs/05-regras-contabilisticas.md#integridade) |
| Acrescentar uma taxa ou conta fiscal configurável | `FiscalParams::DEFS` — ver [fiscalidade e pessoal](docs/18-fiscalidade-e-pessoal.md) |

## Regras que não se negociam

- **Dinheiro em centavos inteiros**; percentagens em pontos base.
- **Lançamentos validados e documentos emitidos não se alteram**: corrigem-se com estorno ou documento de correção (nota de crédito). Uma fatura comunicada à DNRE nunca se anula.
- **Migrações só aditivas**: um ficheiro `.ideia` antigo tem de abrir sem perder dados.
- **Permissões no servidor** (marcas `Route::ADMIN`, `Route::READ`, `Route::PAYROLL` em `src/Routes/`); esconder um botão é só ajuda visual.
- **Os dois modos** (local e servidor, [21-servidor](docs/21-servidor.md)): no modo servidor nenhuma mensagem mostra caminhos, versões ou erros internos do PHP (`Server::exposeDetails()`), e nenhuma ação nova pode ficar aberta sem sessão. Um ficheiro novo na raiz ou fora de `assets/` fica fechado pelo `.htaccess` (lista branca): se o browser precisar dele, acrescente-o à lista e ao `router.php`.
- **Texto da interface em português europeu (pt-PT)**: "A carregar…", "ficheiro", "utilizador", "guardar", "registo".
- Taxas legais (INPS, IRPS, IRPC…) **não se escrevem no código**: são parâmetros configuráveis, em branco por omissão.

## Antes de submeter

1. `php -l` nos ficheiros alterados e `php tests/run.php` (todos a passar). Lógica nova leva testes em `tests/unit/`.
2. `node tests/e2e/smoke.mjs` se mexeu na interface ou na API (ver [testes](docs/09-testes.md)). O pull request corre também os testes atrás de um Apache real (`.github/workflows/servidor.yml`), nos modos local e servidor.
3. Atualize a documentação do módulo, a [API](docs/06-api.md), o [modelo de dados](docs/04-modelo-de-dados.md) (se mudou o esquema) e o [roadmap](docs/10-roadmap.md).
4. Defeitos com causa relevante: escreva um `docs/BUG_REPORT_<data>_<tema>.md` (o que falhou, porquê, correção, verificação).
5. Mensagens de commit em inglês.

## Versão

`IDEIA_VERSION` em `src/bootstrap.php` (mostrada no rodapé do menu), no formato MAJOR.MINOR.PATCH:
MAJOR quando um ficheiro ou integração deixa de ser compatível, MINOR para funcionalidades novas, PATCH só para correções.
A versão do esquema (`Db::SCHEMA_VERSION`) é independente. O histórico das versões está no [roadmap](docs/10-roadmap.md).

## Licença

- Aplicação: **AGPL-3.0** ([LICENSE](LICENSE)). Quem disponibilizar o programa a outros pela rede (modo servidor) tem de lhes dar o código-fonte, com as alterações.
- Bibliotecas e-Fatura e SAF-T (`src/Saft/`, `src/Efatura.php`, `src/EfaturaReceived.php`): **Apache-2.0** ([LICENSE-APACHE-2.0](LICENSE-APACHE-2.0)), para poderem ser usadas noutros programas.
- Contribuições de fora da IDEIA: aceitar o [CLA](CLA.md) no pull request.
- Os termos de utilização do programa estão em `resources/termos/termos.md` ([docs/22](docs/22-atualizacoes-e-notificacoes.md)).
