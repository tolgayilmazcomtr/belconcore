<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\PartnerTransaction;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

/** Sheet biçimi gerçek dosyayla aynı; kişiler uydurmadır. */
class AccountingSheetImportTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    private function sheets(): array
    {
        $h = ['No', 'Tarih', 'Cari Adı / Harcama', 'Tutar (TRY)', 'Etiket', 'Açıklama', 'İmalat', 'Not', 'Makbuz No', 'Fatura'];
        return [
            'GİDER' => [['', '', '', '', '', '', '', '', '', ''], $h,
                ['1', '04.08.2026', 'Ruhsat Giderleri', '₺19.000,00', 'Lihkap', 'Lihkap harcı', 'Ruhsat'],
                ['2', '12.08.2026', 'Kemal Mimar', '₺250.000,00', 'Mimar', 'Mimar ön ödeme', 'Projelendirme'],
                ['3', '31.08.2026', 'Ali Ortak', '₺100.000,00', 'Avans', 'Ortağa avans', 'Para Çekme'],
                ['4', '09.09.2026', 'Deniz Belge', '₺50.000,00', 'Borç Ödeme', 'Verilen borç', 'Para Çekme'],
                ['5', '10.09.2026', 'Deniz Belge', '₺40.000,00', 'Yetki Belgesi', 'Belge kirası', 'Resmi'],
                ['', '', '', '', '', ''],
            ],
            'GELİR' => [$h,
                ['1', '04.08.2026', 'Ali Ortak', '₺300.000,00', 'Borç Geliri', 'Ortak para koydu'],
                ['2', '12.08.2026', 'Veli Ortak', '₺200.000,00', 'Borç Geliri', 'Ortak para koydu'],
                ['3', '02.09.2026', 'Ayşe Örnek', '₺1.000.000,00', 'Satış Geliri', 'A-1 daire satışı peşinat'],
                ['4', '17.09.2026', 'Deniz Belge', '₺50.000,00', 'Borç Geliri', 'Borç geri alındı'],
            ],
            'BORÇLAR' => [['No', 'Tarih', 'Cari', 'Tutar', 'Ödenen', 'Kalan', '', ''],
                ['1', '02.09.2026', 'Emlakçı', '2.000.000,00 TRY', '2.000.000,00 TRY', '0,00 TRY', 'Bekleyen', 'kapandı'],
                ['2', '05.09.2026', 'Nalbur Ahmet', '30.000,00 TRY', '0,00 TRY', '30.000,00 TRY', '', ''],
            ],
            'ALACAKLAR' => [['No', 'Tarih', 'Cari', 'Tutar', 'Ödenen', 'Kalan', '', ''],
                ['1', '02.09.2026', 'Ayşe Örnek', '3.000.000,00 TRY', '1.000.000,00 TRY', '2.000.000,00 TRY', 'Satış Geliri', ''],
                ['2', '09.09.2026', 'Deniz Belge', '50.000,00 TRY', '50.000,00 TRY', '0,00 TRY', 'Bekleyen Alacak', 'ödendi'],
            ],
            'DASHBOARD' => [
                ['KASA', 'TOPLAM GELİR', 'TOPLAM GİDER', '', '', 'BAKİYELER', '', '', '', ''],
                ['₺1.091.000,00', '₺1.550.000,00', '₺459.000,00', '', '', 'HESAP', 'VERİLEN', 'ÇEKİLEN', 'BAKİYE', 'DURUM'],
                ['', '', '', '', '', 'Ali Ortak', '₺300.000,00', '₺100.000,00', '₺200.000,00', ''],
                ['', '', '', '', '', 'Veli Ortak', '₺200.000,00', '₺0,00', '₺200.000,00', ''],
            ],
        ];
    }

    public function test_preview_classifies_and_all_checks_pass(): void
    {
        $r = $this->postJson('/api/accounting/import/preview', ['sheets' => $this->sheets()], $this->h())->assertOk()->json('data');
        $roles = collect($r['names'])->pluck('role', 'name');
        $this->assertSame('partner', $roles['Ali Ortak']);
        $this->assertSame('partner', $roles['Veli Ortak']);
        $this->assertSame('customer', $roles['Ayşe Örnek']);
        $this->assertSame('expense', $roles['Ruhsat Giderleri']);
        $this->assertSame('supplier', $roles['Kemal Mimar']);
        $this->assertSame('supplier', $roles['Deniz Belge']);
        $this->assertTrue($r['ok'], json_encode(collect($r['checks'])->where('ok', false)->values()));
        $kinds = collect($r['operations'])->countBy('kind');
        $this->assertSame(1, $kinds['sale']);
        $this->assertSame(1, $kinds['opening_credit']);     // yalnız kalanı olan borç
        $this->assertSame(2, $kinds['service_expense']);    // mimar + belge kirası
        $this->assertSame(1, $kinds['payment']);            // verilen borç
        $this->assertSame(0, FinanceTransaction::count());  // önizleme hiçbir şey yazmaz
    }

    public function test_import_posts_everything_and_matches_sheet_then_reverts(): void
    {
        $this->postJson('/api/accounting/import', ['sheets' => $this->sheets(), 'source_name' => 'test.xlsx'], $this->h())->assertCreated();
        $pid = $this->project->id;

        $kasa = FinanceAccount::where('project_id', $pid)->where('name', 'Merkez Kasa')->first();
        $this->assertEqualsWithDelta(1091000, $kasa->balance, 0.01);

        $bal = fn($name) => (float) AccountingAccount::where('project_id', $pid)->where('name', $name)->first()->balance;
        $this->assertEqualsWithDelta(2000000, $bal('Ayşe Örnek'), 0.01);   // satış 3M − tahsilat 1M
        $this->assertEqualsWithDelta(0, $bal('Deniz Belge'), 0.01);         // borç verildi + geri alındı, belge kirası ödendi
        $this->assertEqualsWithDelta(0, $bal('Kemal Mimar'), 0.01);         // gider faturası ödendi
        $this->assertEqualsWithDelta(-30000, $bal('Nalbur Ahmet'), 0.01);   // açık borç
        $this->assertNull(AccountingAccount::where('name', 'Emlakçı')->first()); // kapalı borç cari açmaz

        $ali = Partner::where('name', 'Ali Ortak')->first();
        $this->assertSame(300000.0, (float) PartnerTransaction::where('partner_id', $ali->id)->where('type', 'capital_in')->sum('amount'));
        $this->assertSame(100000.0, (float) PartnerTransaction::where('partner_id', $ali->id)->where('type', 'withdrawal')->sum('amount'));
        $this->assertSame(2, Invoice::where('type', 'purchase')->where('status', 'paid')->count());
        $this->assertSame('Lihkap', FinanceTransaction::where('reference', 'like', 'Sheet GİDER #1')->value('category'));
        $this->assertSame(1, \App\Models\Contract::where('type', 'customer_sale')->count());

        // Aynı veri ikinci kez aktarılamaz
        $this->postJson('/api/accounting/import', ['sheets' => $this->sheets()], $this->h())->assertStatus(422);

        // Geri al: her şey silinir, kasa sıfırlanır
        $b = ImportBatch::first();
        $this->postJson("/api/accounting/import/batches/{$b->id}/revert", [], $this->h())->assertOk();
        $this->assertSame(0, Voucher::count());
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, PartnerTransaction::count());
        $this->assertSame(0, FinanceTransaction::count());
        $this->assertSame(0, AccountingAccount::where('project_id', $pid)->count());
        $this->assertSame(0, Partner::count());
        $this->assertNull(FinanceAccount::find($kasa->id));
        // Geri alındıktan sonra yeniden aktarılabilir
        $this->postJson('/api/accounting/import', ['sheets' => $this->sheets()], $this->h())->assertCreated();
    }

    public function test_mismatch_blocks_import_and_role_override_changes_posting(): void
    {
        $s = $this->sheets();
        $s['DASHBOARD'][1][0] = '₺999,00';   // kasa tutmuyor
        $r = $this->postJson('/api/accounting/import/preview', ['sheets' => $s], $this->h())->assertOk()->json('data');
        $this->assertFalse($r['ok']);
        $this->postJson('/api/accounting/import', ['sheets' => $s], $this->h())->assertStatus(422);

        $r = $this->postJson('/api/accounting/import/preview', ['sheets' => $this->sheets(), 'roles' => ['Kemal Mimar' => 'expense']], $this->h())->json('data');
        $this->assertSame('expense', collect($r['operations'])->firstWhere('name', 'Kemal Mimar')['kind']);
    }

    public function test_excel_export_format_with_us_numbers_and_serial_dates(): void
    {
        $s = $this->sheets();
        // SheetJS: "₺19,000.00" ve Excel seri tarih (46238 = 04.08.2026)
        foreach (['GİDER', 'GELİR'] as $tab) {
            foreach ($s[$tab] as $i => $row) {
                if (!isset($row[3]) || !str_starts_with((string) $row[3], '₺')) continue;
                $n = \App\Services\Accounting\SheetImport\AccountingSheetParser::amount($row[3]);
                $s[$tab][$i][3] = '₺' . number_format($n, 2, '.', ',');
                $s[$tab][$i][1] = (string) (\Carbon\Carbon::createFromFormat('d.m.Y', $row[1])->diffInDays(\Carbon\Carbon::create(1899, 12, 30), true));
            }
        }
        $s['DASHBOARD'][1][0] = '₺1,091,000.00';
        $r = $this->postJson('/api/accounting/import/preview', ['sheets' => $s], $this->h())->assertOk()->json('data');
        $this->assertTrue($r['ok'], json_encode(collect($r['checks'])->where('ok', false)->values()));
        $this->assertSame('2026-08-04', collect($r['operations'])->firstWhere('name', 'Ruhsat Giderleri')['date']);
    }
}
