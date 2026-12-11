# 17. Utilizadores e perfis

Por omissão a aplicação abre sem palavra-passe (um computador, uma pessoa). Em **Dados → Empresa e cópias → Utilizadores e acessos** pode ativar os acessos: cria-se o primeiro utilizador, que é sempre contabilista (administrador). Código em `src/Auth.php` e `assets/js/views/users.js`.

## Perfis

| Perfil | Pode |
|--------|------|
| Contabilista (administrador) | Tudo, incluindo utilizadores, dados da empresa, plano de contas, exercícios (criar, bloquear, fechar), apuramento do IVA, importações, configuração da e-Fatura, depreciações e abates |
| Colaborador | Lançamentos, vendas, compras, bancos, imobilizado (fichas) e envio para a e-Fatura. Não anula documentos de venda, não estorna lançamentos e não exclui documentos da comunicação à e-Fatura (operações fiscais irreversíveis, só do contabilista desde a v0.11.1). Não gere utilizadores, a empresa, o plano de contas nem fecha exercícios |
| Só leitura | Consulta relatórios, listas e documentos, imprime e exporta. Não altera nada |

**Acesso ao Pessoal** (v0.13.1): permissão por utilizador, à parte do perfil. O administrador tem sempre; colaborador e só leitura só com a caixa "Acesso ao Pessoal" marcada na ficha do utilizador (por omissão desligada). Sem ela, o menu Pessoal desaparece, o ecrã explica porquê e todas as ações `payroll.*` respondem 403. As notificações do Pessoal (pagamentos em atraso) vão só para quem tem acesso. Motivo: o Código Laboral limita o uso dos dados dos trabalhadores (arts. 45.º e 47.º). Fica no registo de acessos (`acesso_pessoal`).

As permissões são verificadas no servidor (`Api::authorize`) antes de abrir a empresa. O ecrã esconde as ações que o perfil não pode fazer: botões marcados com `data-admin` para colaborador e só leitura, e todos os botões de alteração para só leitura, que vê também o aviso **Só leitura** no topo. Isto é só ajuda visual, porque quem decide é o servidor. Há sempre pelo menos um contabilista ativo.

## Entrada e sessão

- Utilizador e palavra-passe (o browser lembra o último utilizador). Com um só utilizador, o nome pode ficar vazio.
- Palavra-passe com pelo menos 8 caracteres, diferente do nome de utilizador, sem sequências (12345678, abcdefgh), caracteres repetidos nem palavras-passe comuns (v0.11.1). As palavras-passe antigas continuam a funcionar; a regra aplica-se ao criar ou mudar.
- Palavras-passe com hash (`password_hash`), sessão HttpOnly/SameSite, fecho após 4 h sem uso, bloqueio de 5 minutos após 5 tentativas falhadas.
- Cada utilizador pode mudar a sua palavra-passe. O contabilista cria, altera (perfil, nome, ativo, nova palavra-passe) e apaga utilizadores, e pode **desligar os acessos** (apaga todos os utilizadores e volta a abrir sem palavra-passe). No modo servidor não pode (v0.12).
- O registo de acessos guarda o IP do cliente; atrás de um proxy configurado em `IDEIA_TRUSTED_PROXY`, o IP real de `X-Forwarded-For` (v0.12).

## Avatar e a minha conta (v0.12.1)

No canto superior direito aparece o avatar de quem entrou: as iniciais do nome numa cor fixa por utilizador (`assets/js/usermenu.js`). Sem acessos ativos mostra um ícone neutro. O menu do avatar mostra nome, utilizador, perfil e hora de entrada, e tem:

- **A minha atividade**: o histórico de atividade só com as suas operações (ver abaixo).
- **A minha conta**: perfil, data de criação, último acesso; mudar o próprio nome (`auth.profile`) e a palavra-passe (`auth.password`). Também para só leitura.
- **Utilizadores e acessos** e **Registo de acessos** (só contabilista): abrem a gestão de utilizadores numa janela, sem sair do ecrã atual. Sem acessos ativos, o item chama-se **Ativar utilizadores e palavra-passe**.
- **Sair** (antes no rodapé do menu lateral).

O menu abre com clique ou teclado (setas, Escape devolve o foco ao avatar) e fecha ao clicar fora ou mudar de ecrã. À esquerda do avatar fica reservado `#topbar-bell` para o sino de notificações.

