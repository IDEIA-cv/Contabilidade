# Pessoal, fase 2: plano revisto dos pontos em falta

Revisão de 11/12/2026, feita sobre o develop v0.12.0 (esquema v15). Continua o [plano v0.10](20-pessoal-v0.10-plano.md), que está todo implementado.

## Ponto de situação

| Área | Estado no develop |
|---|---|
| IRPS pela fórmula, taxa fixa ou valor manual; tabela copiada para o processamento; "Atualizar taxas" | Feito (v0.10) |
| Tipos de abono com incidência de INPS/IRPS e retenção autónoma | Feito (v0.10) |
| Obrigações do dia 15, pagamento ligado (D 245 / D 242), FOS de apoio em Excel | Feito (v0.10). Só aparecem no ecrã Pessoal |
| Avisos: salário mínimo, NIF e n.º INPS | Feito (v0.10) |
| Recibo por email, todos os recibos numa página, transferências CSV/Excel, IBAN verificado | Feito (v0.10) |
| Faltas | Feito (v0.20, fase B1): registo por tipo (art. 186.º), dias de trabalho pelo calendário, valor-hora (art. 210.º), baixa com complemento, licenças parentais, acerto no mês seguinte |
| Horas extra | Feito (v0.20, fase B1): horas × valor-hora × acréscimo do tipo de dia, nocturno cumulável, avisos do art. 161.º |
| Férias | Feito (v0.22, fase B2): direito com as regras do ano de admissão, saldo com transitado, troca de faltas (art. 191.º), doença nas férias, avisos, mapa do ano, férias da saída e importação de saldos; 13.º mês proposto pela assiduidade |
| Mapa anual por trabalhador | Feito (v0.23, fase C): por trabalhador e mês, conferido com 242, 245 e 231, Excel e declaração por trabalhador |
| Obrigações no Painel / calendário fiscal | Feito (v0.15, fase A): alerta no Painel e ecrã Calendário |
| Assistente dos Parâmetros fiscais | Feito (v0.15, fase A) |
| Fecho do mês | Feito (v0.23, fase C): lista por mês com marcação automática e à mão, itens da empresa; sem bloqueio mensal |
| Feriados | Feito (v0.20, fase B1): tabela com histórico, lista sugerida a confirmar, calendário de trabalho da empresa, prazos guardados no lançamento |
| Conformidade com o Código Laboral | Fase 0 feita (v0.14.2: acesso ao Pessoal, prazo dos salários, categoria) e fase A feita (v0.15: proporcional, descontos por tipo, abonos legais, tempo parcial, tipo de contrato, simulador) e fase B1 feita (v0.20: feriados, calendário da empresa, faltas, baixas e horas extra) e fase B2 feita (v0.22: férias, 13.º mês e importação de Excel) e fase C feita (v0.23: mapa anual e fecho do mês). Ver [análise](23-codigo-laboral-analise.md) |

## Regras laborais usadas (Código Laboral, artigo a artigo)

Fonte primária: **Código Laboral Cabo-verdiano, Decreto-Legislativo n.º 5/2007, de 16 de outubro** (B.O. I Série n.º 37, suplemento), lido a 11/12/2026. O PDF tem duas colunas e os títulos de alguns artigos aparecem trocados na extração; os números abaixo foram conferidos pelo conteúdo.

> **Alterações ao Código:** DL n.º 5/2010 (1.ª), DL n.º 1/2016 (2.ª) e **Lei n.º 32/X/2023, de 4 de agosto (3.ª)**. A 3.ª foi lida (B.O. I Série n.º 82, 11/12): só altera os arts. 271.º e 274.º (licenças parentais e amamentação) e revoga a alínea j) do n.º 2 do art. 186.º. Não toca em nenhum outro artigo deste plano. A **2.ª (DL 1/2016, republicado no B.O. I Série n.º 7, de 4/2/2016)** também foi lida a 11/12: muda os arts. 149.º, 176.º, 186.º, 207.º (horas extra passam a ≥ 35%), 221.º–240.º (despedimentos e indemnizações), 361.º–376.º (contratos a termo, disciplina) e acrescenta adaptabilidade, horário concentrado, tempo parcial escrito, trabalho temporário e teletrabalho. A **1.ª (DL 5/2010)** não foi vista; segundo o preâmbulo do DL 1/2016, só tratou da aplicação no tempo, das associações sindicais, das convenções coletivas e das férias dos marítimos, que não entram neste plano. Por isso, todos os valores continuam a ser parâmetros que o utilizador confirma.

