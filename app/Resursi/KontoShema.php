<?php

namespace App\Resursi;

use App\Models\Account;
use App\Models\PostingAccount;
use App\Moduli\Konta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Кое конто се користи за која улога. Празно = предложеното од програмата. */
class KontoShema extends Resurs
{
    public string $permission = 'setup';

    public string $model = PostingAccount::class;

    public array $collectionActions = ['preview-list', 'set'];

    public bool $canCreate = false;

    public bool $canDelete = false;

    public function rules(Request $r, ?Model $m): array
    {
        return [];
    }

    public function row(Model $m): array
    {
        return $m->only(['id', 'kind', 'slot', 'account_code', 'confirmed', 'note']);
    }

    public function allPreviewList(Request $r): array
    {
        $svoi = PostingAccount::where('firm_id', $this->firm()->id)->get()->keyBy(fn ($x) => $x->kind.'.'.$x->slot);
        $konta = Account::where('firm_id', $this->firm()->id)->pluck('name', 'code');
        $out = [];
        foreach (Konta::DEFAULTS as $vid => $slots) {
            foreach ($slots as $slot => [$kod, $natpis, $strana]) {
                $s = $svoi["$vid.$slot"] ?? null;
                $c = $s->account_code ?? $kod;
                $out[] = ['kind' => $vid, 'kind_label' => Konta::VIDOVI[$vid], 'slot' => $slot, 'label' => $natpis, 'side' => $strana, 'default' => $kod, 'account_code' => $c, 'account_name' => $konta[$c] ?? null, 'own' => $s !== null && $s->account_code !== $kod,
                    'confirmed' => (bool) ($s->confirmed ?? false), 'note' => $s?->note];
            }
        }

        return ['data' => $out];
    }

    public function allSet(Request $r): array
    {
        $d = $r->validate(['kind' => ['required', 'string'], 'slot' => ['required', 'string'], 'account_code' => ['nullable', 'string', 'max:8'], 'confirmed' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:255']], [], ['account_code' => 'конто']);
        abort_unless(isset(Konta::DEFAULTS[$d['kind']][$d['slot']]), 404);
        $kod = $d['account_code'] ?? Konta::DEFAULTS[$d['kind']][$d['slot']][0];
        if (! Account::where('firm_id', $this->firm()->id)->where('code', $kod)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['account_code' => "Конто {$kod} го нема во контниот план."]);
        }
        PostingAccount::updateOrCreate(['firm_id' => $this->firm()->id, 'kind' => $d['kind'], 'slot' => $d['slot']], ['account_code' => $kod, 'confirmed' => $d['confirmed'] ?? true, 'note' => $d['note'] ?? null]);

        return ['message' => Konta::DEFAULTS[$d['kind']][$d['slot']][1]." → {$kod}"];
    }
}
