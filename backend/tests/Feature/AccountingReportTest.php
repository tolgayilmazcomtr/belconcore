<?php

namespace Tests\Feature;

use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class AccountingReportTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function r(string $key, array $q = []): array
    {
        return $this->getJson('/api/accounting/reports/' . $key . ($q ? '?' . http_build_query($q) : ''), $this->h())->assertOk()->json('data');
    }

    public function test_pnl_vat_and_statement(): void
    {
        $kasa = $this->kasa('Kasa', 0);
        $cari = $this->cari('Ayşe Örnek');
        $s = $this->invoice('sales', 100000, 20, ['account_id' => $cari, 'date' => '2026-05-10']);   // 120.000
        $this->invoice('purchase', 40000, 20, ['date' => '2026-05-20', 'category' => 'Beton']);       // 48.000
        $this->invoice('purchase', 10000, 10, ['date' => '2026-06-01', 'category' => 'Elektrik']);   // 11.000
        $this->postJson('/api/accounting/payments', $this->pid() + ['invoice_id' => $s['id'], 'amount' => 50000, 'date' => '2026-06-05', 'method' => 'bank', 'finance_account_id' => $kasa], $this->h())->assertCreated();

        $p = $this->r('pnl', ['from' => '2026-05-01', 'to' => '2026-06-30']);
        $this->assertEquals(100000, $p['totals']['revenue']);
        $this->assertEquals(50000, $p['totals']['cost']);
        $this->assertEquals(50000, $p['totals']['profit']);
        $this->assertEquals(50000, $p['totals']['cash_in']);
        $this->assertSame('2026-05', $p['months'][0]['month']);
        $this->assertEquals(60000, $p['months'][0]['profit']);

        $v = $this->r('vat', ['from' => '2026-05-01', 'to' => '2026-06-30']);
        $this->assertEquals(20000, $v['totals']['output_vat']);
        $this->assertEquals(9000, $v['totals']['input_vat']);
        $this->assertEquals(11000, $v['totals']['payable']);
        $this->assertCount(2, $v['by_rate']);

        $st = $this->r('statement', ['account_id' => $cari]);
        $this->assertEquals(120000, $st['totals']['debit']);
        $this->assertEquals(50000, $st['totals']['credit']);
        $this->assertEquals(70000, $st['closing_balance']);
        $this->get('/api/accounting/reports/statement?format=pdf&account_id=' . $cari, $this->h())->assertOk()->assertHeader('content-type', 'application/pdf');

        $csv = $this->get('/api/accounting/reports/pnl?format=csv&from=2026-05-01&to=2026-06-30', $this->h())->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-05;100000,00', $csv);
    }

    public function test_cashflow_forecast_and_aging(): void
    {
        $kasa = $this->kasa('Kasa', 100000);
        $sale = $this->contract('customer_sale', 3000000, ['counterparty' => 'Alıcı A']);
        $this->postJson("/api/contracts/{$sale}/installments", ['amount' => 200000, 'due_date' => '2026-05-01', 'payment_type' => 'bank'], $this->h()); // gecikmiş 45 gün
        $this->postJson("/api/contracts/{$sale}/installments", ['amount' => 300000, 'due_date' => '2026-08-10', 'payment_type' => 'bank'], $this->h());
        $sub = $this->contract('contractor', 500000, ['counterparty' => 'Taşeron B']);
        $this->postJson("/api/contracts/{$sub}/installments", ['amount' => 150000, 'due_date' => '2026-07-05', 'payment_type' => 'bank'], $this->h());
        $this->postJson('/api/checks', $this->pid() + ['type' => 'received', 'amount' => 25000, 'issue_date' => '2026-06-01', 'due_date' => '2026-07-20'], $this->h());

        $cf = $this->r('cashflow');
        $this->assertEquals(100000, $cf['opening_balance']);
        $this->assertEquals(200000, $cf['overdue']['in']);
        $m = collect($cf['months'])->keyBy('month');
        $this->assertEquals(300000, $m['2026-06']['balance']);                   // 100k + gecikmiş 200k
        $this->assertEquals(25000, $m['2026-07']['in']);
        $this->assertEquals(150000, $m['2026-07']['out']);
        $this->assertEquals(300000, $m['2026-08']['in']);
        $this->assertEquals(475000, $cf['closing_balance']);
        $this->assertCount(12, $cf['months']);

        $ar = $this->r('receivables');
        $this->assertEquals(500000, $ar['totals']['total']);
        $this->assertEquals(200000, $ar['totals']['d31_60']);
        $this->assertEquals(300000, $ar['totals']['not_due']);
        $this->assertSame('Alıcı A', $ar['counterparties'][0]['counterparty']);
        $ap = $this->r('payables');
        $this->assertEquals(150000, $ap['totals']['not_due']);
    }

    public function test_budget_with_cost_item_tagging_and_unit_sales(): void
    {
        $kasa = $this->kasa('Kasa', 0);
        $beton = $this->costItem('Beton', 'Kaba inşaat', 1000000);
        $this->costItem('Elektrik', 'İnce işler', 200000);
        $this->invoice('purchase', 300000, 20, ['cost_item_id' => $beton]);
        $this->postJson('/api/finance/transactions', $this->pid() + ['account_id' => $kasa, 'type' => 'expense', 'amount' => 120000, 'date' => now()->toDateString(), 'cost_item_id' => $beton], $this->h())->assertCreated();
        $this->putJson('/api/costs/settings', $this->pid() + ['unit_count' => 10, 'gross_area_m2' => 1200], $this->h())->assertOk();

        $b = $this->r('budget');
        $kaba = collect($b['categories'])->firstWhere('category', 'Kaba inşaat');
        $this->assertEquals(1000000, $kaba['planned']);
        $this->assertEquals(300000, $kaba['realized']);
        $this->assertEquals(120000, $kaba['paid']);
        $this->assertEquals(700000, $kaba['remaining']);
        $this->assertEquals(1200000, $b['totals']['planned']);
        $this->assertEquals(1000, $b['per_m2']['planned']);
        $this->assertEquals(120000, $b['per_unit']['planned']);

        $u = Unit::create(['project_id' => $this->project->id, 'unit_no' => '5', 'unit_type' => '3+1', 'gross_area' => 140, 'status' => 'sold', 'list_price' => 4000000]);
        $c = $this->contract('customer_sale', 3800000, ['unit_id' => $u->id, 'counterparty' => 'Alıcı']);
        $i1 = $this->postJson("/api/contracts/{$c}/installments", ['amount' => 1000000, 'due_date' => '2026-03-01', 'payment_type' => 'bank', 'status' => 'paid', 'paid_amount' => 1000000], $this->h())->json('data.id');
        $this->postJson("/api/contracts/{$c}/installments", ['amount' => 500000, 'due_date' => '2026-05-01', 'payment_type' => 'bank'], $this->h());
        $this->postJson("/api/contracts/{$c}/installments", ['amount' => 2300000, 'due_date' => '2026-09-01', 'payment_type' => 'bank'], $this->h());

        $us = $this->r('unit-sales');
        $row = collect($us['units'])->firstWhere('unit_no', '5');
        $this->assertEquals(3800000, $row['sale_price']);
        $this->assertEquals(1000000, $row['paid']);
        $this->assertEquals(2800000, $row['remaining']);
        $this->assertEquals(500000, $row['overdue']);
        $this->assertSame('2026-09-01', $row['next_due_date']);
        $this->assertSame(1, $us['totals']['sold']);

        $this->get('/api/accounting/reports/unit-sales?format=csv', $this->h())->assertOk();
        $this->getJson('/api/accounting/reports/nope', $this->h())->assertNotFound();
    }
}
