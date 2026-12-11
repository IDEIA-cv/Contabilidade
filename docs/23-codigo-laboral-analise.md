# Código Laboral vs. código atual: alterações necessárias

Análise de 11/12/2026. Compara o **Código Laboral Cabo-verdiano (Decreto-Legislativo n.º 5/2007, texto original de 2007)** com o que está hoje no develop (v0.12.0, esquema v15). Ficheiros vistos: `src/Payroll.php`, `src/Api.php`, `src/Auth.php`, `src/BugCatcher.php`, `assets/js/views/payroll.js`, `database/schema.sql`.

> O PDF é o texto de 2007. Alterações: DL 5/2010 (não vista; pelo preâmbulo de 2016 não toca no Pessoal), **DL 1/2016** (lido a 11/12; ver o n.º 25) e **Lei n.º 32/X/2023** (lida a 11/12: muda só os arts. 271.º e 274.º e revoga o 186.º, n.º 2, j); ver o n.º 24). Os artigos citados abaixo estão na redação em vigor. Os feriados não estão no Código (o art. 208.º remete para "feriados fixados por lei").

A coluna "Plano" diz se a alteração já está no [plano da fase 2](24-pessoal-fase2-plano.md) (✓) ou se é **nova** (só aparece com esta análise).

## O que já cumpre

| Regra | Artigo | Onde está |
|---|---|---|
| Recibo com nome, n.º de segurança social, período, base, abonos, descontos e líquido | 213.º (recibo) | `Payroll::payslipBody` |
| Pagamento em moeda nacional | 201.º | Tudo em ECV |
| Descontos para o Estado e a Previdência (IRPS, INPS) | 203.º, n.º 2, a) | `Payroll::compute` |
| Faltas reduzem a retribuição e as bases de INPS/IRPS | 190.º | `absence_cents` em `compute` |
| Trabalhador ativo pelo período de admissão/saída | — | `Payroll::create` |
| Processamentos lançados não mudam quando as regras mudam | — | Taxas e tabela copiadas para o processamento |

## Alterações necessárias ao código atual

Prioridade: **Alta** = o resultado pode estar errado perante a lei ou expõe dados; **Média** = falta informação que a lei exige ou controla; **Baixa** = melhoria de conformidade.

### Pessoal: cálculo

| # | Hoje o código faz | A lei diz | Alteração | Prioridade | Plano |
|---|---|---|---|---|---|
| 1 | Paga o **vencimento base completo** a quem entra ou sai a meio do mês (`create` só verifica se o trabalhador está ativo no mês) | A retribuição é a contrapartida do trabalho (199.º); na saída há acertos próprios (62.º) | Proporcional aos dias do contrato no mês, pelo valor-hora (210.º) × horas do período, ou pelos dias de calendário (a confirmar qual). Mostrar "Admitido a DD/MM, X dias" na linha | **Alta** | **Nova** |
| 2 | "Faltas" é um valor livre, sem tipo nem horas | Só descontam as injustificadas, a assistência à família e as autorizadas sem retribuição (189.º, 190.º); as restantes justificadas não tiram nada | Tipos de falta do art. 186.º; só os tipos que descontam reduzem o salário | **Alta** | ✓ ponto 1 |
| 3 | O valor da falta é escrito à mão | Valor-hora = R × 12 ÷ (52 × N) (210.º) | Calcular horas × valor-hora; valor manual continua possível | Média | ✓ ponto 1 |
| 4 | "Horas extra" é um abono com valor livre | ≥ 35% em dia útil (207.º, redação do DL 1/2016; era 50%); ≥ 100% em descanso ou feriado (208.º); não cumuláveis, nocturno cumulável (209.º) | Horas × valor-hora × (1 + acréscimo), aviso abaixo do mínimo | Média | ✓ ponto 1 |
| 5 | Sem limite de horas extra | 2 h/dia, 160 h/ano, 300 h com acordo escrito (161.º) | Aviso por dia e acumulado do ano | Baixa | ✓ ponto 1 |
| 6 | "Outros descontos" é um único valor livre | Só são permitidos os descontos do art. 203.º, n.º 2 (Estado, judiciais, indemnizações com decisão judicial, multas disciplinares, refeições/serviços pedidos, adiantamentos com documento assinado); judiciais + indemnizações + multas ≤ 1/3 da base | Descontos por tipo (lista do 203.º), aviso de 1/3 só sobre b), c), d); adiantamento ligado a um documento | **Alta** | **Nova** (o plano só tinha o aviso de 1/3) |
| 7 | "Subsídio de Natal" e "Subsídio de férias" são abonos com valor livre | Não são obrigatórios; se a empresa pagar 13.º/gratificação de Natal, depende da assiduidade dos 12 meses (206.º, n.os 5 a 7) | Proposta da percentagem pela assiduidade no abono de Natal; texto de ajuda a dizer que não são obrigatórios | Média | ✓ ponto 2 |
| 8 | Sem tipos para isenção de horário, trabalho nocturno ou por turnos | Isenção ≥ 20%, mencionada no recibo (158.º); nocturno ≥ 25% da base (169.º); turnos: subsídio acordado, também pago em férias e baixa (169.º) | Criar estes tipos de abono na migração, com o mínimo legal como aviso | Média | **Nova** |
| 9 | Sem tratamento de baixas | Empregador paga a diferença para o subsídio do INPS nos primeiros 90 dias e o líquido nos 3 primeiros dias de cada baixa, até 15 dias/ano (211.º); maternidade: diferença para o subsídio (212.º) | Complemento de doença e maternidade calculado na linha | Média | ✓ ponto 1 |
| 10 | Aviso de salário mínimo compara a base com o mínimo, mesmo em tempo parcial | Tempo parcial: direitos *pro rata temporis* (178.º) | Comparar com o mínimo × horas da ficha ÷ horas normais; sem horas na ficha, manter o aviso atual | Média | **Nova** |
| 11 | Abonos em espécie não existem como tal | A parte em espécie não pode exceder a parte em dinheiro (201.º, n.º 3) | Marca "em espécie" no tipo de abono e aviso se exceder | Baixa | **Nova** |