| Regra | Valor | Artigo | Uso na aplicação |
|---|---|---|---|
| Período normal de trabalho | Máx. 8 h/dia e 44 h/semana | 149.º, n.º 1 | Horas por semana da empresa (parâmetro) e da ficha, para tempo parcial |
| Valor-hora | **R × 12 ÷ (52 × N)**, R = retribuição mensal normal, N = horas semanais normais | 210.º | Fórmula fixa do valor-hora (deixa de ser "a confirmar") |
| Trabalho extraordinário | Acréscimo **≥ 35%** (era 50% no texto de 2007) | 207.º, na redação do DL 1/2016 | Acréscimo de dia útil (parâmetro, mínimo 35) |
| Duração média | Média semanal, com horas extra, ≤ 48 h no período de referência; repouso mínimo de 12 h seguidas | 149.º-A, 149.º, n.º 2 (DL 1/2016) | Aviso no registo de horas extra |
| Adaptabilidade e horário concentrado | Período normal em termos médios (por acordo ou convenção); até +4 h/dia em horário concentrado | 150.º-A, 150.º-B, 151.º-A (DL 1/2016) | No valor-hora, N = horas semanais **médias** acordadas (campo da ficha) |
| Contrato a tempo parcial | Escrito, com o período normal diário e semanal; sem isso presume-se tempo completo | 176.º, 176.º-A (DL 1/2016) | Ao indicar horas de tempo parcial na ficha, pedir a confirmação "há contrato escrito com o horário"; sem ela, aviso |
| Contrato a termo certo | Tem de indicar o prazo e o motivo; sem eles considera-se sem prazo | 361.º, n.º 3 (DL 1/2016) | Tipo de contrato pede o prazo e o motivo; aviso se faltarem |
| Multa disciplinar | Até 10 dias da retribuição base | 374.º, b) (DL 1/2016) | Aviso no desconto do tipo "multa" |
| Indemnizações e compensações por cessação | Justa causa objetiva: ≥ 20 dias de retribuição por ano de serviço; a termo: retribuições vincendas; obstar à reintegração: 40 dias por ano; termo incerto > 5 anos: 10 dias por ano após os 5 | 238.º, 240.º, 369.º (DL 1/2016) | Tipos de abono de cessação com cálculo sugerido (editável); incidência de INPS/IRPS **a confirmar** |
| Trabalho em descanso semanal ou feriado legal | Acréscimo **≥ 100%** (feriado equiparado a descanso) | 208.º | Acréscimo de descanso/feriado (mínimo 100) |
| Cumulação | Extra e descanso/feriado **não se somam**; o nocturno soma-se a ambos | 209.º | O cálculo usa o maior dos dois, mais o nocturno |
| Limites de horas extra | 2 h/dia; 160 h/ano (300 h com acordo escrito); 4 h/dia em turnos para substituir ausentes | 161.º | Avisos (não bloqueiam; a DGT pode autorizar mais) |
| Trabalho nocturno | 22 h às 6 h; subsídio **≥ 25%** do salário-base | 174.º, 169.º | Tipo de abono "Subsídio nocturno" com mínimo 25% |
| Isenção de horário | Acréscimo **≥ 20%** da retribuição normal, mencionado no recibo | 158.º (retribuição especial) | Tipo de abono "Isenção de horário" com mínimo 20% |
| Tempo parcial | Direitos *pro rata temporis* | 178.º | Valor-hora com as horas da ficha |
| Ausências inferiores ao dia | Somam-se; acima da tolerância contam como meio dia; acima de meio período contam como dia completo | 185.º, n.º 2 | Opção "arredondar ausências curtas" (por omissão desligada, porque depende de acordo) |
| Faltas justificadas | Lista fechada (casamento **6** dias com aviso de 15 dias, falecimento de cônjuge/1.º grau **8** dias, outros parentes **3** dias, na redação do DL 1/2016; doença até 3 com declaração e até 30 com atestado, exames, obrigação legal, assistência à família até 5, autorizadas…). A alínea j), 2 faltas do pai no nascimento, foi **revogada** pela Lei 32/X/2023 e substituída pela licença de paternidade | 186.º | Tipos de ausência criados na migração com estes nomes e limites (avisos se excedidos) |
| Efeitos das justificadas | Sem perda de retribuição, **exceto** assistência à família (alínea i) e autorizadas "sem retribuição" (alínea k) | 189.º | Só estes tipos descontam |
| Injustificadas | Perda da retribuição do período e desconto na antiguidade | 190.º | Descontam sempre |
| Faltas e férias | Não reduzem férias; a pedido do trabalhador, a perda de retribuição pode ser trocada por dias de férias (1 por 1, até 1/3 das férias) | 191.º | Botão "Trocar por dias de férias" na falta |
| Doença | O empregador paga a diferença entre o líquido e o subsídio do INPS nos primeiros 90 dias; paga o líquido por inteiro nos 3 primeiros dias de cada baixa, até 15 dias por ano; sem INPS, paga tudo 3 meses e 2/3 até ao 6.º mês | 211.º | **Entra no plano** (antes estava fora) |
| Maternidade | Licença de **90 dias**; o empregador paga a diferença entre o líquido e o subsídio do INPS | 271.º, n.º 1 (Lei 32/X/2023); 212.º (retribuição) | Tipo de ausência "Licença de maternidade" (90 dias), complemento como na doença |
| Paternidade | **10 dias úteis obrigatórios**, gozados logo a seguir ao nascimento; a antiga falta justificada de 2 dias do pai foi revogada | 271.º, n.º 2; revogação do 186.º, n.º 2, j) (Lei 32/X/2023) | Tipo de ausência "Licença de paternidade" (10 dias úteis), aviso se não for logo a seguir ao nascimento. **Confirmar** quem paga (o Código não diz; provavelmente subsídio do INPS) |
| Morte ou incapacidade da mãe | O pai tem os direitos dos n.os 3 e 4 do art. 271.º, também se a mãe não for trabalhadora, nos 120 dias após o parto | 271.º, n.º 5 | Tipo de ausência para o pai, com nota |
| Amamentação | 2 horas de dispensa por dia nos primeiros 6 meses, podem ser em 2 períodos | 274.º (Lei 32/X/2023) | Registo de dispensa que **não desconta**; aviso se passar dos 6 meses |
| Férias | **22 dias úteis** por ano de serviço; contrato < 1 ano: proporcionais | 52.º | Direito anual (parâmetro) |
| Vencimento das férias | 1 de janeiro; o 1.º período vence após 6 meses de serviço; admitido no 1.º semestre tem 7 dias úteis nesse ano; contrato < 1 ano vence a meio do prazo | 53.º | Regra do ano de admissão (deixa de ser "a confirmar") |
| Gozo | No prazo de 1 ano; 2 períodos por acordo; acumulação até 44 dias úteis | 56.º | Aviso de saldo acima de 44 e de férias por gozar há mais de 1 ano |
| Férias em dinheiro | Até metade, por acordo | 54.º | Abono "Férias pagas em dinheiro", com aviso acima de metade |
| Doença durante as férias | Interrompe se > 5 dias com atestado | 61.º | Ausência de doença dentro de férias devolve os dias |
| Cessação | Paga férias vencidas e não gozadas e as proporcionais do ano da cessação | 62.º | Proposta automática no último processamento |
| Retribuição durante férias | Não inferior à que receberia a trabalhar | 55.º | Férias não descontam nada |
| Descanso semanal | 24 h, em regra ao domingo; pode ser outro dia | 60.º | Calendário de trabalho da empresa |
| Descontos no salário | Só os previstos; judiciais, indemnizações e multas, **em conjunto, até 1/3 da remuneração de base** | 203.º | Aviso de 1/3 só sobre esses descontos (corrigido: antes era sobre todos) |
| 13.º mês / gratificação de Natal | Não obrigatória; **se a empresa a pagar**, depende da assiduidade nos 12 meses: até 3 faltas 100%, 4–6 75%, 7–10 50%, > 10 nada; injustificadas contam a dobrar; casamento, falecimento e sindicais não contam | 206.º, n.os 5 a 7 | Cálculo proposto do abono de Natal |
| Pagamento do salário | Períodos até 31 dias; pago até ao **último dia útil** do período | 200.º | Entrada no calendário fiscal |
| Recibo | Nome, n.º de segurança social, categoria, período, base, outras remunerações, descontos e líquido | 213.º (recibo) | O recibo atual tem tudo, mas a categoria (campo "função") é opcional: passa a ter aviso (fase 0) |
| Feriados | **Não estão no Código** (só "feriados fixados por lei") | 208.º, n.º 2 | Lista sugerida continua **a confirmar** noutro diploma |

