# Pacotes de regras fiscais

Cada ficheiro `*.json` desta pasta é um pacote de regras publicado pela IDEIA com a aplicação (docs/18 e docs/22).

```json
{ "id": "cv-2027", "titulo": "Orçamento do Estado 2027", "fonte": "Lei n.º …",
  "regras": [ { "chave": "inps_employer_bp", "vigente_de": "2027-01-01", "valor": 1650, "fonte": "Portaria …" } ] }
```

- `chave`: `irpc_rate_bp`, `inps_employee_bp`, `inps_employer_bp` (pontos base: 1600 = 16%), `irps_table` (escalões), `min_wage_cents` (centavos); desde a v0.16, limites do Código das Sociedades Comerciais: `audit_turnover_cents` e
  `legal_reserve_min_lda_cents`/`legal_reserve_min_sa_cents` (centavos), `audit_employees` (número inteiro); desde a v0.19, reserva legal e sócios: `legal_reserve_capital_bp`, `legal_reserve_profit_bp`, `dividend_min_bp`,
  `deferral_max_lda_bp`, `deferral_max_sa_bp` (pontos base), `quota_min_cents`, `share_min_cents` (centavos), `dividend_due_days`, `deferral_years_lda` (número inteiro); desde a v0.18, TEU do REMPE:
  `teu_rate_bp`, `teu_start_reduction_bp`, `teu_start_reduction_y2_small_bp`, `teu_pos_base_reduction_bp`, `teu_pos_min_share_bp` (pontos base) e
  `teu_micro_exempt_cents` (centavos), que só aparecem a empresas que estão ou estiveram no REMPE.
- `vigente_de`: primeiro dia em que a regra vale. `null` = valor em vigor sem data conhecida: só preenche parâmetros vazios.
- Nada é gravado sozinho: a empresa vê "Regras fiscais novas a partir de …" e o contabilista confirma ou ignora cada regra.
  Ao confirmar, a regra anterior fecha na véspera; os documentos e processamentos já fechados guardam os valores usados.
- Uma versão que traz um pacote com regras novas é publicada com o nível `fiscal` e a `vigencia` igual à data mais próxima
  (atualizacoes/versao.json), para o aviso de atualização começar a contar.
- Cada regra nova precisa de testes na fronteira (31/12 e 01/01) em `tests/unit/FiscalRulesTest.php`.