### Pessoal: pagamento, recibo e ficha

| # | Hoje o código faz | A lei diz | Alteração | Prioridade | Plano |
|---|---|---|---|---|---|
| 12 | Pagar salários não tem prazo nem estado de atraso; as obrigações só têm INPS e IRPS | Salário pago até ao **último dia útil** do período a que respeita (200.º) | Prazo dos salários nas obrigações, no calendário e no Painel ("Salários de 11/2026 por pagar, prazo 30/11") | **Alta** | **Nova** |
| 13 | A função é opcional e não há aviso | O recibo tem de indicar a **categoria profissional** (213.º) | Aviso "Categoria em falta" na ficha e no processamento; no recibo mudar o rótulo para "Categoria" | Média | **Nova** |
| 14 | O recibo mostra "Faltas" só com o valor | O recibo discrimina a retribuição e os descontos (213.º) | Mostrar dias/horas e tipo de cada falta; horas extra com horas e acréscimo | Baixa | ✓ ponto 1 |
| 15 | Sem tipo de contrato | Férias, vencimento e proporcionais dependem de contrato sem termo, a termo ≥ 1 ano ou < 1 ano (52.º, 53.º); período experimental (143.º e seguintes) | Campos "tipo de contrato" e "fim do contrato a termo" na ficha | Média | **Nova** (necessária para o ponto 2) |
| 16 | A data de saída só retira o trabalhador dos processamentos seguintes | Na cessação: férias vencidas e não gozadas + proporcionais do ano (62.º) | Proposta automática no último processamento | Média | ✓ ponto 2 |

### Dados pessoais e permissões (todos os módulos)

| # | Hoje o código faz | A lei diz | Alteração | Prioridade | Plano |
|---|---|---|---|---|---|
| 17 | **Todos os perfis veem o Pessoal**: o colaborador e o "só leitura" abrem salários, NIF, IBAN, faltas e recibos de todos (`payroll.*` está em `READ` e só `payroll.item_save` é de administrador) | Dados do trabalhador só para a finalidade da relação de trabalho (45.º); o empregador não transfere informação sobre a vida profissional do trabalhador sem consentimento (47.º, n.º 2) | Permissão própria "Acesso ao Pessoal" por utilizador (por omissão só o administrador); sem ela, o menu e as ações `payroll.*` ficam fechados; o Painel não mostra totais de salários | **Alta** | **Nova** |
| 18 | Sem cópia dos dados de um trabalhador | O trabalhador tem direito a cópia gratuita do seu processo individual e dos dados que constem das bases de dados do empregador (47.º, n.º 1) e a pedir correção ou supressão (47.º, n.º 4) | "Exportar dados do trabalhador" (ficha, recibos, faltas, férias) em PDF/Excel; o pedido fica na auditoria | Média | **Nova** |
| 19 | O envio de erros já limpa NIF, IBAN e valores (`BugCatcher::scrub`) | 47.º, n.º 2 | Acrescentar um teste para garantir que mensagens de erro do Pessoal (que incluem o nome do trabalhador, por exemplo "As faltas de X são maiores…") saem sem o nome | Média | **Nova** |
| 20 | A ficha tem campo livre "Notas" | Proibido recolher dados sobre saúde, convicções, vida privada (45.º, n.º 2; 47.º, n.º 3) | Texto de ajuda no campo; atestados como anexo da ausência (com acesso restrito pelo n.º 17), não nas notas | Baixa | **Nova** |

