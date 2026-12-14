<?php

namespace Tests\Feature;

use App\Models\FinanceTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

/**
 * Yol haritası 8 kabul senaryosu: 3 ortak, farklı paylar, biri cebinden gider ödemiş,
 * biri daire parasını kendi hesabına almış; pay değişimi sonrası dönemsel hesap.
 */
class PartnerTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    private int $a, $b, $c, $kasa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        $this->kasa = $this->kasa('Kasa', 0);
        $this->a = $this->postJson('/api/partners', ['name' => 'Ortak A'], $this->h())->assertCreated()->json('data.id');
        $this->b = $this->postJson('/api/partners', ['name' => 'Ortak B'], $this->h())->assertCreated()->json('data.id');
        $this->c = $this->postJson('/api/partners', ['name' => 'Ortak C'], $this->h())->assertCreated()->json('data.id');
        $this->shares('2026-01-01', [50, 30, 20]);
    }

    private function shares(string $from, array $pcts): void
    {
        $this->putJson('/api/partners/shares', ['effective_from' => $from, 'shares' => [
            ['partner_id' => $this->a, 'share_pct' => $pcts[0]], ['partner_id' => $this->b, 'share_pct' => $pcts[1]], ['partner_id' => $this->c, 'share_pct' => $pcts[2]],
        ]], $this->h())->assertOk();
    }

    private function tx(int $partner, string $type, float $amount, string $date, array $extra = []): void
    {
        $this->postJson('/api/partner-transactions', ['partner_id' => $partner, 'type' => $type, 'amount' => $amount, 'date' => $date] + $extra, $this->h())->assertCreated();
    }

    private function scenario(): void
    {
        $this->tx($this->a, 'capital_in', 1000000, '2026-01-10', ['finance_account_id' => $this->kasa]);
        $this->tx($this->b, 'capital_in', 400000, '2026-01-10', ['finance_account_id' => $this->kasa]);
        $this->tx($this->c, 'expense_on_behalf', 200000, '2026-02-01');
        $this->postJson('/api/finance/transactions', $this->pid() + ['account_id' => $this->kasa, 'type' => 'expense', 'amount' => 1000000, 'date' => '2026-02-15'], $this->h())->assertCreated();
        $this->tx($this->c, 'income_kept', 100000, '2026-03-01', ['description' => 'Daire 5 peşinatı']);
    }

    private function report(array $q = []): array
    {
        return $this->getJson('/api/partners/settlement?' . http_build_query($q + ['as_of' => '2026-06-30']), $this->h())->assertOk()->json('data');
    }

    public function test_balances_required_and_transfers_match_hand_calculation(): void
    {
        $this->scenario();
        $this->assertSame(400000.0, $this->balance($this->kasa), 'Sermaye kasaya girdi, gider çıktı');

        $r = $this->report();
        $p = collect($r['partners'])->keyBy('partner_id');
        $this->assertEquals(1200000, $r['project']['total_expense']);
        $this->assertEquals(1000000, $p[$this->a]['balance']);
        $this->assertEquals(400000, $p[$this->b]['balance']);
        $this->assertEquals(100000, $p[$this->c]['balance']);
        $this->assertEquals(600000, $p[$this->a]['required']);
        $this->assertEquals(360000, $p[$this->b]['required']);
        $this->assertEquals(240000, $p[$this->c]['required']);
        $this->assertEquals(300000, $r['project']['residual']);
        $this->assertEquals(250000, $p[$this->a]['settlement_position']);
        $this->assertEquals(-50000, $p[$this->b]['settlement_position']);
        $this->assertEquals(-200000, $p[$this->c]['settlement_position']);

        $t = collect($r['transfers'])->map(fn($x) => [$x['from_partner_id'], $x['to_partner_id'], $x['amount']])->all();
        $this->assertEqualsCanonicalizing([[$this->c, $this->a, 200000.0], [$this->b, $this->a, 50000.0]], $t);
        $this->assertEquals(200000, $r['matrix'][$this->c][$this->a]);

        // Önerilen ödemeler yapılınca herkes denk
        foreach ($r['transfers'] as $x) {
            $this->postJson('/api/partners/settle', ['from_partner_id' => $x['from_partner_id'], 'to_partner_id' => $x['to_partner_id'], 'amount' => $x['amount'], 'date' => '2026-06-01'], $this->h())->assertCreated();
        }
        $after = $this->report();
        $this->assertSame([], $after['transfers']);
        $this->assertSame(400000.0, $this->balance($this->kasa), 'Ortaklar arası ödeme kasayı etkilemez');
    }

    public function test_share_change_applies_from_its_date(): void
    {
        $this->scenario();
        $this->shares('2026-03-01', [40, 40, 20]);
        $this->postJson('/api/finance/transactions', $this->pid() + ['account_id' => $this->kasa, 'type' => 'expense', 'amount' => 500000, 'date' => '2026-04-01'], $this->h())->assertCreated();

        $p = collect($this->report()['partners'])->keyBy('partner_id');
        $this->assertEquals(800000, $p[$this->a]['required']);  // 1.2M × %50 + 500k × %40
        $this->assertEquals(560000, $p[$this->b]['required']);  // 1.2M × %30 + 500k × %40
        $this->assertEquals(340000, $p[$this->c]['required']);  // 1.2M × %20 + 500k × %20
        $this->assertEquals(40.0, $p[$this->a]['share_pct']);
    }

    public function test_net_funding_method_statement_profit_and_pnl_exclusion(): void
    {
        $this->scenario();
        $p = collect($this->report(['method' => 'net_funding'])['partners'])->keyBy('partner_id');
        // (1.2M gider − 100k gelir) × pay
        $this->assertEquals(550000, $p[$this->a]['required']);

        $st = $this->getJson("/api/partners/{$this->c}/statement", $this->h())->assertOk()->json('data');
        $this->assertCount(2, $st['rows']);
        $this->assertEquals(100000, $st['balance']);
        $this->get("/api/partners/{$this->c}/statement?format=csv", $this->h())->assertOk();
        $this->get('/api/partners/settlement?format=pdf', $this->h())->assertOk()->assertHeader('content-type', 'application/pdf');

        // Ortak sermayesi gelir-gider raporunda gelir sayılmaz
        $pnl = $this->getJson('/api/accounting/reports/pnl?from=2026-01-01&to=2026-12-31', $this->h())->json('data');
        $this->assertEquals(0, $pnl['totals']['cash_in']);
        $this->assertEquals(1000000, $pnl['totals']['cash_out']);
    }

    public function test_validation_and_permissions(): void
    {
        $this->putJson('/api/partners/shares', ['effective_from' => '2026-05-01', 'shares' => [['partner_id' => $this->a, 'share_pct' => 60]]], $this->h())
            ->assertUnprocessable()->assertJsonValidationErrors('shares');
        $this->postJson('/api/partner-transactions', ['partner_id' => $this->a, 'type' => 'partner_to_partner', 'amount' => 5, 'date' => '2026-01-01'], $this->h())->assertUnprocessable();
        $this->postJson('/api/partner-transactions', ['partner_id' => $this->a, 'type' => 'withdrawal', 'amount' => -5, 'date' => '2026-01-01'], $this->h())->assertUnprocessable();

        // Kasa ile ilgisi olmayan tipte kasa seçimi yok sayılır
        $this->tx($this->a, 'in_kind', 3000000, '2026-01-02', ['finance_account_id' => $this->kasa, 'description' => 'Arsa']);
        $this->assertSame(0, FinanceTransaction::count());

        // Hareketi olan ortak silinemez
        $this->deleteJson("/api/partners/{$this->a}", [], $this->h())->assertStatus(422);

        \Laravel\Sanctum\Sanctum::actingAs($this->makeSalesUser());
        $this->getJson('/api/partners', $this->h())->assertForbidden();
        $this->getJson('/api/partners/settlement', $this->h())->assertForbidden();
    }
}
