<?php

namespace App\Services\Contracts;

use App\Models\AccountingAccount;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Setting;
use App\Models\Unit;
use Carbon\Carbon;

/**
 * Şablondaki {{grup.alan}} yer tutucularının kataloğu ve değer üretimi.
 * Değerler: proje/firma ayarları + seçilen daire, müşteri, cari + sihirbazda girilenler.
 */
class ContractVariables
{
    public const SETTINGS_KEY = 'contract_settings';

    /** [anahtar => [etiket, örnek]] — editör kenar çubuğu ve örnek önizleme için */
    public const CATALOG = [
        'Firma (biz)' => [
            'firma.unvan' => ['Ticaret unvanı', 'Örnek İnşaat Ltd. Şti.'],
            'firma.adres' => ['Adres', 'Örnek Mah. Deneme Sk. No:1 Merkez / VAN'],
            'firma.vergi_dairesi' => ['Vergi dairesi', 'Van'],
            'firma.vergi_no' => ['Vergi no', '1234567890'],
            'firma.telefon' => ['Telefon', '0432 000 00 00'],
            'firma.eposta' => ['E-posta', 'info@ornek.com'],
            'firma.yetkili' => ['Yetkili kişi', 'Ali Örnek'],
            'firma.yetki_belge_no' => ['Müteahhitlik yetki belge no', '0000000000000000'],
            'firma.iban' => ['Tahsilat IBAN', 'TR00 0000 0000 0000 0000 0000 00'],
        ],
        'Proje' => [
            'proje.ad' => ['Proje adı', 'Örnek Konutları'],
            'proje.konum' => ['Konum (il, ilçe, mahalle)', 'Van ili, Edremit ilçesi, Örnek Mahallesi'],
            'proje.ada_parsel' => ['Ada / parsel', '1234 ada 5 parsel'],
            'proje.tanim' => ['Proje tanımı', '2 blok, zemin + 5 normal kat, toplam 48 daire'],
            'proje.ruhsat_no' => ['Yapı ruhsatı no', '2026/123'],
            'proje.ruhsat_tarihi' => ['Yapı ruhsatı tarihi', '01.03.2026'],
            'proje.teslim_tarihi' => ['Planlanan teslim tarihi', '30.06.2027'],
            'proje.mahkeme' => ['Yetkili mahkeme yeri', 'Van'],
            'proje.tapu_mudurlugu' => ['Tapu müdürlüğü', 'Van Tapu Müdürlüğü'],
        ],
        'Daire' => [
            'daire.kod' => ['Satış kodu', 'B-12'],
            'daire.blok' => ['Blok', 'B Blok'],
            'daire.kat' => ['Kat', '4'],
            'daire.no' => ['Daire no', '12'],
            'daire.tip' => ['Tip', '3+1'],
            'daire.brut_m2' => ['Brüt m²', '160'],
            'daire.net_m2' => ['Net m²', '135'],
            'daire.cephe' => ['Cephe', 'Güney'],
            'daire.liste_fiyati' => ['Liste fiyatı', '8.000.000,00 TL'],
        ],
        'Alıcı (müşteri)' => [
            'alici.ad_soyad' => ['Ad soyad / unvan', 'Ayşe Örnek'],
            'alici.tc_no' => ['T.C. kimlik no', '11111111111'],
            'alici.adres' => ['Adres', 'Örnek Mah. 1. Sk. No:2 İpekyolu / VAN'],
            'alici.telefon' => ['Telefon', '530 111 22 33'],
            'alici.eposta' => ['E-posta', 'ayse@example.com'],
            'alici.vergi_dairesi' => ['Vergi dairesi', 'Van'],
            'alici.vergi_no' => ['Vergi no', ''],
        ],
        'Cari (taşeron / tedarikçi)' => [
            'cari.unvan' => ['Unvan / ad soyad', 'Örnek Yapı Taahhüt'],
            'cari.adres' => ['Adres', 'Sanayi Mah. 3. Sk. No:4 Tuşba / VAN'],
            'cari.vergi_dairesi' => ['Vergi dairesi', 'Van'],
            'cari.vergi_no' => ['Vergi no / TCKN', '9876543210'],
            'cari.telefon' => ['Telefon', '530 111 22 44'],
            'cari.eposta' => ['E-posta', 'info@example.com'],
            'cari.yetkili' => ['Yetkili kişi', 'Mehmet Örnek'],
            'cari.iban' => ['IBAN', 'TR00 0000 0000 0000 0000 0000 00'],
        ],
        'Sözleşme' => [
            'sozlesme.no' => ['Sözleşme no', 'SZ-2026-0001'],
            'sozlesme.tarih' => ['Sözleşme tarihi', '14.12.2026'],
            'sozlesme.bedel' => ['Toplam bedel', '8.000.000,00 TL'],
            'sozlesme.bedel_yazi' => ['Toplam bedel (yazıyla)', 'Sekiz Milyon Türk Lirası'],
            'sozlesme.odenen' => ['Ödenmiş tutar', '2.000.000,00 TL'],
            'sozlesme.odenen_yazi' => ['Ödenmiş tutar (yazıyla)', 'İki Milyon Türk Lirası'],
            'sozlesme.kalan' => ['Kalan tutar', '6.000.000,00 TL'],
            'sozlesme.kalan_yazi' => ['Kalan tutar (yazıyla)', 'Altı Milyon Türk Lirası'],
            'sozlesme.taksit_sayisi' => ['Ödeme planı satır sayısı', '6'],
            'sozlesme.baslangic' => ['İşe başlama tarihi', '01.01.2027'],
            'sozlesme.bitis' => ['İş bitim / teslim tarihi', '30.06.2027'],
            'sozlesme.nusha' => ['Nüsha sayısı', '2'],
            'bugun' => ['Bugünün tarihi', '14.12.2026'],
        ],
        'Tablolar ve bloklar' => [
            'tablo.odeme_plani' => ['Ödeme planı tablosu', ''],
            'tablo.barter_daireler' => ['Barter (verilecek) daireler tablosu', ''],
            'tablo.arsa_sahipleri' => ['Arsa sahipleri tablosu', ''],
            'tablo.dagitim_listesi' => ['Bağımsız bölüm dağıtım listesi', ''],
            'imza.alani' => ['İmza alanı (taraflara göre)', ''],
        ],
    ];

