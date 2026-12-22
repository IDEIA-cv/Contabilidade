<p align="center"><img src="assets/img/logotipo.svg" alt="IDEIA Contabilidade" width="420"></p>

# Contabilidade — IDEIA

Software de contabilidade **open-source** para empresas de **Cabo Verde** (SNCRF), que funciona **no seu computador** (PC ou Mac), sem cloud. Cada empresa é um único ficheiro `.ideia` que se copia para outro computador.

## Usa o Vendus? Traga a faturação e confira os totais

**Novo na v0.30.** O programa liga-se ao Vendus, copia clientes, artigos, faturas, notas de crédito e recibos, lança tudo na contabilidade e compara os dois programas **mês a mês**: documentos, IVA, total, recibos e o que falta receber.

- **Só lê do Vendus**: nada é criado, alterado ou anulado lá
- Mantém os **números e as datas originais**, e nada é comunicado outra vez à e-Fatura
- O que não bate certo aparece a vermelho, com o documento e o motivo
- A chave de acesso só fica guardada se quiser, encriptada e só no seu computador

<p align="center"><img src="assets/img/ajuda/importar-vendus.png" alt="Comparação mês a mês entre o Vendus e o IDEIA Contabilidade, com dados fictícios" width="760"></p>

Testado com três anos de uma conta real: 36 meses iguais ao Vendus. [Como funciona](docs/31-importacao-vendus.md). <sub>O IDEIA Contabilidade é independente e não tem ligação à empresa que faz o Vendus.</sub>

## Funcionalidades (v0.30)

- **Assistente de arranque** para empresas novas (dados, regime, parâmetros fiscais, saldos de abertura, faturação) e **pesquisa global** na barra do topo (Ctrl+K)
- **Vendas**: artigos (produtos e serviços), faturas, faturas-recibo, orçamentos, pró-formas, guias de entrega e de transporte, notas de crédito e de débito, recibos — numeração automática por tipo e série, impressão A4/PDF, lançamento contabilístico automático (a comunicação e-Fatura à DNRE será ligada quando houver credenciais)
- **Documentos relacionados**: nota de crédito e recibo a partir da lista, associar documentos (ex.: orçamento ↔ fatura), duplicar para outro tipo com associação
- **Exportar documentos em ZIP** (vendas e compras), escolhidos à mão ou pelos filtros; tema claro, escuro ou automático
- **Fatura eletrónica (e-Fatura)**: IUD e código QR, XML validado com o XSD oficial da DNRE, talão de venda, contingência e envio pelo Middleware; importação dos documentos recebidos para as compras; conferência do IVA; documentação oficial incluída
- **Compras**: faturas de fornecedores, despesas pagas, notas de crédito de fornecedores e pagamentos, com lançamento automático; dívidas a fornecedores por antiguidade e mapa de pagamentos
- **Artigos** com tipos de artigo definidos por si (IVA e conta sugeridos)
- **Extrato de conta corrente** de clientes e fornecedores (movimentos da contabilidade), em Excel ou PDF
- **Fiscalidade** (v0.9): códigos de IVA configuráveis (não dedutível, pro rata, autoliquidação), retenção na fonte, moeda estrangeira com diferenças de câmbio, faturas de adiantamento, devolução a clientes, estimativa de IRPC; parâmetros fiscais configuráveis
- **Pessoal**: trabalhadores, processamento de salários (INPS, IRPS pela tabela, abonos, faltas, horas extra, férias e 13.º mês), lançamento, pagamentos e obrigações, recibos, mapa anual, simulador de custo e importação de trabalhadores
- **Dívidas de clientes** com antiguidade, ficha do cliente com faturas por pagar e extrato de conta corrente imprimível

