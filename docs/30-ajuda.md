# Área de Ajuda (v0.28)

Pedido de 14/12/2026: cada ecrã já tinha a ajuda do botão "?", mas não havia um sítio com toda a ajuda junta. A área de
Ajuda é para quem tem pouco conhecimento técnico: encontrar a resposta sem saber em que ecrã ela está.

## O que tem

| Parte | Endereço | O que faz |
|---|---|---|
| Índice | `#/ajuda` (sem empresa) ou `#/c/<empresa>/ajuda` | Pesquisa no topo, cinco atalhos (Primeiros passos, Usa o Vendus?, Glossário, Guia em PDF, Comunicar um problema) e os temas por área do programa, pela ordem do menu |
| Tema | `…/ajuda/<chave>` (ex.: `ajuda/relatorios/balanco`) | O texto do "?" desse ecrã, "Ir para o ecrã", "Imprimir" e os outros temas da mesma área |
| Glossário | `…/ajuda/glossario` | Todos os termos dos temas, de A a Z, com filtro e ligação ao tema de onde vêm |
| Imprimir | `…/ajuda/imprimir` | Todos os temas numa página, uma área por folha, para imprimir ou guardar em PDF pelo browser |
| Contacto, guia e versão | `…/ajuda/contacto` | Comunicar um problema, guia do utilizador em PDF, versão, modo, pasta de dados, contacto da IDEIA |

Entradas: "Ajuda" no fim do menu lateral (também na lista de empresas), "Ajuda" no menu da conta (avatar), **F1** (abre o
tema do ecrã onde está), "Ver toda a ajuda" no fundo de cada painel "?", e a pesquisa Ctrl+K, que mostra um grupo "Ajuda"
depois dos dados da empresa.

## Onde estão os textos

Tudo vem de `assets/js/help.js`, o mesmo ficheiro do botão "?" e do guia em PDF (`tools/guias/gerar.mjs`):

- `HELP`: um tema por chave (`title`, `what`, `steps`, `terms` e, se fizer falta, `img`: imagem e legenda, só na página do tema). As chaves dos ecrãs são as de `helpKey()`; os temas
  gerais (`comecar`, `ecra-de-trabalho`, `pesquisa`, `varias-empresas`, `copias`) não têm ecrã e só aparecem na Ajuda.
- `HELP_INDEX`: as áreas e os temas do índice, cada um com o ecrã para onde "Ir para o ecrã" leva (caminho dentro da
  empresa, `#/…` para os que abrem sem empresa, ou `null`).
- `searchHelp()` (pesquisa sem acentos; todas as palavras têm de aparecer; título > termos > texto) e `glossary()`.

Para acrescentar um tema: uma entrada em `HELP` e uma linha em `HELP_INDEX`. `tests/e2e/ajuda.mjs` falha se o índice
tiver uma chave sem texto (a página do tema não abre).

Os ecrãs do Pessoal (faltas, férias, mapa anual, DPR, simulador, importar) passaram a ter ajuda própria
(`pessoal/<ecrã>`); antes mostravam a ajuda geral do Pessoal.

## Guia em PDF dentro do programa

`assets/guias/IDEIA-Contabilidade-Guia-do-utilizador.pdf` (cerca de 5 MB) e `assets/guias/guias.js` (versão, páginas,
tamanho). O guia gerado por `gerar.mjs` tem 13 MB por causa das capturas; `tools/guias/publicar.py` reduz as capturas a
1100 px em JPEG e atualiza o `guias.js`:

```sh
node tools/guias/capturas.mjs && node tools/guias/gerar.mjs
python3 tools/guias/publicar.py /tmp/guias/IDEIA-Contabilidade-Guia-do-utilizador-v0.28.0.pdf
```

Se o guia for de uma versão anterior à do programa, a página diz que a ajuda de cada ecrã está sempre mais atualizada.
O `.htaccess` da raiz só deixa passar `.css/.js/.svg/png`; `assets/guias/.htaccess` acrescenta os `.pdf` dessa pasta. No
nginx, a regra de `docs/21-servidor.md` passou a incluir `png|pdf`.

## Comunicar um problema

O utilizador descreve o que estava a fazer e o que aconteceu. A mensagem vai por `bugs.feedback` para a fila do envio de
erros (`docs/19-envio-de-erros.md`), com as mesmas regras: números com 4 ou mais algarismos, e-mails, textos entre aspas e
caminhos são ocultados antes de guardar; junta-se a versão e o ecrã de onde veio (sem o identificador da empresa). Tenta
enviar logo; sem internet fica na fila. Com o envio de erros desligado (no modo servidor vem desligado), o formulário dá
lugar a um aviso que explica onde se liga.