    public const METHODS = ['cash' => 'Nakit', 'bank' => 'Havale / EFT', 'check' => 'Çek', 'note' => 'Senet', 'apartment' => 'Daire (barter)',
        'vehicle' => 'Araç takası', 'credit' => 'Banka kredisi', 'other' => 'Diğer'];

    public static function settings(int $projectId): array
    {
        $p = Project::find($projectId);
        $s = (array) Setting::get(self::SETTINGS_KEY, [], $projectId);
        $def = [
            'firma_unvan' => $p?->company_name ?: $p?->name, 'firma_adres' => $p?->company_address, 'firma_vergi_dairesi' => $p?->tax_office,
            'firma_vergi_no' => $p?->tax_number, 'firma_telefon' => $p?->company_phone, 'firma_eposta' => $p?->company_email,
            'yetkili' => null, 'yetki_belge_no' => null, 'firma_iban' => null,
            'proje_konum' => null, 'ada_parsel' => null, 'proje_tanim' => null, 'ruhsat_no' => null, 'ruhsat_tarihi' => null,
            'teslim_tarihi' => null, 'mahkeme' => null, 'tapu_mudurlugu' => null,
        ];
        foreach ($def as $k => $v) if (!isset($s[$k]) || $s[$k] === '' || $s[$k] === null) $s[$k] = $v;
        return $s;
    }