O que deixou de ser incerto: período normal, fórmula do valor-hora, acréscimos de 35% e de 100%, limites de horas extra, 22 dias úteis, regra do ano de admissão, efeitos das faltas, limite de 1/3, regra do 13.º mês.

O que continua por confirmar: o texto do DL 5/2010 (só pelo preâmbulo de 2016), quem paga a licença de paternidade, lista de feriados, e se a convenção coletiva do setor da empresa dá mais do que a lei (o Código fixa mínimos).

Princípio mantido: **nenhum valor legal fica gravado sem o utilizador confirmar.** Os valores do Código só enchem o formulário, com o artigo ao lado; ficam gravados quando se carrega em Guardar. Os mínimos legais (35%, 100%, 25%, 20%) geram aviso se o utilizador puser menos.

## Ordem proposta

| Fase | Pontos | Porquê primeiro |
|---|---|---|
| 0 | Conformidade do código atual: acesso ao Pessoal, prazo dos salários, categoria no recibo, teste do envio de erros | Corrige o que já está em uso e está fora da lei ou expõe dados. Começa quando o PR das atualizações e backups (v0.13) entrar no develop |
| A | 5 (assistente) e 4 (obrigações no Painel) | Pequenos e visíveis. O assistente passa a ser também o sítio dos parâmetros novos das fases B e C |
| A | 8 (simulador de custo) | Usa o cálculo que já existe; não precisa de tabelas novas |
| A | 9 (conformidade do cálculo): proporcional na admissão e saída, descontos por tipo, tipos de abono legais, salário mínimo em tempo parcial, tipo de contrato | Corrige resultados do processamento atual; o tipo de contrato é preciso para as férias da fase B2 |
| B1 | Calendário da empresa, feriados e 1 (faltas e horas extra) | Base de tudo o resto: calendário e registo de ausências |
| B2 | 2 (férias) e 7 (importação de Excel) | Usam o registo de ausências; a importação traz os saldos de férias de partida |
| C | 3 (mapa anual) e 6 (fecho do mês) | Usam tudo o que as fases A e B criam |
| D (mais tarde) | Horário por trabalhador | É a parte mais pesada dos calendários. Até lá, todos usam o calendário da empresa |

Cada fase é um PR para o develop, com testes unitários e de browser, e entra na versão que estiver aberta (a v0.13 já tem licença, termos e atualizador; a decidir se a fase A entra nela ou numa v0.13.x).

## 0. Conformidade do código atual (PR pequeno, antes da fase A)

Itens n.os 12, 13, 17 e 19 da [análise](23-codigo-laboral-analise.md):

- **Acesso ao Pessoal** (arts. 45.º e 47.º): permissão própria por utilizador, guardada em `acesso.json` com o perfil. Por omissão só o administrador a tem. Sem ela, o menu Pessoal desaparece e as ações `payroll.*` e `fiscal.published` (na parte do Pessoal) respondem "Sem acesso ao Pessoal". O Painel e as estatísticas não mostram valores de salários a quem não tem acesso. Sem utilizadores (modo de 1 pessoa), nada muda.
- **Prazo dos salários** (art. 200.º): o processamento lançado e não pago tem prazo no último dia útil do mês a que respeita; entra nas obrigações ("Salários de 11/2026: por pagar, prazo 30/11") com o estado em atraso.
- **Categoria no recibo** (art. 213.º): aviso "Categoria em falta" na ficha e no processamento; no recibo e na ficha o rótulo passa de "Função" a "Categoria profissional".
- **Envio de erros** (art. 47.º, n.º 2): teste que garante que as mensagens do Pessoal com o nome do trabalhador saem sem o nome; se falhar, acrescentar o nome à limpeza do `BugCatcher::scrub` (ou tirar o nome dessas mensagens).

## 9. Conformidade do cálculo (fase A)

Itens n.os 1, 6, 8, 10 e 15 da análise:

