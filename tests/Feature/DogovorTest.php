<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Договорот со апликацијата и со ЕРП-от: избирачи, застарен запис, дневник, прием на документи. */
class DogovorTest extends TestCase
{
    use RefreshDatabase;

    public function test_izbirach_na_konta_nudi_samo_kade_se_knizhi(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $k = array_column($this->as($u, $f)->getJson('/api/v1/lookup/accounts?q=230')->assertOk()->json('data'), 'code');
        $this->assertContains('2300', $k);
        $this->assertNotContains('230', $k);
        // Без првата буква: SQLite, за разлика од MySQL, разликува големи и мали кирилични.
        $this->assertNotEmpty($this->as($u, $f)->getJson('/api/v1/lookup/accounts?q='.rawurlencode('обавувачи'))->assertOk()->json('data'));
        $this->assertGreaterThan(200, count($this->as($u, $f)->getJson('/api/v1/lookup/accounts?all=1')->assertOk()->json('data')));
    }

    public function test_zastaren_nacrt_ne_go_gazi_tugjiot(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $e = $this->entry($f, $u, [['100', 5, 0], ['900', 0, 5]], date: '2026-05-01', post: false)->json('entry');
        $telo = ['journal_type_id' => $e['type']['id'], 'date' => '2026-05-02', 'lines' => []];
        $this->as($u, $f)->putJson("/api/v1/journal/{$e['id']}", $telo + ['updated_at' => '2020-01-01T00:00:00+00:00'])->assertStatus(409)->assertJsonPath('error', 'stale');
        $this->as($u, $f)->putJson("/api/v1/journal/{$e['id']}", $telo + ['updated_at' => $e['updated_at']])->assertOk()->assertJsonPath('entry.date', '2026-05-02');
    }

    public function test_dnevnikot_go_pamti_knizhenjeto_i_stornoto(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $id = $this->entry($f, $u, [['100', 5, 0], ['900', 0, 5]], date: '2026-05-01', post: false)->json('entry.id');
        $this->as($u, $f)->postJson("/api/v1/journal/$id/post")->assertOk();
        $this->as($u, $f)->postJson("/api/v1/journal/$id/storno")->assertCreated();
        $this->as($u, $f)->postJson('/api/v1/periods/lock', ['year' => 2026, 'month' => 5])->assertOk();
        $this->assertGreaterThanOrEqual(3, AuditLog::where('firm_id', $f->id)->count());
        // Прегледот не е дејство.
        $k = AuditLog::count();
        $this->as($u, $f)->postJson('/api/v1/r/posting-accounts/-/preview-list')->assertOk();
        $this->assertSame($k, AuditLog::count());
    }

    public function test_pochetna_bara_prvo_zatvoranje(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $this->entry($f, $u, [['100', 5, 0], ['741', 0, 5]], date: '2026-05-01')->assertCreated();
        $r = $this->as($u, $f)->postJson('/api/v1/closing/year/opening', ['year' => 2026, 'preview' => true])->assertStatus(422);
        $this->assertStringContainsString('чекор 2', $r->getContent() ? json_encode($r->json(), JSON_UNESCAPED_UNICODE) : '');
    }

    private function odErp(array $x = []): array
    {
        return $x + ['kind' => 'sales_invoice', 'external_id' => 'sales_invoice:412', 'number' => 'ИФ-1', 'date' => '2026-05-10',
            'partner' => ['id' => 88, 'name' => 'Купувач ДОО', 'tax_id' => '4030000000001'],
            'rows' => [['code' => 'goods', 'base' => 8000, 'vat' => 1440, 'tax_code' => 'И18', 'stock' => 'wholesale', 'cost' => 5210.33]]];
    }

    /** KONEKTOR.md, табелата „Што стигнува“ — ред по ред. */
    public function test_priem_od_erp(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $prati = fn (array ...$d) => $this->as($u, $f)->postJson('/api/v1/connector/documents', ['documents' => $d])->assertOk();

        $id = $prati($this->odErp())->assertJsonPath('data.0.status', 'new')->json('data.0.id');
        $this->as($u, $f)->postJson("/api/v1/r/inbox/$id/check")->assertOk();
        // Истото пак → ништо, и проверката останува.
        $prati($this->odErp())->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'checked');
        // Друга содржина → нова верзија, пак за проверка; еден погрешен не ги запира другите.
        $prati($this->odErp(['kind' => 'nepoznat']), $this->odErp(['number' => 'ИФ-1а']))
            ->assertJsonPath('data.0.ok', false)->assertJsonPath('data.0.error', 'validation')
            ->assertJsonPath('data.1.id', $id)->assertJsonPath('data.1.status', 'new');
        $this->assertSame(2, Document::find($id)->version);
        $this->assertSame(1, Document::count());
        $this->assertSame(1, Partner::where('erp_customer_id', 88)->count());

        // Повлечен, па пак пратен.
        $kluc = ['kind' => 'sales_invoice', 'external_id' => 'sales_invoice:412'];
        $this->as($u, $f)->postJson('/api/v1/connector/withdraw', $kluc)->assertOk();
        $prati($this->odErp(['number' => 'ИФ-1а']))->assertJsonPath('data.0.status', 'new');

        // Прокнижен → трајно заклучен.
        $this->as($u, $f)->postJson("/api/v1/r/inbox/$id/post")->assertOk();
        $prati($this->odErp(['number' => 'ИФ-1б']))->assertJsonPath('data.0.error', 'locked');
        $this->as($u, $f)->postJson('/api/v1/connector/withdraw', $kluc)->assertStatus(409);
        $this->as($u, $f)->getJson('/api/v1/connector/status')->assertOk()->assertJsonPath('data.0.status', 'posted')->assertJsonPath('data.0.external_id', 'sales_invoice:412');
    }
}