    public static function date($v): ?string
    {
        if (!$v) return null;
        try { return Carbon::parse($v)->format('d.m.Y'); } catch (\Throwable) { return (string) $v; }
    }

    public static function unitCode(?Unit $u): ?string
    {
        if (!$u) return null;
        $b = $u->block?->code ?: $u->block?->name;
        return $b ? "{$b}-{$u->unit_no}" : (string) $u->unit_no;
    }

    public static function unitLabel(?Unit $u): string
    {
        if (!$u) return '';
        return trim(($u->block?->name ? $u->block->name . ' · ' : '') . 'Kat ' . ($u->floor_no ?? '-') . ' · No ' . $u->unit_no . ' · ' . $u->unit_type);
    }

    /**
     * Değer haritası. $d: sihirbaz verisi (party, parties, payment_plan, barter_units, distribution, fields, unit_overrides ...)
     * @return array<string,string|null> HTML olmayan değerler düz metindir; tablo.* ve imza.* hazır HTML'dir.
     */
    public static function build(int $projectId, array $d, ?string $contractNo = null, string $type = 'other'): array
    {
        $s = self::settings($projectId);
        $f = (array) ($d['fields'] ?? []);
        $p = Project::find($projectId);
        $unit = !empty($d['unit_id']) ? Unit::with('block')->where('project_id', $projectId)->find($d['unit_id']) : null;
        $cust = !empty($d['customer_id']) ? Customer::where('project_id', $projectId)->find($d['customer_id']) : null;
        $acc = !empty($d['accounting_account_id']) ? AccountingAccount::where('project_id', $projectId)->find($d['accounting_account_id']) : null;
        $party = (array) ($d['party'] ?? []);
        $uo = (array) ($d['unit_overrides'] ?? []);
        $total = (float) ($d['total_value'] ?? 0);
        $plan = array_values(array_filter((array) ($d['payment_plan'] ?? []), fn($r) => is_array($r) && (float) ($r['amount'] ?? 0) > 0));
        $paid = array_sum(array_map(fn($r) => ($r['status'] ?? '') === 'paid' ? (float) $r['amount'] : 0, $plan));
        $pick = fn(...$xs) => collect($xs)->first(fn($x) => $x !== null && $x !== '');

        $custName = $cust ? ($cust->type === 'corporate' && $cust->company_name ? $cust->company_name : trim("{$cust->first_name} {$cust->last_name}")) : null;
        $custAddr = $cust ? trim(implode(' ', array_filter([$cust->address, $cust->district ? $cust->district . ($cust->city ? ' / ' . $cust->city : '') : $cust->city]))) : null;

        $v = [
            'firma.unvan' => $s['firma_unvan'], 'firma.adres' => $s['firma_adres'], 'firma.vergi_dairesi' => $s['firma_vergi_dairesi'],
            'firma.vergi_no' => $s['firma_vergi_no'], 'firma.telefon' => $s['firma_telefon'], 'firma.eposta' => $s['firma_eposta'],
            'firma.yetkili' => $s['yetkili'], 'firma.yetki_belge_no' => $s['yetki_belge_no'], 'firma.iban' => $s['firma_iban'],

            'proje.ad' => $p?->name, 'proje.konum' => $pick($f['proje_konum'] ?? null, $s['proje_konum']),
            'proje.ada_parsel' => $pick($f['ada_parsel'] ?? null, $s['ada_parsel']), 'proje.tanim' => $pick($f['proje_tanim'] ?? null, $s['proje_tanim']),
            'proje.ruhsat_no' => $s['ruhsat_no'], 'proje.ruhsat_tarihi' => self::date($s['ruhsat_tarihi']),
            'proje.teslim_tarihi' => self::date($s['teslim_tarihi']), 'proje.mahkeme' => $s['mahkeme'], 'proje.tapu_mudurlugu' => $s['tapu_mudurlugu'],

            'daire.kod' => $pick($uo['kod'] ?? null, self::unitCode($unit)), 'daire.blok' => $unit?->block?->name, 'daire.kat' => $unit?->floor_no,
            'daire.no' => $unit?->unit_no, 'daire.tip' => $pick($uo['tip'] ?? null, $unit?->unit_type),
            'daire.brut_m2' => $pick($uo['brut_m2'] ?? null, $unit?->gross_area ? rtrim(rtrim(number_format((float) $unit->gross_area, 2, ',', '.'), '0'), ',') : null),
            'daire.net_m2' => $pick($uo['net_m2'] ?? null, $unit?->net_area ? rtrim(rtrim(number_format((float) $unit->net_area, 2, ',', '.'), '0'), ',') : null),
            'daire.cephe' => $uo['cephe'] ?? null, 'daire.liste_fiyati' => $unit?->list_price ? TurkishNumber::format((float) $unit->list_price) : null,

            'alici.ad_soyad' => $pick($party['ad_soyad'] ?? null, $custName), 'alici.tc_no' => $pick($party['tc_no'] ?? null, $cust?->type === 'individual' ? $cust?->tax_number : null),
            'alici.adres' => $pick($party['adres'] ?? null, $custAddr), 'alici.telefon' => $pick($party['telefon'] ?? null, $cust?->phone),
            'alici.eposta' => $pick($party['eposta'] ?? null, $cust?->email), 'alici.vergi_dairesi' => $pick($party['vergi_dairesi'] ?? null, $cust?->tax_office),
            'alici.vergi_no' => $pick($party['vergi_no'] ?? null, $cust?->type === 'corporate' ? $cust?->tax_number : null),

            'cari.unvan' => $pick($party['unvan'] ?? null, $acc?->name), 'cari.adres' => $pick($party['adres'] ?? null, $acc ? trim($acc->address . ($acc->city ? ' / ' . $acc->city : '')) : null),
            'cari.vergi_dairesi' => $pick($party['vergi_dairesi'] ?? null, $acc?->tax_office), 'cari.vergi_no' => $pick($party['vergi_no'] ?? null, $acc?->tax_number),
            'cari.telefon' => $pick($party['telefon'] ?? null, $acc?->phone), 'cari.eposta' => $pick($party['eposta'] ?? null, $acc?->email),
            'cari.yetkili' => $pick($party['yetkili'] ?? null, $acc?->contact_person), 'cari.iban' => $pick($party['iban'] ?? null, $acc?->iban),

            'sozlesme.no' => $contractNo, 'sozlesme.tarih' => self::date($d['contract_date'] ?? null),
            'sozlesme.bedel' => $total ? TurkishNumber::format($total) : null, 'sozlesme.bedel_yazi' => $total ? TurkishNumber::money($total) : null,
            'sozlesme.odenen' => TurkishNumber::format($paid), 'sozlesme.odenen_yazi' => $paid ? TurkishNumber::money($paid) : 'Sıfır Türk Lirası',
            'sozlesme.kalan' => TurkishNumber::format(max(0, $total - $paid)), 'sozlesme.kalan_yazi' => TurkishNumber::money(max(0, $total - $paid)),
            'sozlesme.taksit_sayisi' => (string) count($plan),
            'sozlesme.baslangic' => self::date($d['start_date'] ?? null), 'sozlesme.bitis' => self::date($pick($d['end_date'] ?? null, $s['teslim_tarihi'])),
            'sozlesme.nusha' => (string) ($f['nusha'] ?? 2),
            'bugun' => now()->format('d.m.Y'),
        ];

        // Şablona özel alanlar: {{alan.anahtar}}
        $raw = [];
        foreach ($f as $k => $val) {
            if (is_array($val)) continue;
            if (is_string($val) && str_contains($val, "\n")) { $v['alan.' . $k] = self::paragraphs($val); $raw[] = 'alan.' . $k; continue; }
            $v['alan.' . $k] = is_string($val) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? self::date($val) : (string) $val;
        }
        $v['__raw'] = $raw;

        $v['tablo.odeme_plani'] = self::planTable($plan, $total);
        $v['tablo.barter_daireler'] = self::barterTable($projectId, (array) ($d['barter_units'] ?? []));
        $v['tablo.arsa_sahipleri'] = self::ownersTable((array) ($d['parties'] ?? []));
        $v['tablo.dagitim_listesi'] = self::distributionTable($projectId, (array) ($d['distribution'] ?? []));
        $v['imza.alani'] = self::signatures($type, $v, (array) ($d['parties'] ?? []));
        return $v;
    }

