<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\ClosingStep;
use App\Models\Filing;
use App\Models\Firm;
use App\Moduli\Ddv;
use App\Moduli\Knizi;
use App\Moduli\Naplata;
use App\Moduli\Obrasci;
use App\Moduli\Sandace;
use App\Moduli\Zatvoranje;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ДДВ-04, обрасците на годишната сметка, затворање, курсни разлики и прием од ЕРП. */
class ObrasciController extends ApiController
{
    // ── Обрасци ─────────────────────────────────────────────────────────────

    private function smee(Request $r, string $form, bool $zapis = false): void
    {
        $k = $form === 'ddv04' ? 'vat' : 'closing';
        abort_unless($zapis ? $r->user()->canWrite($k) : $r->user()->hasPermission($k), 403, 'Немате дозвола за овој образец.');
    }

    public function show(Request $r, string $form): JsonResponse
    {
        $this->smee($r, $form);
        [$year, $period] = $this->period($r, $form);

        return response()->json(['data' => Obrasci::presmetaj(Firm::current(), $form, $year, $period),
            'filing' => Filing::where('firm_id', Firm::current()->id)->where('form', $form)->where('year', $year)->where('period', $period)->where('status', 'posted')->latest('id')->first(['id', 'version', 'created_at', 'note'])]);
    }

    private function period(Request $r, string $form): array
    {
        $d = $r->validate(['year' => [$form === 'ddv04' ? 'nullable' : 'required', 'integer', 'between:2000,2100'], 'period' => [$form === 'ddv04' ? 'required' : 'nullable', 'string', 'max:10']], [], ['year' => 'година', 'period' => 'период']);
        if ($form === 'ddv04') {
            Ddv::granici($d['period']);

            return [(int) substr($d['period'], 0, 4), $d['period']];
        }

        return [(int) $d['year'], ''];
    }

    public function set(Request $r, string $form): JsonResponse
    {
        $this->smee($r, $form, true);
        [$year, $period] = $this->period($r, $form);
        $d = $r->validate(['field' => ['required', 'string', 'max:10', Rule::in(array_column(Obrasci::def($form)['fields'], 0))], 'value' => ['nullable', 'numeric'], 'note' => ['nullable', 'string', 'max:255']], [], ['field' => 'поле', 'value' => 'износ']);
        Obrasci::vnesi(Firm::current(), $r->user()->id, $form, $year, $period, $d['field'], isset($d['value']) ? (string) $d['value'] : null, $d['note'] ?? null);
        AuditLog::note('образец', $form, null, "{$year} {$period} поле {$d['field']} = ".($d['value'] ?? 'од книги'));

        return $this->show($r, $form);
    }

    /** Архивирај ја сликата на образецот што е поднесен (без книжење; ДДВ-04 има своја рута). */
    public function file(Request $r, string $form): JsonResponse
    {
        abort_if($form === 'ddv04', 404);
        $this->smee($r, $form, true);
        [$year] = $this->period($r, $form);
        $f = Firm::current();
        $x = Filing::create(['firm_id' => $f->id, 'form' => $form, 'year' => $year, 'period' => '', 'data' => Obrasci::presmetaj($f, $form, $year), 'note' => $r->input('note'), 'created_by' => $r->user()->id, 'app_version' => config('version.number'),
            'version' => 1 + (int) Filing::where('firm_id', $f->id)->where('form', $form)->where('year', $year)->max('version')]);
        AuditLog::note('поднесено', $form, $x->id, (string) $year);

        return response()->json(['message' => 'Архивирано како поднесено, верзија '.$x->version.'.', 'id' => $x->id], 201);
    }

    // ── ДДВ ─────────────────────────────────────────────────────────────────

    public function vatPeriods(Request $r): JsonResponse
    {
        $f = Firm::current();
        $year = (int) $r->query('year', date('Y'));
        $pod = Filing::where('firm_id', $f->id)->where('form', 'ddv04')->where('year', $year)->where('status', 'posted')->with('entry.type')->get()->keyBy('period');

        return response()->json(['data' => array_map(function ($p) use ($f, $pod) {
            [$od, $do] = Ddv::granici($p);
            $x = $pod[$p] ?? null;
            $v = $x ? $x->data : Obrasci::presmetaj($f, 'ddv04', (int) substr($p, 0, 4), $p, false);
            $pol = array_column($v['fields'], 'value', 'field');

            return ['period' => $p, 'from' => $od, 'to' => $do, 'due' => date('Y-m-25', strtotime($do.' +1 day')), 'output' => $pol['20'] ?? 0, 'input' => $pol['29'] ?? 0, 'balance' => $pol['31'] ?? 0, 'filed' => $x !== null,
                'filing_id' => $x?->id, 'filed_at' => $x?->created_at?->format('Y-m-d'), 'entry' => $x?->entry ? ['id' => $x->entry->id, 'label' => $x->entry->label()] : null];
        }, Ddv::periodi($f, $year))]);
    }

