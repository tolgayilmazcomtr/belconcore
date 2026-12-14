<?php

namespace App\Services\Accounting\SheetImport;

use App\Models\AccountingAccount;
use App\Models\AccountMovement;
use App\Models\Contract;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\ImportBatch;
use App\Models\ImportRecord;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Partner;
use App\Models\PartnerTransaction;
use App\Models\Voucher;
use App\Services\Accounting\InvoiceCalculator;
use App\Services\Accounting\VoucherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Muhasebe Sheet'ini projeye aktarır.
 *
 * Kişi rolleri: partner (ortak), customer (müşteri carisi), supplier (tedarikçi / taşeron carisi), expense (carisiz gider kalemi), income (carisiz gelir).
 * GİDER  · ortak → ortak para çekişi | cari + borç/avans etiketi → ödeme fişi (cari bize borçlanır) | cari diğer → faturasız gider faturası + ödeme | gider kalemi → kasa gideri
 * GELİR  · ortak → sermaye girişi | cari → tahsilat fişi | gelir kalemi → kasa geliri
 * ALACAKLAR · satış yapılan müşteri → satış bedeli cariye borç + satış sözleşmesi; diğer satırlar fişlerden zaten oluşur (kontrol edilir)
 * BORÇLAR · kalanı olan satır → tedarikçi carisine açılış alacağı
 * Kasa, gelir/gider toplamları, ortak bakiyeleri ve kalan alacaklar Sheet ile karşılaştırılır; tutmazsa aktarım yapılmaz.
 */
class AccountingSheetImporter
{
    public const ROLES = ['partner' => 'Ortak', 'customer' => 'Müşteri carisi', 'supplier' => 'Tedarikçi / taşeron carisi', 'expense' => 'Gider kalemi (carisiz)', 'income' => 'Gelir kalemi (carisiz)'];
    private const LOAN_TAGS = ['borc odeme', 'avans', 'borc', 'borc verme', 'emanet'];
    private const EXPENSE_WORDS = ['gider', 'masraf', 'harcama', 'harc', 'vergi', 'diger', 'planlanmamis', 'market', 'ulasim', 'yakit', 'kirtasiye', 'iletisim', 'personel', 'temizlik', 'yemek', 'saglik', 'is guvenligi', 'nalbur'];

    public function __construct(private VoucherService $vouchers) {}

