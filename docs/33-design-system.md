# Design system

Regras para que um ecrã novo pareça e funcione como os que já existem. Não é um redesenho: descreve o aspeto do programa e dá nome a cada peça. Os ecrãs existentes já seguem estas regras.

| O quê | Onde |
|---|---|
| Regras (este documento) | `docs/33-design-system.md` |
| Galeria de componentes, com exemplos e código | [`docs/design-system/index.html`](design-system/index.html): abre com duplo clique, sem servidor |
| Cores, letra, cantos, espaços, sombras | variáveis no topo de `assets/css/app.css` |
| Componentes em JavaScript | `assets/js/util.js` (`modal`, `confirmDialog`, `toast`, `pager`, `money`, `fmtDate`) e `assets/js/charts.js` |
| Verificação automática | `tests/unit/DesignSystemTest.php` |

A galeria usa o `app.css` verdadeiro, por isso nunca fica diferente do programa.

## Princípios

1. **Percebe-se sem saber contabilidade.** Quem usa o programa tem pouco à-vontade técnico. Cada ecrã diz para que serve e qual é o passo seguinte.
2. **Uma ação principal.** Em cada ecrã ou janela há um só botão azul.
3. **O número é o conteúdo.** Valores alinhados à direita, com o mesmo formato em todo o lado, e a cor só quando quer dizer alguma coisa.
4. **A cor nunca vai sozinha.** Um estado tem sempre palavra, sinal ou ícone.
5. **Funciona sem internet.** Sem tipos de letra, ícones ou bibliotecas de fora.

## Cor

- O fundo do ecrã é `--bg`; cartões, campos e janelas são `--surface`; cabeçalhos de tabela e totais são `--surface-2`. Separe com `--border`. O contorno de um campo é `--field-border`, mais escuro, para se ver onde escrever (3:1 nos três fundos).
- Texto em `--text`; explicações e etiquetas em `--muted`. Os dois leem-se nestes três fundos.
- `--primary` é ação e ligação: botão principal, ligação, separador aberto, contorno do foco. Um separador fechado escurece para `--text` ao passar o rato; o aberto fica em `--primary`. Texto por cima em `--primary-ink`. Não o use para decorar.
- Estados: `--good` concluído, `--warn` falta fazer, `--bad` erro ou perigo. O fundo é o `-soft` da mesma cor.
- Gráficos: `--series-1` ano atual, `--series-2` ano anterior, `--series-3` linha. Partes de um total: `--pie-1` a `--pie-6` por ordem, e `--pie-other` para o resto.
- O menu lateral é escuro nos dois temas e tem as suas próprias cores, `--sidebar-*`.
- O azul do logótipo (`#0B60A6`) e o amarelo e vermelho da marca ficam só no logótipo. A interface usa `--primary`.
- Nunca escreva uma cor num ecrã. Se faltar uma, crie a variável nos dois temas.

## Letra

Letra do sistema (`--font`), para abrir depressa e sem internet. Códigos, contas e NIF em `--mono`.

| Variável | Tamanho | Uso |
|---|---|---|
| `--fs-title` | 22 px, negrito | título do ecrã (`h1`) |
| `--fs-value` | 20 px, 600 | valor de um indicador |
| `--fs-panel` | 17 px, negrito | título de painel lateral, total do documento |
| `--fs-heading` | 16 px, negrito | título de cartão (`h2`) |
| `--fs-lead` | 15 px | texto em destaque |
| `--fs-body` | 14 px, linha 1,45 | texto normal, botões, campos, tabelas |
| `--fs-dense` | 13 px | legendas e listas compactas |
| `--fs-small` | 12 px | etiquetas dos campos, cabeçalhos de tabela, notas |
| `--fs-caption` | 11 px, 600 | distintivos, eixos dos gráficos |
| `--fs-micro` | 10 px, negrito | só o contador do sino |

## Espaço, cantos e sombras

- Espaços: `--space-4`, `6`, `8`, `10`, `12`, `14`, `16`, `24` e `32`. Entre botões 8; entre campos 12; dentro e entre cartões 16; à volta do ecrã 24 (16 no telemóvel).
- Cantos: `--radius-control` em botões e avisos, `--radius-field` em campos, `--radius` em cartões, `--radius-lg` em janelas, `--radius-pill` em distintivos.
- Sombras: `--shadow` nos cartões, `--shadow-pop` em menus, `--shadow-panel` no painel do sino, `--shadow-modal` nas janelas, `--shadow-float` em barras flutuantes. Um cartão não ganha sombra ao passar o rato: muda a cor do contorno.
- Camadas: use `--z-*`. Não invente números.

## Um ecrã, de cima para baixo

1. **Cabeçalho** (`page-head`): título igual ao do menu, uma frase, ações à direita.
2. **Avisos** (`alert`), se houver algo a resolver.
3. **Indicadores** (`kpis`), de 3 a 6.
4. **Filtros** (`toolbar`).
5. **Conteúdo** em cartões (`card`), normalmente uma tabela.