    private static function e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

    /** Çok satırlı metin → paragraflar; "-", "•" veya "*" ile başlayan satırlar madde listesi olur. */
    public static function paragraphs(string $text): string
    {
        $out = '';
        $list = false;
        foreach (preg_split('/\r?\n/', trim($text)) as $line) {
            $t = trim($line);
            if (preg_match('/^[-•*]\s*(.+)$/u', $t, $m)) {
                if (!$list) { $out .= '<ul>'; $list = true; }
                $out .= '<li>' . self::e($m[1]) . '</li>';
                continue;
            }
            if ($list) { $out .= '</ul>'; $list = false; }
            if ($t === '') continue;
            // Küçük harf içermeyen kısa satırlar başlık kabul edilir: "1. KALIP İŞLERİ"
            $out .= mb_strlen($t) < 90 && preg_match('/\p{Lu}/u', $t) && !preg_match('/\p{Ll}/u', $t) ? '<p><b>' . self::e($t) . '</b></p>' : '<p>' . self::e($t) . '</p>';
        }
        if ($list) $out .= '</ul>';
        return $out;
    }

    private static function planTable(array $plan, float $total): ?string
    {
        if (!$plan) return null;
        $h = '<table class="t"><thead><tr><th>#</th><th>Ödeme</th><th>Vade / tarih</th><th>Şekli</th><th style="text-align:right">Tutar</th><th>Durumu</th></tr></thead><tbody>';
        $sum = 0;
        foreach ($plan as $i => $r) {
            $sum += (float) $r['amount'];
            $h .= '<tr><td>' . ($i + 1) . '</td><td>' . self::e($r['label'] ?? '') . '</td><td>' . self::e(self::date($r['date'] ?? null) ?? ($r['date_text'] ?? '')) . '</td><td>'
                . self::e(self::METHODS[$r['method'] ?? 'cash'] ?? ($r['method'] ?? '')) . '</td><td style="text-align:right">' . TurkishNumber::format((float) $r['amount'])
                . '</td><td>' . (($r['status'] ?? '') === 'paid' ? 'ÖDENDİ' : 'ÖDENECEK') . '</td></tr>';
        }
        $h .= '<tr><td colspan="4"><b>TOPLAM</b></td><td style="text-align:right"><b>' . TurkishNumber::format($sum) . '</b></td><td></td></tr></tbody></table>';
        if ($total && abs($sum - $total) > 0.009) $h .= '<p class="eksik">Uyarı: ödeme planı toplamı (' . TurkishNumber::format($sum) . ') sözleşme bedelinden (' . TurkishNumber::format($total) . ') farklı.</p>';
        return $h;
    }