- **Admissão e saída a meio do mês**: a linha do mês fica com o vencimento proporcional aos dias de contrato (por omissão dias de calendário ÷ dias do mês; a confirmar se deve ser pelas horas do art. 210.º) e mostra "Admitido a DD/MM · X dias". Os abonos fixos seguem a mesma proporção, exceto os marcados "não proporcional".
- **Descontos por tipo** (art. 203.º): "Outros descontos" passa a uma lista de descontos da linha, cada um com o tipo (judicial/penhora, indemnização por decisão judicial, multa disciplinar, refeição ou serviço pedido, adiantamento, outro autorizado pelo trabalhador). Aviso se judiciais + indemnizações + multas > 1/3 da base. O adiantamento pede a referência do documento assinado. A conta 238 mantém-se; o lançamento passa a ter uma linha por tipo.
- **Tipos de abono legais** criados na migração: "Isenção de horário" (mínimo 20%, art. 158.º), "Subsídio nocturno" (mínimo 25% da base, art. 169.º), "Subsídio de turno" (valor acordado). Aviso se o valor ficar abaixo do mínimo.
- **Salário mínimo em tempo parcial** (art. 178.º): com horas semanais na ficha, o aviso compara com o mínimo × horas ÷ horas normais.
- **Tipo de contrato** na ficha: sem termo, a termo (com data de fim) ou outro; aviso 30 dias antes do fim de um contrato a termo.

## Base comum: feriados e dias úteis (fase B, antes de 1 e 2)

- Tabela `holidays` (data, nome, âmbito nacional/municipal). Na criação de um ano, o botão "Preencher com os feriados nacionais" sugere a lista acima, com Páscoa e Cinzas calculadas. O utilizador confirma e grava.
- `Calendar::isWorkday(data)` e `Calendar::workdays(de, até)`: sábados, domingos e feriados gravados não contam.
- `Payroll::dueDate` passa a usar o calendário. Se não houver feriados gravados para o ano, mantém o 15 de agosto, para não mudar prazos sem confirmação.

### Histórico dos feriados

O calendário é usado por outras partes (prazos do dia 15, dias úteis de férias, calendário fiscal, fecho do mês). Por isso, alterar um feriado não pode mudar em silêncio o que já foi calculado.

- **Nada se apaga.** Cada feriado tem `criado_em`, `removido_em` e `motivo`. Retirar um feriado marca-o como removido; alterar a data cria um registo novo e marca o antigo. A lista "Histórico" mostra todas as versões, e cada mudança fica na auditoria com o utilizador.
- **Consulta por data de referência.** `Calendar::workdays(de, até, em = agora)` responde com os feriados que estavam em vigor na data `em`. Assim é sempre possível refazer um cálculo antigo tal como foi feito.
- **Quem usa o calendário guarda o resultado.** A ausência guarda os dias úteis contados e a lista das datas excluídas. A obrigação guarda a data-limite quando o processamento é lançado (`inps_due_date`, `irps_due_date`). O fecho do mês guarda a data da marcação. Um feriado alterado depois não muda férias já gozadas, prazos já lançados nem meses já fechados.
- **Recalcular só quando o utilizador pede.** Se um feriado novo ou removido afetar registos em aberto (férias marcadas para o futuro, obrigações por pagar), aparece um aviso com a lista e o botão "Recalcular estes registos". Registos fechados (lançados, pagos ou de meses fechados) não se recalculam.
- **Ligação às regras com data da v0.14.** A lista de feriados sugerida pelo botão "Preencher" passa a vir do pacote de regras com data (`vigente_de`/`vigente_ate`), com a fonte. Se o pacote trouxer uma mudança, por exemplo um feriado novo por lei, entra como proposta para o utilizador aceitar, nunca diretamente.
### Empresas que trabalham aos feriados

Os feriados têm dois usos diferentes, por isso há dois calendários:

- **Calendário oficial**: feriados nacionais e municipais. Serve para os **prazos legais** (dia 15 do INPS/IRPS, IVA), que não dependem do horário da empresa.
- **Calendário de trabalho da empresa**: os dias da semana em que a empresa trabalha (por exemplo, de segunda a sábado) e, para cada feriado, se a empresa trabalha ou fecha. Serve para as **férias e faltas em dias úteis**.
- **Horário por trabalhador** (fase D, depois das fases A a C): quem trabalha por turnos ou ao fim de semana pode ter um horário próprio que se sobrepõe ao da empresa. Sem horário próprio, usa o da empresa.
- **Trabalho num feriado** continua a ser feriado para efeitos de pagamento. As horas feitas nesse dia usam o acréscimo de feriado, se o utilizador o tiver definido. Escolher "a empresa trabalha neste feriado" muda os dias úteis, mas não o acréscimo.
- **Histórico**: os dias de trabalho da empresa e os horários por trabalhador também guardam as versões com data de início (`vigente_de`). Mudar o horário em março não altera as férias contadas em janeiro.
- `Calendar::workdays(de, até, trabalhador, em)` responde pelo calendário da empresa e, por baixo, pelo oficial. O parâmetro `trabalhador` existe desde a fase B, para que a fase D só acrescente o horário próprio, sem mudar quem chama.

- **Cópias e importação.** Os feriados vão no ficheiro `.ideia` da empresa, com o histórico. Ao abrir uma cópia antiga, os cálculos guardados continuam iguais.

## 1. Faltas, horas extra e baixas

