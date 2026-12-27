<?php

/*
 | Пакети за ажурирање на Windows програмата — види App\Support\Paketi.
 |
 | Тука стои само ОТПЕЧАТОКОТ (SHA-256) на клучот; самиот клуч е во .env кај
 | развивачот и `lokalna-app/build.py` го чита оттаму. Клучот е 48 случајни
 | бајти, па од отпечатокот не може да се погоди. Празно = објавата е заклучена.
 */

return [
    'kluc_sha256' => env('PAKETI_KLUC_SHA256', 'e90d9d9c33bd3c4f23daaf02c47cca7a8e918e52d4d2a2f1b71763ba36b677d0'),

    // Вон public и вон git; објавата на кодот на Netcup не ја допира `storage`.
    'koren' => storage_path('paketi'),
];
