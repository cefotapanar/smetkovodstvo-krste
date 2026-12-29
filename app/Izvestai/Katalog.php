<?php

namespace App\Izvestai;

/**
 * Сите извештаи. Клуч → [група, назив, дозвола, параметри, [класа, метод]].
 * Параметрите ги црта апликацијата сама (`Parametri::OPIS`), серверот ги
 * проверува од истиот опис.
 */
final class Katalog
{
    public const SITE = [
        'bruto'          => ['Книги', 'Бруто биланс', 'reports', ['from', 'to', 'level'], [Knigi::class, 'bruto']],
        'dnevnik'        => ['Книги', 'Дневник', 'reports', ['from', 'to'], [Knigi::class, 'dnevnik']],
        'glavna'         => ['Книги', 'Главна книга', 'reports', ['from', 'to', 'account_id?'], [Knigi::class, 'glavna']],
        'karticka-konto' => ['Книги', 'Картичка на конто', 'cards', ['from', 'to', 'account_id'], [Knigi::class, 'kartickaKonto']],
        'karticka-partner' => ['Книги', 'Картичка на клиент', 'cards', ['from', 'to', 'partner_id'], [Knigi::class, 'kartickaPartner']],
        'mesta'          => ['Книги', 'Трошоци по место на трошок', 'reports', ['from', 'to'], [Knigi::class, 'mesta']],
        'rezultat'       => ['Книги', 'Приходи, расходи и резултат по месеци', 'reports', ['year'], [Knigi::class, 'rezultat']],
        'nalog'          => ['', 'Налог за книжење', 'journal', ['id'], [Knigi::class, 'nalog']],

        'starosna'       => ['Клиенти', 'Старосна структура', 'cards', ['side', 'date'], [Partneri::class, 'starosna']],
        'otvoreni'       => ['Клиенти', 'Отворени ставки', 'cards', ['side', 'partner_id?'], [Partneri::class, 'otvoreni']],
        'ios'            => ['Клиенти', 'ИОС — извод на отворени ставки', 'cards', ['side', 'partner_id', 'date'], [Partneri::class, 'ios']],
        'opomena'        => ['Клиенти', 'Опомена пред тужба', 'cards', ['partner_id', 'date', 'days'], [Partneri::class, 'opomena']],
        'kamata'         => ['Клиенти', 'Пресметка на казнена камата', 'cards', ['partner_id', 'from', 'to'], [Partneri::class, 'kamata']],
        'dokument'       => ['', 'Документ', 'journal', ['id'], [Partneri::class, 'dokument']],

        'kif'            => ['ДДВ', 'КИФ — книга на излезни фактури', 'vat', ['from', 'to'], [DdvIzvestai::class, 'kif']],
        'kuf'            => ['ДДВ', 'КУФ — книга на влезни фактури', 'vat', ['from', 'to'], [DdvIzvestai::class, 'kuf']],
        'ddv04'          => ['ДДВ', 'ДДВ-04 — пресметка', 'vat', ['period'], [DdvIzvestai::class, 'ddv04']],
        'clen32a'        => ['ДДВ', 'Извештај за промет по чл. 32-а', 'vat', ['period'], [DdvIzvestai::class, 'clen32a']],

        'blagajna'       => ['Банка и благајна', 'Благајнички дневник', 'cash', ['cash_desk_id', 'from', 'to'], [Pari::class, 'blagajna']],
        'uplatnica'      => ['', 'Уплатница / исплатница', 'cash', ['id'], [Pari::class, 'uplatnica']],
        'izvod'          => ['', 'Извод', 'bank', ['id'], [Pari::class, 'izvod']],
        'izvodi'         => ['Банка и благајна', 'Банкарски изводи', 'bank', ['from', 'to', 'ids?'], [Pari::class, 'izvodi']],
        'banka-promet'   => ['Банка и благајна', 'Промет и салдо по банкарски сметки', 'bank', ['from', 'to'], [Pari::class, 'banki']],
        'nalozi'         => ['Банка и благајна', 'Налози за плаќање', 'payment_orders', ['from', 'to', 'ids?'], [Pari::class, 'nalozi']],
        'kursna'         => ['Банка и благајна', 'Курсна листа', 'bank', ['date'], [Pari::class, 'kursna']],
        'kursni-razliki' => ['Банка и благајна', 'Пресметка на курсни разлики', 'bank', ['date'], [Pari::class, 'kursni']],

        'sredstva'       => ['Средства', 'Регистар на основни средства', 'fixed_assets', ['date'], [Sredstva::class, 'registar']],
        'amortizacija'   => ['Средства', 'Пресметка на амортизација', 'fixed_assets', ['id'], [Sredstva::class, 'amortizacija']],
        'sredstva-popis' => ['Средства', 'Пописна листа на средства', 'fixed_assets', ['date'], [Sredstva::class, 'popis']],
        'siten'          => ['Средства', 'Ситен инвентар во употреба', 'fixed_assets', ['date'], [Sredstva::class, 'siten']],
        'sredstvo'       => ['', 'Картон на средство', 'fixed_assets', ['id'], [Sredstva::class, 'karton']],

        'plata'          => ['Плати', 'Рекапитулар на плата', 'payroll', ['id'], [PlatiIzvestai::class, 'rekapitular']],
        'listici'        => ['Плати', 'Платни листи', 'payroll', ['id'], [PlatiIzvestai::class, 'listici']],
        'plata-isplata'  => ['Плати', 'Список за исплата', 'payroll', ['id'], [PlatiIzvestai::class, 'isplata']],
        'plata-godina'   => ['Плати', 'Годишен преглед по вработен', 'payroll', ['year'], [PlatiIzvestai::class, 'godishen']],

        'bs'             => ['Годишна сметка', 'Биланс на состојба', 'closing', ['year'], [Godisna::class, 'bs']],
        'bu'             => ['Годишна сметка', 'Биланс на успех', 'closing', ['year'], [Godisna::class, 'bu']],
        'de'             => ['Годишна сметка', 'Државна евиденција (ДЕ)', 'closing', ['year'], [Godisna::class, 'de']],
        'spd'            => ['Годишна сметка', 'СПД — приходи по дејности', 'closing', ['year'], [Godisna::class, 'spd']],
        'beleski'        => ['Годишна сметка', 'Белешки кон финансиските извештаи', 'closing', ['year'], [Godisna::class, 'beleski']],
        'db'             => ['Годишна сметка', 'Даночен биланс (ДБ)', 'closing', ['year'], [Godisna::class, 'db']],
        'dbvp'           => ['Годишна сметка', 'Даночен биланс на вкупен приход (ДБ-ВП)', 'closing', ['year'], [Godisna::class, 'dbvp']],
        'akontacija'     => ['Годишна сметка', 'Месечна аконтација на данок на добивка', 'closing', ['year'], [Godisna::class, 'akontacija']],
    ];
}