    public function vatSubmit(Request $r): JsonResponse
    {
        $d = $r->validate(['period' => ['required', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:255']]);
        $f = Ddv::podnesi(Firm::current(), $r->user(), $d['period'], $d['note'] ?? null);
        AuditLog::note('поднесено', 'ddv04', $f->id, $d['period']);

        return response()->json(['message' => "ДДВ-04 за {$d['period']} е запишана како поднесена. Периодот е затворен за ДДВ.", 'id' => $f->id, 'entry_id' => $f->journal_entry_id], 201);
    }

    // ── Затворање ───────────────────────────────────────────────────────────

    public function month(Request $r): JsonResponse
    {
        $d = $r->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'month' => ['required', 'integer', 'between:1,12']]);

        return response()->json(['data' => Zatvoranje::mesec(Firm::current(), (int) $d['year'], (int) $d['month'])]);
    }

    public function step(Request $r): JsonResponse
    {
        $d = $r->validate(['year' => ['required', 'integer'], 'month' => ['required', 'integer', 'between:0,12'], 'step' => ['required', Rule::in(['review', 'sent'])], 'done' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        ClosingStep::updateOrCreate(['firm_id' => Firm::current()->id, 'year' => $d['year'], 'month' => $d['month'], 'step' => $d['step']], ['done' => $d['done'], 'note' => $d['note'] ?? null, 'user_id' => $r->user()->id]);

        return $this->month($r);
    }

    public function year(Request $r): JsonResponse
    {
        return response()->json(['data' => Zatvoranje::godina(Firm::current(), (int) $r->validate(['year' => ['required', 'integer', 'between:2000,2100']])['year'])]);
    }

    public function yearStep(Request $r, string $step): JsonResponse
    {
        $d = $r->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'preview' => ['nullable', 'boolean']]);
        $f = Firm::current();
        if (! empty($d['preview'])) {
            return response()->json(Knizi::pregled($f, Zatvoranje::stavki($f, $step, (int) $d['year'])));
        }
        $e = Zatvoranje::izvrsi($f, $r->user(), $step, (int) $d['year']);
        AuditLog::note('затворање', $step, $e->id, (string) $d['year']);

        return response()->json(['message' => Zatvoranje::CEKORI[$step].' — прокнижено со '.$e->loadMissing('type')->label().'.', 'entry_id' => $e->id], 201);
    }

    // ── Курсни разлики ──────────────────────────────────────────────────────

    public function fx(Request $r): JsonResponse
    {
        $d = $r->validate(['date' => ['required', 'date_format:Y-m-d'], 'preview' => ['nullable', 'boolean']], [], ['date' => 'датум']);
        if (! empty($d['preview'])) {
            return response()->json(Knizi::pregled(Firm::current(), Naplata::stavkiKursni(Firm::current(), $d['date'])));
        }
        $e = Naplata::kniziKursni(Firm::current(), $r->user(), $d['date']);

        return response()->json(['message' => 'Курсните разлики се прокнижени: '.$e->loadMissing('type')->label().'.', 'entry_id' => $e->id], 201);
    }

    // ── Прием од ЕРП (подготовка — KONEKTOR.md) ─────────────────────────────

    public function primi(Request $r): JsonResponse
    {
        $d = $r->validate(['documents' => ['required', 'array', 'min:1', 'max:200']]);
        $out = [];
        foreach ($d['documents'] as $x) {
            $red = ['kind' => $x['kind'] ?? null, 'external_id' => $x['external_id'] ?? null];
            try {
                $out[] = $red + ['ok' => true] + Sandace::primi(Firm::current(), $r->user(), (array) $x);
            } catch (\Illuminate\Validation\ValidationException|\App\Exceptions\DocumentLocked $e) {
                $out[] = $red + ['ok' => false, 'error' => $e instanceof \App\Exceptions\DocumentLocked ? 'locked' : 'validation', 'message' => $e->getMessage()];
            }
        }
        $ok = count(array_filter($out, fn ($x) => $x['ok']));

        return response()->json(['message' => "Примени: {$ok} од ".count($out).'.', 'data' => $out]);
    }

    public function povleci(Request $r): JsonResponse
    {
        $d = $r->validate(['kind' => ['required', 'string'], 'external_id' => ['required', 'string']]);
        Sandace::povleci(Firm::current(), $d['kind'], $d['external_id']);

        return response()->json(['message' => 'Документот е повлечен.']);
    }

    /** Состојба на документите за ЕРП-от: дали нешто е прокнижено (тогаш таму се заклучува). */
    public function sostojba(Request $r): JsonResponse
    {
        $d = $r->validate(['since' => ['nullable', 'date']]);

        return response()->json(['data' => \App\Models\Document::ofFirm()->where('source', 'erp')->when($d['since'] ?? null, fn ($q, $s) => $q->where('updated_at', '>=', $s))->with('entry.type')->orderBy('updated_at')->limit(1000)->get()
            ->map(fn ($x) => ['kind' => $x->kind, 'external_id' => $x->external_id, 'version' => $x->version, 'status' => $x->status, 'entry' => $x->entry?->label(), 'updated_at' => $x->updated_at?->toIso8601String()])->all()]);
    }
}