    /** Rol önerisi ve var olan kayıtlarla eşleştirme */
    public function plan(int $projectId, array $sheets, array $roleOverrides = [], ?int $financeAccountId = null): array
    {
        $p = AccountingSheetParser::parse($sheets);
        $n = fn($s) => AccountingSheetParser::norm($s);
        $dashPartners = collect($p['dashboard']['partners'])->keyBy(fn($x) => $n($x['name']));
        $partners = Partner::where('project_id', $projectId)->get()->keyBy(fn($x) => $n($x->name));
        $accounts = AccountingAccount::where('project_id', $projectId)->get()->keyBy(fn($x) => $n($x->name));
        $saleNames = collect($p['gelir'])->filter(fn($r) => str_contains($n($r['etiket']), 'satis'))->map(fn($r) => $n($r['name']))->unique();

        $names = [];
        $touch = function (string $name, string $side, float $amt) use (&$names, $n) {
            $k = $n($name);
            $names[$k] ??= ['key' => $k, 'name' => $name, 'gelir' => 0.0, 'gider' => 0.0, 'alacak' => 0.0, 'borc' => 0.0];
            $names[$k][$side] += $amt;
        };
        foreach ($p['gider'] as $r) $touch($r['name'], 'gider', $r['amount']);
        foreach ($p['gelir'] as $r) $touch($r['name'], 'gelir', $r['amount']);
        foreach ($p['alacaklar'] as $r) $touch($r['name'], 'alacak', $r['amount']);
        foreach ($p['borclar'] as $r) $touch($r['name'], 'borc', $r['amount']);

        foreach ($names as $k => &$x) {
            $suggest = match (true) {
                $dashPartners->has($k) || $partners->has($k) => 'partner',
                $saleNames->contains($k) || $x['alacak'] > 0 && $x['gider'] == 0 && $x['gelir'] > 0 => 'customer',
                $x['gider'] > 0 && $x['gelir'] == 0 && $x['alacak'] == 0 && $x['borc'] == 0 && collect(self::EXPENSE_WORDS)->contains(fn($w) => str_contains($k, $w)) => 'expense',
                $x['gelir'] > 0 && $x['gider'] == 0 && $x['alacak'] == 0 && collect(['gelir', 'faiz', 'kira'])->contains(fn($w) => str_contains($k, $w)) => 'income',
                $x['alacak'] > 0 && $x['gider'] == 0 => 'customer',
                default => 'supplier',
            };
            $x['suggested'] = $suggest;
            $x['role'] = isset($roleOverrides[$x['name']]) && isset(self::ROLES[$roleOverrides[$x['name']]]) ? $roleOverrides[$x['name']] : $suggest;
            $x['existing'] = $x['role'] === 'partner' ? ($partners[$k]->id ?? null) : (in_array($x['role'], ['customer', 'supplier']) ? ($accounts[$k]->id ?? null) : null);
        }
        unset($x);

        $ops = $this->operations($p, $names);
        $fa = $financeAccountId ? FinanceAccount::where('project_id', $projectId)->find($financeAccountId) : null;
        $checks = $this->checks($p, $ops, $names);
        $warnings = [];
        if ($p['missing']) $warnings[] = 'Bulunamayan sekmeler: ' . implode(', ', $p['missing']) . '.';
        if ($fa && (float) $fa->balance != 0.0) $warnings[] = "Seçilen kasa “{$fa->name}” şu an " . number_format((float) $fa->balance, 2, ',', '.') . ' ₺ bakiyeli; aktarım bu bakiyenin üzerine eklenir.';
        if (collect($names)->where('role', 'partner')->count() && !\App\Models\PartnerShare::whereIn('partner_id', Partner::where('project_id', $projectId)->pluck('id'))->exists()) {
            $warnings[] = 'Ortakların pay oranları girilmemiş. Aktarımdan sonra Ortak Hesapları ekranından payları girin; “kim kime borçlu” hesabı paylara göre yapılır.';
        }
        $undated = collect($ops)->whereNull('date')->count();
        if ($undated) $warnings[] = "{$undated} satırın tarihi okunamadı; bu satırlar aktarılmaz.";
        $prev = ImportBatch::where('project_id', $projectId)->where('kind', 'accounting_sheet')->whereNull('reverted_at')->where('signature', $this->signature($p))->first();
        if ($prev) $warnings[] = "Bu veri {$prev->created_at->format('d.m.Y H:i')} tarihinde zaten aktarılmış. Tekrar aktarmak için önce o aktarımı geri alın.";

        return [
            'names' => array_values($names), 'operations' => $ops, 'checks' => $checks, 'warnings' => $warnings,
            'ok' => collect($checks)->every(fn($c) => $c['ok']) && !$prev && !$undated,
            'counts' => ['gider' => count($p['gider']), 'gelir' => count($p['gelir']), 'alacaklar' => count($p['alacaklar']), 'borclar' => count($p['borclar'])],
            'signature' => $this->signature($p), 'roles' => self::ROLES,
        ];
    }

    private function signature(array $p): string
    {
        return hash('sha256', json_encode([$p['gider'], $p['gelir'], $p['alacaklar'], $p['borclar']]));
    }

