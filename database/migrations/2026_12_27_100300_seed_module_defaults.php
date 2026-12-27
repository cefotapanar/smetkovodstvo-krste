<?php

use App\Models\Firm;
use App\Models\Role;
use App\Moduli\FirmDefaults;
use App\Moduli\LawData;
use App\Support\LedgerGuard;
use Illuminate\Database\Migrations\Migration;

/*
 | Законските податоци (даночни шифри, стапки, амортизациони групи) и почетните
 | поставки за постоечките фирми; тригерите одново — сега ги чуваат и ДДВ записите.
 */
return new class extends Migration
{
    public function up(): void
    {
        LawData::ensure();
        Firm::query()->each(fn (Firm $f) => FirmDefaults::ensure($f));
        LedgerGuard::install();

        // Улога што книжи налози ги добива и новите модули — инаку по ажурирањето
        // сметководителот би гледал празно мени додека некој не ги означи рачно.
        $novi = ['invoices', 'stock_docs', 'settlements', 'bank', 'cash', 'payment_orders', 'payroll', 'setup', 'audit'];
        foreach (Role::all() as $r) {
            $p = (array) $r->permissions;
            if (in_array('journal.write', $p, true)) {
                $zapis = array_map(fn ($k) => $k.'.write', array_filter($novi, Role::supportsWrite(...)));
                $r->update(['permissions' => array_values(array_unique(array_merge($p, $novi, $zapis)))]);
            }
        }
    }

    public function down(): void
    {
        LedgerGuard::uninstall();
    }
};
