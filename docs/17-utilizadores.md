# 17. Utilizadores e perfis

Por omissão a aplicação abre sem palavra-passe (um computador, uma pessoa). Em **Dados → Empresa e cópias → Utilizadores e acessos** pode ativar os acessos: cria-se o primeiro utilizador, que é sempre contabilista (administrador). Código em `src/Auth.php` e `assets/js/views/users.js`.

## Perfis

| Perfil | Pode |
|--------|------|
| Contabilista (administrador) | Tudo, incluindo utilizadores, dados da empresa, plano de contas, exercícios (criar, bloquear, fechar), apuramento do IVA, importações, configuração da e-Fatura, depreciações e abates |
| Colaborador | Lançamentos, vendas, compras, bancos, imobilizado (fichas) e envio para a e-Fatura. Não anula documentos de venda, não estorna lançamentos e não exclui documentos da comunicação à e-Fatura (operações fiscais irreversíveis, só do contabilista desde a v0.11.1). Não gere utilizadores, a empresa, o plano de contas nem fecha exercícios |
| Só leitura | Consulta relatórios, listas e documentos, imprime e exporta. Não altera nada |

As permissões são verificadas no servidor (`Api::authorize`) antes de abrir a empresa. O ecrã esconde as ações que o perfil não pode fazer: botões marcados com `data-admin` para colaborador e só leitura, e todos os botões de alteração para só leitura, que vê também o aviso **Só leitura** no topo. Isto é só ajuda visual, porque quem decide é o servidor. Há sempre pelo menos um contabilista ativo.

## Entrada e sessão

- Utilizador e palavra-passe (o browser lembra o último utilizador). Com um só utilizador, o nome pode ficar vazio.
- Palavra-passe com pelo menos 8 caracteres, diferente do nome de utilizador, sem sequências (12345678, abcdefgh), caracteres repetidos nem palavras-passe comuns (v0.11.1). As palavras-passe antigas continuam a funcionar; a regra aplica-se ao criar ou mudar.
- Palavras-passe com hash (`password_hash`), sessão HttpOnly/SameSite, fecho após 4 h sem uso, bloqueio de 5 minutos após 5 tentativas falhadas.
- Cada utilizador pode mudar a sua palavra-passe. O contabilista cria, altera (perfil, nome, ativo, nova palavra-passe) e apaga utilizadores, e pode **desligar os acessos** (apaga todos os utilizadores e volta a abrir sem palavra-passe).

## Registo de autor

Cada operação do registo de auditoria (`audit_log.user`, esquema v11) guarda quem a fez. A tabela de auditoria em **Empresa e cópias** mostra a coluna **Utilizador**. Sem acessos ativos fica vazio.

## Registo de acessos

Entradas, saídas, tentativas falhadas, entradas recusadas, bloqueios, ativar/desligar acessos, criar/alterar/apagar utilizadores e mudanças de palavra-passe ficam em `<pasta de dados>/acesso-registo.log` (uma linha JSON por evento: `ts` na hora de Cabo Verde, `event`, `user`, `ip`, `details`). O contabilista vê os últimos 300 em **Utilizadores e acessos → Registo de acessos** (`auth.log`). O ficheiro guarda só a metade mais recente quando passa de 1 MB. Fica fora das empresas porque os acessos são da instalação.

## Ficheiro

`<pasta de dados>/acesso.json` (fechado ao browser pelo `.htaccess`): `{users: [{username, name, role, hash, active, created_at, last_login, failures, locked_until}]}`. O formato antigo (`{hash}`, só palavra-passe) é lido como o utilizador `admin`, contabilista.

Os utilizadores são da instalação (todas as empresas da pasta de dados), não de cada empresa.

## Aviso no Painel sobre o uso partilhado

Na primeira vez que abre o Painel, cada browser mostra um aviso (fecha-se com "Percebi, não mostrar mais", guardado no browser):

- não abrir os dados numa pasta partilhada (unidade de rede, Dropbox, OneDrive, Google Drive), porque dois computadores a abrir o mesmo ficheiro ao mesmo tempo podem estragá-lo;
- a versão para PC só aceita ligações do próprio computador (com `allow_remote` ligado, o aviso diz que a rede está aberta e pede utilizadores com palavra-passe);
- as gravações em simultâneo são feitas uma de cada vez (v0.11), mas duas pessoas no mesmo rascunho ficam com a última gravação.
