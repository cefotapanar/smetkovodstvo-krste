<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\Document;
use App\Models\ErpConnection;
use App\Models\JournalEntry;
use App\Models\PartnerAccount;
use App\Moduli\Konta;
use App\Moduli\Trosoci;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Трошоците од Крсте: платени од извод (плата, кирија, регрес, картичка) и по вид во влезна фактура. */
class TrosociTest extends TestCase
{
    use RefreshDatabase;

    private const TREZOR = '100000000063095';

    private $f;

    private $u;

    /** @var array<int, array{date: string, rows: list<array>, lines: list<array>}> изводи што ги нуди Крсте */
    private array $izvodi = [];

    private array $fakturi = [];

    private bool $stalenHash = false;

    private const LICE = ['id' => 71, 'name' => 'Закуподавач Проба', 'tax_id' => null, 'country' => 'MK', 'is_person' => true];

    protected function setUp(): void
    {
        parent::setUp();
        [$this->f, $this->u] = $this->ledgerFirm();
        BankAccount::create(['firm_id' => $this->f->id, 'name' => 'НЛБ', 'number' => '210064531010119', 'currency' => 'MKD', 'account_id' => $this->acc($this->f, '100')]);
        ErpConnection::create(['firm_id' => $this->f->id, 'url' => 'https://erp.proba', 'token' => 'sk_tocen']);
        Http::fake(function (Request $r) {
            $pat = parse_url($r->url(), PHP_URL_PATH);
            if (preg_match('~/(take|book)$~', $pat)) {
                return Http::response(['data' => array_map(fn ($d) => ['id' => $d['id'], 'ok' => true, 'message' => null], $r['documents'])]);
            }
            if (preg_match('~/bank-statements/(\d+)/file$~', $pat, $m)) {
                return Http::response($this->mt((int) $m[1]));
            }

            return match (true) {
                str_ends_with($pat, '/bank-statements') => Http::response(['trial' => true, 'next' => null, 'data' => array_map(fn ($i, $id) => ['id' => $id, 'state' => 'ready', 'hash' => $this->stalenHash ? 'ist' : md5(json_encode($i)), 'number' => (string) $id, 'date' => $i['date'],
                    'account' => '210064531010119', 'currency' => 'MKD', 'opening' => 0, 'closing' => 0, 'file' => ['name' => 'x.txt', 'sha256' => hash('sha256', $this->mt($id)), 'size' => 1],
                    'lines' => array_map(fn ($l, $n) => $l + ['n' => $n, 'in' => $i['rows'][$n][0] === 'C' ? $i['rows'][$n][1] : 0, 'out' => $i['rows'][$n][0] === 'D' ? $i['rows'][$n][1] : 0, 'partner' => null, 'purpose' => null, 'documents' => []], $i['lines'], array_keys($i['lines']))], $this->izvodi, array_keys($this->izvodi))]),
                str_ends_with($pat, '/customers') => Http::response(['next' => null, 'data' => [self::LICE + ['used' => true, 'city' => 'Скопје']]]),
                str_ends_with($pat, '/purchase_invoice') => Http::response(['trial' => true, 'next' => null, 'data' => array_map(fn ($x) => $x + ['hash' => md5(json_encode($x))], $this->fakturi)]),
                default => Http::response(['data' => [], 'next' => null, 'trial' => true]),
            };
        });
    }

    /** Извод со измислени ставки: [C|D, износ, име, опис, сметка]. */
    private function mt(int $id): string
    {
        $i = $this->izvodi[$id];
        $pari = fn (float $x) => number_format($x, 2, ',', '');
        $den = substr(str_replace('-', '', $i['date']), 2);
        $saldo = 100000.0;
        $t = ":20:1\r\n:25:210064531010119\r\n:28C:".str_pad((string) $id, 3, '0', STR_PAD_LEFT)."\r\n:60F:C{$den}MKD".$pari($saldo)."\r\n";
        foreach ($i['rows'] as $n => [$dc, $c, $ime, $opis, $sm]) {
            $saldo += $dc === 'C' ? $c : -$c;
            $t .= ":61:{$den}".substr($den, 2)."{$dc}".$pari($c)."NMSC{$sm}//R{$n}\r\n:86:/".($dc === 'C' ? 'ORDP' : 'BENM')."/{$sm}/BNAME/{$ime}/PRPD/{$opis}/CODE/0\r\n";
        }

        return "{1:F01NLB}{2:O940}{4:\r\n{$t}:62F:C{$den}MKD".$pari($saldo)."\r\n-}\r\n";
    }

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    private function uvezi(string $vid = 'bank_statement', string $st = 'new'): array
    {
        $this->api('POST', 'krste/refresh')->assertOk();
        $o = $this->api('POST', "krste/{$vid}/import", ['status' => $st])->assertOk()->json();
        $this->assertSame([], $o['errors']);

        return $o;
    }

