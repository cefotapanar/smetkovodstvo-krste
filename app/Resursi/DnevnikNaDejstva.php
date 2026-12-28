<?php

namespace App\Resursi;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class DnevnikNaDejstva extends Resurs
{
    public string $permission = 'audit';

    public string $model = AuditLog::class;

    private const DEJSTVA = ['post' => 'книжење', 'post-day' => 'книжење на ден', 'storno' => 'сторно', 'import' => 'увоз', 'check' => 'проверка', 'ignore' => 'не се книжи', 'restore' => 'вратено', 'return' => 'вратено во Крсте',
        'set' => 'конто во шема', 'fetch' => 'преземање', 'sent' => 'пратено во банка', 'unsent' => 'вратено од пратено', 'from-open' => 'налози од обврски', 'from-payroll' => 'налози од плата',
        'from-vat' => 'налог од ДДВ', 'confirm' => 'потврда', 'dispose' => 'отуѓување', 'lock' => 'заклучување', 'unlock' => 'ОТКЛУЧУВАЊЕ'];

    private const SHTO = ['journal' => 'Налог', 'periods' => 'Месец', 'invoices-out' => 'Излезни фактури', 'invoices-in' => 'Влезни фактури', 'stock-docs' => 'Материјално', 'settlements' => 'Компензации', 'inbox' => 'Сандаче',
        'bank-accounts' => 'Банкарски сметки', 'bank-statements' => 'Изводи', 'bank-rules' => 'Правила за изводи', 'cash-desks' => 'Благајни', 'cash-vouchers' => 'Благајна', 'rates' => 'Курсна листа',
        'payment-orders' => 'Налози за плаќање', 'fixed-assets' => 'Основни средства', 'small-inventory' => 'Ситен инвентар', 'depreciation-runs' => 'Амортизација', 'employees' => 'Вработени', 'payrolls' => 'Плати',
        'parameters' => 'Параметри', 'tax-codes' => 'Даночни шифри', 'posting-accounts' => 'Шеми', 'filings' => 'Поднесени', 'ddv04' => 'ДДВ-04', 'bs' => 'Биланс на состојба', 'bu' => 'Биланс на успех', 'de' => 'ДЕ', 'db' => 'ДБ',
        'dbvp' => 'ДБ-ВП', 'users' => 'Корисници', 'roles' => 'Улоги', 'firms' => 'Фирми', 'system' => 'Систем', 'closing_tax' => 'Данок на добивка', 'closing' => 'Резултат', 'opening' => 'Почетна состојба', 'transfer' => 'Пренос на резултат'];

    public bool $canCreate = false;

    public bool $canDelete = false;

    public function query(Request $r): Builder
    {
        return parent::query($r)->with('user');
    }

    public function filter(Builder $q, Request $r): Builder
    {
        $r->validate(['from' => $this->date(), 'to' => $this->date()]);

        return $q->when($r->query('from'), fn ($b, $v) => $b->where('created_at', '>=', $v))->when($r->query('to'), fn ($b, $v) => $b->where('created_at', '<=', $v.' 23:59:59'))
            ->when($r->query('user_id'), fn ($b, $v) => $b->where('user_id', (int) $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => $w->where('summary', 'like', "%$v%")->orWhere('action', 'like', "%$v%")->orWhere('subject', 'like', "%$v%")))->orderByDesc('id');
    }

    public function rules(Request $r, ?Model $m): array
    {
        abort(404);
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'at' => $m->created_at?->format('Y-m-d H:i:s'), 'user' => $m->user?->name, 'action' => self::DEJSTVA[$m->action] ?? $m->action, 'subject' => self::SHTO[$m->subject] ?? $m->subject, 'subject_id' => $m->subject_id, 'summary' => $m->summary, 'data' => $m->data, 'ip' => $m->ip];
    }
}
