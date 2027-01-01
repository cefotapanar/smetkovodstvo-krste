<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\CashDesk;
use App\Models\PartnerAccount;
use App\Models\TaxCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PariTest extends TestCase
{
    use RefreshDatabase;

    private const MT = "{1:F01NLB}{2:O940}{4:\n:20:1\n:25:210064531010119\n:28C:005\n:60F:C260504MKD10000,00\n:61:2605040504C1180,00NMSC210000000000111//R1\n:86:/ORDP/210000000000111/BNAME/Купувач ДОО/PRPD/Фактура Ф-1/CODE/220\n:61:2605040504D120,00NMSC210000000000999//R2\n:86:/BENM/210000000000999/BNAME/НЛБ Банка/PRPD/Провизија/CODE/666\n:62F:C260504MKD11060,00\n-}";

    private $f;

    private $u;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->f, $this->u] = $this->ledgerFirm();
    }

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    private function banka(): int
    {
        return $this->api('POST', 'r/bank-accounts', ['name' => 'НЛБ', 'number' => '210064531010119', 'account_id' => $this->acc($this->f, '100'), 'currency' => 'MKD'])->assertCreated()->json('data.id');
    }

    public function test_izvod_rachen_so_vrzana_faktura(): void
    {
        $p = $this->partner($this->f, 'Купувач');
        $this->entry($this->f, $this->u, [['120', 1180, 0, $p], ['741', 0, 1180]], 'ИФ', '2026-05-01')->assertCreated();
        $lid = $this->api('GET', "lookup/open-items?partner_id=$p")->json('data.0.line_id');
        $b = $this->banka();
        $telo = ['bank_account_id' => $b, 'number' => '1', 'date' => '2026-05-04', 'opening' => 0, 'closing' => 1130, 'rows' => [
            ['direction' => 'in', 'amount' => 1180, 'partner_id' => $p, 'account_id' => $this->acc($this->f, '120'), 'match_line_id' => $lid],
            ['direction' => 'out', 'amount' => 50]]];
        $id = $this->api('POST', 'r/bank-statements', $telo)->assertCreated()->assertJsonPath('data.difference', 0)->json('data.id');
        // Ставка без конто не се книжи.
        $this->api('POST', "r/bank-statements/$id/post")->assertStatus(422);
        $telo['rows'][1]['account_id'] = $this->acc($this->f, '446');
        $this->api('PUT', "r/bank-statements/$id", $telo)->assertOk();
        $this->api('POST', "r/bank-statements/$id/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame([], $this->api('GET', "lookup/open-items?partner_id=$p")->json('data'));
        $tb = collect($this->api('GET', 'reports/trial-balance?from=2026-01-01&to=2026-12-31')->json('rows'))->keyBy('code');
        $this->assertEquals(1130, $tb['100']['balance_debit']);
        $this->assertEquals(50, $tb['446']['balance_debit']);
    }

    public function test_izvod_shto_ne_se_sobira_ne_se_knizi(): void
    {
        $id = $this->api('POST', 'r/bank-statements', ['bank_account_id' => $this->banka(), 'number' => '1', 'date' => '2026-05-04', 'opening' => 0, 'closing' => 999, 'rows' => [
            ['direction' => 'in', 'amount' => 100, 'account_id' => $this->acc($this->f, '900')]]])->assertCreated()->json('data.id');
        $this->api('POST', "r/bank-statements/$id/post")->assertStatus(422);
    }

    public function test_uvoz_mt940(): void
    {
        $this->banka();
        $p = $this->partner($this->f, 'Купувач ДОО');
        $r = $this->api('POST', 'r/bank-statements/-/import', ['raw' => self::MT])->assertOk();
        $this->assertCount(1, $r->json('created'), json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $s = $this->api('GET', 'r/bank-statements/'.$this->api('GET', 'r/bank-statements')->json('data.0.id'))->json('data');
        $this->assertEquals([1180, 120], [$s['in'], $s['out']]);
        $this->assertEquals(0, $s['difference']);
        // Истата датотека пак → ништо ново.
        $this->assertCount(0, $this->api('POST', 'r/bank-statements/-/import', ['raw' => self::MT])->json('created'));
    }

    public function test_blagajna(): void
    {
        $this->travelTo('2026-05-10');      // состојбата е по деловна година: од 01.01.2027 мајската благајна е 0
        $d = CashDesk::where('firm_id', $this->f->id)->value('id');
        $n = ['cash_desk_id' => $d, 'date' => '2026-05-04'];
        $this->api('POST', 'r/cash-vouchers', $n + ['direction' => 'in', 'account_id' => $this->acc($this->f, '900'), 'amount' => 500, 'description' => 'Влог'])->assertCreated()->assertJsonPath('data.number', 1);
        $this->api('POST', 'r/cash-vouchers', $n + ['direction' => 'out', 'account_id' => $this->acc($this->f, '449'), 'amount' => 120, 'description' => 'Канцелариски'])->assertCreated()->assertJsonPath('data.number', 1);
        $this->api('POST', 'r/cash-vouchers/-/preview-day', $n)->assertOk()->assertJsonPath('balanced', true);
        $this->api('POST', 'r/cash-vouchers/-/post-day', $n)->assertOk();
        $this->assertEquals(380, $this->api('GET', 'r/cash-vouchers')->json('filters.cash_desks.0.balance'));
        $this->api('POST', 'r/cash-vouchers/-/post-day', $n)->assertStatus(409);
        // Минус во благајна не може.
        $this->api('POST', 'r/cash-vouchers', ['date' => '2026-05-05'] + $n + ['direction' => 'out', 'account_id' => $this->acc($this->f, '449'), 'amount' => 9999, 'description' => 'Многу'])->assertCreated();
        $this->api('POST', 'r/cash-vouchers/-/post-day', ['date' => '2026-05-05'] + $n)->assertStatus(422);
    }

    public function test_nalozi_od_otvoreni(): void
    {
        $s = $this->partner($this->f, 'Добавувач');
        $this->api('PUT', "partners/$s", ['name' => 'Добавувач', 'accounts' => ['300000000000123'], 'payment_days' => 15, 'email' => 'a@b.mk'])->assertOk()->assertJsonPath('partner.accounts.0', '300000000000123')->assertJsonPath('partner.payment_days', 15);
        $this->assertSame(1, PartnerAccount::count());
        $drug = $this->partner($this->f, 'Друг');
        $this->api('PUT', "partners/$drug", ['name' => 'Друг', 'accounts' => ['300000000000123']])->assertStatus(422);
        $this->entry($this->f, $this->u, [['650', 1000, 0], ['220', 0, 1000, $s]], 'ВФ', '2026-05-01')->assertCreated();
        $o = $this->api('POST', 'r/payment-orders/-/preview-open')->assertOk()->json('data');
        $this->assertCount(1, $o);
        $this->api('POST', 'r/payment-orders/-/from-open', ['line_ids' => [$o[0]['line_id'] ?? $o[0]['id']], 'date' => '2026-05-10', 'bank_account_id' => $this->banka()])->assertOk();
        $n = $this->api('GET', 'r/payment-orders')->json('data.0');
        $this->assertEquals(1000, $n['amount']);
        $this->assertSame('300000000000123', $n['recipient_account']);
        $this->assertStringContainsString('300000000000123', $this->api('POST', 'r/payment-orders/-/preview-export', ['ids' => [$n['id']]])->json('content'));
        $this->api('POST', "r/payment-orders/{$n['id']}/sent")->assertOk();
        $this->api('DELETE', "r/payment-orders/{$n['id']}")->assertStatus(409);
    }

    public function test_devizen_izvod_nikogash_ne_e_eden_na_eden(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*nbrm*' => \Illuminate\Support\Facades\Http::response('', 500)]);
        $b = $this->api('POST', 'r/bank-accounts', ['name' => 'Девизна', 'number' => '210064531010220', 'account_id' => $this->acc($this->f, '100'), 'currency' => 'EUR'])->assertCreated()->json('data.id');
        $t = ['bank_account_id' => $b, 'number' => '1', 'date' => '2026-05-04', 'opening' => 0, 'closing' => 10, 'rows' => [['direction' => 'in', 'amount' => 10]]];
        $this->api('POST', 'r/bank-statements', $t)->assertStatus(422)->assertJsonPath('message', 'Нема курс за EUR на 04.05.2026 — внеси го рачно.');
        $this->api('POST', 'r/rates', ['date' => '2026-05-04', 'currency' => 'EUR', 'rate' => 61.5])->assertCreated();
        $this->api('POST', 'r/bank-statements', $t)->assertCreated()->assertJsonPath('data.rate', 61.5);
    }

    public function test_kursni_razliki(): void
    {
        $k = \App\Models\Partner::create(['firm_id' => $this->f->id, 'name' => 'DE GmbH', 'country' => 'DE'])->id;
        $id = $this->api('POST', 'r/invoices-out', ['kind' => 'sales_invoice', 'number' => 'E1', 'date' => '2026-05-01', 'partner_id' => $k, 'currency' => 'EUR', 'rate' => 61, 'rows' => [['code' => 'goods', 'base' => 100, 'tax_code_id' => TaxCode::where('code', 'ИИЗ')->value('id')]]])->json('data.id');
        $this->api('POST', "r/invoices-out/$id/post")->assertOk();
        $this->api('POST', 'r/rates', ['date' => '2026-06-30', 'currency' => 'EUR', 'rate' => 61.5, 'units' => 1])->assertCreated();
        $this->api('POST', 'exchange-differences', ['date' => '2026-06-30', 'preview' => true])->assertOk()->assertJsonPath('total_debit', 50);
        $this->api('POST', 'exchange-differences', ['date' => '2026-06-30'])->assertCreated();
        $tb = collect($this->api('GET', 'reports/trial-balance?from=2026-01-01&to=2026-12-31')->json('rows'))->keyBy('code');
        $this->assertEquals(6150, $tb['121']['balance_debit']);
        $this->assertEquals(50, $tb['775']['balance_credit']);
        // Втор пат на ист ден — нема нова разлика.
        $this->api('POST', 'exchange-differences', ['date' => '2026-06-30'])->assertStatus(422);
    }

    public function test_poleto_od_bankata_ne_se_menuva(): void
    {
        // Две исти провизии во ист ден (само износот е друг) и уплата што ќе се подели.
        $mt = str_replace('D120,00NMSC210000000000999//R2', "D20,00NMSC210000000000999//R2\n:86:/BENM/210000000000999/BNAME/НЛБ Банка/PRPD/Провизија/CODE/666\n:61:2605040504D100,00NMSC210000000000999//R2", self::MT);
        $this->banka();
        $id = $this->api('POST', 'r/bank-statements/-/import', ['raw' => $mt])->assertOk()->json('created.0');
        $d = $this->api('GET', "r/bank-statements/$id")->assertJsonPath('data.from_bank', true)->json('data');
        $this->assertSame([0, 1, 2], array_column($d['rows'], 'bank_line'));
        $red = fn (array $r) => array_intersect_key($r, array_flip(\App\Moduli\Banka::RED));
        $telo = fn (array $rows, array $x = []) => $x + array_intersect_key($d, array_flip(['bank_account_id', 'number', 'date', 'opening', 'closing'])) + ['rows' => array_map($red, $rows)];
        $put = fn (array $t) => $this->api('PUT', "r/bank-statements/$id", $t);
        [$a, $b, $c] = $d['rows'];

        $put($telo([$a, $b, $c]))->assertOk();
        $put($telo([$c, $b, $a]))->assertOk();                                          // само друг редослед
        foreach ([['amount' => 1181], ['direction' => 'out'], ['purpose' => 'друго'], ['cp_name' => 'Друг'], ['cp_account' => null], ['code' => '221'], ['reference' => 'R9']] as $smena) {
            $put($telo([$smena + $a, $b, $c]))->assertStatus(422)->assertJsonValidationErrors('rows');
        }
        $put($telo([$a, $b]))->assertStatus(422);                                       // избришана
        $put($telo([$a, $b, $c, ['amount' => 5] + $c]))->assertStatus(422);               // додадена
        $put($telo([$a, ['amount' => 60] + $b, ['amount' => 60] + $c]))->assertStatus(422); // префрлено меѓу две исти провизии
        foreach (['number' => '6', 'date' => '2026-05-05', 'opening' => 10001, 'closing' => 1] as $k => $v) {
            $put($telo([$a, $b, $c], [$k => $v]))->assertStatus(422)->assertJsonValidationErrors($k);
        }

        // Делење: збирот останува, а од бројот на ставката се гледа што може пак да се спои.
        $r = $put($telo([['amount' => 1000, 'account_id' => $this->acc($this->f, '120'), 'partner_id' => $this->partner($this->f, 'Друг')] + $a, ['amount' => 180] + $a, $b, $c]))->assertOk();
        $this->assertSame([0, 0, 1, 2], array_column($r->json('data.rows'), 'bank_line'));
        $put($telo([['amount' => 1000] + $a, ['amount' => 181] + $a, $b, $c]))->assertStatus(422);
        $put($telo([$a, $b, $c]))->assertOk();                                          // споено назад
        $this->assertCount(3, \App\Models\BankStatement::find($id)->rows);

        // Без датотека (внесен пред да се чуваат): мерка е она што стои.
        \App\Models\BankStatementFile::query()->delete();
        $put($telo([['amount' => 1000] + $a, ['amount' => 180] + $a, $b, $c]))->assertOk();
        $put($telo([['amount' => 1000] + $a, ['amount' => 170] + $a, $b, $c]))->assertStatus(422);
        $put($telo([$a, $b, $c]))->assertOk();
    }
}