    private function operations(array $p, array $names): array
    {
        $n = fn($s) => AccountingSheetParser::norm($s);
        $role = fn($name) => $names[$n($name)]['role'] ?? 'supplier';
        $ops = [];
        foreach ($p['gider'] as $r) {
            $rl = $role($r['name']);
            $kind = match ($rl) {
                'partner' => 'partner_out',
                'customer', 'supplier' => in_array($n($r['etiket']), self::LOAN_TAGS) ? 'payment' : 'service_expense',
                default => 'expense',
            };
            $ops[] = $r + ['sheet' => 'GİDER', 'kind' => $kind, 'cash' => -$r['amount']];
        }
        $saleNames = [];
        foreach ($p['gelir'] as $r) {
            $rl = $role($r['name']);
            $kind = match ($rl) { 'partner' => 'partner_in', 'customer', 'supplier' => 'receipt', default => 'income' };
            if ($kind === 'receipt' && str_contains($n($r['etiket']), 'satis')) $saleNames[$n($r['name'])] = true;
            $ops[] = $r + ['sheet' => 'GELİR', 'kind' => $kind, 'cash' => $r['amount']];
        }
        foreach ($p['alacaklar'] as $r) {
            $isSale = isset($saleNames[$n($r['name'])]) || str_contains($n($r['label']), 'satis');
            if ($isSale && in_array($role($r['name']), ['customer', 'supplier'])) {
                $ops[] = ['key' => $r['key'], 'row' => $r['row'], 'sheet' => 'ALACAKLAR', 'kind' => 'sale', 'date' => $r['date'], 'name' => $r['name'], 'amount' => $r['amount'],
                    'etiket' => 'Satış', 'aciklama' => 'Satış bedeli' . ($r['note'] ? ' — ' . $r['note'] : ''), 'cash' => 0, 'expected_remaining' => $r['remaining']];
            }
        }
        foreach ($p['borclar'] as $r) {
            if ($r['remaining'] > 0.009 && in_array($role($r['name']), ['customer', 'supplier'])) {
                $ops[] = ['key' => $r['key'], 'row' => $r['row'], 'sheet' => 'BORÇLAR', 'kind' => 'opening_credit', 'date' => $r['date'], 'name' => $r['name'], 'amount' => $r['remaining'],
                    'etiket' => 'Açık borç', 'aciklama' => 'Sheet borç kaydı — kalan' . ($r['note'] ? ' — ' . $r['note'] : ''), 'cash' => 0];
            }
        }
        usort($ops, fn($a, $b) => [$a['date'] ?? '9999', $a['kind'] === 'sale' ? 0 : 1] <=> [$b['date'] ?? '9999', $b['kind'] === 'sale' ? 0 : 1]);
        return $ops;
    }

    private function checks(array $p, array $ops, array $names): array
    {
        $c = [];
        $fmt = fn($v) => round((float) $v, 2);
        $cash = $fmt(array_sum(array_column($ops, 'cash')));
        $d = $p['dashboard'];
        $c[] = ['label' => 'Kasa bakiyesi', 'expected' => $d['kasa'], 'actual' => $cash, 'ok' => $d['kasa'] === null || abs($d['kasa'] - $cash) < 0.01];
        $gelir = $fmt(collect($p['gelir'])->sum('amount'));
        $gider = $fmt(collect($p['gider'])->sum('amount'));
        $c[] = ['label' => 'Toplam gelir', 'expected' => $d['gelir'], 'actual' => $gelir, 'ok' => $d['gelir'] === null || abs($d['gelir'] - $gelir) < 0.01];
        $c[] = ['label' => 'Toplam gider', 'expected' => $d['gider'], 'actual' => $gider, 'ok' => $d['gider'] === null || abs($d['gider'] - $gider) < 0.01];

        $n = fn($s) => AccountingSheetParser::norm($s);
        foreach ($d['partners'] as $dp) {
            $in = $fmt(collect($ops)->where('kind', 'partner_in')->filter(fn($o) => $n($o['name']) === $n($dp['name']))->sum('amount'));
            $out = $fmt(collect($ops)->where('kind', 'partner_out')->filter(fn($o) => $n($o['name']) === $n($dp['name']))->sum('amount'));
            $c[] = ['label' => "Ortak {$dp['name']} — verilen", 'expected' => $fmt($dp['in']), 'actual' => $in, 'ok' => abs($dp['in'] - $in) < 0.01];
            $c[] = ['label' => "Ortak {$dp['name']} — çekilen", 'expected' => $fmt($dp['out']), 'actual' => $out, 'ok' => abs($dp['out'] - $out) < 0.01];
        }
        // Cari kalanları: satış − tahsilat + ödeme (hizmet gideri faturası ve ödemesi birbirini kapatır)
        foreach ($p['alacaklar'] as $a) {
            $mine = collect($ops)->filter(fn($o) => $n($o['name']) === $n($a['name']));
            if (($names[$n($a['name'])]['role'] ?? '') === 'partner') continue;
            $bal = $fmt($mine->where('kind', 'sale')->sum('amount') + $mine->where('kind', 'payment')->sum('amount') - $mine->where('kind', 'receipt')->sum('amount') - $mine->where('kind', 'opening_credit')->sum('amount'));
            $c[] = ['label' => "Alacak {$a['name']} — kalan", 'expected' => $a['remaining'], 'actual' => $bal, 'ok' => abs($a['remaining'] - $bal) < 0.01];
        }
        return $c;
    }

