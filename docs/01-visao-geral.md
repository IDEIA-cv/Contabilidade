# 1. Visão geral

## Objetivo

Dar às micro, pequenas e médias empresas de Cabo Verde (e aos gabinetes de contabilidade) uma contabilidade completa em SNCRF que:

- funciona sem internet, no próprio computador, ou (desde a v0.12) num servidor próprio, com HTTPS e utilizadores obrigatórios ([21-servidor](21-servidor.md));
- guarda cada empresa num único ficheiro (`.ideia`) que se copia para outro PC ou Mac;
- traz a faturação do **Vendus** pela API e compara os totais dos dois programas mês a mês ([31](31-importacao-vendus.md));
- importa o histórico de outros programas (SAF-T do Primavera, PHC, Sage, Vendus; folhas Excel);
- exporta o SAF-T CV de contabilidade e, numa fase seguinte, liga-se ao e-Fatura.

## Módulos (versão 0.30)

| Área | O que existe |
|------|--------------|
| Empresas | Várias empresas por instalação (carteira com alertas), cada uma num ficheiro `.ideia`; criar, abrir cópia, cópias verificadas, automáticas e encriptadas; regime fiscal com data (contabilidade organizada ou REMPE); assistente de arranque para empresas novas (dados, regime, parâmetros, saldos de abertura, faturação) |
| Vendas | Orçamentos, pró-formas, faturas, faturas-recibo, talões, notas de crédito e débito, guias e recibos com numeração por tipo e série; artigos e famílias; dívidas de clientes por antiguidade; avenças (faturação periódica) e lembretes de cobrança; ficha e extrato de cada cliente |
| Compras | Faturas de fornecedores, despesas pagas, notas de crédito, pagamentos parciais ou de várias faturas, dívidas a fornecedores e mapa de pagamentos |
| Fatura eletrónica | IUD, XML validado pelo XSD oficial, envio ao Middleware da DNRE ao emitir, contingência, documentos recebidos, conferência do IVA, conservação dos XML e regime do DL 79/2020 |
| Contabilidade | Plano SNCRF, lançamentos (rascunho → validado, estorno, anexos, cadeia de integridade SHA-256), clientes e fornecedores, reconciliação bancária, imobilizado com depreciações, sócios, capital e aplicação de resultados |
| Pessoal | Trabalhadores, processamento de salários (INPS, IRPS pela tabela ou taxa, abonos, faltas, horas extra, férias, 13.º mês), recibos, pagamentos e obrigações do dia 15, mapa anual, simulador de custo, importação de trabalhadores |
| Relatórios | Balancete, extrato de conta, diário, balanço e demonstração dos resultados com o ano anterior; apuramento do IVA e do TEU; Excel, CSV e PDF |
| Estatísticas | Rácios, vendas e artigos, compras, prazos de pagamento, gastos, clientes e fornecedores, orçamento, previsão, indicadores próprios, **Pessoal** (custo, efetivo, absentismo, horas extra) e relatório de atividade |
| Dados e configuração | **Importação do Vendus com comparação dos totais**, importação SAF-T e Excel/CSV, exportação SAF-T CV, exercícios e fecho, fecho do mês, prestação de contas (pacote e ata), códigos de IVA, parâmetros fiscais com datas, histórico de atividade, calendário de prazos e feriados |
| Programa | Utilizadores e perfis, notificações, atualizações assinadas dentro do programa, envio de erros, ajuda "?" em cada ecrã, pesquisa global (Ctrl+K), tema claro/escuro, versão portátil (sem instalação) e modo servidor |

A história de cada versão está no [roadmap](10-roadmap.md).

## Avisos importantes

- O plano de contas base (`database/sncrf.php`) e o modelo de balanço/DR seguem o SNCRF mas **têm de ser validados por um contabilista certificado (OPACC)** antes de uso em produção.
- O namespace do SAF-T CV exportado (`urn:OECD:StandardAuditFile-Tax:CV_1.0`) tem de ser confirmado com o XSD oficial da DNRE e o ficheiro validado no SAFTPRO.