## Registo de autor

Cada operação do registo de auditoria (`audit_log.user`, esquema v11) guarda quem a fez. Sem acessos ativos fica vazio (aparece como "Sem utilizador (antes dos acessos)").

## Histórico de atividade (v0.12.2)

**Dados e configuração → Histórico de atividade** (`#/c/<empresa>/atividade`, `assets/js/views/activity.js`, `src/Activity.php`, ação `activity.list`) junta o registo de auditoria da empresa e, com **Incluir entradas e saídas**, o registo de acessos da instalação, do mais recente para o mais antigo.

- Filtros: utilizador, área (vendas, compras, lançamentos, pessoal…, entradas e utilizadores), período e pesquisa. Exporta para Excel com os filtros aplicados.
- Descrições legíveis ("Emitiu FT 2025/12 (1 380,00)") com ligação para o documento, lançamento, bem ou processamento. Operações sem descrição conhecida mostram o código e os pormenores.
- O contabilista vê todos e escolhe o utilizador. Colaborador e só leitura veem só a sua atividade: o servidor impõe o filtro (também em `audit.list`), e o IP das entradas só aparece ao contabilista.
- **A minha atividade** no menu do avatar abre o mesmo ecrã só com a atividade de quem entrou, na empresa aberta.
- O cartão **Registo de auditoria** em Empresa e cópias usa o mesmo componente em versão compacta (filtros, 25 por página) com ligação para o histórico completo.
- Os registos não se apagam pela aplicação.

## Registo de acessos

Entradas, saídas, tentativas falhadas, entradas recusadas, bloqueios, ativar/desligar acessos, criar/alterar/apagar utilizadores (também a mudança do próprio nome) e mudanças de palavra-passe ficam em `<pasta de dados>/acesso-registo.log` (uma linha JSON por evento: `ts` na hora de Cabo Verde, `event`, `user`, `ip`, `details`). O contabilista vê os últimos 300 em **Utilizadores e acessos → Registo de acessos** (`auth.log`). O ficheiro guarda só a metade mais recente quando passa de 1 MB. Fica fora das empresas porque os acessos são da instalação.

## Ficheiro

`<pasta de dados>/acesso.json` (fechado ao browser pelo `.htaccess`): `{users: [{username, name, role, hash, active, created_at, last_login, failures, locked_until}]}`. O formato antigo (`{hash}`, só palavra-passe) é lido como o utilizador `admin`, contabilista.

Os utilizadores são da instalação (todas as empresas da pasta de dados), não de cada empresa.

Desde a v0.12 as sessões são de cada instalação (nome do cookie ligado à pasta de dados, cookie limitado à pasta da aplicação,
ficheiros de sessão em `<pasta de dados>/sessoes`) e as alterações a `acesso.json` são feitas com bloqueio (`acesso.lock`), para que
duas entradas em simultâneo não se apaguem uma à outra.

## Modo servidor e rede local (v0.12)

- **Servidor** ([21-servidor](21-servidor.md)): os acessos são obrigatórios e não se podem desligar. Sem utilizadores, o site mostra
  "Criar o primeiro contabilista", que pede o código de instalação (`<pasta de dados>/codigo-instalacao.txt` ou `IDEIA_SETUP_CODE`).
- **Rede local** (`allow_remote`): no próprio computador continua a abrir sem palavra-passe enquanto não houver utilizadores, mas quem
  entra de outro computador tem sempre de ter utilizador. Os acessos só se ativam no computador da instalação.

## Aviso no Painel sobre o uso partilhado

Na primeira vez que abre o Painel, cada browser mostra um aviso (fecha-se com "Percebi, não mostrar mais", guardado no browser):

- não abrir os dados numa pasta partilhada (unidade de rede, Dropbox, OneDrive, Google Drive), porque dois computadores a abrir o mesmo ficheiro ao mesmo tempo podem estragá-lo;
- a versão para PC só aceita ligações do próprio computador (com `allow_remote` ligado, o aviso diz que a rede está aberta e pede utilizadores com palavra-passe);
- as gravações em simultâneo são feitas uma de cada vez (v0.11); desde a v0.12, se duas pessoas tiverem o mesmo rascunho aberto, a segunda gravação é recusada com o aviso de quem gravou e quando.
