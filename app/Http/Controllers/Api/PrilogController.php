<?php

namespace App\Http\Controllers\Api;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Firm;
use App\Moduli\Izvori;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Прилози (скениран документ, царинска, договор) кон запис. Датотеките се вон
 * јавна папка; телото на барањето е самата датотека, без обвивка.
 */
class PrilogController extends ApiController
{
    /** вид → [табела, дозволи — доволна е една] */
    private const VIDOVI = [
        'journal' => ['journal_entries', ['journal']], 'document' => ['documents', ['invoices', 'stock_docs', 'settlements', 'inbox']], 'statement' => ['bank_statements', ['bank']],
        'cash' => ['cash_vouchers', ['cash']], 'asset' => ['fixed_assets', ['fixed_assets']], 'employee' => ['employees', ['payroll']], 'payroll' => ['payrolls', ['payroll']],
        'filing' => ['filings', ['vat', 'closing']], 'partner' => ['partners', ['partners']],
    ];

    private const DOZVOLENI = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'xml' => 'application/xml', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'txt' => 'text/plain', 'csv' => 'text/csv'];

    private const MAX = 15 * 1048576;

    private function proveri(Request $r, string $tip, int $id, bool $zapis): void
    {
        $v = self::VIDOVI[$tip] ?? abort(404);
        $u = $r->user();
        abort_unless(collect($v[1])->contains(fn ($k) => $zapis ? $u->canWrite($k) : $u->hasPermission($k)), 403, 'Немате дозвола за прилозите на овој запис.');
        abort_unless(DB::table($v[0])->where('id', $id)->where('firm_id', Firm::current()->id)->exists(), 404, 'Записот не постои.');
    }

    private function red(Attachment $a): array
    {
        return ['id' => $a->id, 'name' => $a->name, 'mime' => $a->mime, 'size' => $a->size, 'created_at' => $a->created_at?->format('Y-m-d H:i')];
    }

    public function index(Request $r): JsonResponse
    {
        $d = $r->validate(['owner_type' => ['required', 'string'], 'owner_id' => ['required', 'integer']]);
        $this->proveri($r, $d['owner_type'], (int) $d['owner_id'], false);

        return response()->json(['data' => Attachment::ofFirm()->where('owner_type', $d['owner_type'])->where('owner_id', $d['owner_id'])->orderBy('id')->get()->map($this->red(...))->all()]);
    }

    public function store(Request $r): JsonResponse
    {
        $d = validator($r->query(), ['owner_type' => ['required', 'string'], 'owner_id' => ['required', 'integer'], 'name' => ['required', 'string', 'max:200']])->validate();
        $this->proveri($r, $d['owner_type'], (int) $d['owner_id'], true);
        $ime = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '_', $d['name']));
        $ext = strtolower(pathinfo($ime, PATHINFO_EXTENSION));
        $telo = $r->getContent();
        $greska = match (true) {
            ! isset(self::DOZVOLENI[$ext]) => 'Дозволени се: '.implode(', ', array_keys(self::DOZVOLENI)).'.',
            $telo === ''                   => 'Датотеката е празна.',
            strlen($telo) > self::MAX      => 'Датотеката е поголема од 15 MB.',
            default                        => null,
        };
        if ($greska) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => $greska]);
        }
        $sha = hash('sha256', $telo);
        $firm = Firm::current()->id;
        $pateka = "prilozi/{$firm}/".date('Y')."/{$sha}.{$ext}";
        Storage::disk('local')->put($pateka, $telo);
        $a = Attachment::create(['firm_id' => $firm, 'owner_type' => $d['owner_type'], 'owner_id' => $d['owner_id'], 'name' => $ime, 'mime' => self::DOZVOLENI[$ext], 'size' => strlen($telo), 'sha256' => $sha, 'path' => $pateka, 'created_by' => $r->user()->id]);
        AuditLog::note('прилог', $d['owner_type'], (int) $d['owner_id'], $ime);

        return response()->json(['message' => 'Прикачено.', 'data' => $this->red($a)], 201);
    }

    public function show(Request $r, int $id): StreamedResponse
    {
        $a = Attachment::ofFirm()->findOrFail($id);
        $this->proveri($r, $a->owner_type, $a->owner_id, false);

        return Storage::disk('local')->download($a->path, $a->name, ['Content-Type' => $a->mime]);
    }

    public function destroy(Request $r, int $id): JsonResponse
    {
        $a = Attachment::ofFirm()->findOrFail($id);
        $this->proveri($r, $a->owner_type, $a->owner_id, true);
        // Исправа на прокнижено книжење мора да се чува (ЗТД, 5/10 години).
        $prokniz = match (true) {
            $a->owner_type === 'journal' => DB::table('journal_entries')->where('id', $a->owner_id)->value('status') === 'posted',
            isset(Izvori::TABELI[$a->owner_type]) => DB::table(Izvori::TABELI[$a->owner_type][0])->where('id', $a->owner_id)->value('journal_entry_id') !== null,
            default => false,
        };
        if ($prokniz) {
            throw new \App\Exceptions\DocumentLocked('Прилог на прокнижен документ не се брише — исправите се чуваат по закон.');
        }
        $a->delete();
        // Иста датотека може да е прикачена и на друго место.
        if (! Attachment::where('path', $a->path)->exists()) {
            Storage::disk('local')->delete($a->path);
        }
        AuditLog::note('бришење прилог', $a->owner_type, $a->owner_id, $a->name);

        return response()->json(['message' => 'Прилогот е избришан.']);
    }
}