    /** Planı uygular. Tüm işlem tek veritabanı işlemidir; hata olursa hiçbir şey yazılmaz. */
    public function execute(int $projectId, array $sheets, array $roleOverrides, ?int $financeAccountId, int $userId, ?string $sourceName = null, bool $force = false): ImportBatch
    {
        $plan = $this->plan($projectId, $sheets, $roleOverrides, $financeAccountId);
        if (!$plan['ok'] && !$force) throw ValidationException::withMessages(['plan' => 'Kontroller tutmuyor veya veri zaten aktarılmış; önizlemeyi inceleyin.']);

        return DB::transaction(function () use ($projectId, $plan, $financeAccountId, $userId, $sourceName) {
            $batch = ImportBatch::create(['project_id' => $projectId, 'kind' => 'accounting_sheet', 'source_name' => $sourceName, 'signature' => $plan['signature'], 'created_by' => $userId]);
            $rec = fn($m, ?string $key = null) => ImportRecord::create(['import_batch_id' => $batch->id, 'model_type' => get_class($m), 'model_id' => $m->id, 'row_key' => $key]);

            $fa = $financeAccountId ? FinanceAccount::where('project_id', $projectId)->findOrFail($financeAccountId) : null;
            if (!$fa) {
                $fa = FinanceAccount::where('project_id', $projectId)->where('type', 'cash')->where('name', 'Merkez Kasa')->first();
                if (!$fa) { $fa = FinanceAccount::create(['project_id' => $projectId, 'type' => 'cash', 'name' => 'Merkez Kasa', 'currency' => 'TRY', 'balance' => 0, 'opening_balance' => 0, 'status' => 'active']); $rec($fa); }
            }

            // Ortaklar ve cariler
            $partnerIds = [];
            $accountIds = [];
            $both = [];
            foreach ($plan['operations'] as $o) $both[AccountingSheetParser::norm($o['name'])][$o['sheet']] = true;
            foreach ($plan['names'] as $x) {
                if (!isset($both[$x['key']])) continue; // hareketi olmayan isim (ör. kapanmış borç) için kayıt açılmaz
                if ($x['role'] === 'partner') {
                    $pt = $x['existing'] ? Partner::find($x['existing']) : null;
                    if (!$pt) { $pt = Partner::create(['project_id' => $projectId, 'name' => $x['name'], 'type' => 'person', 'is_active' => true]); $rec($pt); }
                    $partnerIds[$x['key']] = $pt->id;
                } elseif (in_array($x['role'], ['customer', 'supplier'])) {
                    $acc = $x['existing'] ? AccountingAccount::find($x['existing']) : null;
                    if (!$acc) {
                        $sides = $both[$x['key']] ?? [];
                        $type = isset($sides['GİDER']) && (isset($sides['GELİR']) || isset($sides['ALACAKLAR'])) ? 'both' : $x['role'];
                        $acc = AccountingAccount::create(['project_id' => $projectId, 'type' => $type, 'name' => $x['name'], 'status' => 'active', 'balance' => 0, 'tags' => ['sheet-aktarim']]);
                        $rec($acc);
                    }
                    $accountIds[$x['key']] = $acc->id;
                }
            }

            $summary = ['partner_in' => 0, 'partner_out' => 0, 'receipt' => 0, 'payment' => 0, 'service_expense' => 0, 'expense' => 0, 'income' => 0, 'sale' => 0, 'opening_credit' => 0];
            foreach ($plan['operations'] as $o) {
                if (!$o['date']) continue;
                $k = AccountingSheetParser::norm($o['name']);
                $desc = trim(implode(' · ', array_filter([$o['aciklama'], $o['imalat'] ?? null, $o['not'] ?? null])));
                $tag = trim(($o['etiket'] ?? '') ?: 'Diğer');
                $ref = "Sheet {$o['sheet']} #" . ($o['no'] ?? $o['row']);

                switch ($o['kind']) {
                    case 'partner_in':
                    case 'partner_out':
                        $t = PartnerTransaction::create(['project_id' => $projectId, 'partner_id' => $partnerIds[$k], 'date' => $o['date'],
                            'type' => $o['kind'] === 'partner_in' ? 'capital_in' : 'withdrawal', 'amount' => $o['amount'], 'finance_account_id' => $fa->id,
                            'description' => mb_substr("$tag — $desc ($ref)", 0, 255), 'created_by' => $userId]);
                        $rec($t, $o['key']);
                        break;

                    case 'expense':
                    case 'income':
                        $t = FinanceTransaction::create(['project_id' => $projectId, 'account_id' => $fa->id, 'type' => $o['kind'], 'amount' => $o['amount'], 'date' => $o['date'],
                            'description' => mb_substr("{$o['name']} — $desc", 0, 255), 'category' => $tag, 'reference' => $ref, 'created_by' => $userId]);
                        $rec($t, $o['key']);
                        break;

                    case 'service_expense':
                        $calc = InvoiceCalculator::compute([['quantity' => 1, 'unit_price' => $o['amount'], 'tax_rate' => 0]], 0);
                        $inv = Invoice::create(['project_id' => $projectId, 'type' => 'purchase', 'kind' => 'normal', 'account_id' => $accountIds[$k], 'invoice_no' => null,
                            'date' => $o['date'], 'due_date' => $o['date'], 'description' => mb_substr("$tag — $desc", 0, 255), 'category' => $tag, 'currency' => 'TRY', 'fx_rate' => 1,
                            'document_type' => 'paper', 'notes' => "Faturasız gider — $ref", 'tags' => ['sheet-aktarim'], 'stopaj_rate' => 0,
                            'subtotal' => $calc['subtotal'], 'discount_total' => $calc['discount_total'], 'tax_total' => $calc['tax_total'], 'tevkifat_total' => $calc['tevkifat_total'],
                            'stopaj_amount' => $calc['stopaj_amount'], 'total' => $calc['total'], 'paid_amount' => 0, 'remaining' => $calc['total'], 'status' => 'sent']);
                        InvoiceItem::create(['invoice_id' => $inv->id, 'description' => mb_substr($tag . ($o['imalat'] ? ' — ' . $o['imalat'] : ''), 0, 255), 'quantity' => 1, 'unit' => 'Götürü',
                            'unit_price' => $o['amount'], 'tax_rate' => 0, 'discount_rate' => 0, 'tevkifat_rate' => 0, 'sort_order' => 0] + $calc['lines'][0]);
                        $rec($inv, $o['key']);
                        $v = $this->vouchers->create($projectId, ['accounting_account_id' => $accountIds[$k], 'direction' => 'payment', 'date' => $o['date'],
                            'description' => mb_substr("$tag — $desc", 0, 255), 'tags' => ['sheet-aktarim'],
                            'lines' => [['method' => 'cash', 'amount' => $o['amount'], 'finance_account_id' => $fa->id, 'description' => $ref]],
                            'allocations' => [['invoice_id' => $inv->id, 'amount' => $o['amount']]]], $userId);
                        $this->categorize($v, $tag);
                        $rec($v, $o['key']);
                        break;

                    case 'payment':
                    case 'receipt':
                        $v = $this->vouchers->create($projectId, ['accounting_account_id' => $accountIds[$k], 'direction' => $o['kind'], 'date' => $o['date'],
                            'description' => mb_substr("$tag — $desc", 0, 255), 'tags' => ['sheet-aktarim'],
                            'lines' => [['method' => 'cash', 'amount' => $o['amount'], 'finance_account_id' => $fa->id, 'description' => $ref]], 'auto_allocate' => false], $userId);
                        $this->categorize($v, $tag);
                        $rec($v, $o['key']);
                        break;

                    case 'sale':
                        $m = AccountMovement::create(['project_id' => $projectId, 'accounting_account_id' => $accountIds[$k], 'date' => $o['date'], 'type' => 'sale',
                            'debit' => $o['amount'], 'credit' => 0, 'description' => mb_substr("Daire satış bedeli — {$o['name']} ($ref)", 0, 255), 'ref' => 'Satış', 'created_by' => $userId]);
                        $rec($m, $o['key']);
                        $note = collect($plan['operations'])->filter(fn($x) => $x['kind'] === 'receipt' && AccountingSheetParser::norm($x['name']) === $k)->pluck('aciklama')->first();
                        $ct = Contract::create(['project_id' => $projectId, 'type' => 'customer_sale', 'title' => mb_substr("Daire satışı — {$o['name']}", 0, 255), 'counterparty' => $o['name'],
                            'accounting_account_id' => $accountIds[$k], 'total_value' => $o['amount'], 'contract_date' => $o['date'], 'start_date' => $o['date'], 'status' => 'active',
                            'description' => mb_substr("Sheet aktarımı. Tahsilatlar cari ekstresindedir." . ($note ? " Not: $note" : ''), 0, 2000), 'created_by' => $userId,
                            'contract_no' => app(\App\Services\Contracts\ContractComposer::class)->nextNo($projectId)]);
                        $rec($ct, $o['key']);
                        break;

                    case 'opening_credit':
                        $m = AccountMovement::create(['project_id' => $projectId, 'accounting_account_id' => $accountIds[$k], 'date' => $o['date'], 'type' => 'opening',
                            'debit' => 0, 'credit' => $o['amount'], 'description' => mb_substr("{$o['aciklama']} ($ref)", 0, 255), 'created_by' => $userId]);
                        $rec($m, $o['key']);
                        break;
                }
                $summary[$o['kind']] = ($summary[$o['kind']] ?? 0) + 1;
            }

            foreach ($accountIds as $id) AccountingAccount::find($id)?->recalculateBalance();
            $fa->recalculate();
            $batch->update(['summary' => $summary + [
                'finance_account_id' => $fa->id, 'finance_account' => $fa->name, 'kasa_after' => (float) $fa->fresh()->balance,
                'accounts' => count($accountIds), 'partners' => count($partnerIds), 'checks' => $plan['checks'],
            ]]);
            return $batch->fresh();
        });
    }

