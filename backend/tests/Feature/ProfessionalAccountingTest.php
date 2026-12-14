<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountMovement;
use App\Models\Check;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class ProfessionalAccountingTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    private function bal(int $accountId): float
    {
        return (float) AccountingAccount::find($accountId)->balance;
    }

    private function voucher(array $data): array
    {
        return $this->postJson('/api/accounting/vouchers', $data, $this->h())->assertCreated()->json('data');
    }

    // ── Fatura ────────────────────────────────────────────────────────────

    public function test_invoice_with_discount_withholding_and_stopaj(): void
    {
        $cari = $this->cari('Taşeron', 'supplier');
        $inv = $this->postJson('/api/accounting/invoices', $this->pid() + [
            'type' => 'purchase', 'account_id' => $cari, 'date' => '2026-06-01', 'due_date' => '2026-07-01', 'invoice_no' => 'A-1',
            'stopaj_rate' => 0.03, 'tags' => ['kaba inşaat', 'blok A'],
            'items' => [
                ['description' => 'Kalıp işçiliği', 'quantity' => 100, 'unit' => 'm²', 'unit_price' => 1000, 'tax_rate' => 20, 'discount_rate' => 10, 'tevkifat_rate' => 0.4],
                ['description' => 'Nakliye', 'quantity' => 1, 'unit_price' => 5000, 'tax_rate' => 20],
            ],
        ], $this->h())->assertCreated()->json('data');

        // Satır 1: 100.000 − %10 = 90.000 matrah; KDV 18.000; tevkifat 7.200 → 100.800
        // Satır 2: 5.000 matrah; KDV 1.000 → 6.000
        // Matrah 95.000; KDV 19.000; tevkifat 7.200; stopaj %3 = 2.850 → ödenecek 103.950
        $this->assertEquals(95000, $inv['subtotal']);
        $this->assertEquals(10000, $inv['discount_total']);
        $this->assertEquals(19000, $inv['tax_total']);
        $this->assertEquals(7200, $inv['tevkifat_total']);
        $this->assertEquals(2850, $inv['stopaj_amount']);
        $this->assertEquals(103950, $inv['total']);
        $this->assertEquals(100800, $inv['items'][0]['total']);
        $this->assertSame(['kaba inşaat', 'blok A'], $inv['tags']);
        $this->assertSame(-103950.0, $this->bal($cari), 'Alış faturası cariye borçlanmamızdır');

        // İade faturası ters yönde
        $this->invoice('purchase', 10000, 20, ['account_id' => $cari, 'kind' => 'return']);
        $this->assertSame(-91950.0, $this->bal($cari));

        // Etiket filtresi ve liste toplamı
        $list = $this->getJson('/api/accounting/invoices?type=purchase&tag=blok A', $this->h())->assertOk()->json();
        $this->assertSame(1, $list['total']);
        $this->assertEquals(103950, $list['summary']['total']);

        // İptal edilince cari hareketi kalkar
        $this->postJson("/api/accounting/invoices/{$inv['id']}/cancel", [], $this->h())->assertOk();
        $this->assertSame(12000.0, $this->bal($cari));
    }

    public function test_foreign_currency_invoice_posts_try_and_project_isolation(): void
    {
        $cari = $this->cari('İthalatçı', 'supplier');
        $inv = $this->invoice('purchase', 1000, 20, ['account_id' => $cari, 'currency' => 'EUR', 'fx_rate' => 35.5]);
        $this->assertSame(-42600.0, $this->bal($cari)); // 1.200 € × 35,5

        $other = \App\Models\Project::create(['name' => 'Nest']);
        $this->getJson("/api/accounting/invoices/{$inv['id']}", ['X-Project-Id' => (string) $other->id])->assertNotFound();
        $otherCari = AccountingAccount::create(['project_id' => $other->id, 'type' => 'both', 'name' => 'Başka']);
        $this->postJson('/api/accounting/invoices', $this->pid() + ['type' => 'sales', 'account_id' => $otherCari->id, 'date' => now()->toDateString(),
            'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1, 'tax_rate' => 0]]], $this->h())->assertStatus(422);
    }

    public function test_invoice_attachment_and_paid_invoice_protection(): void
    {
        Storage::fake('public');
        $kasa = $this->kasa();
        $cari = $this->cari();
        $inv = $this->invoice('sales', 1000, 0, ['account_id' => $cari]);
        $this->post("/api/accounting/invoices/{$inv['id']}/attachment", ['file' => UploadedFile::fake()->create('fatura.pdf', 50, 'application/pdf')], $this->h())
            ->assertOk()->assertJsonPath('data.attachment_name', 'fatura.pdf');

        $this->voucher(['accounting_account_id' => $cari, 'direction' => 'receipt', 'date' => now()->toDateString(), 'auto_allocate' => true,
            'lines' => [['method' => 'cash', 'amount' => 400, 'finance_account_id' => $kasa]]]);
        $this->assertEquals(600, Invoice::find($inv['id'])->remaining);
        $this->deleteJson("/api/accounting/invoices/{$inv['id']}", [], $this->h())->assertStatus(422);
        $this->postJson("/api/accounting/invoices/{$inv['id']}/cancel", [], $this->h())->assertStatus(422);
    }

    // ── Karma ödeme + barter ─────────────────────────────────────────────

    public function test_mixed_payment_to_subcontractor_with_unit_checks_cash_and_endorsement(): void
    {
        $kasa = $this->kasa('Kasa', 500000);
        $banka = $this->kasa('Banka', 0);
        $musteri = $this->cari('Müşteri', 'customer');
        $taseron = $this->cari('Örnek Yapı', 'supplier');
        $f1 = $this->invoice('purchase', 1000000, 0, ['account_id' => $taseron, 'date' => '2026-05-01', 'due_date' => '2026-05-31']);
        $f2 = $this->invoice('purchase', 500000, 0, ['account_id' => $taseron, 'date' => '2026-06-01', 'due_date' => '2026-06-30']);
        $unit = Unit::create(['project_id' => $this->project->id, 'unit_no' => '12', 'unit_type' => '2+1', 'status' => 'available', 'list_price' => 650000]);

        // Müşteriden çek tahsil et (portföye girer)
        $this->voucher(['accounting_account_id' => $musteri, 'direction' => 'receipt', 'date' => '2026-06-05',
            'lines' => [['method' => 'check', 'amount' => 50000, 'check_no' => 'MÇ-1', 'bank_name' => 'Örnek Bank', 'due_date' => '2026-09-01']]]);
        $musteriCheck = Check::where('check_no', 'MÇ-1')->first();
        $this->assertSame('received', $musteriCheck->type);
        $this->assertSame(-50000.0, $this->bal($musteri), 'Avans tahsilat');
        $this->getJson('/api/accounting/vouchers/portfolio-checks', $this->h())->assertJsonCount(1, 'data');

        // Taşerona: 1 daire (600.000) + kendi çekimiz (300.000) + nakit (100.000) + müşteri çeki ciro (50.000)
        $v = $this->voucher(['accounting_account_id' => $taseron, 'direction' => 'payment', 'date' => '2026-06-10', 'auto_allocate' => true, 'tags' => ['blok A'],
            'lines' => [
                ['method' => 'barter', 'amount' => 600000, 'unit_id' => $unit->id],
                ['method' => 'check', 'amount' => 300000, 'check_no' => 'K-100', 'due_date' => '2026-08-15', 'finance_account_id' => $banka],
                ['method' => 'cash', 'amount' => 100000, 'finance_account_id' => $kasa],
                ['method' => 'endorse', 'check_id' => $musteriCheck->id],
            ]]);

        $this->assertEquals(1050000, $v['total']);
        $this->assertStringStartsWith('ÖF-2026-', $v['no']);
        $this->assertEquals(0, Invoice::find($f1['id'])->remaining, 'En eski vadeli fatura önce kapanır');
        $this->assertEquals(450000, Invoice::find($f2['id'])->remaining);
        $this->assertSame(-450000.0, $this->bal($taseron));
        $this->assertSame(400000.0, $this->balance($kasa));

        $unit->refresh();
        $this->assertSame('sold', $unit->status);
        $this->assertSame('Örnek Yapı', $unit->owner_name);
        $barter = Contract::where('unit_id', $unit->id)->first();
        $this->assertSame('customer_sale', $barter->type);
        $this->assertEquals(600000, $barter->installments()->sum('paid_amount'));

        $own = Check::where('check_no', 'K-100')->first();
        $this->assertSame('given', $own->type);
        $this->assertSame('pending', $own->status);
        $this->assertSame('endorsed', $musteriCheck->fresh()->status);
        $this->assertSame($taseron, $musteriCheck->fresh()->endorsed_to_account_id);

        // Daire satış raporunda tahsil edilmiş görünür
        $row = collect($this->getJson('/api/accounting/reports/unit-sales', $this->h())->json('data.units'))->firstWhere('unit_no', '12');
        $this->assertEquals(600000, $row['paid']);

        // Kendi çekimiz vadede ödenince bankadan düşer
        $this->putJson("/api/checks/{$own->id}", ['status' => 'cleared'], $this->h())->assertOk();
        $this->assertSame(-300000.0, $this->balance($banka));

        // İşlem görmüş çek varken fiş silinemez
        $this->deleteJson("/api/accounting/vouchers/{$v['id']}", [], $this->h())->assertUnprocessable();
        $this->putJson("/api/checks/{$own->id}", ['status' => 'pending'], $this->h())->assertOk();
        $this->assertSame(0.0, $this->balance($banka));

        // Fiş silinince her şey geri alınır
        $this->deleteJson("/api/accounting/vouchers/{$v['id']}", [], $this->h())->assertOk();
        $this->assertSame(-1500000.0, $this->bal($taseron));
        $this->assertSame(500000.0, $this->balance($kasa));
        $this->assertEquals(1000000, Invoice::find($f1['id'])->remaining);
        $this->assertSame('available', $unit->fresh()->status);
        $this->assertNull(Contract::find($barter->id));
        $this->assertNull(Check::where('check_no', 'K-100')->first());
        $this->assertSame('pending', $musteriCheck->fresh()->status);
        $this->assertNull($musteriCheck->fresh()->endorsed_to_account_id);
    }

    public function test_barter_with_sales_invoice_keeps_balance_correct(): void
    {
        $taseron = $this->cari('Örnek Yapı', 'supplier');
        $this->invoice('purchase', 1000000, 0, ['account_id' => $taseron]);
        $unit = Unit::create(['project_id' => $this->project->id, 'unit_no' => '7', 'unit_type' => '3+1', 'status' => 'reserved']);

        $v = $this->voucher(['accounting_account_id' => $taseron, 'direction' => 'payment', 'date' => now()->toDateString(), 'auto_allocate' => true,
            'lines' => [['method' => 'barter', 'amount' => 1010000, 'unit_id' => $unit->id, 'create_invoice' => true, 'kdv_rate' => 1]]]);

        $sales = Invoice::where('type', 'sales')->where('account_id', $taseron)->first();
        $this->assertEquals(1000000, $sales->subtotal, 'KDV dahil 1.010.000 → matrah 1.000.000 + %1 KDV');
        $this->assertEquals(10000, $sales->tax_total);
        $this->assertSame('paid', $sales->status, 'Barter faturası mahsupla kapanır');
        // Alış 1.000.000 (alacak) − satış faturası 1.010.000 (borç) = cari bize 10.000 borçlu
        $this->assertSame(10000.0, $this->bal($taseron));
        $this->assertSame(0, AccountMovement::where('source_type', 'voucher_line')->count(), 'Barter hareketini fatura üretir');

        $this->deleteJson("/api/accounting/vouchers/{$v['id']}", [], $this->h())->assertOk();
        $this->assertSame(-1000000.0, $this->bal($taseron));
        $this->assertSame('reserved', $unit->fresh()->status, 'Önceki durumuna döner');
        $this->assertSame(0, Invoice::where('type', 'sales')->count());
    }

    public function test_bounced_checks_reopen_debt_including_endorsed(): void
    {
        $musteri = $this->cari('Müşteri', 'customer');
        $taseron = $this->cari('Taşeron', 'supplier');
        $this->invoice('sales', 200000, 0, ['account_id' => $musteri]);
        $this->voucher(['accounting_account_id' => $musteri, 'direction' => 'receipt', 'date' => now()->toDateString(), 'auto_allocate' => true,
            'lines' => [['method' => 'check', 'amount' => 200000, 'check_no' => 'KÇ-9', 'due_date' => now()->addMonth()->toDateString()]]]);
        $this->assertSame(0.0, $this->bal($musteri));
        $chk = Check::where('check_no', 'KÇ-9')->first();

        $this->voucher(['accounting_account_id' => $taseron, 'direction' => 'payment', 'date' => now()->toDateString(),
            'lines' => [['method' => 'endorse', 'check_id' => $chk->id]]]);
        $this->assertSame(200000.0, $this->bal($taseron), 'Taşerona avans');

        $this->putJson("/api/checks/{$chk->id}", ['status' => 'bounced'], $this->h())->assertOk();
        $this->assertSame(200000.0, $this->bal($musteri), 'Müşteri tekrar borçlu');
        $this->assertSame(0.0, $this->bal($taseron), 'Taşerona ödeme geri alındı');

        $this->putJson("/api/checks/{$chk->id}", ['status' => 'endorsed'], $this->h())->assertOk();
        $this->assertSame(0.0, $this->bal($musteri));
        $this->assertSame(200000.0, $this->bal($taseron));
    }

    public function test_allocation_validations_and_period_lock(): void
    {
        $kasa = $this->kasa();
        $a = $this->cari('A');
        $b = $this->cari('B');
        $invB = $this->invoice('sales', 1000, 0, ['account_id' => $b]);
        $invA = $this->invoice('sales', 1000, 0, ['account_id' => $a]);

        $base = ['accounting_account_id' => $a, 'direction' => 'receipt', 'date' => now()->toDateString(), 'lines' => [['method' => 'cash', 'amount' => 500, 'finance_account_id' => $kasa]]];
        $this->postJson('/api/accounting/vouchers', $base + ['allocations' => [['invoice_id' => $invB['id'], 'amount' => 500]]], $this->h())->assertUnprocessable();
        $this->postJson('/api/accounting/vouchers', $base + ['allocations' => [['invoice_id' => $invA['id'], 'amount' => 600]]], $this->h())->assertUnprocessable();
        $this->postJson('/api/accounting/vouchers', ['lines' => [['method' => 'barter', 'amount' => 5, 'unit_id' => 1]]] + $base, $this->h())->assertUnprocessable();
        $this->assertEquals(1000, Invoice::find($invA['id'])->remaining, 'Başarısız fiş hiçbir şey değiştirmez');
        $this->assertSame(0.0, $this->balance($kasa));

        $this->postJson('/api/accounting/vouchers', $base + ['allocations' => [['invoice_id' => $invA['id'], 'amount' => 500]]], $this->h())->assertCreated();
        $this->assertSame('partial', Invoice::find($invA['id'])->status);

        $this->putJson('/api/accounting/period-lock', ['locked_until' => now()->toDateString()], $this->h())->assertOk();
        $this->postJson('/api/accounting/vouchers', $base, $this->h())->assertUnprocessable();
    }

    // ── Cari kartı ────────────────────────────────────────────────────────

    public function test_account_card_opening_transfer_movements_reconciliation_and_balances(): void
    {
        $kasa = $this->kasa();
        $a = $this->cari('Alıcı A', 'customer');
        $b = $this->cari('Tedarikçi B', 'supplier');
        $this->postJson("/api/accounting/accounts/{$a}/opening", ['date' => '2026-01-01', 'amount' => 50000, 'side' => 'debit'], $this->h())->assertCreated();
        $this->invoice('sales', 100000, 0, ['account_id' => $a, 'date' => '2026-02-01', 'due_date' => '2026-02-15']);
        $this->voucher(['accounting_account_id' => $a, 'direction' => 'receipt', 'date' => '2026-03-01', 'auto_allocate' => true,
            'lines' => [['method' => 'cash', 'amount' => 30000, 'finance_account_id' => $kasa]]]);
        $this->postJson("/api/accounting/accounts/{$a}/transfer", ['to_account_id' => $b, 'date' => '2026-03-05', 'amount' => 20000], $this->h())->assertCreated();

        $this->assertSame(100000.0, $this->bal($a)); // 50k + 100k − 30k − 20k
        $this->assertSame(20000.0, $this->bal($b));

        $card = $this->getJson("/api/accounting/accounts/{$a}/card", $this->h())->assertOk()->json('data');
        $this->assertEquals(100000, $card['summary']['balance']);
        $this->assertEquals(70000, $card['summary']['overdue'], 'Fatura kalanı 70.000, vadesi geçmiş');
        $this->assertCount(1, $card['open_invoices']);
        $this->assertCount(1, $card['vouchers']);

        $mv = $this->getJson("/api/accounting/accounts/{$a}/movements?from=2026-02-01", $this->h())->assertOk()->json('data');
        $this->assertEquals(50000, $mv['opening_balance']);
        $this->assertCount(3, $mv['rows']);
        $this->assertEquals(100000, $mv['closing_balance']);

        $st = $this->getJson("/api/accounting/reports/statement?account_id={$a}", $this->h())->json('data');
        $this->assertEquals(100000, $st['closing_balance']);

        $this->get("/api/accounting/accounts/{$a}/reconciliation?as_of=2026-03-31", $this->h())->assertOk()->assertHeader('content-type', 'application/pdf');

        $bal = $this->getJson('/api/accounting/accounts/balances', $this->h())->assertOk()->json('data');
        $this->assertEquals(120000, $bal['totals']['receivable']);
        $this->assertEquals(70000, $bal['totals']['overdue_receivable']);

        // Elle girilen hareket silinebilir, fatura hareketi silinemez
        $opening = AccountMovement::where('type', 'opening')->first();
        $this->deleteJson("/api/accounting/accounts/{$a}/movements/{$opening->id}", [], $this->h())->assertNoContent();
        $inv = AccountMovement::where('type', 'invoice')->first();
        $this->deleteJson("/api/accounting/accounts/{$a}/movements/{$inv->id}", [], $this->h())->assertUnprocessable();
        $this->assertSame(50000.0, $this->bal($a));
    }

    public function test_rebuild_command_is_idempotent_and_keeps_manual_entries(): void
    {
        $a = $this->cari('A');
        $this->invoice('sales', 1000, 0, ['account_id' => $a]);
        $this->postJson("/api/accounting/accounts/{$a}/opening", ['date' => '2026-01-01', 'amount' => 500, 'side' => 'credit'], $this->h())->assertCreated();
        $before = AccountMovement::count();
        $this->artisan('accounting:rebuild-ledger')->assertSuccessful();
        $this->artisan('accounting:rebuild-ledger')->assertSuccessful();
        $this->assertSame($before, AccountMovement::count());
        $this->assertSame(500.0, $this->bal($a));
    }

    public function test_voucher_pdf_and_list(): void
    {
        $kasa = $this->kasa();
        $a = $this->cari('A');
        $v = $this->voucher(['accounting_account_id' => $a, 'direction' => 'receipt', 'date' => now()->toDateString(),
            'lines' => [['method' => 'cash', 'amount' => 100, 'finance_account_id' => $kasa], ['method' => 'bank', 'amount' => 50, 'finance_account_id' => $kasa]]]);
        $this->get("/api/accounting/vouchers/{$v['id']}/pdf", $this->h())->assertOk()->assertHeader('content-type', 'application/pdf');
        $list = $this->getJson('/api/accounting/vouchers?direction=receipt', $this->h())->assertOk()->json();
        $this->assertEquals(150, $list['summary']['receipts']);

        // Düzenleme: aynı numara, yeni tutar
        $u = $this->putJson("/api/accounting/vouchers/{$v['id']}", ['accounting_account_id' => $a, 'direction' => 'receipt', 'date' => now()->toDateString(),
            'lines' => [['method' => 'cash', 'amount' => 80, 'finance_account_id' => $kasa]]], $this->h())->assertOk()->json('data');
        $this->assertSame($v['no'], $u['no']);
        $this->assertSame(80.0, $this->balance($kasa));
        $this->assertSame(-80.0, $this->bal($a));
    }
}
