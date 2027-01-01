<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\ErpConnection;
use App\Models\ExchangeRate;
use App\Models\Partner;
use App\Models\TaxCode;
use App\Moduli\Naplata;
use App\Support\Mt940Parser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Девизи од Крсте: откуп од денарската, девизен извод во обликот на НЛБ, фактура платена со картичка. */
class DevizenKrsteTest extends TestCase
{
    use RefreshDatabase;

    private const DEN = '210064531010119';

    private const DEV = '71910000-978-0000000000001';

    private $f;

    private $u;

    private array $izvodi = [];

    private array $fajlovi = [];

    private array $zamel = ['id' => 81, 'name' => 'ZAMEL Sp. z o.o.', 'tax_id' => 'PL1', 'country' => 'PL'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 12:00:00');
        [$this->f, $this->u] = $this->ledgerFirm();
        foreach (['2027-01-05' => 61.5, '2027-01-10' => 61.6, '2027-01-12' => 61.7, '2026-12-16' => 61.5] as $d => $k) {
            ExchangeRate::create(['date' => $d, 'currency' => 'EUR', 'rate' => $k, 'source' => 'nbrm']);
        }
        ErpConnection::create(['firm_id' => $this->f->id, 'url' => 'https://erp.proba', 'token' => 'sk_tocen']);
        Http::fake(function (Request $r) {
            $pat = parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                (bool) preg_match('~/bank-statements/(take|book|unbook)$~', $pat) => Http::response(['data' => array_map(fn ($x) => ['id' => $x['id'], 'ok' => true, 'message' => null], $r['documents'])]),
                (bool) preg_match('~/bank-statements/(\d+)/file$~', $pat, $m) => Http::response($this->fajlovi[$m[1]]),
                str_ends_with($pat, '/bank-statements') => Http::response(['next' => null, 'data' => array_values($this->izvodi)]),
                str_ends_with($pat, '/customers') => Http::response(['next' => null, 'data' => [$this->zamel + ['used' => true]]]),
                str_ends_with($pat, '/items') => Http::response(['data' => [], 'next' => null]),
                default => Http::response(['message' => 'нема'], 404),
            };
        });
    }

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    /** @param list<array{0: string, 1: float, 2: array}> $stavki насока, износ, што знае Крсте */
    private function izvod(int $id, string $den, string $valuta, array $stavki): void
    {
        $d6 = str_replace('-', '', substr($den, 2));
        $pari = fn (float $x) => number_format($x, 2, ',', '');
        $dev = $valuta !== 'MKD';
        $t = "{1:F01NLB}{2:I940}{4:\r\n:20:1\r\n:25:".($dev ? self::DEV : self::DEN)."\r\n:28C:0{$id}".($dev ? '/1' : '')."\r\n:60F:C{$d6}{$valuta}".$pari(100000)."\r\n";
        $kraj = 100000;
        $linii = [];
        foreach ($stavki as $n => [$dc, $iznos, $l]) {
            $kraj += $dc === 'C' ? $iznos : -$iznos;
            $t .= $dev ? ":61:{$d6}{$dc}R".$pari($iznos)."NTRF2027001/978/00{$n}//145000{$n}\r\n"
                : ":61:{$d6}".substr($d6, 2).$dc.$pari($iznos)."NMSC//R{$n}\r\n:86:/BENM/1/BNAME/{$l['ime']}/PRPD/{$l['opis']}/CODE/{$l['code']}\r\n";
            if ($iznos > 0) {
                $linii[] = ['n' => $n, 'in' => $dc === 'C' ? $iznos : 0, 'out' => $dc === 'D' ? $iznos : 0, 'partner' => null, 'purpose' => null, 'documents' => []];
                $linii[array_key_last($linii)] = array_diff_key($l, ['ime' => 1, 'opis' => 1]) + end($linii);
            }
        }
        $t .= ":62F:C{$d6}{$valuta}".$pari($kraj)."\r\n-}\r\n";
        $this->fajlovi[$id] = $t;
        $this->izvodi[$id] = ['id' => $id, 'number' => (string) $id, 'date' => $den, 'account' => preg_replace('/\D/', '', $dev ? self::DEV : self::DEN), 'currency' => $valuta, 'opening' => 0, 'closing' => 0, 'hash' => 'h',
            'file' => ['name' => "$id.txt", 'sha256' => hash('sha256', $t), 'size' => 1], 'lines' => $linii];
    }

    private function prezemi(string $st = 'new'): void
    {
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->api('POST', 'krste/bank_statement/import', ['status' => $st])->assertOk()->assertJsonPath('errors', []);
    }

    private function knizi(int $broj): void
    {
        $this->api('POST', 'r/bank-statements/'.BankStatement::where('number', (string) $broj)->value('id').'/post')->assertOk();
    }

    private function faktura(string $broj, float $iznos): int
    {
        $p = Partner::where('erp_customer_id', 81)->value('id');
        $id = $this->api('POST', 'r/invoices-in', ['kind' => 'purchase_invoice', 'number' => $broj, 'date' => '2027-01-05', 'partner_id' => $p, 'currency' => 'EUR',
            'rows' => [['code' => 'goods', 'base' => $iznos, 'tax_code_id' => TaxCode::where('code', 'В00')->value('id')]]])->assertCreated()->json('data.id');
        $this->api('POST', "r/invoices-in/$id/post")->assertOk();

        return $p;
    }

    private function saldo(string $konto): float
    {
        $r = collect($this->api('GET', 'reports/trial-balance?from=2027-01-01&to=2027-12-31')->json('rows'))->firstWhere('code', $konto);

        return round((float) ($r['balance_debit'] ?? 0) - (float) ($r['balance_credit'] ?? 0), 2);
    }

    private function konta(int $broj): array
    {
        return BankStatement::where('number', (string) $broj)->sole()->rows()->with('account')->get()->map(fn ($r) => [$r->account?->code, $r->direction, (float) $r->amount, $r->doc_number, $r->fc_amount === null ? null : (float) $r->fc_amount])->all();
    }

    private function dok(string $broj, float $iznos, array $jos = []): array
    {
        return $jos + ['kind' => 'purchase_invoice', 'id' => 5, 'number' => $broj, 'amount' => $iznos];
    }

    public function test_oblikot_na_nlb_za_devizna_smetka(): void
    {
        $this->izvod(28, '2027-01-10', 'EUR', [['C', 280, []], ['D', 0, []], ['D', 280, []]]);
        $i = (new Mt940Parser)->parse($this->fajlovi[28])[0];
        $this->assertSame(['28', '719100009780000000000001', 'EUR', 100000.0], [$i['izvod_broj'], $i['account'], $i['currency'], $i['closing']]);
        $this->assertSame([['C', 280.0, null, '1450000'], ['D', 0.0, null, '1450001'], ['D', 280.0, null, '1450002']], array_map(fn ($e) => [$e['dc'], $e['amount'], $e['cp_account'], $e['bank_ref']], $i['entries']));
        // Сторно на банката останува сторно, со и без буквата.
        foreach (['RD' => 'C', 'RC' => 'D', 'RDR' => 'C', 'DR' => 'D', 'DD' => 'D', 'CD' => 'C'] as $oznaka => $dc) {
            $x = (new Mt940Parser)->parse("{1:F}{4:\n:25:1\n:28C:1\n:61:270110{$oznaka}5,00NTRF//X\n-}")[0]['entries'];
            $this->assertSame($dc, $x[0]['dc'], $oznaka);
        }
    }

    public function test_otkup_pa_plakjanje_od_deviznata(): void
    {
        $this->izvod(5, '2027-01-10', 'MKD', [['D', 17304, ['ime' => 'НЛБ', 'opis' => 'Купопродажба на девизи', 'code' => 'FREX', 'purpose' => 'fx_purchase', 'currency' => 'EUR', 'currency_amount' => 280]], ['D', 620, ['ime' => 'НЛБ', 'opis' => 'Провизија', 'code' => 'FEES', 'purpose' => 'bank_fee']]]);
        $this->izvod(28, '2027-01-10', 'EUR', [['C', 280, ['purpose' => 'fx_purchase']], ['D', 0, []], ['D', 280, ['partner' => $this->zamel, 'documents' => [$this->dok('ZK1', 280)]]]]);
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->assertStringContainsString('ќе се додаде сама', collect($this->api('GET', 'krste/bank_statement')->json('data'))->firstWhere('external_id', 28)['note']);
        $this->prezemi();
        $this->assertSame([['101', 'out', 17304.0, null, null], ['446', 'out', 620.0, null, null]], $this->konta(5));
        $this->assertSame([['101', 'in', 280.0, null, null], ['221', 'out', 280.0, 'ZK1', null]], $this->konta(28));
        $ba = BankAccount::with('account')->where('currency', 'EUR')->sole();
        $this->assertSame(['719100009780000000000001', '103', 'Девизна сметка EUR'], [$ba->number, $ba->account->code, $ba->name]);

        // Салдата и датотеката се поклопуваат и без ставката од 0,00; изводот може да се зачува без промена.
        $s = $this->api('GET', 'r/bank-statements/'.BankStatement::where('number', '28')->value('id'))->json('data');
        $this->assertSame([0, [0, 1]], [(int) $s['difference'], array_column($s['rows'], 'bank_line')]);
        $this->api('PUT', "r/bank-statements/{$s['id']}", ['rows' => array_map(fn ($r) => array_filter($r, fn ($x) => $x !== null), $s['rows'])] + array_intersect_key($s, array_flip(['bank_account_id', 'number', 'date', 'opening', 'closing'])))->assertOk();

        $p = $this->faktura('ZK1', 280);
        $this->knizi(5);
        $this->knizi(28);
        $this->assertSame([], $this->api('GET', "lookup/open-items?partner_id=$p")->json('data'));
        // 280 × (61,60 − 61,50) = 28 на фактурата; 17.304 − 280 × 61,60 = 56 на откупот; 620 е провизија.
        $this->assertEquals([0, 0, 0, 84, 620], [$this->saldo('101'), $this->saldo('221'), $this->saldo('103'), $this->saldo('475'), $this->saldo('446')]);
        $this->assertSame([], Naplata::kursniRazliki($this->f, '2027-01-12'));
        $z = collect($this->api('GET', 'closing/month?year=2027&month=1')->json('data') ?? [])->firstWhere('step', 'bank_'.$ba->id);
        $this->assertNotNull($z);
        $this->assertSame('Книги 0,00, извод 100.000,00 EUR', $z['note']);      // почетната состојба уште ја нема
    }

    public function test_faktura_vo_evra_platena_so_kartichka(): void
    {
        // Банката зела 17.250; по курсот на фактурата (61,50) тоа е 17.220 — остатокот од 30 е нејзиниот курс, не аванс.
        $l = ['ime' => 'НЛБ', 'opis' => 'MBDP: ZAMEL', 'code' => '', 'partner' => $this->zamel, 'documents' => [$this->dok('ZK2', 17220, ['currency' => 'EUR', 'currency_amount' => 280])]];
        $this->izvod(6, '2027-01-10', 'MKD', [['D', 17250, $l]]);
        $this->prezemi();
        $this->assertSame([['221', 'out', 17250.0, 'ZK2', 280.0]], $this->konta(6));
        $p = $this->faktura('ZK2', 280);

        // Измена од програма што валутата не ја враќа: останува. Поделена: сразмерно.
        $s = $this->api('GET', 'r/bank-statements/'.BankStatement::where('number', '6')->value('id'))->json('data');
        $glava = array_intersect_key($s, array_flip(['bank_account_id', 'number', 'date', 'opening', 'closing']));
        $r = array_filter(array_diff_key($s['rows'][0], ['currency' => 1, 'fc_amount' => 1]), fn ($x) => $x !== null);
        $this->api('PUT', "r/bank-statements/{$s['id']}", $glava + ['rows' => [['amount' => 8625] + $r, array_diff_key(['amount' => 8625] + $r, ['partner_id' => 1, 'doc_number' => 1])]])->assertOk();
        $this->assertSame([140.0, null], array_column($this->konta(6), 4));
        $this->api('PUT', "r/bank-statements/{$s['id']}", $glava + ['rows' => [$r]])->assertOk();
        $this->assertSame([280.0], array_column($this->konta(6), 4));

        $this->knizi(6);
        $this->assertSame([], $this->api('GET', "lookup/open-items?partner_id=$p")->json('data'));
        $this->assertEquals([0, 30], [$this->saldo('221'), $this->saldo('475')]);
        $this->assertSame([], Naplata::kursniRazliki($this->f, '2027-01-12'));
    }

    public function test_kartichka_del_od_fakturata_i_dopolneta_podocna(): void
    {
        $l = ['ime' => 'НЛБ', 'opis' => 'MBDP: ZAMEL', 'code' => '', 'partner' => $this->zamel, 'documents' => [$this->dok('ZK3', 6150)]];
        $this->izvod(7, '2027-01-10', 'MKD', [['D', 9000, $l]]);
        $this->prezemi();
        $this->assertSame([['221', 'out', 6150.0, 'ZK3', null], ['221', 'out', 2850.0, null, null]], $this->konta(7));

        // Крсте ја дополнило валутата: стигнува со „Сменети“. Остатокот над 3 % не е курс и останува отворен.
        $l['documents'][0] += ['currency' => 'EUR', 'currency_amount' => 100];
        $this->izvod(7, '2027-01-10', 'MKD', [['D', 9000, $l]]);
        $this->prezemi('changed');
        $p = $this->faktura('ZK3', 280);
        $this->assertSame(100.0, $this->konta(7)[0][4]);
        $this->knizi(7);
        $o = collect($this->api('GET', "lookup/open-items?partner_id=$p")->json('data'));
        $this->assertEquals([-180, 2850], [$o->firstWhere('doc_number', 'ZK3')['fc_remaining'], $o->firstWhere('doc_number', null)['remaining']]);
    }

    public function test_otkup_do_2026_e_samoto_plakjanje(): void
    {
        $l = ['ime' => 'НЛБ', 'opis' => 'Купопродажба на девизи', 'code' => 'FREX', 'partner' => $this->zamel, 'documents' => [$this->dok('ZK1', 17220)]];
        $this->izvod(8, '2026-12-16', 'MKD', [['D', 17220, $l]]);
        $this->izvod(9, '2027-01-10', 'MKD', [['D', 17220, $l]]);
        $this->prezemi();
        $this->assertSame(['221', '101'], [$this->konta(8)[0][0], $this->konta(9)[0][0]]);
    }
}