- **Parâmetros** (Parâmetros fiscais → Pessoal): horas por semana (44), acréscimos (dia útil 35%, descanso e feriado 100%, nocturno 25%), tolerância de atraso e opção de arredondar ausências curtas (art. 185.º). Ficam copiados para o processamento, como as taxas. Cada valor mostra o artigo.
- **Valor-hora** = retribuição mensal normal × 12 ÷ (52 × horas semanais) (art. 210.º). A "retribuição mensal normal" inclui a base e os abonos regulares e periódicos (art. 199.º); cada tipo de abono ganha a marca "conta para o valor-hora", ligada por omissão nos fixos.
- **Registo de ausências** (tabela `employee_absences`: trabalhador, de, até, dias ou horas, tipo, notas, anexo do atestado). Tipos criados na migração pela lista do art. 186.º, com o limite de cada um (por exemplo, casamento até 5 dias): exceder o limite gera aviso. Descontam só as injustificadas, a assistência à família e as autorizadas sem retribuição (arts. 189.º e 190.º).
- **Valor da falta** = horas em falta × valor-hora. Um dia de falta = horas diárias do horário. Isto substitui o "vencimento ÷ 30" da versão anterior, que não tem base legal.
- **Trocar por férias** (art. 191.º): numa falta que desconta, o botão "Trocar por dias de férias" anula o desconto e tira os dias do saldo, até 1/3 das férias do ano.
- **Horas extra**: no mês indica-se a data e as horas; o tipo de dia (útil, descanso, feriado) vem do calendário. Valor = horas × valor-hora × (1 + acréscimo), com descanso e feriado não cumuláveis com o extra e o nocturno cumulável (art. 209.º). A linha guarda horas, valor-hora e acréscimo, para o recibo.
- **Licenças parentais** (art. 271.º, na redação da Lei 32/X/2023): maternidade 90 dias, paternidade 10 dias úteis logo a seguir ao nascimento, e dispensa de amamentação de 2 h/dia nos primeiros 6 meses (art. 274.º), que não desconta.
- **Baixas por doença e maternidade** (arts. 211.º e 212.º): a ausência de doença com atestado marca a linha do mês com "complemento a pagar". O utilizador indica o subsídio diário do INPS (quando o souber); a aplicação calcula o complemento = líquido que receberia − subsídio, nos primeiros 90 dias, e o líquido por inteiro nos 3 primeiros dias de cada baixa, com o máximo de 15 dias por ano. Sem INPS (trabalhador não inscrito): 100% nos 3 primeiros meses e 2/3 até ao 6.º.
- **Avisos**: horas extra acima de 2 h/dia ou 160 h/ano (art. 161.º); descontos judiciais, de indemnizações e multas acima de 1/3 da base (art. 203.º); faltas injustificadas a chegar a 10 seguidas ou 20 interpoladas em 12 meses (justa causa, secção do art. 231.º, alínea i); acréscimo abaixo do mínimo legal.
- **Tempo parcial**: a ficha ganha "horas por semana" (opcional); o valor-hora usa essas horas (art. 178.º, *pro rata temporis*).
- **Ausência registada depois de o mês estar lançado**: não altera o processamento lançado. Aparece um aviso, e a falta entra no processamento seguinte como "Acerto de faltas de MM/AAAA". O mesmo para horas extra esquecidas.
- **Compatibilidade**: `absence_cents` mantém-se; processamentos lançados não mudam; a migração só acrescenta colunas e tabelas.

## 2. Saldo de férias e 13.º mês

- **Direito** (art. 52.º e 53.º): 22 dias úteis, vencidos a 1 de janeiro. No ano de admissão: 7 dias úteis se admitido no 1.º semestre; o 1.º período completo vence após 6 meses de serviço. Contratos de menos de 1 ano: proporcionais, vencidos a meio do prazo.
- **Por trabalhador e ano**: direito, transitado, gozado (ausências do tipo férias, em dias úteis pelo calendário de trabalho), marcado, trocado por faltas (art. 191.º), pago em dinheiro (art. 54.º) e saldo.
- **Doença durante as férias** (art. 61.º): uma baixa de mais de 5 dias com atestado dentro de um período de férias devolve esses dias ao saldo.
- **Ecrã Pessoal → Férias**: saldo de cada um, mapa de férias do ano (o art. 58.º prevê que o empregador o elabore quando não há acordo), exportação para Excel e impressão para afixar.
- **Avisos**: marcar acima do saldo; saldo acima de 44 dias úteis (art. 56.º); férias vencidas há mais de 1 ano sem gozo; pagar em dinheiro mais de metade.
- **Saída** (art. 62.º): o último processamento recebe a proposta "Férias vencidas e não gozadas" e "Férias proporcionais do ano da cessação", com dias e valor (retribuição de férias igual à de serviço, art. 55.º).
- **13.º mês / gratificação de Natal** (art. 206.º, n.os 5 a 7), só para empresas que o pagam: o abono de Natal propõe a percentagem pela assiduidade dos 12 meses (até 3 faltas 100%, 4 a 6 75%, 7 a 10 50%, mais de 10 nada; injustificadas contam a dobrar; casamento, falecimento e faltas sindicais não contam). O valor fica editável.

## 3. Mapa anual por trabalhador

- `Payroll::annual(ano)`: só processamentos lançados. Por trabalhador e mês: ilíquido, abonos, faltas, base INPS, INPS do trabalhador e da entidade, base IRPS, IRPS, líquido; totais do ano.
- **Conferência**: os totais de IRPS e INPS batem com os movimentos das contas 242 e 245 do diário SAL; se não baterem (por exemplo, por lançamentos à mão), mostra a diferença.
- **Saídas**: Excel com uma folha por trabalhador e uma folha de resumo; declaração de rendimentos e retenções por trabalhador, para imprimir ou enviar por email (mesma janela dos recibos).
- O modelo oficial da declaração anual da entidade empregadora não está confirmado: este mapa é de apoio, como a FOS.

