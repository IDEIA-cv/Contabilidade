<?php
use Ideia\Money;

return [
    'converte formatos comuns para centavos' => function () {
        same(123456, Money::toCents('1.234,56'));
        same(123456, Money::toCents('1 234,56'));
        same(123456, Money::toCents('1234.56'));
        same(123456, Money::toCents('1,234.56'));
        same(1250, Money::toCents('12,5'));
        same(123400, Money::toCents('1,234'));
        same(-5000, Money::toCents('-50'));
        same(-5000, Money::toCents('(50,00)'));
        same(0, Money::toCents(''));
        same(1000, Money::toCents(10));
        same(1001, Money::fromDecimal('10.005'));
    },
    'A7: "1.500" escrito à portuguesa é mil e quinhentos; XML continua com ponto decimal' => function () {
        same(150000, Money::toCents('1.500'));
        same(150000, Money::toCents('1,500'));
        same(150000, Money::toCents('1.500,00'));
        same(123456700, Money::toCents('1.234.567'));
        same(150, Money::toCents('1.5'));
        same(150, Money::toCents('1.50'));
        same(50, Money::toCents('0.500'));
        same(150, Money::fromDecimal('1.500'));
        same(-1250, Money::fromDecimal('-12.5'));
        throws(fn() => Money::fromDecimal('1,5'));
    },
    'rejeita texto inválido' => function () {
        throws(fn() => Money::toCents('abc'));
    },
    'formata' => function () {
        same('1 234,56', Money::format(123456));
        same('-0,05', Money::format(-5));
        same('1234.56', Money::decimal(123456));
    },
];
