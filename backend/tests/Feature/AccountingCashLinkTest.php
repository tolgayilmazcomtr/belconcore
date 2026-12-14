<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\FinanceTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class AccountingCashLinkTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_invoice_payment_with_cash_account_moves_cash_and_can_be_reverted(): void
    {
        $kasa = $this->kasa('Kasa', 1000);
        $cari = $this->cari();
        $sale = $this->invoice('sales', 10000, 20, ['account_id' => $cari]); // toplam 12.000

        $pay = $this->postJson('/api/accounting/payments', $this->pid() + [
            'invoice_id' => $sale['id'], 'amount' => 5000, 'date' => now()->toDateString(), 'method' => 'cash', 'finance_account_id' => $kasa,
        ], $this->h())->assertCreated()->json('data');

        $this->assertSame(6000.0, $this->balance($kasa));
        $tx = FinanceTransaction::where('source_type', 'payment')->where('source_id', $pay['id'])->first();
        $this->assertSame('income', $tx->type);
        $this->assertSame($cari, $tx->accounting_account_id);
        $this->assertSame(7000.0, (float) AccountingAccount::find($cari)->balance, 'Cari: 12.000 − 5.000');

        // Otomatik hareket kasa ekranından silinemez
        $this->deleteJson("/api/finance/transactions/{$tx->id}", [], $this->h())->assertStatus(422);

        // Ödeme silinince kasa geri döner
        $this->deleteJson("/api/accounting/payments/{$pay['id']}", [], $this->h())->assertOk();
        $this->assertSame(1000.0, $this->balance($kasa));
        $this->assertSame(12000.0, (float) AccountingAccount::find($cari)->balance);
    }

    public function test_purchase_payment_is_expense_and_account_balance_sign_is_correct(): void
    {
        $banka = $this->kasa('Banka', 50000);
        $cari = $this->cari('Tedarikçi', 'supplier');
        $sale = $this->invoice('sales', 1000, 0, ['account_id' => $cari]);
        $buy = $this->invoice('purchase', 500, 0, ['account_id' => $cari]);

        $this->postJson('/api/accounting/payments', $this->pid() + ['invoice_id' => $sale['id'], 'amount' => 400, 'date' => now()->toDateString(), 'method' => 'bank', 'finance_account_id' => $banka], $this->h())->assertCreated();
        $this->postJson('/api/accounting/payments', $this->pid() + ['invoice_id' => $buy['id'], 'amount' => 500, 'date' => now()->toDateString(), 'method' => 'bank', 'finance_account_id' => $banka], $this->h())->assertCreated();

        $this->assertSame(49900.0, $this->balance($banka)); // +400 −500
        // Açık satış 600 − açık alış 0 = 600 (eski formül 100 gösteriyordu)
        $this->assertSame(600.0, (float) AccountingAccount::find($cari)->balance);
    }

    public function test_payment_without_cash_account_does_not_touch_cash(): void
    {
        $kasa = $this->kasa('Kasa', 100);
        $sale = $this->invoice('sales', 1000, 0);
        $this->postJson('/api/accounting/payments', $this->pid() + ['invoice_id' => $sale['id'], 'amount' => 100, 'date' => now()->toDateString(), 'method' => 'check'], $this->h())->assertCreated();
        $this->assertSame(100.0, $this->balance($kasa));
        $this->assertSame(0, FinanceTransaction::count());
    }

    public function test_installment_payment_and_check_clearing_move_cash(): void
    {
        $kasa = $this->kasa('Kasa', 0);
        $sale = $this->contract('customer_sale', 3000000);
        $inst = $this->postJson("/api/contracts/{$sale}/installments", [
            'amount' => 500000, 'due_date' => now()->toDateString(), 'payment_type' => 'bank',
        ], $this->h())->assertCreated()->json('data.id');

        $this->putJson("/api/contracts/{$sale}/installments/{$inst}", [
            'status' => 'paid', 'paid_amount' => 500000, 'paid_date' => now()->toDateString(), 'finance_account_id' => $kasa,
        ], $this->h())->assertOk();
        $this->assertSame(500000.0, $this->balance($kasa));

        // Ödeme geri alınınca hareket silinir
        $this->putJson("/api/contracts/{$sale}/installments/{$inst}", ['status' => 'pending', 'paid_amount' => 0], $this->h())->assertOk();
        $this->assertSame(0.0, $this->balance($kasa));

        // Daire ile ödeme (kat karşılığı) kasaya girmez
        $this->postJson("/api/contracts/{$sale}/installments", [
            'amount' => 100, 'due_date' => now()->toDateString(), 'payment_type' => 'apartment', 'status' => 'paid', 'paid_amount' => 100, 'finance_account_id' => $kasa,
        ], $this->h())->assertCreated();
        $this->assertSame(0.0, $this->balance($kasa));

        $check = $this->postJson('/api/checks', $this->pid() + [
            'type' => 'given', 'amount' => 20000, 'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'finance_account_id' => $kasa,
        ], $this->h())->assertCreated()->json('data.id');
        $this->assertSame(0.0, $this->balance($kasa), 'Bekleyen çek kasayı etkilemez');
        $this->putJson("/api/checks/{$check}", ['status' => 'cleared'], $this->h())->assertOk();
        $this->assertSame(-20000.0, $this->balance($kasa));
        $this->putJson("/api/checks/{$check}", ['status' => 'bounced'], $this->h())->assertOk();
        $this->assertSame(0.0, $this->balance($kasa));
    }

    public function test_installment_invoice_is_purchase_for_contractor_and_linked(): void
    {
        $cari = $this->cari('Taşeron', 'supplier');
        $c = $this->contract('contractor', 100000, ['accounting_account_id' => $cari]);
        $inst = $this->postJson("/api/contracts/{$c}/installments", ['amount' => 10000, 'due_date' => now()->toDateString(), 'payment_type' => 'bank'], $this->h())->json('data.id');
        $inv = $this->postJson("/api/contracts/{$c}/installments/{$inst}/invoice", ['account_id' => $cari], $this->h())->assertSuccessful()->json('data');
        $this->assertSame('purchase', $inv['type']);
        $this->assertSame($inst, \App\Models\Invoice::find($inv['id'])->installment_id);

        // Yaşlandırmada aynı borç iki kez sayılmaz (fatura + taksit)
        $aging = $this->getJson('/api/accounting/reports/payables', $this->h())->assertOk()->json('data');
        $this->assertSame(10000.0, (float) $aging['totals']['total']);
    }

    public function test_period_lock_blocks_changes_in_closed_period(): void
    {
        $kasa = $this->kasa('Kasa', 0);
        $sale = $this->invoice('sales', 1000, 0, ['date' => '2026-01-10']);
        $pay = $this->postJson('/api/accounting/payments', $this->pid() + ['invoice_id' => $sale['id'], 'amount' => 100, 'date' => '2026-01-15', 'method' => 'cash', 'finance_account_id' => $kasa], $this->h())->json('data.id');

        $this->putJson('/api/accounting/period-lock', ['locked_until' => '2026-01-31'], $this->h())->assertOk()->assertJsonPath('data.locked_until', '2026-01-31');

        $this->postJson('/api/finance/transactions', $this->pid() + ['account_id' => $kasa, 'type' => 'expense', 'amount' => 5, 'date' => '2026-01-20'], $this->h())
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->deleteJson("/api/accounting/payments/{$pay}", [], $this->h())->assertUnprocessable();
        $this->postJson('/api/finance/transactions', $this->pid() + ['account_id' => $kasa, 'type' => 'expense', 'amount' => 5, 'date' => '2026-02-01'], $this->h())->assertCreated();

        \Laravel\Sanctum\Sanctum::actingAs($this->makeSalesUser());
        $this->putJson('/api/accounting/period-lock', ['locked_until' => null], $this->h())->assertForbidden();
    }
}