## 4. Obrigações no Painel e calendário fiscal

- `Calendar::upcoming(dias = 45)` junta, por data: salários por pagar até ao último dia útil do mês (art. 200.º, da fase 0), obrigações do dia 15 por pagar (INPS e IRPS), processamento do mês ainda não criado ou não lançado depois do dia 25, e as declarações de IVA cujo período terminou e ainda não foram apuradas (prazo de entrega a **confirmar**, por isso aparece sem data-limite até o utilizador a indicar).
- **Painel**: alerta amarelo para o que está vencido e azul para os próximos 10 dias, com link direto (por exemplo, "INPS e IRPS de 11/2026: 48 300 até 15/12. Pagar"). Só para perfis com acesso ao Pessoal.
- **Calendário** (Painel → "Ver calendário"): lista dos próximos 45 dias e do que ficou para trás.
- Quando entrar o centro de notificações (sino, já aprovado para a v0.13), estas entradas passam a ser notificações de estado, que fecham sozinhas quando a obrigação é paga. O `Calendar` é a fonte para as duas coisas, para não duplicar código.

## 5. Assistente dos Parâmetros fiscais

- **Painel**: 4.º passo nos "Primeiros passos": "Confirme os parâmetros fiscais (IVA, INPS, IRPS, salário mínimo)". Não abre nenhuma janela ao iniciar a aplicação.
- **Pessoal**: na primeira entrada sem taxas de INPS ou sem tabela de IRPS, abre um assistente curto:
  1. Taxas de INPS (trabalhador e entidade)
  2. Tabela de retenção de IRPS e mínimo
  3. Salário mínimo
  4. Horário, valor-hora, acréscimos e dias de férias (fase B)
  5. Feriados do ano (fase B)
  6. Resumo e Guardar

  Cada passo tem "Preencher com os valores publicados" e mostra a fonte. "Fazer mais tarde" fecha e não volta a abrir sozinho nessa empresa, mas os avisos continuam e o botão "Configurar" do Pessoal reabre o assistente.
- **Perfis**: só administrador e contabilista gravam; o perfil de leitura vê "Peça ao administrador para configurar os parâmetros".
- Usa as mesmas validações de `FiscalParams::save`, sem regras novas no servidor.

## 6. Fecho do mês

- **Exercícios e fecho → Fecho do mês**: lista de verificação por mês, com marcação automática quando os dados o mostram:
  - vendas do mês emitidas (sem rascunhos) e avenças geradas
  - compras do e-Fatura importadas (marcação manual)
  - reconciliação bancária feita até ao fim do mês
  - salários processados, lançados e pagos
  - INPS e IRPS do mês anterior pagos
  - IVA do período apurado
  - itens livres acrescentados pelo utilizador
- Tabela `month_close` (ano, mês, item, feito, por quem, quando, nota). As marcações manuais ficam na auditoria.
- **Fora deste plano**: bloquear lançamentos num mês fechado. Hoje só se bloqueia o ano inteiro, e um bloqueio mensal mexe no diário todo. Fica como proposta separada.

## 7. Importar trabalhadores e saldos de férias de Excel

- **Pessoal → Importar**: aceita .xlsx e .csv. O .xlsx é lido no servidor com `ZipArchive` e SimpleXML, que o pacote portátil já exige (o lançador recusa arrancar sem eles). Não entra nenhuma biblioteca nova.
- **Modelo para descarregar**: uma folha "Trabalhadores" (nome, NIF, n.º INPS, função, vencimento base, admissão, email, IBAN, modo de IRPS, taxa fixa) e uma folha "Férias" (NIF, ano, dias transitados, dias já gozados no ano). Cada coluna tem uma nota com o formato.
- **Correspondência de colunas**: se o ficheiro vier de outro programa (por exemplo, Primavera), o utilizador escolhe que coluna corresponde a cada campo, e a escolha fica guardada para a próxima vez.
- **Pré-visualização antes de gravar**: linhas novas, linhas que atualizam um trabalhador existente (pelo NIF ou, sem NIF, pelo nome), e erros por linha (NIF inválido, IBAN errado, valor ilegível), com os mesmos avisos da ficha. Grava tudo numa transação ou nada.
- Os saldos importados entram como "transitado" e "gozado antes da aplicação", com a origem "importação de DD/MM", para se distinguirem das ausências registadas.
- Fica na auditoria (ficheiro, n.º de linhas, utilizador). Só administrador e contabilista.

## 8. Simulador "quanto custa contratar"

- **Pessoal → Simulador** (também disponível no perfil de leitura, porque não grava nada).
- Dois sentidos: a partir do **ilíquido** (vencimento base mais abonos) ou do **líquido pretendido**. Neste caso procura o ilíquido por aproximações sucessivas, porque a fórmula do IRPS tem escalões.
- Mostra: ilíquido, INPS do trabalhador, IRPS, líquido, INPS da entidade, custo mensal e custo anual para a empresa (12 meses, mais 13.º e subsídio de férias se o utilizador os marcar, porque não são obrigatórios).
- Usa `Payroll::compute` com os parâmetros atuais. Se faltar a tabela de IRPS ou as taxas de INPS, abre o assistente do ponto 5.
- Pode imprimir ou exportar para Excel, com a nota "Simulação com os parâmetros de DD/MM/AAAA; não substitui o processamento".

## Critérios de aceitação por fase

Uma fase só se dá por terminada quando:

