<?php

namespace App\Services\Accounting\SheetImport;

use Carbon\Carbon;

/**
 * Belcon muhasebe Sheet biçimini okur: GİDER, GELİR, ALACAKLAR, BORÇLAR ve DASHBOARD sekmeleri.
 * Girdi: sekme adı => satırlar (hücre metinleri). Excel yüklemesi tarayıcıda, Sheet bağlantısı sunucuda bu biçime çevrilir.
 */
class AccountingSheetParser
{
    public static function norm(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s), 'UTF-8');
        $s = strtr($s, ['ı' => 'i', 'İ' => 'i', 'i̇' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c']);
        return preg_replace('/\s+/u', ' ', $s);
    }

    public static function amount($v): ?float
    {
        if (is_int($v) || is_float($v)) return (float) $v;
        $s = trim((string) $v);
        if ($s === '') return null;
        $neg = str_contains($s, '-') || (str_starts_with($s, '(') && str_ends_with($s, ')'));
        $s = preg_replace('/[^\d.,]/u', '', $s);
        if ($s === '') return null;
        $c = strrpos($s, ',');
        $d = strrpos($s, '.');
        if ($c !== false && $d !== false) {
            // İkisi de varsa sondaki ondalık ayracıdır: 1.250.000,50 (TR) veya 1,250,000.50 (EN)
            $s = $c > $d ? str_replace(',', '.', str_replace('.', '', $s)) : str_replace(',', '', $s);
        } elseif ($c !== false) {
            $s = preg_match('/,\d{1,2}$/', $s) && substr_count($s, ',') === 1 ? str_replace(',', '.', $s) : str_replace(',', '', $s);
        } elseif ($d !== false && (substr_count($s, '.') > 1 || preg_match('/\.\d{3}$/', $s))) {
            $s = str_replace('.', '', $s); // 1.250.000
        }
        $n = (float) $s;
        return $neg ? -$n : $n;
    }

    public static function date($v): ?string
    {
        $s = trim((string) $v);
        if ($s === '') return null;
        if (is_numeric($s) && (float) $s > 20000 && (float) $s < 80000) return Carbon::create(1899, 12, 30)->addDays((int) $s)->toDateString(); // Excel seri no
        foreach (['d.m.Y', 'd/m/Y', 'Y-m-d', 'd.m.y', 'j.n.Y'] as $f) {
            try { $d = Carbon::createFromFormat('!' . $f, $s); if ($d && $d->year > 2000 && $d->year < 2100) return $d->toDateString(); } catch (\Throwable) {}
        }
        return null;
    }

    /** Sekmeyi ada göre bulur (büyük/küçük harf ve Türkçe karakter duyarsız) */
    public static function sheet(array $sheets, string $name): ?array
    {
        foreach ($sheets as $k => $rows) if (self::norm($k) === self::norm($name)) return array_values((array) $rows);
        return null;
    }

    /** Başlık satırını bulup her satırı [başlık => değer] dizisine çevirir. Boş sütun başlıkları col7, col8 olur. */
    public static function table(?array $rows, array $mustHave = ['tarih', 'tutar']): array
    {
        if (!$rows) return [];
        $hi = null;
        foreach (array_slice($rows, 0, 10, true) as $i => $r) {
            $cells = array_map(fn($c) => self::norm((string) $c), (array) $r);
            $ok = true;
            foreach ($mustHave as $m) if (!collect($cells)->contains(fn($c) => str_starts_with($c, $m))) { $ok = false; break; }
            if ($ok) { $hi = $i; break; }
        }
        if ($hi === null) return [];
        $head = [];
        foreach ((array) $rows[$hi] as $j => $h) {
            $n = self::norm((string) $h);
            $head[$j] = match (true) {
                $n === '' => 'col' . $j,
                str_starts_with($n, 'cari') => 'cari',
                str_starts_with($n, 'tutar') => 'tutar',
                str_starts_with($n, 'tarih') => 'tarih',
                str_starts_with($n, 'aciklama') => 'aciklama',
                str_starts_with($n, 'odenen') => 'odenen',
                default => $n,
            };
        }
        $out = [];
        foreach (array_slice($rows, $hi + 1, null, true) as $i => $r) {
            $row = ['_row' => $i + 1];
            foreach ((array) $r as $j => $c) if (isset($head[$j])) $row[$head[$j]] = is_string($c) ? trim($c) : $c;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @return array{gider:array,gelir:array,alacaklar:array,borclar:array,dashboard:array,missing:array}
     */
    public static function parse(array $sheets): array
    {
        $missing = [];
        $tx = function (string $name, string $kind) use ($sheets, &$missing) {
            $rows = self::sheet($sheets, $name);
            if ($rows === null) { $missing[] = $name; return []; }
            $out = [];
            foreach (self::table($rows) as $r) {
                $amt = self::amount($r['tutar'] ?? null);
                $name = trim((string) ($r['cari'] ?? ''));
                if (!$amt || $name === '') continue;
                $out[] = [
                    'key' => $kind . '-' . ($r['no'] ?? $r['_row']), 'row' => $r['_row'], 'no' => $r['no'] ?? null, 'date' => self::date($r['tarih'] ?? null),
                    'name' => $name, 'amount' => round(abs($amt), 2), 'etiket' => trim((string) ($r['etiket'] ?? '')),
                    'aciklama' => trim((string) ($r['aciklama'] ?? '')), 'imalat' => trim((string) ($r['imalat'] ?? $r['daire'] ?? '')),
                    'not' => trim((string) ($r['not'] ?? '')), 'makbuz' => trim((string) ($r['makbuz no'] ?? '')), 'fatura' => trim((string) ($r['fatura'] ?? '')),
                ];
            }
            return $out;
        };
        $bal = function (string $name, string $kind) use ($sheets) {
            $out = [];
            foreach (self::table(self::sheet($sheets, $name)) as $r) {
                $name = trim((string) ($r['cari'] ?? ''));
                $amt = self::amount($r['tutar'] ?? null);
                if ($name === '' || !$amt) continue;
                $out[] = ['key' => $kind . '-' . ($r['no'] ?? $r['_row']), 'row' => $r['_row'], 'date' => self::date($r['tarih'] ?? null), 'name' => $name,
                    'amount' => round(abs($amt), 2), 'paid' => round(abs((float) self::amount($r['odenen'] ?? 0)), 2), 'remaining' => round((float) self::amount($r['kalan'] ?? 0), 2),
                    'label' => trim((string) ($r['col6'] ?? '')), 'note' => trim((string) ($r['col7'] ?? ''))];
            }
            return $out;
        };

        return [
            'gider' => $tx('GİDER', 'G'), 'gelir' => $tx('GELİR', 'E'),
            'alacaklar' => $bal('ALACAKLAR', 'A'), 'borclar' => $bal('BORÇLAR', 'B'),
            'dashboard' => self::dashboard(self::sheet($sheets, 'DASHBOARD') ?? []),
            'missing' => $missing,
        ];
    }

    /** DASHBOARD: KASA / TOPLAM GELİR / TOPLAM GİDER ve ortak bakiyeleri (HESAP · VERİLEN · ÇEKİLEN) */
    public static function dashboard(array $rows): array
    {
        $out = ['kasa' => null, 'gelir' => null, 'gider' => null, 'partners' => []];
        foreach ($rows as $i => $r) {
            foreach ((array) $r as $j => $c) {
                $n = self::norm((string) $c);
                $below = $rows[$i + 1][$j] ?? null;
                if ($n === 'kasa') $out['kasa'] = self::amount($below);
                if ($n === 'toplam gelir') $out['gelir'] = self::amount($below);
                if ($n === 'toplam gider') $out['gider'] = self::amount($below);
                if ($n === 'hesap') {
                    for ($k = $i + 1; $k < count($rows); $k++) {
                        $name = trim((string) ($rows[$k][$j] ?? ''));
                        if ($name === '') break;
                        $out['partners'][] = ['name' => $name, 'in' => self::amount($rows[$k][$j + 1] ?? null) ?? 0, 'out' => self::amount($rows[$k][$j + 2] ?? null) ?? 0];
                    }
                }
            }
        }
        return $out;
    }
}
