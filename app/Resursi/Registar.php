<?php

namespace App\Resursi;

/** Клуч во адресата (`/api/v1/r/<клуч>`) → ресурс. */
final class Registar
{
    public const SITE = [
        'invoices-out'      => [Dokument::class, 'prodazba'],
        'invoices-in'       => [Dokument::class, 'nabavka'],
        'stock-docs'        => [Dokument::class, 'zaliha'],
        'settlements'       => [Dokument::class, 'presmetki'],
        'inbox'             => [Dokument::class, null],
        'bank-accounts'     => [BankarskaSmetka::class],
        'bank-statements'   => [Izvod::class],
        'bank-rules'        => [BankarskoPravilo::class],
        'cash-desks'        => [Blagajni::class],
        'cash-vouchers'     => [BlagajnickiNalog::class],
        'rates'             => [Kurs::class],
        'payment-orders'    => [NalogZaPlakanje::class],
        'fixed-assets'      => [Sredstvo::class, 'asset'],
        'small-inventory'   => [Sredstvo::class, 'small'],
        'depreciation-runs' => [AmortizacijaPresmetka::class],
        'employees'         => [Vraboten::class],
        'payrolls'          => [Plata::class],
        'parameters'        => [Parametar::class],
        'tax-codes'         => [DanocnaSifra::class],
        'posting-accounts'  => [KontoShema::class],
        'filings'           => [Podneseni::class],
        'items'             => [Artikl::class],
        'audit'             => [DnevnikNaDejstva::class],
    ];

    public static function get(string $key): Resurs
    {
        $x = self::SITE[$key];

        return new $x[0](...array_slice($x, 1));
    }
}