### Lei n.º 32/X/2023 (3.ª alteração, em vigor desde 5/8/2023)

| # | Hoje o código faz | A lei diz | Alteração | Prioridade | Plano |
|---|---|---|---|---|---|
| 24 | Nada sobre licenças parentais (ausências só como valor) | Maternidade 90 dias; paternidade 10 dias úteis obrigatórios logo a seguir ao nascimento; amamentação 2 h/dia nos primeiros 6 meses; a falta de 2 dias do pai (186.º, n.º 2, j) foi revogada | Tipos de ausência "Licença de maternidade", "Licença de paternidade" e "Dispensa de amamentação" (não desconta); não criar o tipo antigo de 2 dias do pai | Média | ✓ ponto 1 (acrescentado agora) |

### DL n.º 1/2016 (2.ª alteração, em vigor desde outubro de 2016)

| # | Hoje o código faz | A lei diz | Alteração | Prioridade | Plano |
|---|---|---|---|---|---|
| 25 | Ficha sem forma de contrato; abonos de cessação inexistentes; descontos sem tipo | Horas extra ≥ 35% (207.º); casamento 6 faltas, falecimento 8 e 3 (186.º); tempo parcial e termo certo só valem por escrito (176.º-A, 361.º); multa ≤ 10 dias da base (374.º); indemnizações de cessação (238.º, 240.º, 369.º); média ≤ 48 h com horas extra (149.º-A) | Mínimo de 35% nas horas extra; limites novos nos tipos de falta; confirmação de contrato escrito no tempo parcial e prazo + motivo no termo certo; aviso da multa; abonos de cessação com cálculo sugerido; aviso da média de 48 h | Média | ✓ regras e pontos 1, 9 (acrescentado agora) |

### Outros módulos

| # | Módulo | Ponto | Alteração | Prioridade |
|---|---|---|---|---|
| 21 | Painel e calendário | Prazo dos salários (200.º) | Entra no calendário fiscal do ponto 4 do plano | Média (com o n.º 12) |
| 22 | Contabilidade (lançamento SAL) | Adiantamentos por conta da retribuição só com documento assinado (203.º, n.º 2, f) | Adiantamento ao trabalhador como movimento próprio (conta 2xx de pessoal), descontado no processamento seguinte e ligado ao documento | Baixa |
| 23 | Vendas, compras, e-Fatura, imobilizado, IVA, avenças | Não são afetados pelo Código Laboral | Nada | — |

## Ordem recomendada

1. **Já, num PR pequeno (v0.12.x)**: n.º 17 (acesso ao Pessoal), n.º 12 (prazo dos salários), n.º 13 (categoria no recibo), n.º 19 (teste do envio de erros). Não precisam de tabelas novas, exceto a permissão, e fecham os pontos mais expostos.
2. **Com a fase A do plano**: n.º 1 (proporcional na admissão e saída), n.º 6 (descontos por tipo), n.º 8 (tipos de abono legais), n.º 10 (mínimo em tempo parcial), n.º 15 (tipo de contrato).
3. **Fases B e C do plano**: o resto (n.os 2 a 5, 7, 9, 11, 14, 16, 18, 20, 22).

Os itens marcados "Nova" estão no plano da fase 2 (fase 0 e ponto 9).

## Pontos a confirmar

- **Revisões de 2010 e 2016 do Código**: se algum artigo citado mudou.
- **Admissão e saída a meio do mês (n.º 1)**: proporcional por dias de calendário (÷ 30) ou por horas (art. 210.º).
- **Lista de feriados**: está num diploma próprio.
- **Convenção coletiva do setor**: pode dar mais do que os mínimos do Código.
- **Lei de proteção de dados pessoais de Cabo Verde**: os n.os 17, 18 e 20 seguem o Código Laboral; a lei de dados pode pedir mais, por exemplo prazos de conservação.