    /** Fiş kasa hareketine Sheet etiketini kategori olarak yazar (raporlarda gider/gelir türü görünsün) */
    private function categorize(Voucher $v, string $tag): void
    {
        FinanceTransaction::where('source_type', 'voucher_line')->whereIn('source_id', $v->lines->pluck('id'))->update(['category' => $tag]);
    }

    /** Aktarımı geri alır: oluşturulan tüm kayıtlar ters sırayla silinir */
    public function revert(ImportBatch $batch): void
    {
        if ($batch->reverted_at) throw ValidationException::withMessages(['batch' => 'Bu aktarım zaten geri alınmış.']);
        DB::transaction(function () use ($batch) {
            $accounts = [];
            $finance = [];
            foreach ($batch->records()->orderByDesc('id')->get() as $r) {
                $m = $r->model_type::find($r->model_id);
                if (!$m) continue;
                switch ($r->model_type) {
                    case Voucher::class: $accounts[] = $m->accounting_account_id; $this->vouchers->delete($m); break;
                    case Invoice::class: $accounts[] = $m->account_id; $m->items()->delete(); $m->delete(); break;
                    case AccountMovement::class: $accounts[] = $m->accounting_account_id; $m->delete(); break;
                    case FinanceTransaction::class: $finance[] = $m->account_id; $m->delete(); break;
                    case PartnerTransaction::class: $m->delete(); break;
                    case Contract::class: $m->delete(); break;
                    case AccountingAccount::class:
                        if (!$m->movements()->exists() && !Invoice::where('account_id', $m->id)->exists() && !Voucher::where('accounting_account_id', $m->id)->exists()) $m->delete();
                        break;
                    case Partner::class: if (!PartnerTransaction::where('partner_id', $m->id)->exists()) $m->delete(); break;
                    case FinanceAccount::class: if (!FinanceTransaction::where('account_id', $m->id)->exists()) $m->delete(); break;
                }
            }
            foreach (array_unique(array_filter($accounts)) as $id) AccountingAccount::find($id)?->recalculateBalance();
            foreach (array_unique(array_filter(array_merge($finance, [$batch->summary['finance_account_id'] ?? null]))) as $id) FinanceAccount::find($id)?->recalculate();
            $batch->update(['reverted_at' => now()]);
        });
    }
}