    private static function barterTable(int $projectId, array $rows): ?string
    {
        $rows = array_values(array_filter($rows, fn($r) => is_array($r) && (!empty($r['unit_id']) || !empty($r['label']))));
        if (!$rows) return null;
        $units = Unit::with('block')->where('project_id', $projectId)->whereIn('id', array_filter(array_column($rows, 'unit_id')))->get()->keyBy('id');
        $h = '<table class="t"><thead><tr><th>#</th><th>Bağımsız bölüm</th><th>Tip</th><th>Brüt m²</th><th style="text-align:right">Mahsup bedeli</th></tr></thead><tbody>';
        $sum = 0;
        foreach ($rows as $i => $r) {
            $u = $units[$r['unit_id'] ?? 0] ?? null;
            $sum += (float) ($r['value'] ?? 0);
            $h .= '<tr><td>' . ($i + 1) . '</td><td>' . self::e($u ? self::unitCode($u) . ' (' . self::unitLabel($u) . ')' : ($r['label'] ?? '')) . '</td><td>' . self::e($u?->unit_type)
                . '</td><td>' . self::e($u?->gross_area ? (float) $u->gross_area : '') . '</td><td style="text-align:right">' . TurkishNumber::format((float) ($r['value'] ?? 0)) . '</td></tr>';
        }
        return $h . '<tr><td colspan="4"><b>TOPLAM</b></td><td style="text-align:right"><b>' . TurkishNumber::format($sum) . '</b></td></tr></tbody></table>';
    }

