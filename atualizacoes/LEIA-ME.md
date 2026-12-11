# Manifesto de versões

`versao.json` descreve a versão atual para o aviso de atualização dentro da aplicação. Atualize-o sempre que mudar
`IDEIA_VERSION` (src/bootstrap.php):

| Campo | Significado |
| --- | --- |
| `versao` | Igual a `IDEIA_VERSION` (o CI recusa se não for) |
| `nivel` | `normal`, `seguranca` ou `fiscal` |
| `vigencia` | Só no nível `fiscal`: data (AAAA-MM-DD) a partir da qual as versões anteriores calculam mal |
| `afeta` | Temas fiscais: `iva`, `irps`, `inps`, `saft`, `efatura` |
| `resumo` | Uma frase para a notificação |
| `novidades` | Lista curta do que mudou (aparece depois de atualizar) |
| `minima_correta` | Por tema, a versão mais antiga que ainda calcula bem, ex.: `{"irps": "0.14.0"}` |
| `etapas_dias` | Lançamento por etapas: dias até a versão aparecer a todos no canal estável (as versões `fiscal` e `seguranca` não esperam) |

O CI (`.github/workflows/portatil.yml`) gera `manifesto.json` com `tools/atualizacoes/manifesto.php`, assinado com o
segredo `IDEIA_UPDATE_SIGNING_KEY`, e publica-o como anexo da release (`portatil-develop` para o canal develop, a tag
`vN.N.N` para o canal estável). A aplicação só aceita manifestos assinados por uma das chaves públicas em
`resources/atualizacoes/chaves/`. Ver docs/22-atualizacoes-e-notificacoes.md.
