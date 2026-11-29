# Lacunas fiscais e de pessoal — v0.9.0 (28/11/2026)

## Contexto

O relatório de testes funcionais (v4, versão 0.8.0) deixou nove cenários como lacunas, isto é, funcionalidades que não existiam:
B8 (devolução a cliente), B9 (adiantamentos), B13 (moeda estrangeira), B14 (retenção na fonte em vendas), C6 (IVA não dedutível),
C7 (criar códigos de IVA), C8 (autoliquidação), G1 (salários) e H7 (estimativa de IRPC).

Decisões do utilizador: adiantamentos por fatura de adiantamento; salários num modelo simplificado; taxas configuráveis e em branco por omissão;
implementação faseada (IVA → vendas/compras → IRPC e salários).

## O que mudou

Ver [18-fiscalidade-e-pessoal.md](18-fiscalidade-e-pessoal.md). Esquema v13 (migração aditiva, sem apagar dados).

## Defeito encontrado durante o teste no browser (corrigido)

**Sintoma:** no processamento de salários, ao alterar "Outros abonos" o ilíquido subia mas o IRPS ficava no valor anterior (6 500 em vez de 6 700 para 10 % de 67 000).

**Causa:** o ecrã enviava todos os campos da linha, incluindo o IRPS já calculado; o servidor tratava qualquer IRPS recebido como valor indicado à mão e deixava de o recalcular.

**Correção:**
- `payroll_lines.irps_manual` guarda se o IRPS foi indicado à mão; `Payroll::updateLine` só muda esse estado quando o campo `irps` é enviado (vazio = volta à taxa da ficha) e mantém-no quando se altera outro campo.
- O ecrã envia apenas o campo alterado e assinala o IRPS "manual".

**Verificação:** teste de regressão em `tests/unit/GapsTest.php` (IRPS recalculado ao mudar outro campo; manual mantém-se; vazio volta à ficha) e repetição no browser (IRPS 6 800 para ilíquido 68 000).

## Pequenas correções de interface no mesmo teste

- Pagamento/recebimento em moeda estrangeira: o primeiro campo passou a chamar-se "Valor da fatura a liquidar", para não se confundir com "Valor pago em CVE".
- Pagamento de salários de um ano anterior propõe a data do processamento (antes propunha a data de hoje, de outro exercício).
- Recibo de vencimento mostra "—" quando a ficha não tem NIF ou n.º de INPS.
- Campos editáveis do processamento mais estreitos para a tabela caber no ecrã.

## Verificação

- `php tests/run.php`: 91 testes, 0 falhas (inclui 12 testes novos em `GapsTest.php`).
- Script de cenários: os nove cenários de lacuna passam a OK (60 OK, 4 avisos, 1 falha, todos já conhecidos e fora deste âmbito).
- Browser, instância isolada: códigos de IVA, parâmetros fiscais, compra com autoliquidação em EUR e pagamento com diferença de câmbio, venda com retenção e recibo, adiantamento e dedução, devolução a cliente, trabalhador, processamento, lançamento, pagamento, recibo e estimativa de IRPC; cadeias de hash íntegras e débitos iguais a créditos.

## Pressupostos legais por confirmar

IVA exigível no adiantamento; base de INPS/IRPS dos subsídios; contas 698/788 e 241; simplificações do IRPC (sem derrama, tributações autónomas, benefícios ou reporte de prejuízos).
