# 22 — Atualizações, notificações, cópias fora do computador e termos (v0.13)

Cada cliente tem a sua cópia do programa. Quando as regras fiscais mudam, uma versão antiga continua a calcular com as
regras antigas; e as cópias de segurança passam a ser da responsabilidade do cliente. A v0.13 resolve as duas coisas:

- **Notificações** (sino no topo, à esquerda do avatar): avisos da empresa aberta e do programa.
- **Atualizações dentro da aplicação**, com manifesto assinado, cópia verificada de tudo antes, bloqueio de escritas,
  autoteste depois e botão para voltar à versão anterior.
- **Cópias fora deste computador**: segundo destino da cópia automática (pen, disco externo, pasta da nuvem) e aviso da
  última cópia que saiu do computador.
- **Termos de utilização** aceites pelo administrador (cópias e atualizações são responsabilidade do cliente) e
  **licença AGPL-3.0** (bibliotecas e-Fatura/SAF-T em Apache-2.0).

## Notificações

| | Sistema | Empresa |
|---|---|---|
| Onde ficam | `<dados>/notificacoes.sqlite` (por instalação) | tabelas `notifications` e `notification_states` no `.ideia` (esquema v16) |
| Exemplos | versão nova, aviso fiscal, regras por rever, sem cópia fora do computador, atualização concluída/falhou | faturas vencidas, lembretes por enviar, avenças por faturar, e-Fatura pendente/rejeitada, INPS/IRPS até dia 15, cadeia de integridade, rascunhos antigos, eventos de outros utilizadores (fatura emitida, compra registada, salários lançados, recebidos da e-Fatura) |
| Apagar | arquiva (fica no histórico) | apaga para esse utilizador |
| Limpeza | nunca (histórico) | lidas há mais de 90 dias e eventos com mais de 1 ano |

- **Evento** (aconteceu uma vez) ou **estado** (`key` única enquanto aberta: fecha-se sozinho quando a condição deixa de existir, ex.: já não há faturas vencidas). Os estados da empresa são recalculados no máximo de hora a hora (`Notifications::refreshCompany`).
- Estado de leitura **por utilizador** (`notification_states`). Quem faz a ação não é notificado dela. Uma notificação pode ser só para alguns perfis (`roles`).
- O aviso de atualização fiscal fica **fixo** (`pinned`) até se atualizar: não se pode apagar.
- Interface: `assets/js/notifications.js` (sino, painel lateral, faixa de aviso, ecrã de espera, termos) e as vistas `#/notificacoes` (filtros, histórico, ações em bloco) e `#/atualizacoes`. O sino consulta `notifications.count` a cada minuto.

## Atualizações

### Manifesto

Publicado pelo CI como anexo da release (o zip só tem SHA-256 depois de construído):

| Canal | Endereço |
|---|---|
| estável (lançamentos `v*`) | `https://github.com/IDEIA-cv/contabilidade/releases/latest/download/manifesto.json` |
| develop (testes) | `https://github.com/IDEIA-cv/contabilidade/releases/download/portatil-develop/manifesto.json` |

O conteúdo vem de [`atualizacoes/versao.json`](../atualizacoes/LEIA-ME.md) (nível, vigência, temas afetados, novidades), que se atualiza no mesmo commit que muda `IDEIA_VERSION`. Formato: `{formato, chave, dados, assinatura}`, com `dados` em JSON e assinatura ECDSA P-256/SHA-256 (`openssl_verify`). A app aceita as chaves públicas em `resources/atualizacoes/chaves/*.pem` (duas: a principal e a de reserva).

**Chaves.** Gerar uma vez, num computador da IDEIA: `php tools/atualizacoes/gerar-chave.php ideia-2026 <pasta segura>` (e de novo para `ideia-2026-reserva`). Fazer commit das públicas; a privada principal vai para o segredo `IDEIA_UPDATE_SIGNING_KEY` do ambiente **assinatura** do GitHub (Settings → Environments, com aprovação manual obrigatória) e fica guardada offline. O job `manifesto` do `portatil.yml` só corre depois dessa aprovação.

Verificação: no máximo uma vez por dia (`updates.check`, cache em `<dados>/atualizacao.json`), sem enviar dados das empresas. `IDEIA_UPDATE_CHECK=0` desliga; o administrador também a pode desligar na vista Atualizações. Variáveis para testes: `IDEIA_UPDATE_URL`, `IDEIA_UPDATE_CHANNEL`, `IDEIA_TEST_UPDATE_KEY` (ficheiro com uma chave pública de teste), `IDEIA_TODAY`, `IDEIA_UPDATE_STRATEGY`, `IDEIA_UPDATE_ROOT` (só na linha de comandos: pasta do programa a atualizar nos testes).

### Níveis

| Nível | Interface | Bloqueia? |
|---|---|---|
| normal | sino; lançamento por etapas (`disponivel_para_todos_em`, 3 dias no canal estável) | não |
| segurança | sino + faixa azul (esconde-se 7 dias) | não |
| fiscal | sino fixo + faixa amarela com os dias que faltam para a vigência | não |
| fiscal vencido (vigência ≤ hoje) | faixa vermelha; as ações fiscais (`Updates::FISCAL_ACTIONS`: emitir, registar compras, salários, IVA, SAF-T, e-Fatura) respondem 409 `outdated` e só continuam com confirmação, registada na auditoria (`versao.desatualizada_confirmada`) | pede confirmação |

