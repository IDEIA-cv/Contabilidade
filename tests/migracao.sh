#!/usr/bin/env bash
# Migração a partir das últimas versões (docs/22): para cada uma das últimas N versões publicadas no histórico
# (commits onde IDEIA_VERSION mudou), cria a empresa de demonstração com o código dessa versão e abre-a com a versão
# atual (tests/migracao.php). Precisa do histórico completo do git (actions/checkout com fetch-depth: 0).
#   tests/migracao.sh [N=5]
set -euo pipefail
N="${1:-5}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PHP="${PHP:-php}"
CUR="$(sed -n "s/.*IDEIA_VERSION', '\([^']*\)'.*/\1/p" "$ROOT/src/bootstrap.php")"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# commits que mudaram a versão (mais recente primeiro), uma entrada por versão, sem a atual
seen=" $CUR "
list=()
while read -r sha; do
  v="$(git -C "$ROOT" show "$sha:src/bootstrap.php" 2>/dev/null | sed -n "s/.*IDEIA_VERSION', '\([^']*\)'.*/\1/p")"
  [ -n "$v" ] || continue
  case "$seen" in *" $v "*) continue ;; esac
  seen="$seen$v "
  list+=("$v:$sha")
  [ "${#list[@]}" -ge "$N" ] && break
done < <(git -C "$ROOT" log --format=%H --first-parent HEAD -- src/bootstrap.php)

[ "${#list[@]}" -gt 0 ] || { echo "Sem versões anteriores no histórico (falta fetch-depth: 0?)"; exit 1; }
fail=0
for item in "${list[@]}"; do
  v="${item%%:*}"; sha="${item#*:}"
  old="$WORK/app-$v"; data="$WORK/dados-$v"
  mkdir -p "$old" "$data"
  git -C "$ROOT" archive "$sha" | tar -x -C "$old"
  if ! "$PHP" "$old/tools/seed-demo.php" "$data" >"$WORK/seed-$v.log" 2>&1; then
    echo "FALHOU [v$v] a demonstração da versão antiga não foi criada:"; tail -5 "$WORK/seed-$v.log"; fail=1; continue
  fi
  "$PHP" "$ROOT/tests/migracao.php" "$data" "v$v → v$CUR" || fail=1
done
exit $fail
