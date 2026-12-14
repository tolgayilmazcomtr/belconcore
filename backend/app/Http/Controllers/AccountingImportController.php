<?php

namespace App\Http\Controllers;

use App\Models\ImportBatch;
use App\Services\Accounting\SheetImport\AccountingSheetImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Muhasebe Sheet / Excel aktarımı: önizleme (hiçbir şey yazmaz), aktarım ve geri alma.
 * Veri ya tarayıcıda okunan Excel sekmeleri (sheets) ya da "bağlantıya sahip herkes görüntüleyebilir" Sheet adresinden gelir.
 */
class AccountingImportController extends Controller
{
    private const TABS = ['GİDER', 'GELİR', 'ALACAKLAR', 'BORÇLAR', 'DASHBOARD'];

    public function __construct(private AccountingSheetImporter $importer) {}

    private function input(Request $request): array
    {
        $d = $request->validate([
            'url' => 'nullable|string|max:500', 'sheets' => 'nullable|array', 'sheets.*' => 'array', 'source_name' => 'nullable|string|max:255',
            'roles' => 'nullable|array', 'roles.*' => 'string|in:' . implode(',', array_keys(AccountingSheetImporter::ROLES)),
            'finance_account_id' => 'nullable|integer',
        ]);
        $sheets = $d['sheets'] ?? null;
        if (!$sheets && !empty($d['url'])) $sheets = $this->fetch($d['url']);
        abort_if(!$sheets, 422, 'Excel dosyası yükleyin veya Sheet bağlantısını girin.');
        // Hücreleri metne indir, aşırı büyük girdiyi sınırla
        $clean = [];
        foreach ($sheets as $name => $rows) {
            $clean[(string) $name] = array_map(fn($r) => array_map(fn($c) => is_scalar($c) ? (string) $c : '', array_slice((array) $r, 0, 30)), array_slice((array) $rows, 0, 5000));
        }
        return [$clean, $d['roles'] ?? [], $d['finance_account_id'] ?? null, $d['source_name'] ?? null];
    }

    private function fetch(string $url): array
    {
        if (!preg_match('~/spreadsheets/d/([a-zA-Z0-9_-]{20,})~', $url, $m)) abort(422, 'Geçerli bir Google Sheet bağlantısı girin.');
        $out = [];
        foreach (self::TABS as $tab) {
            $r = Http::timeout(20)->get("https://docs.google.com/spreadsheets/d/{$m[1]}/gviz/tq", ['tqx' => 'out:csv', 'sheet' => $tab]);
            if ($r->status() === 401 || $r->status() === 403 || str_contains((string) $r->header('Content-Type'), 'text/html')) {
                abort(422, 'Sheet okunamadı. Paylaşımı “Bağlantıya sahip herkes görüntüleyebilir” yapın ya da Dosya › İndir › Excel ile indirip yükleyin.');
            }
            if (!$r->successful()) continue;
            $rows = [];
            $fh = fopen('php://temp', 'r+');
            fwrite($fh, $r->body());
            rewind($fh);
            while (($row = fgetcsv($fh)) !== false) $rows[] = $row;
            fclose($fh);
            $out[$tab] = $rows;
        }
        return $out;
    }

    public function preview(Request $request)
    {
        [$sheets, $roles, $fa] = $this->input($request);
        return response()->json(['data' => $this->importer->plan($this->projectId($request), $sheets, $roles, $fa)]);
    }

    public function store(Request $request)
    {
        [$sheets, $roles, $fa, $name] = $this->input($request);
        $batch = $this->importer->execute($this->projectId($request), $sheets, $roles, $fa, $request->user()->id, $name);
        return response()->json(['data' => $batch, 'message' => 'Aktarım tamamlandı.'], 201);
    }

    public function batches(Request $request)
    {
        return response()->json(['data' => ImportBatch::where('project_id', $this->projectId($request))->with('creator:id,name')->withCount('records')->orderByDesc('id')->get()]);
    }

    public function revert(Request $request, int $id)
    {
        $b = ImportBatch::where('project_id', $this->projectId($request))->findOrFail($id);
        $this->importer->revert($b);
        return response()->json(['message' => 'Aktarım geri alındı; oluşturulan tüm kayıtlar silindi.']);
    }
}
