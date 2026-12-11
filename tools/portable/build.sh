#!/bin/bash
# Monta os pacotes portáteis a partir do repositório e de binários PHP já descarregados.
# Uso: tools/portable/build.sh <pasta-php> <pasta-saída>
#   <pasta-php> contém subpastas windows/ (php.exe, ext/, dll), mac-arm64/php, mac-x64/php, linux-x64/php
#   (as que existirem entram no pacote "todos"; windows e mac geram também pacotes próprios).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PHPDIR="$(cd "$1" && pwd)"
OUT="$(mkdir -p "$2" && cd "$2" && pwd)"
VERSION="$(sed -n "s/.*IDEIA_VERSION', '\([^']*\)'.*/\1/p" "$ROOT/src/bootstrap.php")"
NAME="IDEIA Contabilidade"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# Aplicação: ficheiros do git, sem testes nem ferramentas de desenvolvimento.
mkdir -p "$WORK/app"
(cd "$ROOT" && git archive --format=tar HEAD) | tar -xf - -C "$WORK/app"
rm -rf "$WORK/app/tests" "$WORK/app/.github" "$WORK/app/tools/bench.php" "$WORK/app/data"/*.ideia 2>/dev/null || true

# Envio de erros (IdeiaBugCatcher): a chave pública do projeto já está no código (BugCatcher::DEFAULT_KEY).
# Aqui só se marca o ambiente (develop = staging) e, se existir o segredo IDEIABUGCATCHER_API_KEY, usa-se essa chave.
if [ -n "${IDEIABUGCATCHER_API_KEY:-}" ] || [ -n "${IDEIABUGCATCHER_RELEASE_STAGE:-}" ]; then
  KEY="$(printf '%s' "${IDEIABUGCATCHER_API_KEY:-}" | tr -cd '0-9A-Za-z_-')"
  ENDPOINT="$(printf '%s' "${IDEIABUGCATCHER_ENDPOINT:-https://bug.ideia.cv}" | tr -cd '0-9A-Za-z:/._-')"
  STAGE="$(printf '%s' "${IDEIABUGCATCHER_RELEASE_STAGE:-production}" | tr -cd '0-9A-Za-z_-')"
  if [ -n "$KEY" ]; then
    printf '{"key":"%s","endpoint":"%s","stage":"%s"}\n' "$KEY" "$ENDPOINT" "$STAGE" > "$WORK/app/bugcatcher.json"
  else
    printf '{"endpoint":"%s","stage":"%s"}\n' "$ENDPOINT" "$STAGE" > "$WORK/app/bugcatcher.json"
  fi
  echo "Envio de erros: ambiente $STAGE${KEY:+ (chave do segredo)}"
fi

# Canal de atualizações deste pacote (develop = versões de teste; estavel = lançamentos): app/canal.json
CANAL="$(printf '%s' "${IDEIA_CANAL:-estavel}" | tr -cd 'a-z')"
printf '{"canal":"%s"}\n' "$CANAL" > "$WORK/app/canal.json"
echo "Canal de atualizações: $CANAL"

make_pkg() { # make_pkg <sufixo> <plataformas...>
  local suffix="$1"; shift
  local dir="$WORK/pkg-$suffix/$NAME"
  mkdir -p "$dir/php" "$dir/dados"
  cp -R "$WORK/app" "$dir/app"
  cp "$ROOT/tools/portable/LEIA-ME.txt" "$dir/"
  for p in "$@"; do
    [ -d "$PHPDIR/$p" ] || continue
    cp -R "$PHPDIR/$p" "$dir/php/$p"
    case "$p" in
      windows) cp "$ROOT/tools/portable/Abrir IDEIA.bat" "$dir/"; cp "$ROOT/tools/portable/php.ini" "$dir/php/windows/php.ini" ;;
      mac-*)   cp "$ROOT/tools/portable/Abrir IDEIA.command" "$ROOT/tools/portable/LEIA-ME PRIMEIRO no Mac.txt" "$dir/"; chmod +x "$dir/Abrir IDEIA.command" "$dir/php/$p/php" ;;
      linux-*) cp "$ROOT/tools/portable/abrir-ideia.sh" "$dir/"; chmod +x "$dir/abrir-ideia.sh" "$dir/php/$p/php" ;;
    esac
  done
  local zip="$OUT/IDEIA-Contabilidade-$VERSION-$suffix.zip"
  rm -f "$zip"
  (cd "$WORK/pkg-$suffix" && zip -qr -X "$zip" "$NAME")
  echo "$zip ($(du -h "$zip" | cut -f1))"
}

# Pacote de atualização (igual para todos os sistemas): só a pasta app/, sem PHP, lançadores nem dados.
# É o ficheiro que a aplicação descarrega quando o utilizador aceita uma atualização (docs/22-atualizacoes-e-notificacoes.md).
upd="$WORK/pkg-atualizacao"
mkdir -p "$upd"
cp -R "$WORK/app" "$upd/app"
rm -rf "$upd/app/data"
zip_upd="$OUT/IDEIA-Contabilidade-$VERSION-atualizacao.zip"
rm -f "$zip_upd"
(cd "$upd" && zip -qr -X "$zip_upd" app)
echo "$zip_upd ($(du -h "$zip_upd" | cut -f1))"

make_pkg windows windows
make_pkg mac mac-arm64 mac-x64
make_pkg todos windows mac-arm64 mac-x64 linux-x64

# Pacote para servidor (Apache/cPanel, nuvem): só a aplicação, sem PHP portátil nem lançadores.
# O conteúdo da pasta "contabilidade" vai para a pasta pública do site; os dados ficam fora dela (docs/21-servidor.md).
srv="$WORK/pkg-servidor/contabilidade"
mkdir -p "$srv"
cp -R "$WORK/app/." "$srv/"
rm -rf "$srv/tools/portable" "$srv/bugcatcher.json"
cp "$ROOT/tools/servidor/LEIA-ME.txt" "$WORK/pkg-servidor/LEIA-ME-SERVIDOR.txt"
zip="$OUT/IDEIA-Contabilidade-$VERSION-servidor.zip"
rm -f "$zip"
(cd "$WORK/pkg-servidor" && zip -qr -X "$zip" contabilidade LEIA-ME-SERVIDOR.txt)
echo "$zip ($(du -h "$zip" | cut -f1))"