- Plano de contas SNCRF, clientes e fornecedores (NIF), vários exercícios e várias empresas
- Lançamentos com rascunho, validação, numeração sequencial, estorno, documentos anexos e **cadeia de integridade SHA-256**
- Balancete, extrato de conta, diário, balanço e demonstração dos resultados (com ano anterior), em Excel, CSV ou PDF
- **Reconciliação bancária**: importação de extratos, conciliação automática e manual, mapa de reconciliação
- Apuramento do IVA com mapas por código e por cliente/fornecedor
- **Imobilizado**: fichas dos bens, depreciações e amortizações lançadas por exercício, abate e venda, mapa de depreciações
- Fecho do exercício e abertura do seguinte
- **Importação do Vendus** pela API, com comparação dos totais mês a mês (v0.30)
- **Importação** do histórico por SAF-T (Primavera, PHC, Sage…) e por folhas Excel/CSV; **exportação** SAF-T CV 1.01_01 (contabilidade ou completo), validada com o XSD oficial
- **Estatísticas**: painel (com imobilizado), rácios, vendas por artigo e por tipo de artigo com margem, compras por fornecedor e conta, prazos reais de recebimento e pagamento, gastos, antiguidade de saldos, orçamento, previsão, indicadores próprios, **pessoal** (custo, efetivo, absentismo, horas extra), relatório de gestão
- Cópias de segurança verificadas (automáticas todos os dias) e restauro
- **Utilizadores com perfis** (contabilista, colaborador, só leitura), autor no registo de auditoria, e diagnóstico automático da instalação
- **Avenças** (faturas recorrentes) e **lembretes de cobrança** aos clientes em atraso (v0.11)
- **Sociedades e REMPE**: sócios, capital e aplicação de resultados, prestação de contas com pacote e ata, regime REMPE com o TEU; calendário de prazos com feriados; fecho do mês
- **Ajuda "?" em cada ecrã**, notificações e atualizações assinadas dentro do programa
- **Duas formas de instalar** (v0.12): pasta local no PC/Mac, sem instalação, ou **servidor online** (Apache/cPanel, nuvem) com HTTPS e utilizadores obrigatórios, cópias por cron e aviso quando duas pessoas editam o mesmo documento

## Começar

**Utilizadores:** descarregue a versão portátil (zip com o PHP incluído) nos lançamentos do GitHub, descompacte em qualquer pasta e faça duplo clique em `Abrir IDEIA`. Não precisa de instalar nada. Ver [docs/02-instalacao.md](docs/02-instalacao.md).

**Servidor online** (Apache/cPanel, nuvem): pacote `-servidor.zip` e modo servidor com HTTPS e utilizadores obrigatórios. Ver [docs/21-servidor.md](docs/21-servidor.md).

**Programadores:** PHP 8.0+ com `pdo_sqlite` (incluído no XAMPP).

```bash
# na pasta htdocs do XAMPP, ou em qualquer pasta:
git clone https://github.com/IDEIA-cv/Contabilidade.git contabilidade
cd contabilidade
php tools/seed-demo.php      # opcional: empresa de demonstração
php -S 127.0.0.1:8765 tools/portable/router.php   # ou use o Apache do XAMPP: http://localhost/contabilidade/
```

No Mac com XAMPP, dê permissão de escrita ao Apache: `sudo chown -R daemon data`.

## Documentação

Toda a documentação técnica está em [`docs/`](docs/README.md): instalação, arquitetura, modelo de dados, regras contabilísticas, API, importação/exportação, estatísticas, testes, roadmap e decisões de arquitetura. O guia técnico e o guia do utilizador em PDF geram-se com `tools/guias/` (ver [testes](docs/09-testes.md#guias-em-pdf)).

## Testes

```bash
php tests/run.php            # testes unitários
node tests/e2e/smoke.mjs     # teste no browser (Playwright), com o servidor a correr
```

Em cada push corre a CI de qualidade (`.github/workflows/qualidade.yml`: PHPStan, ESLint, PHP 8.0 e 8.4, cobertura, acessibilidade, XSS e fuzz da API). Em cada pull request, o GitHub Actions (`.github/workflows/servidor.yml`) corre os testes unitários e os testes no browser atrás de um Apache real, nos modos local e servidor ([docs/09-testes.md](docs/09-testes.md)).

## Estado

Versão 0.30, em validação. O plano de contas e os mapas devem ser revistos por um contabilista certificado, a exportação SAF-T (já conforme o XSD 1.01_01) validada no SAFTPRO e a e-Fatura homologada com a DNRE antes de uso em produção ([roadmap](docs/10-roadmap.md)).

## Ramos

- `main`: versões estáveis
- `develop`: integração
- `feature/*`: desenvolvimento de cada funcionalidade

## Licença

AGPL-3.0 ([LICENSE](LICENSE)); bibliotecas e-Fatura e SAF-T em Apache-2.0 ([LICENSE-APACHE-2.0](LICENSE-APACHE-2.0)). Contribuições externas: [CLA](CLA.md).