- **0**: um utilizador colaborador sem a permissão não abre o Pessoal nem pela API (403 em todas as ações `payroll.*`); com a permissão abre; um processamento não pago depois do último dia útil aparece em atraso; o teste do envio de erros passa.
- **A**: o processamento de um trabalhador admitido a 16 de um mês de 30 dias paga metade da base; 3 descontos de tipos diferentes dão 3 linhas no lançamento e o aviso de 1/3 só conta os judiciais, as indemnizações e as multas; uma empresa nova chega ao primeiro processamento sem sair do assistente; o alerta do Painel aparece no dia 1 e desaparece ao pagar; o simulador dá o mesmo líquido que o processamento para 5 casos (abaixo do limiar, nos três escalões, com abono autónomo).
- **B1**: uma falta de 2 dias, 3 horas extra num feriado (100%) e uma baixa de 5 dias com complemento dão os valores esperados, calculados à mão numa folha anexa ao teste; mudar um feriado não altera um mês lançado; uma falta registada depois do lançamento aparece como acerto no mês seguinte.
- **B2**: o saldo de férias bate com uma folha de controlo para 3 casos (admitido a meio do ano, com transitado, com saída e compensação); o modelo de importação com 50 trabalhadores entra em menos de 5 segundos.
- **C**: o mapa anual de um ano com 12 meses lançados bate com as contas 242 e 245; o fecho do mês marca sozinho tudo o que os dados mostram.
- **Todas**: testes unitários e de browser verdes, nenhum ecrã novo com erros de acessibilidade (axe) nem a transbordar a 390 px, e a nota mínima do módulo Pessoal mantém-se em 9,5 pelo método da revisão de qualidade.

## Esquema, migração e compatibilidade

- Número do esquema: o seguinte ao que a v0.13 (atualizações e backups) deixar. Só aditivo: `payroll_deductions` (descontos por tipo), `employees.contract_type`/`contract_end`, permissão de acesso ao Pessoal em `acesso.json` (fora da base de dados), `holidays` (com histórico: `criado_em`, `removido_em`, `motivo`, `substitui_id`), `inps_due_date`/`irps_due_date` nos processamentos, `work_calendar` (dias de trabalho da empresa e feriados em que trabalha, com `vigente_de`), `employee_schedules` (horário próprio, com `vigente_de`, só na fase D), `import_mappings` (correspondência de colunas guardada), `employee_absences`, `month_close`; colunas novas em `payroll_items` (unidade, acréscimo), `payroll_line_items` (horas, valor-hora, acréscimo) e `payroll_lines` (dias e horas de falta, faltas manuais, acerto de MM/AAAA), `employees` (horas por semana); parâmetros novos em `FiscalParams`.
- Cópia de segurança antes da migração (já pedida no plano do atualizador; se esse ainda não tiver entrado, entra aqui).
- Processamentos lançados não mudam. A API antiga (`absence` em valor) continua a funcionar.

## Testes

- **Unitários**: permissão de acesso ao Pessoal em todas as ações `payroll.*`, prazo dos salários (último dia útil, com fim de semana), aviso de categoria, envio de erros sem o nome; proporcional na admissão e na saída, descontos por tipo e 1/3, mínimos dos abonos legais, salário mínimo em tempo parcial, aviso de fim de contrato; licenças parentais (90 dias, 10 dias úteis, amamentação não desconta); calendário (Páscoa, Cinzas, fins de semana, feriados gravados vs. sem feriados, consulta numa data passada, feriado alterado não muda férias gozadas nem prazos lançados, aviso de recalcular só para registos em aberto, empresa que trabalha ao sábado e num feriado, horário por trabalhador, prazos legais iguais com qualquer horário, acréscimo de feriado mantido), `dueDate` com e sem feriados; valor-hora (art. 210.º), dia de falta pelas horas diárias e horas extra com cada acréscimo; ausências que descontam e que não descontam; faltas manuais; tempo parcial; acerto de falta registada depois do lançamento; aviso de 1/3; saldo de férias (admitido no 1.º e no 2.º semestre, contrato < 1 ano, transitado, acumulação > 44, troca por faltas, doença durante férias, saída com vencidas e proporcionais); 13.º mês por assiduidade (3, 6, 10 e 11 faltas, injustificadas a dobrar); complemento de doença (3 primeiros dias, limite de 15 por ano, 90 dias, sem INPS); acréscimos não cumuláveis e nocturno cumulável; limites de horas extra; mapa anual e conferência com 242/245; calendário fiscal; fecho do mês automático e manual; importação (xlsx e csv, colunas trocadas, NIF repetido, IBAN errado, transação que falha a meio não grava nada); simulador (ilíquido → líquido igual ao processamento; líquido → ilíquido com erro ≤ 1 centavo nos três escalões e no limiar); migração v15 → v16.
- **Browser**: assistente completo pelos valores publicados, "Fazer mais tarde" e reabrir; perfil de leitura; registar falta e férias, criar processamento e ver o desconto; horas extra no mês; alerta do Painel, pagar e ver o alerta desaparecer; mapa anual em Excel; fecho do mês; importar o modelo com 1 erro, corrigir e gravar; simulador nos dois sentidos; sem erros na consola.
- O teste de Pessoal da v0.10 continua a passar sem mudanças.

## O que depende de terceiros

- **Contabilista ou jurista**: o texto do DL 5/2010 (as alterações de 2016 e 2023 já foram vistas), incidência de INPS/IRPS das indemnizações por cessação, quem paga a licença de paternidade, se as licenças parentais contam como faltas para o 13.º mês (o art. 206.º, n.º 6, só exclui as alíneas a) a c) do art. 186.º), proporcional na admissão por dias ou por horas, lista de feriados (diploma próprio), convenção coletiva do setor, e se a "retribuição mensal normal" do valor-hora inclui todos os abonos regulares. Mais os pontos já pendentes da v0.10 (fórmula do IRPS, mínimo de 100, retenção autónoma, isenções de refeição e transporte).
- **INPS**: formato oficial da FOS, limite de incidência e DUC.
- **DNRE**: modelo da declaração anual da entidade empregadora e prazo de entrega da declaração de IVA.
- **Empresa**: formato do ficheiro de pagamentos em lote do banco da empresa.