Sem internet: `Updates::RULES_REVIEWED_UNTIL` diz até quando as regras desta versão foram revistas; passada essa data, aparece o aviso "regras por rever".

### Como se aplica

1. **Verificações** (`Updates::preflight`, mostradas logo na vista): forma de atualizar possível, permissões, espaço livre, empresas que abrem e **nenhum documento por comunicar à e-Fatura**.
2. **Bloqueio**: `<dados>/.atualizacao.lock`. Enquanto existe, a API recusa todas as escritas (503 `updating`), a cópia automática e as notificações param, e o browser de todos os utilizadores mostra o ecrã de espera.
3. **Cópia** de tudo para `backups/antes-de-<versão>_<data>/`: cada empresa com transação exclusiva (espera até 30 s pelas gravações em curso) + `VACUUM INTO` + `integrity_check`, repetida se o ficheiro mudar; `acesso.json`, `termos.json`, `notificacoes.sqlite`, `config.php`; lista `lista.sha256` relida e conferida.
4. **Descarga** do zip (só `app/`), conferido com o SHA-256 do manifesto; extração recusa `..`, `data/`, `.ideia` e `config.php`.
5. **Aplicar**, conforme a instalação (`Updates::strategy`):
   - `pasta` (pacote portátil, pelo lançador): o pedido cria `atualizacao/reiniciar`; o lançador para o `php -S`, muda `app/` para `app.anterior-<versão>`, põe a nova no lugar e volta a arrancar na mesma porta (no Windows uma pasta em uso não muda de nome, por isso é o lançador que o faz; e como o PHP mantém aberto o script que corre, o `Abrir IDEIA.bat` corre uma cópia do lançador em `dados\.lancador.php` com `--app=<pasta app>`; a troca tenta de novo durante 5 s se o antivírus segurar um ficheiro). "Atualizar quando fechar o programa" deixa `pendente.json` para o próximo arranque.
   - `no-local` (XAMPP, Apache): copia por cima, guardando a versão atual em `atualizacao/anterior-<versão>/`.
   - `git` e `dados-dentro` (dados dentro da pasta do programa): recusa, com o motivo.
6. **Terminar** no primeiro pedido à versão nova (`finishIfNeeded`): migrações (com cópia de cada empresa antes de mudar o esquema, `Db::migrate`), **autoteste** (diagnóstico, `integrity_check`, cadeias dos lançamentos e das vendas). Se falhar, o bloqueio fica e o administrador escolhe voltar atrás ou continuar.
7. **Voltar à versão anterior** (vista Atualizações): repõe a pasta antiga e os dados da cópia `antes-de`; o estado atual fica em `backups/depois-de-<versão>_<data>/`.

Uma atualização interrompida (computador desligou a meio) é detetada pela idade do bloqueio: o administrador escolhe voltar atrás ou cancelar.

## Cópias fora deste computador

`Empresa e cópias → Cópias fora deste computador`: pasta (`<dados>/copia-externa.json`) fora da pasta de dados. A cópia automática diária de cada empresa é copiada para lá (SHA-256 conferido, ficam 14). A última cópia que saiu do computador (pasta externa, descarga, descarga cifrada) aparece na página Empresas e gera a notificação de sistema após 30 dias (ou se nunca houve).

## Termos e licença

- `resources/termos/termos.md`, versão em `Terms::VERSION` (aumentar quando o texto mudar: volta a ser pedido). Aceitação em `<dados>/termos.json` e no registo de acessos. Só o administrador aceita; os restantes veem o aviso.
- Testes automáticos: `php tools/seed-demo.php <dados> --aceitar-termos`.
- Licença: [AGPL-3.0](../LICENSE) para a aplicação; [Apache-2.0](../LICENSE-APACHE-2.0) para `src/Saft/`, `src/Efatura.php` e `src/EfaturaReceived.php`; contribuições externas com o [CLA](../CLA.md).

## Testes

- Unitários: `tests/unit/UpdatesTest.php`, `tests/unit/NotificationsTest.php`, `tests/unit/FiscalRulesTest.php` (regras com data, v0.14) e `tests/unit/UpdatesFluxoTest.php` (v0.26): o atualizador inteiro numa instalação descartável apontada por `IDEIA_UPDATE_ROOT` (aceite só na linha de comandos) e numa pasta de dados própria — cópia por cima, primeiro arranque e autoteste, voltar atrás, interrompida, pacote portátil com o lançador (ao fechar, troca de `app/`, reverter) e recusas.
- Migração a partir de versões antigas: `tests/migracao.sh 10` cria a empresa de demonstração com o código de cada uma das últimas 10 versões do histórico e abre-a com a versão atual (`tests/migracao.php`): linhas por tabela iguais, esquema atual, cópia `antes-esquema`, `integrity_check` e cadeias. Corre em cada PR.
- No browser: `node tests/e2e/update.mjs` monta um pacote portátil da versão atual e uma versão +1 assinada com uma chave de teste, e confirma no browser: aviso no sino, bloqueio pela e-Fatura pendente, atualizar, ecrã de espera, recarregar na versão nova, dados iguais (impressão digital das tabelas), cópia `antes-de` conferida, pasta anterior guardada, escritas recusadas com bloqueio, voltar atrás. Corre no Linux (`servidor.yml`, em cada PR) e no Windows (`portatil.yml`).