    private static function ownersTable(array $parties): ?string
    {
        $parties = array_values(array_filter($parties, fn($r) => is_array($r) && !empty($r['ad_soyad'])));
        if (!$parties) return null;
        $h = '<table class="t"><thead><tr><th>#</th><th>Ad soyad</th><th>T.C. kimlik no</th><th>Adres (tebligat)</th><th>Arsa payı</th></tr></thead><tbody>';
        foreach ($parties as $i => $r) {
            $h .= '<tr><td>' . ($i + 1) . '</td><td>' . self::e($r['ad_soyad']) . '</td><td>' . self::e($r['tc_no'] ?? '') . '</td><td>' . self::e($r['adres'] ?? '') . '</td><td>' . self::e($r['pay'] ?? '') . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private static function distributionTable(int $projectId, array $rows): ?string
    {
        $rows = array_values(array_filter($rows, fn($r) => is_array($r) && (!empty($r['unit_id']) || !empty($r['label']))));
        if (!$rows) return null;
        $units = Unit::with('block')->where('project_id', $projectId)->whereIn('id', array_filter(array_column($rows, 'unit_id')))->get()->keyBy('id');
        $h = '<table class="t"><thead><tr><th>#</th><th>Bağımsız bölüm</th><th>Tip</th><th>Cephe / not</th><th>Hak sahibi</th></tr></thead><tbody>';
        foreach ($rows as $i => $r) {
            $u = $units[$r['unit_id'] ?? 0] ?? null;
            $h .= '<tr><td>' . ($i + 1) . '</td><td>' . self::e($u ? self::unitCode($u) . ' (' . self::unitLabel($u) . ')' : ($r['label'] ?? '')) . '</td><td>' . self::e($u?->unit_type ?? ($r['tip'] ?? ''))
                . '</td><td>' . self::e($r['note'] ?? '') . '</td><td>' . self::e($r['owner'] ?? '') . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private static function signatures(string $type, array $v, array $parties): string
    {
        $cell = fn(string $role, ?string $name, string $hint) => '<td style="width:50%;vertical-align:top;padding:8px;text-align:center"><b>' . self::e($role) . '</b><br>'
            . self::e($name ?: '') . '<br><br><br><br><span style="font-size:9px;color:#64748b">' . self::e($hint) . '</span></td>';
        $us = $cell(in_array($type, ['customer_sale', 'supplier']) ? ($type === 'supplier' ? 'ALICI' : 'SATICI') : ($type === 'land_share' ? 'YÜKLENİCİ' : 'İŞVEREN'), $v['firma.unvan'] ?? '', 'Kaşe ve imza');
        if ($type === 'land_share') {
            $owners = array_values(array_filter($parties, fn($r) => !empty($r['ad_soyad'])));
            $h = '<table style="width:100%;margin-top:18px"><tr>' . $us . $cell('ARSA SAHİPLERİ', '', 'Ad soyad ve imza') . '</tr></table>';
            if ($owners) {
                $h .= '<table class="t" style="margin-top:6px"><thead><tr><th>Arsa sahibi</th><th style="width:45%">İmza</th></tr></thead><tbody>';
                foreach ($owners as $o) $h .= '<tr><td style="height:34px">' . self::e($o['ad_soyad']) . '</td><td></td></tr>';
                $h .= '</tbody></table>';
            }
            return $h;
        }
        $other = match ($type) {
            'customer_sale' => $cell('ALICI', $v['alici.ad_soyad'] ?? '', 'Ad soyad ve imza'),
            'contractor' => $cell('TAŞERON', $v['cari.unvan'] ?? '', 'Kaşe ve imza'),
            'supplier' => $cell('SATICI', $v['cari.unvan'] ?? '', 'Kaşe ve imza'),
            default => $cell('KARŞI TARAF', $v['cari.unvan'] ?: ($v['alici.ad_soyad'] ?? ''), 'Ad soyad / kaşe ve imza'),
        };
        return '<table style="width:100%;margin-top:18px"><tr>' . $us . $other . '</tr></table>';
    }

    /** Örnek değerlerle önizleme haritası (şablon editörü) */
    public static function samples(): array
    {
        $out = [];
        foreach (self::CATALOG as $items) foreach ($items as $k => [$label, $sample]) $out[$k] = $sample !== '' ? $sample : null;
        $out['tablo.odeme_plani'] = self::planTable([
            ['label' => 'Kapora', 'date' => now()->toDateString(), 'amount' => 250000, 'method' => 'cash', 'status' => 'paid'],
            ['label' => 'Peşinat', 'date' => now()->addDays(7)->toDateString(), 'amount' => 1750000, 'method' => 'bank', 'status' => 'pending'],
            ['label' => '1. taksit', 'date' => now()->addMonth()->toDateString(), 'amount' => 1000000, 'method' => 'bank', 'status' => 'pending'],
        ], 3000000);
        $out['tablo.barter_daireler'] = self::barterTable(0, [['label' => 'B-12 (B Blok · Kat 4 · No 12 · 3+1)', 'value' => 7250000]]);
        $out['tablo.arsa_sahipleri'] = self::ownersTable([['ad_soyad' => 'Ayşe Örnek', 'tc_no' => '11111111111', 'adres' => 'Örnek Mah. Van', 'pay' => '1/2'], ['ad_soyad' => 'Mehmet Örnek', 'tc_no' => '22222222222', 'adres' => 'Deneme Mah. Van', 'pay' => '1/2']]);
        $out['tablo.dagitim_listesi'] = self::distributionTable(0, [['label' => 'A-1 (Zemin kat)', 'tip' => '2+1', 'note' => 'Peyzaj', 'owner' => 'Ayşe Örnek'], ['label' => 'A-2 (Zemin kat)', 'tip' => '3+1', 'note' => 'Cadde', 'owner' => 'Yüklenici']]);
        $out['imza.alani'] = self::signatures('customer_sale', $out, []);
        return $out;
    }

    /** {{anahtar}} → değer. Eksik değerler $missing'e eklenir; $final ise noktalı boşluk bırakılır. */
    public static function render(string $body, array $vars, array &$missing = [], bool $final = false): string
    {
        $labels = [];
        foreach (self::CATALOG as $items) foreach ($items as $k => [$l]) $labels[$k] = $l;
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/u', function ($m) use ($vars, &$missing, $final, $labels) {
            $k = $m[1];
            $val = $vars[$k] ?? null;
            if ($val === null || $val === '') {
                $missing[$k] = $labels[$k] ?? $k;
                return $final ? '…………………' : '<span class="eksik" data-var="' . self::e($k) . '">[' . self::e($labels[$k] ?? $k) . ']</span>';
            }
            return str_starts_with($k, 'tablo.') || str_starts_with($k, 'imza.') || in_array($k, (array) ($vars['__raw'] ?? []), true) ? $val : self::e($val);
        }, $body);
    }
}
