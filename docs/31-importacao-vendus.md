# 31. Importação do Vendus

Traz a faturação do Vendus para uma empresa e compara os resultados dos dois programas (v0.30). Ecrã: **Importar e exportar → Vendus**. Código: `src/Import/Vendus.php` e `src/Import/VendusClient.php`. API: <https://www.vendus.cv/ws/v1.1/>.

## Garantias

- **Só leitura no Vendus**: `VendusClient` só sabe fazer pedidos GET.
- **A chave não fica guardada**: vem em cada pedido do ecrã e não entra na empresa, no registo de atividade, nos erros nem no browser.
- **Nada vai à e-Fatura**: os documentos entram com `efatura_status = 'excluido'`, não voltam à fila e `Efatura::buildXml` recusa-os.
- **Não mexe na numeração**: guardam o número de origem em `doc_no`; `series` e `number` ficam vazios e não entram na cadeia de hash das séries. O lançamento contabilístico entra na cadeia dos lançamentos.
- **Pode repetir-se**: o que já entrou não entra outra vez; o que falhou é tentado de novo; um documento anulado no Vendus é estornado aqui.

Os documentos importados ficam lançados e não se apagam: use primeiro uma empresa de teste.

## O que entra

| Vendus | Aqui |
|---|---|
| FT, FR, ND, NC | o mesmo tipo |
| FS (talão de venda) | TV |
| RG (recibo) | RC |
| OT, PF, EC, DC, guias | ignorados (não mexem nas contas); a comparação diz quantos são |

- **Clientes**: liga ao que tem o mesmo NIF; sem NIF, ao que tem o mesmo nome e também não tem NIF; senão cria. Consumidor final fica sem ficha.
- **IVA**: pela taxa. Sem um código com essa taxa, o documento não entra e a mensagem diz o que criar. Taxa 0: `ISE` (ou `TEU` no REMPE).
- **Totais**: valem os do documento. Arredondamentos e desconto global são repartidos pelas linhas; se a diferença for maior do que 1 ECV por linha, o documento é recusado.
- **Notas de crédito**: ligadas à fatura indicada nas linhas (`reference_document`) ou em `related_docs`.
- **Recibos**: cada linha do recibo traz a fatura (`reference_document`) e o valor pago; sem linhas usam-se os `related_docs`. Se a soma não der o valor do recibo, paga-se da mais antiga para a mais recente, com aviso.
- **IUD**: lido das observações, se for válido.

## Comparação

Por mês: número de documentos, base, IVA, total e recibos do Vendus (valores da lista) contra os documentos daqui, e contra as contas da classe 7 e a 2433. Por fatura: valor por receber. Vendas de outra origem na mesma empresa aparecem na coluna Contabilidade.

Um recibo posterior à data de fim já conta no Vendus e aqui não: para comparar o que está por receber, use o dia de hoje como data de fim.

## Limites e por confirmar

- Testado com respostas fingidas (`tests/unit/VendusTest.php`, `tests/e2e/vendus.mjs`) e com uma conta real de Cabo Verde (FT, NC e RG; FR, FS e ND só com a documentação).
- Importar por ordem de datas: um recibo importado antes da fatura fica na conta do cliente e não se liga a ela depois.
- A API não devolve o IUD da e-Fatura nos documentos vistos: fica vazio.
- A conta de rendimentos vem do tipo do artigo no Vendus (produto 711, serviço 721).
- Cada documento é um pedido à API; se o Vendus responder com o limite de pedidos, o ecrã espera e continua.
- Só um meio de pagamento por documento: fica o de maior valor.
- Os recibos importados não vão no SAF-T F desta aplicação (são do programa que os emitiu).
- `IDEIA_VENDUS_URL` (variável de ambiente do servidor) muda o endereço da API, só para testes.
