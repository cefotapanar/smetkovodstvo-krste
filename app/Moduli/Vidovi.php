<?php

namespace App\Moduli;

/**
 * Видовите документи — исти за рачен внес и за документ од ЕРП-от.
 *
 * grupa: екранот на кој се гледа; nalog: видот на налогот; stavki: кои
 * категории ставки смее да има (`code`) — од нив се гради паѓачкиот список.
 */
final class Vidovi
{
    public const GRUPI = [
        'prodazba' => ['Излезни фактури', 'invoices'],
        'nabavka'  => ['Влезни фактури', 'invoices'],
        'zaliha'   => ['Материјално', 'stock_docs'],
        'presmetki' => ['Трошоци и пресметки', 'settlements'],
    ];

    public const SITE = [
        'sales_invoice'   => ['Излезна фактура', 'prodazba', 'ИФ', ['goods', 'service', 'product', 'asset', 'other', 'advance']],
        'sales_credit'    => ['Книжно одобрение (дадено)', 'prodazba', 'ИФ', ['goods', 'service', 'product', 'asset', 'other']],
        'sales_advance'   => ['Авансна фактура (издадена)', 'prodazba', 'ИФ', ['advance']],
        'purchase_invoice' => ['Влезна фактура', 'nabavka', 'ВФ', ['goods', 'dependent', 'service', 'expense', 'material', 'asset', 'duty', 'vat_import', 'advance']],
        'purchase_credit' => ['Книжно одобрение (примено)', 'nabavka', 'ВФ', ['goods', 'dependent', 'expense', 'service', 'material', 'asset']],
        'purchase_advance' => ['Авансна фактура (примена)', 'nabavka', 'ВФ', ['advance']],
        'customs'         => ['Царинска декларација (ЕЦД)', 'nabavka', 'ВФ', ['duty', 'vat_import']],
        'receipt'         => ['Приемница (калкулација)', 'zaliha', 'КЛ', ['goods', 'material', 'product']],
        'transfer'        => ['Пренос меѓу магацини (ПЛТ)', 'zaliha', 'КЛ', ['to_retail', 'from_retail']],
        'price_change'    => ['Нивелација на цени', 'zaliha', 'КЛ', ['change']],
        'retail_day'      => ['Дневен пазар', 'zaliha', 'МП', ['sale']],
        'stock_count'     => ['Попис — вишок и кусок', 'zaliha', 'КЛ', ['surplus', 'shortage', 'shortage_vat']],
        'work_order'      => ['Работен налог (производство)', 'zaliha', 'КЛ', ['consumed', 'produced']],
        'issue'           => ['Излез од залиха (раздолжување)', 'zaliha', 'КЛ', ['goods', 'product', 'material']],
        'compensation'    => ['Компензација', 'presmetki', 'КП', ['free']],
        'cession'         => ['Цесија (отстапување побарување)', 'presmetki', 'КП', ['free']],
        'assignation'     => ['Асигнација (упатување)', 'presmetki', 'КП', ['free']],
        'debt_takeover'   => ['Преземање на долг', 'presmetki', 'КП', ['free']],
        'interest'        => ['Камата', 'presmetki', 'КР', ['free']],
        'write_off'       => ['Отпис на побарување или обврска', 'presmetki', 'КП', ['free']],
        'expense'         => ['Трошок без фактура', 'presmetki', 'РН', ['free']],
        'free'            => ['Друга пресметка', 'presmetki', 'КП', ['free']],
    ];

    public const STAVKI = [
        'goods' => 'Стоки', 'service' => 'Услуги', 'product' => 'Производи', 'asset' => 'Основно средство',
        'other' => 'Останато', 'advance' => 'Аванс', 'dependent' => 'Зависен трошок', 'expense' => 'Трошок',
        'material' => 'Материјали', 'duty' => 'Царина и давачки', 'vat_import' => 'ДДВ при увоз',
        'to_retail' => 'Во продавница', 'from_retail' => 'Од продавница', 'change' => 'Промена на цена', 'sale' => 'Продажба',
        'surplus' => 'Вишок', 'shortage' => 'Кусок', 'shortage_vat' => 'ДДВ на кусок', 'consumed' => 'Потрошено',
        'produced' => 'Произведено', 'free' => 'Ставка', Raspored::NEMA => 'За распоредување', 'rounding' => 'Заокружување',
    ];

    public static function label(string $kind): string
    {
        return self::SITE[$kind][0] ?? $kind;
    }

    /** Како `label`, но сторно фактурата (ист вид, негативен износ) се кажува со име — инаку изгледа како обична. */
    public static function ime(\App\Models\Document $d): string
    {
        return match (true) {
            (float) $d->total >= 0          => self::label($d->kind),
            $d->kind === 'sales_invoice'    => 'Сторно на излезна фактура',
            $d->kind === 'purchase_invoice' => 'Сторно на влезна фактура',
            default                         => self::label($d->kind),
        };
    }

    public static function grupa(string $kind): string
    {
        return self::SITE[$kind][1];
    }

    /** @return list<string> видовите во групата */
    public static function vo(string $grupa): array
    {
        return array_keys(array_filter(self::SITE, fn ($v) => $v[1] === $grupa));
    }
}
