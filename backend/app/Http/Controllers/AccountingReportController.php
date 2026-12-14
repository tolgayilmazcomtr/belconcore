<?php

namespace App\Http\Controllers;

use App\Services\Accounting\PeriodLock;
use App\Services\Accounting\ReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /accounting/reports/{key}?from=&to=&format=csv
 * key: pnl, cashflow, receivables, payables, budget, unit-sales, vat, statement (account_id ile)
 */
class AccountingReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function show(Request $request, string $key)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'account_id' => 'nullable|integer', 'format' => 'nullable|in:json,csv,pdf']);
        $pid = (int) $this->projectId($request);
        $from = $request->filled('from') ? Carbon::parse($request->query('from'))->startOfDay() : now()->startOfYear();
        $to = $request->filled('to') ? Carbon::parse($request->query('to'))->endOfDay() : now()->endOfDay();

        $data = match ($key) {
            'pnl'         => $this->reports->pnl($pid, $from, $to),
            'cashflow'    => $this->reports->cashflow($pid),
            'receivables' => $this->reports->aging($pid, 'receivable'),
            'payables'    => $this->reports->aging($pid, 'payable'),
            'budget'      => $this->reports->budget($pid),
            'unit-sales'  => $this->reports->unitSales($pid),
            'vat'         => $this->reports->vat($pid, $from, $to),
            'statement'   => $this->reports->statement($pid, (int) $request->query('account_id'),
                                $request->filled('from') ? $from : null, $request->filled('to') ? $to : null),
            default       => abort(404, 'Bilinmeyen rapor.'),
        };

        return match ($request->query('format', 'json')) {
            'csv'   => $this->csv($key, $data),
            'pdf'   => $this->pdf($key, $data, $pid),
            default => response()->json(['data' => $data]),
        };
    }

    // ── Dönem kilidi ──

    public function periodLock(Request $request)
    {
        $until = PeriodLock::lockedUntil((int) $this->projectId($request));
        return response()->json(['data' => ['locked_until' => $until?->toDateString()]]);
    }

    public function updatePeriodLock(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['Admin', 'Accounting']), 403, 'Dönem kilidini yalnızca yönetici veya muhasebe değiştirebilir.');
        $data = $request->validate(['locked_until' => 'nullable|date|before_or_equal:today']);
        PeriodLock::set((int) $this->projectId($request), $data['locked_until'] ?? null);
        return $this->periodLock($request);
    }

    // ── Dışa aktarım ──

    /** Her raporun ana tablosu Excel uyumlu CSV (UTF-8 BOM, ';') */
    private function csv(string $key, array $d): StreamedResponse
    {
        [$head, $rows] = match ($key) {
            'pnl' => [['Ay', 'Satış (KDV hariç)', 'Alış (KDV hariç)', 'Brüt kâr', 'Kasa giriş', 'Kasa çıkış', 'Net nakit'],
                collect($d['months'])->map(fn($r) => [$r['month'], $r['revenue'], $r['cost'], $r['profit'], $r['cash_in'], $r['cash_out'], $r['cash_net']])],
            'cashflow' => [['Ay', 'Beklenen giriş', 'Beklenen çıkış', 'Net', 'Tahmini bakiye', 'Taksit tahsilatı', 'Çek tahsili', 'Fatura tahsilatı', 'Taksit ödemesi', 'Çek ödemesi', 'Fatura ödemesi', 'Hakediş'],
                collect($d['months'])->map(fn($r) => [$r['month'], $r['in'], $r['out'], $r['net'], $r['balance'], ...array_values($r['details'])])],
            'receivables', 'payables' => [['Cari', 'Vadesi gelmemiş', '1-30 gün', '31-60 gün', '61-90 gün', '90+ gün', 'Toplam', 'Kayıt'],
                collect($d['counterparties'])->map(fn($r) => [$r['counterparty'], $r['not_due'], $r['d1_30'], $r['d31_60'], $r['d61_90'], $r['d90p'], $r['total'], $r['count']])],
            'budget' => [['Kategori', 'Kalem', 'Durum', 'Bütçe', 'Taahhüt', 'Gerçekleşen', 'Ödenen', 'Kalan', 'Sapma %'],
                collect($d['categories'])->flatMap(fn($c) => collect($c['items'])->map(fn($r) => [$c['category'], $r['name'], $r['status'], $r['planned'], $r['committed'], $r['realized'], $r['paid'], $r['remaining'], $r['variance_rate'] !== null ? round($r['variance_rate'] * 100, 1) : '']))],
            'unit-sales' => [['Blok', 'Daire', 'Tip', 'm²', 'Durum', 'Liste fiyatı', 'Sahibi', 'Satış bedeli', 'Tahsil edilen', 'Kalan', 'Gecikmiş', 'Sonraki vade', 'Sonraki tutar'],
                collect($d['units'])->map(fn($r) => [$r['block'], $r['unit_no'], $r['unit_type'], $r['gross_area'], $r['status'], $r['list_price'], $r['owner'], $r['sale_price'], $r['paid'], $r['remaining'], $r['overdue'], $r['next_due_date'], $r['next_due_amount']])],
            'vat' => [['Ay', 'Hesaplanan KDV (satış)', 'İndirilecek KDV (alış)', 'Ödenecek / devreden'],
                collect($d['months'])->map(fn($r) => [$r['month'], $r['output_vat'], $r['input_vat'], $r['payable']])],
            'statement' => [['Tarih', 'Belge', 'Açıklama', 'Borç', 'Alacak', 'Bakiye'],
                collect($d['rows'])->map(fn($r) => [$r['date'], $r['ref'], $r['description'], $r['debit'], $r['credit'], $r['balance']])],
        };

        $num = fn($v) => is_float($v) || is_int($v) ? number_format((float) $v, 2, ',', '') : $v;
        return response()->streamDownload(function () use ($head, $rows, $num) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $head, ';');
            foreach ($rows as $r) fputcsv($out, array_map($num, $r), ';');
            fclose($out);
        }, "{$key}-" . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function pdf(string $key, array $d, int $pid)
    {
        abort_unless($key === 'statement', 404, 'Bu rapor için PDF yok; CSV kullanın.');
        $project = \App\Models\Project::find($pid);
        $html = view('pdf.statement', ['d' => $d, 'project' => $project])->render();
        return Pdf::loadHTML($html)->setPaper('a4')->stream('cari-ekstre-' . $d['account']['id'] . '.pdf');
    }
}