    private function trosok(int $id, float $gross, array $x = []): array
    {
        return $x + ['kind' => 'expense', 'id' => $id, 'number' => "ТР-{$id}", 'type' => 'по старо', 'amount' => $gross, 'expense_type' => 'electricity', 'date' => '2026-11-30', 'gross' => $gross];
    }

    private function redovi(BankStatement $s): array
    {
        return $s->rows()->with('account')->get()->map(fn ($r) => [$r->account?->code, $r->direction, (float) $r->amount, $r->partner_id !== null, $r->doc_number])->all();
    }

    private function nalog(?JournalEntry $e): array
    {
        return $e->lines()->with('account')->orderBy('line_no')->get()->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit, $l->partner_id !== null])->all();
    }

    private function saldo(string $konto): float
    {
        return round((float) \DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('e.firm_id', $this->f->id)->where('e.status', 'posted')
            ->where('l.account_id', $this->acc($this->f, $konto))->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) s')->value('s'), 2);
    }

    public function test_trosok_od_izvod_e_svoj_nalog_na_svojot_den_i_se_vraka_so_izvodot(): void
    {
        $this->izvodi[7] = ['date' => '2026-12-28', 'rows' => [['D', 2400, 'Електро Проба', 'сметка за ноември', '300000000000111'], ['D', 590, 'MBDP: PRODAVNICA', 'картичка', '210000000000999']],
            'lines' => [['purpose' => 'expense', 'documents' => [$this->trosok(501, 2400)]], ['purpose' => 'expense', 'documents' => [$this->trosok(502, 590, ['expense_type' => 'other', 'type' => 'Нешто друго'])]]]];
        $this->uvezi();
        $s = BankStatement::sole();
        $this->assertSame([['259', 'out', 2400.0, false, 'ТР-501'], ['259', 'out', 590.0, false, 'ТР-502']], $this->redovi($s));
        [$a, $b] = Document::where('kind', 'expense')->orderBy('external_id')->get()->all();
        $this->assertSame(['2026-11-30', 'Струја и греење · Електро Проба', 'new', null], [substr($a->date, 0, 10), $a->description, $a->status, Trosoci::cheka($a)]);
        $this->assertSame('избери конто', Trosoci::cheka($b));

        // Еден клик: изводот и трошокот што може; другиот чека со причина, а изводот не чека на него.
        $o = $this->api('POST', 'r/bank-statements/-/post', ['ids' => [$s->id]])->assertOk()->assertJsonPath('posted', 1)->json();
        $this->assertStringContainsString('чекаат (1): ТР-502: избери конто', $o['message']);
        $a->refresh();
        $this->assertSame([['403', 2400.0, 0.0, false], ['259', 0.0, 2400.0, false]], $this->nalog($a->entry));
        $this->assertSame('2026-11-30', substr((string) $a->entry->date, 0, 10));
        $this->assertSame([590.0, 2400.0], [$this->saldo('259'), $this->saldo('403')]);
        $z = collect($this->api('GET', 'r/settlements')->json('data'))->keyBy('number');
        $this->assertSame(['избери конто', null], [$z['ТР-502']['erp_note'], $z['ТР-501']['erp_note']]);
        $this->assertSame('избери конто', $this->api('GET', "r/bank-statements/{$s->id}")->json('data.expenses.1.note'));

        // Човекот го избира контото во истиот екран; бројот, видот и врската со изводот остануваат.
        $d = $this->api('GET', "r/settlements/{$b->id}")->json('data');
        $rows = array_map(fn ($r) => array_intersect_key($r, array_flip(['code', 'side', 'base', 'description'])) + ['account_id' => $r['account_id'] ?: $this->acc($this->f, '449')], $d['rows']);
        $this->api('PUT', "r/settlements/{$b->id}", ['kind' => 'free', 'number' => $d['number'], 'date' => $d['date'], 'rows' => $rows, 'updated_at' => $d['updated_at']])->assertOk();
        $this->assertSame('expense', $b->fresh()->kind);
        $this->api('POST', "r/settlements/{$b->id}/post")->assertOk();
        $this->assertSame([0.0, 590.0], [$this->saldo('259'), $this->saldo('449')]);
        $this->api('DELETE', "r/settlements/{$b->id}")->assertStatus(409);

        // Раскнижен извод → и трошоците. Повторно книжење: сè одново, со контото што го избрал човекот.
        $this->api('POST', "journal/{$s->fresh()->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        $this->assertSame(['new', 'new', 0.0, 0.0], [$a->fresh()->status, $b->fresh()->status, $this->saldo('403'), $this->saldo('259')]);
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertOk();
        $this->assertSame([2400.0, 590.0, 0.0], [$this->saldo('403'), $this->saldo('449'), $this->saldo('259')]);

        // Вратен во Крсте: нема извод, нема ни трошок; преземен пак — истото.
        $this->api('POST', "r/bank-statements/{$s->id}/return")->assertOk();
        $this->assertSame([0, 0.0], [Document::where('kind', 'expense')->count(), $this->saldo('403')]);
        $this->uvezi();
        $this->assertSame(2, Document::where('kind', 'expense')->count());
    }

    public function test_kirija_ceka_danok_od_drug_izvod(): void
    {
        $k = fn (float $del, ?float $danok) => ['kind' => 'expense', 'id' => 600, 'number' => 'ТР-600', 'amount' => $del, 'date' => '2026-12-01', 'gross' => 10000, 'expense_type' => null] + ($danok === null ? [] : ['tax' => $danok]);
        $this->izvodi[11] = ['date' => '2026-12-10', 'rows' => [['D', 9100, 'ZAKUPODAVAC PROBA', 'Kirija 910970101226', '300000000000222']], 'lines' => [['purpose' => 'rent', 'partner' => self::LICE, 'documents' => [$k(9100, null)]]]];
        $this->uvezi();
        $s = BankStatement::sole();
        $this->assertSame([['253', 'out', 9100.0, true, 'ТР-600']], $this->redovi($s));
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertOk();
        $d = Document::where('kind', 'expense')->sole();
        $this->assertSame(['new', 9100.0], [$d->status, $this->saldo('253')]);
        $this->assertStringContainsString('чека данок', Trosoci::cheka($d));

        // Следниот извод го носи данокот → трошокот се дополнува и се книжи сам.
        $this->izvodi[12] = ['date' => '2026-12-11', 'rows' => [['D', 900, 'Danok', 'Kirija 910970101226', 'MK07'.self::TREZOR]], 'lines' => [['purpose' => 'rent', 'documents' => [$k(900, 900)]]]];
        $this->uvezi();
        $s2 = BankStatement::where('number', '12')->sole();
        $this->assertSame([['235', 'out', 900.0, false, 'ТР-600']], $this->redovi($s2));
        $this->api('POST', "r/bank-statements/{$s2->id}/post")->assertOk();
        $d->refresh();
        $this->assertSame([['414', 10000.0, 0.0, false], ['253', 0.0, 9100.0, true], ['235', 0.0, 900.0, false]], $this->nalog($d->entry));
        $this->assertSame([0.0, 0.0, 10000.0], [$this->saldo('253'), $this->saldo('235'), $this->saldo('414')]);

        // Раскнижен само вториот: трошокот го плаќа и првиот, па останува.
        $this->api('POST', "journal/{$s2->fresh()->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        $this->assertSame(['posted', 900.0 * -1], [$d->fresh()->status, $this->saldo('235')]);
        $this->api('POST', "journal/{$s->fresh()->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        $this->assertSame(['new', 0.0], [$d->fresh()->status, $this->saldo('414')]);
    }

    public function test_regres_dve_lica_i_brojki_sto_ne_se_sovpagjaat(): void
    {
        $x = ['kind' => 'expense', 'id' => 700, 'number' => 'ТР-700', 'date' => '2026-12-28', 'gross' => 22222, 'tax' => 2222];
        $r = fn (array $d, string $ime, float $c, string $sm = '300000000000333') => [['D', $c, $ime, 'Regres 910970281226', $sm], ['purpose' => 'regres', 'documents' => [$d + $x]]];
        $site = [$r(['amount' => 10000], 'PRV PROBA', 10000), $r(['amount' => 10000], 'VTOR PROBA', 10000), $r(['amount' => 2000], 'Danok', 2000, self::TREZOR)];
        $this->izvodi[21] = ['date' => '2026-12-28', 'rows' => array_column($site, 0), 'lines' => array_column($site, 1)];
        $this->uvezi();
        $s = BankStatement::sole();
        $this->assertSame([['242', 'out', 10000.0, false, 'ТР-700'], ['242', 'out', 10000.0, false, 'ТР-700'], ['235', 'out', 2000.0, false, 'ТР-700']], $this->redovi($s));
        $d = Document::where('kind', 'expense')->sole();
        $this->assertStringContainsString('платено е 22.000,00', Trosoci::cheka($d));
        $this->api('POST', "r/settlements/{$d->id}/post")->assertStatus(422);

        // Поправено во Крсте (бруто 22.000, данок 2.000) → се нуди како сменето и се средува само.
        $x = ['gross' => 22000, 'tax' => 2000] + $x;
        foreach ($this->izvodi[21]['lines'] as $n => &$l) {
            $l['documents'] = [['amount' => [10000, 10000, 2000][$n]] + $x];
        }
        unset($l);
        $this->uvezi('bank_statement', 'changed');
        $this->assertNull(Trosoci::cheka($d->fresh()));
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertOk();
        $this->assertSame([['422', 22000.0, 0.0, false], ['242', 0.0, 20000.0, false], ['235', 0.0, 2000.0, false]], $this->nalog($d->fresh()->entry));
        $this->assertSame([0.0, 0.0], [$this->saldo('242'), $this->saldo('235')]);
    }

    public function test_plata_i_nalogot_od_ujp_e_postar_od_vidot(): void
    {
        $red = fn (string $ime, string $opis, string $vid, string $sm = '300000000000444') => [['D', 100, $ime, $opis, $sm], ['purpose' => $vid, 'partner' => $vid === 'rent' ? self::LICE : null]];
        $site = [$red('VRABOTEN PROBA', 'Plata 910202612', 'payroll'), $red('Penziski', '910202612', 'payroll', self::TREZOR), $red('Zdravstvo', '910202612', 'payroll', self::TREZOR), $red('0.5% dodatno', '910202612', 'payroll', self::TREZOR),
            $red('Vrabotuvanje', '910202612', 'payroll', self::TREZOR), $red('Danok', '910202612', 'payroll', self::TREZOR), $red('NEKOJ', '910970281226', 'payroll'), $red('NEKOJ', '910202612', 'rent'), $red('NEKOJ', 'x', 'other_income'), $red('NEKOJ', 'x', 'nov_vid')];
        $this->izvodi[31] = ['date' => '2026-12-28', 'rows' => array_column($site, 0), 'lines' => array_column($site, 1)];
        $this->uvezi();
        $this->assertSame(['240', '2340', '2341', '2342', '2343', '2344', null, null, null, null], array_column($this->redovi(BankStatement::sole()), 0));
        $this->assertSame(0, Document::where('kind', 'expense')->count());
    }

    public function test_ist_trosok_so_drug_iznos_na_vtor_izvod_ne_se_pogoduva(): void
    {
        $i = fn (string $den, float $del, float $gross) => ['date' => $den, 'rows' => [['D', $del, 'Електро', 'дел', '300000000000111']], 'lines' => [['purpose' => 'expense', 'documents' => [$this->trosok(801, $gross, ['amount' => $del])]]]];
        $this->izvodi = [41 => $i('2026-12-01', 1000, 3000), 42 => $i('2026-12-02', 1000, 3500)];
        $this->uvezi();
        $d = Document::where('kind', 'expense')->sole();
        $this->assertSame(3000.0, (float) $d->total);
        $this->assertStringContainsString('3.000,00 и 3.500,00', Trosoci::cheka($d));
        $this->izvodi[42] = $i('2026-12-02', 1000, 3000);
        $this->uvezi('bank_statement', 'changed');
        $this->assertNull(Trosoci::cheka($d->fresh()));
        // Платен во делови: трошокот е цел, неплатеното останува обврска.
        $this->api('POST', 'r/bank-statements/-/post', ['ids' => BankStatement::pluck('id')->all()])->assertJsonPath('posted', 2);
        $this->assertSame([3000.0, -1000.0], [$this->saldo('403'), $this->saldo('259')]);
    }

    public function test_zaklucen_mesec_ne_go_zapira_izvodot(): void
    {
        $this->izvodi[51] = ['date' => '2026-12-05', 'rows' => [['D', 700, 'Вода', 'ноември', '300000000000111']], 'lines' => [['purpose' => 'expense', 'documents' => [$this->trosok(901, 700, ['expense_type' => 'water_waste'])]]]];
        $this->uvezi();
        \App\Models\PeriodLock::create(['firm_id' => $this->f->id, 'locked_to' => '2026-11-30', 'year' => 2026, 'month' => 11, 'user_id' => $this->u->id, 'action' => 'lock']);
        $s = BankStatement::sole();
        $m = $this->api('POST', 'r/bank-statements/-/post', ['ids' => [$s->id]])->assertJsonPath('posted', 1)->json('message');
        $this->assertStringContainsString('Трошоци што чекаат (1)', $m);
        $this->assertSame(['new', 700.0], [Document::where('kind', 'expense')->value('status'), $this->saldo('259')]);
    }

    public function test_ddv_od_fiskalna_smetka(): void
    {
        $d = fn (array $x) => $x + ['vat_rate' => 18, 'receipt_number' => '0045/112', 'receipt_date' => '2026-11-30'];
        $tr = [$this->trosok(1, 1180, $d(['expense_type' => 'materials', 'vat' => 180, 'seller' => ['name' => 'Железар Проба', 'tax_id' => '4030000000001']])), $this->trosok(2, 1180, $d(['expense_type' => 'fuel_car', 'vat' => 180])),
            $this->trosok(3, 7080, $d(['expense_type' => 'materials', 'vat' => 1080])), $this->trosok(4, 1100, $d(['expense_type' => 'office', 'vat' => 100, 'vat_rate' => 10, 'receipt_number' => null])),
            $this->trosok(5, 1000, $d(['expense_type' => 'office', 'vat' => 180])), $this->trosok(6, 6000, $d(['expense_type' => 'materials', 'vat' => 915.25]))];
        $this->izvodi[71] = ['date' => '2027-01-05', 'rows' => array_map(fn ($x) => ['D', $x['gross'], 'MBDP: PROBA', 'картичка', '300000000000111'], $tr), 'lines' => array_map(fn ($x) => ['purpose' => 'expense', 'documents' => [$x]], $tr)];
        $this->uvezi();
        $s = BankStatement::sole();
        $m = $this->api('POST', 'r/bank-statements/-/post', ['ids' => [$s->id]])->assertJsonPath('posted', 1)->json('message');
        $this->assertStringContainsString('ТР-4: нема број на фискалната сметка', $m);
        $this->assertStringContainsString('ТР-5: ДДВ 180,00 не е 18 % од 1.000,00', $m);
        $dok = Document::where('kind', 'expense')->get()->keyBy('external_id');
        // Со одбивка; патничко возило и над 6.000 — цел износ во трошок; точно 6.000 — со одбивка.
        $this->assertSame([['401', 1000.0, 0.0, false], ['1300', 180.0, 0.0, false], ['259', 0.0, 1180.0, false]], $this->nalog($dok[1]->entry));
        $this->assertSame([['403', 1180.0, 0.0, false], ['259', 0.0, 1180.0, false]], $this->nalog($dok[2]->entry));
        $this->assertSame([['401', 7080.0, 0.0, false], ['259', 0.0, 7080.0, false]], $this->nalog($dok[3]->entry));
        $this->assertSame([1095.25, 1180.0], [$this->saldo('1300'), (float) $dok[1]->total]);
        $this->assertSame([2, 1095.25], [\DB::table('vat_entries')->count(), (float) \DB::table('vat_entries')->sum('vat')]);
        $p = \App\Moduli\Ddv::polinja($this->f, '2026-К4');
        $this->assertSame(109525, $p['22']);
        $kuf = json_encode($this->api('GET', 'izvestai/kuf?from=2026-10-01&to=2026-12-31')->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Железар Проба · 4030000000001', $kuf);
        $this->assertStringContainsString('0045', $kuf);

        // Раскнижен → и ДДВ-то се враќа. Човекот го трга ДДВ-то од ставките → нема ни запис за пријавата.
        $this->api('POST', "journal/{$s->fresh()->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        $this->assertSame([0.0, 0], [$this->saldo('1300'), \App\Moduli\Ddv::polinja($this->f, '2026-К4')['22'] ?? 0]);
        $x = $this->api('GET', "r/settlements/{$dok[1]->id}")->json('data');
        $red = fn (string $str, string $k, float $c) => ['code' => 'free', 'side' => $str, 'account_id' => $this->acc($this->f, $k), 'base' => $c];
        $put = ['kind' => 'expense', 'number' => $x['number'], 'date' => $x['date'], 'tax_date' => $x['tax_date']];
        $this->api('PUT', "r/settlements/{$dok[1]->id}", $put + ['updated_at' => $x['updated_at'], 'rows' => [$red('D', '401', 1100), $red('D', '1300', 80), $red('P', '259', 1180)]])->assertOk();
        $this->api('POST', "r/settlements/{$dok[1]->id}/post")->assertStatus(422);
        $this->api('PUT', "r/settlements/{$dok[1]->id}", $put + ['updated_at' => $this->api('GET', "r/settlements/{$dok[1]->id}")->json('data.updated_at'), 'rows' => [$red('D', '401', 1180), $red('P', '259', 1180)]])->assertOk();
        $this->api('POST', "r/settlements/{$dok[1]->id}/post")->assertOk();
        $this->assertSame([0.0, 0], [$this->saldo('1300'), \App\Moduli\Ddv::polinja($this->f, '2026-К4')['22'] ?? 0]);
    }

    /** Во Крсте видот, ДДВ и бројот на сметката се средуваат и по книжењето на изводот — `hash` останува ист. */
    public function test_trosok_dopolnet_vo_krste_po_knizenjeto_na_izvodot(): void
    {
        $d = fn (array $x = []) => $x + ['expense_type' => 'materials', 'vat' => 180, 'vat_rate' => 18, 'receipt_number' => null, 'receipt_date' => '2026-11-30'];
        $this->stalenHash = true;
        $bez = ['expense_type' => 'materials'];
        $stavi = function (array $tr): void {
            $this->izvodi[81] = ['date' => '2026-12-05', 'rows' => array_map(fn ($c) => ['D', $c, 'MBDP: PROBA', 'картичка', '300000000000111'], [1180, 1180, 1180, 500]),
                'lines' => array_map(fn ($x) => ['purpose' => 'expense', 'documents' => $x], $tr)];
        };
        $stavi([[$this->trosok(1, 1180, $d())], [$this->trosok(2, 1180, $bez)], [$this->trosok(3, 1180, $bez)], [$this->trosok(4, 500, $bez)]]);
        $this->uvezi();
        $s = BankStatement::sole();
        $this->assertStringContainsString('ТР-1: нема број', $this->api('POST', 'r/bank-statements/-/post', ['ids' => [$s->id]])->assertJsonPath('posted', 1)->json('message'));
        $dok = fn (int $id) => Document::where('kind', 'expense')->where('external_id', (string) $id)->first();
        $this->assertSame(['new', 'posted', 'posted', 'posted'], [$dok(1)->status, $dok(2)->status, $dok(3)->status, $dok(4)->status]);
        // Контото што тука го избрал човек за непрокнижениот.
        $dok(1)->rows()->where('side', 'D')->orderBy('row_no')->first()->update(['account_id' => $this->acc($this->f, '449')]);

        // 1 го доби бројот; 2 доби ДДВ; 3 е поделен на две стапки (нов трошок); 4 доби број без ДДВ — за книгите ништо.
        $stavi([[$this->trosok(1, 1180, $d(['receipt_number' => '0045/1']))], [$this->trosok(2, 1180, $d(['receipt_number' => '7']))],
            [$this->trosok(31, 590, $d(['vat' => 90, 'receipt_number' => '8'])), $this->trosok(32, 590, $d(['vat' => 53.64, 'vat_rate' => 10, 'receipt_number' => '8']))], [$this->trosok(4, 500, $bez + ['receipt_number' => '9'])]]);
        foreach ([1, 2] as $_) {        // второто освежување не менува ништо
            $o = $this->api('POST', 'krste/refresh')->assertOk()->json();
            $this->assertSame(0, collect($o['kinds'])->firstWhere('key', 'bank_statement')['changed']);
            $this->assertNull(Trosoci::cheka($dok(1)));
            $this->assertStringContainsString('ДДВ за одбивка 0,00 → 180,00, сметка број — → 7', Trosoci::cheka($dok(2)));
            $this->assertStringContainsString('го нема веќе на изводот', Trosoci::cheka($dok(3)));
            $this->assertStringContainsString('го заменува ТР-3', Trosoci::cheka($dok(31)));
            $this->assertNull(Trosoci::cheka($dok(4)));
        }
        $this->assertSame('posted', $s->fresh()->status);
        $this->assertSame([2860.0, 1180.0], [$this->saldo('401'), $this->saldo('259')]);

        $this->api('POST', "r/settlements/{$dok(1)->id}/post")->assertOk();
        $this->assertSame([['449', 1000.0, 0.0, false], ['1300', 180.0, 0.0, false], ['259', 0.0, 1180.0, false]], $this->nalog($dok(1)->entry));
        // Раскнижен → го зема новото; замeнетиот го нема, па новите може.
        $this->api('POST', "r/settlements/{$dok(31)->id}/post")->assertStatus(422);
        foreach ([2, 3] as $n) {
            $this->api('POST', "journal/{$dok($n)->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        }
        $this->assertNull($dok(3));
        $this->assertNull(Trosoci::cheka($dok(2)));
        foreach ([2, 31, 32] as $n) {
            $this->api('POST', "r/settlements/{$dok($n)->id}/post")->assertOk();
        }
        $this->assertSame([0.0, 503.64, 2], [$this->saldo('259'), $this->saldo('1300'), \DB::table('vat_entries')->where('doc_number', '8')->count()]);

        // ДДВ-то тргнато рачно во Крсте: намерно е, без прашања — целиот износ е трошок.
        $stavi([[$this->trosok(1, 1180, $d(['receipt_number' => '0045/1']))], [$this->trosok(2, 1180, $bez)], [$this->trosok(31, 590, $d(['vat' => 90, 'receipt_number' => '8'])), $this->trosok(32, 590, $d(['vat' => 53.64, 'vat_rate' => 10, 'receipt_number' => '8']))], []]);
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->assertStringContainsString('ДДВ за одбивка 180,00 → 0,00', Trosoci::cheka($dok(2)));
        // 4: ставката е прокнижена на обврска, а во Крсте веќе не плаќа трошок → изводот мора пак да се преземе.
        $this->assertStringContainsString('врати го изводот во Крсте', Trosoci::cheka($dok(4)));
        $this->api('POST', "journal/{$dok(2)->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        $this->api('POST', "r/settlements/{$dok(2)->id}/post")->assertOk();
        $this->assertSame([['401', 1180.0, 0.0, false], ['259', 0.0, 1180.0, false]], $this->nalog($dok(2)->entry));
    }

    public function test_fiskalna_za_prijaven_period_odi_vo_periodot_na_izvodot(): void
    {
        \App\Models\Filing::create(['firm_id' => $this->f->id, 'form' => 'ddv04', 'year' => 2026, 'period' => '2026-К4', 'status' => 'posted', 'data' => [], 'version' => 1, 'created_by' => $this->u->id, 'app_version' => 'x']);
        $this->izvodi[72] = ['date' => '2027-01-05', 'rows' => [['D', 118, 'MBDP: PROBA', 'x', '300000000000111']], 'lines' => [['purpose' => 'expense', 'documents' => [$this->trosok(9, 118, ['expense_type' => 'office', 'vat' => 18, 'vat_rate' => 18, 'receipt_number' => '7'])]]]];
        $this->uvezi();
        $this->api('POST', 'r/bank-statements/-/post', ['ids' => [BankStatement::value('id')]])->assertJsonPath('posted', 1);
        $d = Document::where('kind', 'expense')->sole();
        $this->assertSame(['posted', '2026-11-30', '2027-01-05'], [$d->status, substr($d->date, 0, 10), substr((string) \DB::table('vat_entries')->value('tax_date'), 0, 10)]);
    }

    public function test_bankata_ne_stanuva_klient_po_smetka(): void
    {
        $this->izvodi[61] = ['date' => '2026-12-05', 'rows' => [['D', 50, 'НЛБ Банка АД', 'нешто', '210000000000999'], ['D', 60, 'Закуподавач Проба', 'нешто', '300000000000222']], 'lines' => [['partner' => self::LICE], ['partner' => self::LICE]]];
        $this->uvezi();
        $this->assertSame(['300000000000222'], PartnerAccount::pluck('number')->all());
        PartnerAccount::create(['firm_id' => $this->f->id, 'number' => '210000000000999', 'partner_id' => PartnerAccount::value('partner_id')]);       // научена од порано
        $p = \App\Moduli\Banka::predlog($this->f, ['direction' => 'in', 'amount' => 5, 'cp_name' => 'НЛБ Банка АД', 'cp_account' => '210000000000999']);
        $this->assertSame([null, null], [$p['account_id'], $p['partner_id']]);
    }

    public function test_vlezna_faktura_po_vid_trosok(): void
    {
        $fakt = function (int $id, string $zemja, array $rows): void {
            $c = array_sum(array_map(fn ($r) => $r['base'] + $r['vat'], $rows));
            $this->fakturi[$id] = ['id' => $id, 'kind' => 'purchase_invoice', 'state' => 'ready', 'number' => "Ф-{$id}", 'own_number' => "ВФ-{$id}", 'total' => $c, 'date' => '2026-12-05', 'tax_date' => '2026-12-05', 'due_date' => null,
                'partner' => ['id' => 900 + $id, 'name' => "Добавувач {$id}", 'tax_id' => null, 'country' => $zemja], 'currency' => 'MKD', 'rate' => 1, 'description' => '', 'rows' => $rows];
        };
        $r = fn (string $vid, string $opis, float $b, float $v = 0) => ['description' => $opis, 'base' => $b, 'vat' => $v, 'tax_code' => $v ? 'В18' : 'В00', 'expense_type' => $vid];
        $fakt(1, 'MK', [$r('electricity', 'струја', 1000, 180), $r('fuel_car', 'бензин', 1000, 180), $r('purchase_transport', 'превоз', 500, 90), $r('customs_duty', 'царина', 300), $r('asset', 'машина', 2000, 360), $r('other', 'нешто', 10, 1.8), ['code' => 'goods', 'description' => 'стока', 'base' => 100, 'vat' => 18, 'tax_code' => 'В18']]);
        $fakt(2, 'DE', [$r('software', 'hosting', 1000), $r('small_tools', 'alat', 500), $r('repairs', 'servis', 200)]);
        $this->uvezi('purchase_invoice');
        $kako = fn (int $id) => Document::where('external_id', (string) $id)->where('kind', 'purchase_invoice')->sole()->rows()->with('account', 'taxCode')->get()->map(fn ($x) => [$x->code, $x->account?->code, $x->taxCode?->code, (float) $x->vat])->all();
        $this->assertSame([['expense', '403', 'В18', 180.0], ['expense', '403', 'ВБО', 180.0], ['dependent', null, 'В18', 90.0], ['duty', null, 'В00', 0.0], ['asset', null, 'В18', 360.0], ['unset', null, 'В18', 1.8], ['goods', null, 'В18', 18.0]], $kako(1));
        $this->assertSame([['service', '419', 'С18', 180.0], ['expense', '408', 'В00', 0.0], ['unset', null, 'В00', 0.0]], $kako(2));
        $d1 = Document::where('external_id', '1')->where('kind', 'purchase_invoice')->sole();
        $this->assertSame(1700.0, (float) Document::where('external_id', '2')->where('kind', 'purchase_invoice')->value('total'));        // нашиот данок не му се должи на добавувачот

        // Човекот го менува контото на струјата и го решава „Друго“; нова верзија од Крсте не му го гази.
        $redovi = $d1->rows()->get();
        $v18 = \App\Models\TaxCode::where('code', 'В18')->value('id');
        $this->api('POST', "r/invoices-in/{$d1->id}/arrange", ['rows' => [['id' => $redovi[0]->id, 'code' => 'expense', 'account_id' => $this->acc($this->f, '400'), 'tax_code_id' => $v18], ['id' => $redovi[5]->id, 'code' => 'expense', 'account_id' => $this->acc($this->f, '449'), 'tax_code_id' => $v18]]])->assertOk();
        $this->fakturi[1]['due_date'] = '2026-12-31';
        $this->fakturi[1]['rows'][1]['expense_type'] = 'fuel_van';
        $this->uvezi('purchase_invoice', 'changed');
        $this->assertSame([['expense', '400', 'В18', 180.0], ['expense', '403', 'В18', 180.0]], array_slice($kako(1), 0, 2));
        $this->assertSame(['expense', '449', 'В18', 1.8], $kako(1)[5]);

        $this->api('POST', "r/invoices-in/{$d1->id}/post")->assertOk();
        $this->assertSame([1000.0, 1000.0, 10.0], [$this->saldo('400'), $this->saldo('403'), $this->saldo('449')]);
    }

    /** Листата е договор со Крсте: кодот не се брише, а секој вид освен „Друго“ има конто во планот. */
    public function test_listata(): void
    {
        $this->assertCount(31, Trosoci::VIDOVI);
        foreach (array_keys(Trosoci::VIDOVI) as $k) {
            $this->assertNotNull(Trosoci::ime($k), $k);
            $this->assertSame($k === 'other', Trosoci::konto($this->f, $k) === null, $k);
        }
        foreach (Konta::DEFAULTS['trosoci'] as $k => [$kod]) {
            $this->assertTrue(Account::where('firm_id', $this->f->id)->where('code', $kod)->exists(), $k);
        }
        $this->assertNull(Trosoci::konto($this->f, 'nov_kod'));
        $md = file_get_contents(base_path('KONEKTOR.md'));
        foreach (array_keys(Trosoci::VIDOVI) as $k) {
            $this->assertStringContainsString("| `{$k}` |", $md);
        }
        // Шемата: Адри го менува контото за вид, и следниот трошок оди таму.
        $this->api('POST', 'r/posting-accounts/-/set', ['kind' => 'trosoci', 'slot' => 'software', 'account_code' => '448'])->assertOk();
        $this->assertSame($this->acc($this->f, '448'), Trosoci::konto($this->f, 'software'));
    }
}
