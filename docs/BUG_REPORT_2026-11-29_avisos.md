# Avisos do relatório de testes funcionais (v0.9.0) — correção na v0.11.1

O relatório de 28/11/2026 deixou 12 avisos. Foram confirmados todos no código e resolvidos os 7 com mais impacto para quem usa a aplicação.

| Aviso | Causa | Correção | Verificação |
|---|---|---|---|
| A7 "1.500" lido como 1,50 | `Money::toCents` e `toCents` (browser) tratavam um ponto isolado como decimal | Um ponto seguido de exatamente 3 dígitos (com parte inteira diferente de zero) é separador de milhares. Os valores de ficheiros XML (SAF-T, e-Fatura recebida) passam a usar `Money::fromDecimal`, que mantém o ponto decimal | `MoneyTest` |
| N4/H4 clientes compensados | O balanço separava os saldos por conta (todos os clientes na 211); o painel de vendas somava documentos com saldo negativo | Balanço por conta e terceiro; `Sales::summary` só soma valores em dívida, como a lista de dívidas | `WarningsTest` |
| N5 caixa negativa escondida | A classe 1 entrava no balanço pelo saldo líquido | Classe 1 por conta, saldos credores no passivo corrente; alerta no painel e na carteira de empresas | `WarningsTest` |
| D3 crédito de IVA anterior | O mapa só lia os movimentos do período | `credito_anterior`, `a_entregar`, `a_reportar`; o lançamento de apuramento usa primeiro a 2437 | `WarningsTest` |
| N11 restauro | `PRAGMA integrity_check` lança exceção em ficheiros cortados antes de devolver o resultado; a cadeia não era verificada; o nome ficava igual | Exceção traduzida para mensagem clara; cadeia recalculada (sem confiar na verificação guardada) e aviso no ecrã; nome com "(cópia de …)" quando já existe empresa com o mesmo nome e NIF | `WarningsTest`, `CryptoTest` |
| N10 utilizadores | Só 6 caracteres; acessos sem registo; anular/estornar/excluir fora da lista do contabilista; "Guardar rascunho" visível em só leitura | Regras de palavra-passe; `acesso-registo.log` e ecrã Registo de acessos; `sales.cancel`, `entries.reverse`, `efatura.exclude` só do contabilista; botão escondido | `ApiAuthTest`, `RulesTest`, `WarningsTest` |
| N6 usabilidade | Mudar o tipo recarregava o ecrã; o diálogo não fechava ao mudar de página; datas ISO em mensagens; auditoria em UTC; data do recibo sempre a de hoje | O que foi escrito passa para o novo tipo; diálogos fecham ao mudar de página; datas dd/mm/aaaa; `audit_log.ts` na hora local; data do recibo como no pagamento a fornecedor | Teste no browser |

Não resolvidos (decisão de 29/11/2026): N8, N7, H11 (há alternativa e acontecem pouco); I9 (sem valor numa aplicação aberta e local; a proteção vem da assinatura da e-Fatura); A6 (sem algoritmo oficial do dígito de controlo; a e-Fatura valida o NIF); B2 (prática aceite, confirmar na homologação). A descrição dos motivos do art.º 65.º nas notas de crédito precisa do texto legal; para já o ecrã indica a origem dos números.
