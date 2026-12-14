<?php

namespace Tests\Feature;

use App\Models\FinanceTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class ProgressPaymentTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    private function payload(array $o = []): array
    {
        return $o + [
            'date' => now()->toDateString(), 'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->toDateString(),
            'kdv_rate' => 0.20, 'tevkifat_rate' => 0.4, 'stopaj_rate' => 0.03, 'teminat_rate' => 0.05, 'advance_deduction' => 10000,
            'items' => [
                ['description' => 'Kaba inşaat beton', 'unit' => 'm³', 'quantity' => 100, 'unit_price' => 800],
                ['description' => 'Demir işçiliği', 'unit' => 'ton', 'quantity' => 10, 'unit_price' => 2000],
            ],
        ];
    }

    public function test_full_flow_calculation_approval_payment_and_pdf(): void
    {
        $kasa = $this->kasa('Banka', 200000);
        $c = $this->contract('contractor', 1000000, ['counterparty' => 'Örnek Yapı Ltd.']);

        $pp = $this->postJson("/api/contracts/{$c}/progress-payments", $this->payload(), $this->h())->assertCreated()->json('data');
        // brüt 100.000; KDV 20.000; tevkifat 8.000; stopaj 3.000; teminat 5.000; avans 10.000 → net 94.000
        $this->assertEquals(100000, $pp['gross_amount']);
        $this->assertEquals(20000, $pp['kdv_amount']);
        $this->assertEquals(8000, $pp['tevkifat_amount']);
        $this->assertEquals(3000, $pp['stopaj_amount']);
        $this->assertEquals(5000, $pp['teminat_amount']);
        $this->assertEquals(94000, $pp['net_payable']);
        $this->assertSame(1, $pp['no']);

        // Taslak düzenlenebilir
        $pp = $this->putJson("/api/progress-payments/{$pp['id']}", $this->payload(['advance_deduction' => 0]), $this->h())->assertOk()->json('data');
        $this->assertEquals(104000, $pp['net_payable']);

        $this->postJson("/api/progress-payments/{$pp['id']}/pay", ['finance_account_id' => $kasa, 'paid_date' => now()->toDateString()], $this->h())->assertStatus(422);
        $this->postJson("/api/progress-payments/{$pp['id']}/approve", [], $this->h())->assertOk()->assertJsonPath('data.status', 'approved');
        $this->putJson("/api/progress-payments/{$pp['id']}", $this->payload(), $this->h())->assertStatus(422);

        $this->postJson("/api/progress-payments/{$pp['id']}/pay", ['finance_account_id' => $kasa, 'paid_date' => now()->toDateString()], $this->h())
            ->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(96000.0, $this->balance($kasa));
        $this->assertSame('progress_payment', FinanceTransaction::first()->source_type);

        $sum = $this->getJson("/api/contracts/{$c}/progress-payments", $this->h())->assertOk()->json('summary');
        $this->assertEquals(100000, $sum['gross_approved']);
        $this->assertEquals(900000, $sum['remaining_work']);
        $this->assertEquals(0.1, $sum['progress_rate']);
        $this->assertEquals(5000, $sum['teminat_held']);

        $this->get("/api/progress-payments/{$pp['id']}/pdf", $this->h())->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->postJson("/api/progress-payments/{$pp['id']}/unpay", [], $this->h())->assertOk();
        $this->assertSame(200000.0, $this->balance($kasa));

        // İkinci hakediş numarası 2
        $pp2 = $this->postJson("/api/contracts/{$c}/progress-payments", $this->payload(), $this->h())->assertCreated()->json('data');
        $this->assertSame(2, $pp2['no']);
    }

    public function test_rules_and_permissions(): void
    {
        $sale = $this->contract('customer_sale', 5000000);
        $this->postJson("/api/contracts/{$sale}/progress-payments", $this->payload(), $this->h())->assertStatus(422);

        $c = $this->contract('contractor', 1000);
        $this->postJson("/api/contracts/{$c}/progress-payments", $this->payload(['items' => []]), $this->h())->assertUnprocessable();

        \Laravel\Sanctum\Sanctum::actingAs($this->makeSalesUser());
        $this->postJson("/api/contracts/{$c}/progress-payments", $this->payload(), $this->h())->assertForbidden();
    }
}