```js
export async function render({ view }) {
  setCrumbs('Dívidas de clientes');
  const rows = await api.get('…');
  view.innerHTML = `
    <div class="page-head"><div><h1>Dívidas de clientes</h1><p class="muted">Faturas emitidas e ainda não recebidas.</p></div>
      <div class="toolbar"><button class="primary" id="new">Registar recebimento</button></div></div>
    <div class="card">${rows.length ? `<div class="table-wrap"><table>…</table></div>` : '<div class="empty">Não há dívidas de clientes.</div>'}</div>`;
}
```

Formulários longos: campos em `form`, agrupados em cartões, e os botões em `sticky-actions`. Uma tarefa de até 6 campos cabe numa janela.

## Texto

- Português europeu, frases curtas, sem “por favor”. Fale com o utilizador na terceira pessoa: “Escolha o cliente”.
- Só a primeira letra em maiúscula: “Fatura de fornecedor”.
- Botões com verbo: “Guardar”, “Registar pagamento”. As mesmas palavras em todo o lado: **Guardar** (não Gravar), **Apagar** (rascunhos e registos), **Anular** (documentos já emitidos), **Imprimir / PDF** (a janela do browser também guarda em PDF), **Voltar à lista**.
- Confirmação: título em pergunta (“Apagar rascunho?”), a consequência no texto, e o verbo no botão. Se apaga, anula ou desliga, `confirmDialog(…, { danger: true })`: o botão fica todo vermelho (num ecrã, `danger` tem só as letras vermelhas). O texto não repete a pergunta.
- Erro: o que falhou e como resolver. “O NIF tem de ter 9 algarismos.”
- Lista vazia: “Ainda não há…” e o passo seguinte; ou “Não há … com este filtro.”
- Dinheiro `115 000,00` com `money()`, datas `22/12/2026` com `fmtDate()`, percentagens `15%`. A moeda (ECV) só no total ou na etiqueta.
- Sem emojis. Os sinais usados são ✓ ✕ ▲ ▼ ‹ ›.

## Estados dos registos

| Cor | Quando | Palavras |
|---|---|---|
| `good` | concluído | Pago, Emitido, Lançado, Exportada, Ativo |
| `warn` | falta fazer | Rascunho, Por pagar, Por exportar |
| `bad` | problema | Vencido, Em atraso, Anulado, Rejeitado, Com erros |
| `info` | à espera de um passo normal | Por comunicar |
| sem cor | não pede atenção | Inativo, Fechado, Não se aplica |

## Ícones

Só o menu lateral e a barra de topo têm ícones: desenho a traço, 24×24, linha de 1,8 a 2, pontas redondas, sem preenchimento, com a cor do texto. Estão em `ICONS` (`main.js`). Botões e títulos não levam ícone.

## Acessibilidade e tamanhos de ecrã

- Contraste de texto de pelo menos 4,5:1 nos dois temas (o teste confirma os pares de cores).
- Tudo se faz com o teclado. O foco vê-se: contorno de 2 px em `--primary`. Não o retire.
- Cada campo tem etiqueta; um botão só com símbolo tem `aria-label`; os separadores usam `role="tab"`.
- Ecrãs: até 900 px o menu fecha e as colunas empilham; até 760 px as linhas dos documentos passam a cartões; até 560 px a barra de topo encolhe. Verifique sempre a 390 px: a página não desliza para o lado.
- Animações só no menu e na roda de espera, e respeitam “reduzir movimento”.

## Lista de verificação de um ecrã novo

- [ ] Só usa peças da galeria. Uma peça nova entra primeiro na galeria.
- [ ] Nenhuma cor, tamanho de letra ou canto escrito à mão; sem `style="…"`, salvo larguras e cores calculadas dos gráficos.
- [ ] Um só botão principal; `data-admin` no que é do contabilista.
- [ ] Lista vazia, a carregar e erro tratados.
- [ ] Tema de ajuda em `help.js` e entrada em `NAV`.
- [ ] Visto em claro, escuro e a 390 px.
- [ ] `php tests/run.php DesignSystem` e o percurso de qualidade passam.

## Acrescentar ou mudar uma peça

1. Veja se uma peça existente resolve, talvez com outra combinação de classes.
2. Escreva o CSS em `app.css`, só com variáveis.
3. Acrescente um `<article class="ds">` à galeria, com exemplo e regras.
4. Uma variável de cor nova leva valor claro e escuro. O tema escuro está escrito duas vezes (automático e escolhido); o teste confirma que são iguais.

## Ajustes pequenos

Em vez de `style="…"`, use estas classes do `app.css`:

| Para | Classes |
|---|---|
| Margens | `mb-0`, `mb-6`, `mb-8`, `ml-6`, `mr-auto` |
| Alinhar | `items-center`, `justify-center`, `float-right` |
| Texto | `warn-text`, `underline`, `ellipsis`, `wrap-any`, `sub-head` |
| Formulários | `field-row`, `check-row`, `block-label`, `fieldset.plain`, `form.six` |
| Caixas e tabelas | `scroll-box`, `notice-list`, `card.slim`, `table.fixed-cols`, `tr.group-start` |

O teste recusa estilos soltos, emojis, confirmações sem pergunta no título e confirmações de apagar sem o botão vermelho.