Nenhum destes bloqueia o trabalho: tudo fica configurável e marcado "a confirmar" até haver resposta.

## Avaliação do plano

Reavaliado a 11/12/2026 (3.ª vez), depois de ler a Lei n.º 32/X/2023 e de verificar o plano contra a [análise do código atual](23-codigo-laboral-analise.md). Método igual ao da revisão de qualidade: as validações externas não baixam a nota e estão listadas à parte.

**Verificação feita e o que corrigiu:**

1. O plano não incluía os 12 itens "novos" da análise do código atual: acrescentados como **fase 0** (4 itens, PR pequeno) e **ponto 9** (5 itens, fase A); os restantes já estavam nos pontos 1 e 2 ou ficam como baixa prioridade na análise.
2. O ponto de situação não referia as falhas de conformidade: acrescentado.
3. O calendário fiscal (ponto 4) não tinha o prazo dos salários do art. 200.º: acrescentado.
4. O esquema estava fixado em v16, que a v0.13 provavelmente vai usar: passa a ser "o seguinte ao da v0.13".
5. A linha do recibo dizia "conferir": a conferência foi feita (falta só o aviso da categoria).
6. Lei 32/X/2023: licenças de maternidade (90 dias), paternidade (10 dias úteis), amamentação (2 h/dia, 6 meses) e a revogação da falta de 2 dias do pai entraram nas regras e no ponto 1.
7. Encontrada uma dúvida nova: se as licenças parentais contam como faltas para o 13.º mês. Ficou nos pontos a confirmar; até lá, a aplicação não as conta e mostra a nota.
8. Os critérios de aceitação não cobriam a fase 0 nem o ponto 9: acrescentados.

| Critério | Peso | Nota | Porquê |
|---|---|---|---|
| Regras legais com fonte e pontos incertos marcados | 15% | 9,5 | Código de 2007, 2.ª alteração (2016) e 3.ª (2023) lidos, artigo em cada regra na redação em vigor. Falta o texto do DL 5/2010 (só o preâmbulo de 2016 diz o que mudou) e o diploma dos feriados |
| Nenhum valor imposto (política do projeto) | 10% | 10 | Tudo passa pelo botão "Preencher" e por Guardar; mínimos legais só como aviso |
| Coerência entre pontos e com a análise do código | 10% | 9,5 | Um registo de ausências, um calendário, um assistente; a análise e o plano estão agora alinhados item a item |
| Histórico e estabilidade dos cálculos | 10% | 9,5 | Feriados e calendários com versões; resultados guardados; recalcular só a pedido; acertos no mês seguinte |
| Migração e compatibilidade | 10% | 9,5 | Só aditiva, cópia antes, número do esquema depois da v0.13, API e testes da v0.10 intactos |
| Facilidade para utilizadores pouco técnicos | 10% | 9,5 | Assistente, alertas com link, importação com pré-visualização, simulador |
| Casos difíceis cobertos | 10% | 9,5 | Admissão/saída a meio do mês, tempo parcial, licenças parentais, doença, 13.º mês, empresas que trabalham aos feriados |
| Âmbito e faseamento | 10% | 9,5 | Fase 0 pequena primeiro; fases pela ordem das dependências; horário por trabalhador adiado |
| Testes e critérios de aceitação | 10% | 9,5 | Critérios concretos para todas as fases, incluindo a 0 |
| Dados pessoais e permissões | 5% | 9,5 | Acesso ao Pessoal por utilizador, exportação de dados do trabalhador, envio de erros testado |
| **Total ponderado** | | **9,55** | |

Para passar de 9,55 é preciso a confirmação externa (DL 5/2010, feriados, licença de paternidade, incidência das indemnizações).

**Validações externas (não contam para a nota):** contabilista ou jurista (texto do DL 5/2010, incidência das indemnizações, feriados, convenção coletiva, abonos no valor-hora, licença de paternidade, licenças e 13.º mês, proporcional por dias ou horas), INPS (FOS, limite, DUC), DNRE (declaração anual, prazo do IVA), banco (pagamentos em lote).

### O que mudou desde a primeira versão deste plano

- Faltas e férias usam o mesmo registo de ausências.
- Os feriados são uma tabela editável com histórico, e há um calendário de trabalho da empresa separado do oficial.
- O assistente não abre no arranque da aplicação; respeita os perfis.
- O calendário fiscal alimenta o centro de notificações da v0.13.
- O mapa anual confere os totais com as contas 242 e 245.
- Novos: importação de Excel (ponto 7) e simulador de custo (ponto 8).
- O horário por trabalhador passou para a fase D; a fase B foi dividida em B1 e B2.
- Novos casos: tempo parcial, faltas registadas depois do lançamento.
- Depois da leitura do Código Laboral: regras com artigo, valor-hora do art. 210.º, acréscimos de 100% em descanso e feriado, limites de horas extra, tipos de falta do art. 186.º, troca de faltas por férias, regras de vencimento das férias, complemento de doença e maternidade (deixou de estar fora), 13.º mês por assiduidade, aviso de 1/3 corrigido.
- Critérios de aceitação por fase.
- DL 1/2016 lido: horas extra ≥ 35% (não 50%), novas faltas por casamento (6) e falecimento (8 e 3), tempo parcial e termo certo por escrito, multa ≤ 10 dias, indemnizações de cessação, duração média de 48 h.
- Lei 32/X/2023 (licenças parentais) e alinhamento com a análise do código atual: fase 0 e ponto 9.
