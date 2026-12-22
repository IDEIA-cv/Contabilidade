# 32. Divulgação: vir do Vendus

Textos e factos prontos para o site, redes sociais, email e apresentações sobre a [importação do Vendus](31-importacao-vendus.md) (v0.30). O documento 31 é o técnico; este é o que se diz a quem vai usar.

## A mensagem

> **Usa o Vendus? Traga a sua faturação para a contabilidade e veja, mês a mês, que os totais batem certo.**

O IDEIA Contabilidade liga-se ao Vendus, copia clientes, artigos, faturas, notas de crédito e recibos, faz os lançamentos contabilísticos e mostra uma tabela com os dois programas lado a lado. Sem folhas de Excel e sem voltar a escrever faturas.

![Comparação mês a mês entre o Vendus e o IDEIA Contabilidade, com dados fictícios](../assets/img/ajuda/importar-vendus.png)

## Os cinco argumentos

| Argumento | O que se pode dizer | Porque é verdade |
|---|---|---|
| **Prova, não promessa** | "No fim vê se está tudo igual: documentos, IVA, total, recibos e o que falta receber." | Comparação por mês e por fatura; o que não bate aparece a vermelho, com o motivo |
| **Sem risco para o Vendus** | "Só lê. Nada é criado, alterado ou anulado no Vendus." | O programa só faz pedidos de leitura à API |
| **Contabilidade feita** | "Cada fatura e cada recibo entram já lançados na contabilidade." | Lançamento automático nas contas de vendas, IVA e clientes |
| **Números originais** | "As faturas mantêm o número e a data, e não são comunicadas outra vez à e-Fatura." | Ficam marcadas como importadas e fora do envio |
| **A chave é sua** | "A chave de acesso só fica guardada se quiser, encriptada e só no seu computador." | Por omissão é esquecida ao sair do ecrã; guardada, fica fora do ficheiro da empresa e das cópias |

## Como funciona, em três passos

1. No Vendus, copie a chave em **APPS > API**.
2. No IDEIA Contabilidade, abra **Importar e exportar → Vendus**, cole a chave e escolha o período.
3. Carregue em **Importar** e veja a comparação.

## Textos prontos

**Uma linha:** Do Vendus para a contabilidade, com os totais conferidos mês a mês.

**Rede social:**

> Fatura no Vendus e faz a contabilidade noutro lado?
>
> O IDEIA Contabilidade traz os clientes, as faturas, as notas de crédito e os recibos do Vendus, lança tudo na contabilidade e mostra, mês a mês, se os totais são iguais.
>
> ✔ Só lê do Vendus, não altera nada
> ✔ Mantém os números e as datas das faturas
> ✔ Os dados ficam no seu computador
>
> Software de código aberto, feito em Cabo Verde pela IDEIA.

**Email ou site:**

> **Vem do Vendus? Não comece do zero.**
>
> Com a chave de acesso da sua conta, o IDEIA Contabilidade copia os clientes, os artigos e a faturação do ano que escolher. Cada documento entra com o número e a data originais e já lançado na contabilidade. No fim, uma tabela compara os dois programas mês a mês: documentos, valor sem IVA, IVA, total e recibos, e ainda o que falta receber de cada cliente. Se algo não bater certo, o programa diz qual é o documento e porquê.
>
> O Vendus continua a funcionar como sempre: o programa só lê, nunca altera.

**Para gabinetes de contabilidade:**

> O cliente fatura no Vendus e envia-lhe folhas de Excel? Importe a faturação diretamente, com lançamentos, IVA e contas correntes, e confirme os totais antes de apurar o IVA.

## O que se pode afirmar sobre os testes

Importámos três anos de uma conta real de Cabo Verde (2024 a 2026) e **os 36 meses ficaram iguais ao Vendus** em número de documentos, valor sem IVA, IVA, total e recibos. O teste foi em 22/12/2026, com a versão 0.30.0.

Não publicar valores, clientes nem o nome da empresa testada sem autorização dela.

## O que não dizer

- **Que substitui o Vendus** ou que é um programa de faturação certificado: a homologação da e-Fatura com a DNRE ainda está em curso ([roadmap](10-roadmap.md)).
- **Que há parceria** ou aprovação do Vendus. Vendus é marca do seu proprietário: usar só o nome, para dizer de onde vêm os dados, sem o logótipo. Juntar: "O IDEIA Contabilidade é independente e não tem ligação à empresa que faz o Vendus."
- **Que importa tudo**: não traz compras, fornecedores, orçamentos, pró-formas nem guias.
- **Que bate sempre certo**: o que se garante é que a comparação mostra as diferenças. Um recibo de uma fatura anterior ao período importado, por exemplo, entra na conta do cliente sem fatura.
- **Que os documentos importados se podem apagar**: ficam lançados. Aconselhar a experimentar primeiro numa empresa de teste.

## Imagens

- `assets/img/ajuda/importar-vendus.png`: a comparação, com dados fictícios. Pode ser publicada.
- Para refazer (também a imagem do guia do utilizador): `node tools/guias/capturas-vendus.mjs`. Nunca usar capturas de uma empresa real.
