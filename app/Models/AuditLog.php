<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Дневник на дејства: кој, кога, што. Само се додава. */
class AuditLog extends Model
{
    use BelongsToFirm;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['data' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Никогаш не фрла: дневник што паѓа не смее да запре книжење. */
    public static function note(string $action, ?string $subject = null, ?int $id = null, ?string $summary = null, ?array $data = null): void
    {
        try {
            self::create([
                'firm_id' => Firm::current()?->id, 'user_id' => auth()->id(), 'action' => $action,
                'subject' => $subject, 'subject_id' => $id, 'summary' => $summary === null ? null : mb_substr($summary, 0, 500),
                'data' => $data, 'ip' => request()?->ip(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
