<?php

namespace App\Projekt;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ПРИВРЕМЕНО — ставка на работната табла (прашање, одлука, белешка). */
class ProjectItem extends Model
{
    public const SIDES = ['owner' => 'Сопственик', 'accountant' => 'Сметководител'];

    public const KINDS = ['question' => 'Прашање', 'decision' => 'Одлука', 'note' => 'Белешка'];

    protected $fillable = [
        'key', 'side', 'kind', 'phase', 'title', 'body', 'status', 'decision',
        'decided_by', 'decided_by_name', 'decided_at', 'created_by', 'sort',
    ];

    protected $casts = ['decided_at' => 'datetime'];

    public function comments(): HasMany
    {
        return $this->hasMany(ProjectComment::class)->orderBy('created_at')->orderBy('id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDecided(): bool
    {
        return $this->status === 'decided';
    }

    /**
     * Како работи програмата сега — тоа што го запишува „✔ Потврди“. Стои во кодот, не во
     * табелата: текстот се менува заедно со однесувањето што го опишува.
     */
    public function predlog(): ?string
    {
        static $site = null;
        $site ??= array_column(require ProjectSync::file(), 'predlog', 'key');

        return $this->key === null ? null : ($site[$this->key] ?? null);
    }

    /** Одговор со свој текст; без текст = потврда на предлогот. */
    public function odgovori(User $user, ?string $body): void
    {
        $body = trim((string) $body);
        if ($body === '' && $this->predlog() === null) {
            throw ValidationException::withMessages(['body' => 'Напишете го одговорот.']);
        }
        $this->update([
            'status' => 'decided', 'decision' => $body !== '' ? $body : 'Потврдено: '.$this->predlog(),
            'decided_by' => $user->id, 'decided_by_name' => null, 'decided_at' => now(),
        ]);
    }

    /** Старата одлука не се губи — останува како коментар, за да се знае што било. */
    public function otvoriPak(User $user): void
    {
        DB::transaction(function () use ($user) {
            if ($this->decision) {
                $this->comments()->create([
                    'user_id' => $user->id,
                    'body'    => 'Отворено одново. Претходна одлука ('.($this->deciderName() ?? '—').', '.$this->decided_at?->format('d.m.Y').'): '.$this->decision,
                ]);
            }
            $this->update(['status' => 'open', 'decision' => null, 'decided_by' => null, 'decided_by_name' => null, 'decided_at' => null]);
        });
    }

    /** Кој одлучил — корисник од страницата или „во разговор“ (ставка од кодот). */
    public function deciderName(): ?string
    {
        return $this->decider?->name ?? $this->decided_by_name;
    }
}
