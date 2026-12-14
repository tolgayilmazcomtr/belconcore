<?php

namespace App\Services\Contracts;

/**
 * Sistemle gelen sözleşme şablonları. Metinler resources/contract-templates altındadır.
 * Alan tipleri: text | textarea | money | number | percent | date
 */
class TemplateLibrary
{
    private const KABA_KAPSAM = <<<TXT
1. DONATI (DEMİR) İŞLERİ
- Donatı demirleri İşveren tarafından temin edilir. Kesme, bükme, bağlama, projeye uygun yerleştirme ve beton dökümüne hazır hale getirme Taşeron'a aittir. Bağlama teli Taşeron'a aittir.
2. KALIP İŞLERİ
- Tüm kalıp malzemesi, işçiliği, beton döküm işçiliği ve yardımcı elemanlar Taşeron'a aittir.
- Beton tedariki, planlanması ve döküm sonrası sulama (kür) İşveren'e aittir.
3. LENTO, DUVAR ÖRME VE DUVAR ANKRAJI İŞLERİ
- Kapı ve pencere boşluklarındaki tüm lentolar, dış duvarlar 20 cm ve iç duvarlar 15 cm olmak üzere tüm duvar örme işleri ve duvarların taşıyıcı sisteme ankrajı Taşeron tarafından yapılır.
- Hatalı lento ve ankraj imalatından doğan söküm, yeniden imalat, çatlak ve ayrılma hasarları Taşeron'a aittir.
TXT;

    private const KABA_SARTNAME = <<<TXT
1. GENEL
Taşeron; onaylı statik ve mimari projelere, uygulama detaylarına, fen ve sanat kurallarına, TS ve EN standartlarına ve betonarme yapı kurallarına eksiksiz uyar.
2. KALIP İŞLERİ
- Kalıplar düzgün yüzeyli, rijit, deforme olmamış malzemeyle yapılır; bombe yapmış veya ölçü kaybı olan kalıp kullanılmaz.
- Aks toleransı kolon ve perdelerde ±5 mm, kirişlerde ±10 mm'dir. Aks kayması kesin kusurdur.
- Düşeylik sapması kat yüksekliğinde ±5 mm, toplam yükseklikte ±10 mm'yi geçemez. Kontroller lazer ve şakülle yapılır.
- Kiriş kot farkı ±5 mm'dir; döşemelerde sehim ve dalgalanma kabul edilmez.
- Kolon ve perde kesit toleransı ±5 mm, kiriş kesit toleransı ±10 mm'dir.
- Kalıp açılması, patlama ve deformasyondan doğan söküm, beton zayiatı ve zaman kaybı Taşeron'a aittir.
3. DONATI İŞLERİ
- Kesme ve bükme projedeki çap, boy ve büküm açılarına birebir uygun yapılır; hatalı kesilen demir fire sayılır ve Taşeron'a aittir.
- Donatılar sıkı ve düzgün bağlanır; paspayı projeye uygun olur. Eksik veya yanlış donatı, bindirme boyu ve paspayı hataları kesin kusurdur.
4. BETON DÖKÜMÜ
- Vibratör, mastar ve gerekli tüm ekipman Taşeron'a aittir. Yeterli vibrasyon yapılır; segregasyon, boşluk ve soğuk derz kabul edilmez.
- Hatalı kalıp veya donatı nedeniyle boşa giden beton Taşeron'a aittir.
5. DUVAR, LENTO VE ANKRAJ
- Duvarlar şaşırtmalı örülür; derzler eşit ve sürekli olur. Kat yüksekliğinde düşeylik sapması ±10 mm'yi geçemez.
- Lentolar boşluğun her iki yanında en az 20 cm oturma payıyla, duvar kalınlığında yapılır.
- Duvar ankrajları düşeyde en fazla 50 cm arayla, başlangıç, bitiş, köşe ve doğrama kenarlarında yapılır. Döşeme altı birleşimlerde kama ve köpük kullanılır.
- Donma riski olan, aşırı sıcak veya yağışlı havada önlem alınmadan duvar ve lento imalatı yapılamaz.
6. KONTROL VE KABUL
İmalatlar beton dökümünden önce İşveren veya yetkilendirdiği kişilerce kontrol edilir. Onay alınmadan beton dökülemez; onaysız dökümün tüm sonuçları Taşeron'a aittir. Kusurlu imalat düzeltilmeden sonraki aşamaya geçilemez.
TXT;

    /** @return array<string, array> slug => meta */
    public static function all(): array
    {
        $saleFields = [
            ['key' => 'alan_toleransi', 'label' => 'Brüt alan toleransı (%)', 'type' => 'percent', 'default' => '5'],
            ['key' => 'noter_suresi', 'label' => 'Noterde satış vaadine dönüştürme süresi (gün)', 'type' => 'number', 'default' => '30'],
            ['key' => 'cayma_suresi', 'label' => 'Cayma süresi (gün)', 'type' => 'number', 'default' => '14', 'help' => 'Tüketiciye satışta en az 14 gün.'],
            ['key' => 'fesih_tazminat_orani', 'label' => 'Alıcı feshinde tazminat oranı (%)', 'type' => 'percent', 'default' => '2', 'help' => 'Ön ödemeli konut satışında yasal üst sınır %2.'],
            ['key' => 'iade_suresi', 'label' => 'Fesihte iade süresi (gün)', 'type' => 'number', 'default' => '60'],
            ['key' => 'nusha', 'label' => 'Nüsha sayısı', 'type' => 'number', 'default' => '2'],
        ];
        $contractorFields = [
            ['key' => 'is_adi', 'label' => 'İşin adı', 'type' => 'text', 'default' => 'İNCE İŞLER'],
            ['key' => 'isin_kapsami', 'label' => 'İşin kapsamı', 'type' => 'textarea', 'default' => "- İşin kapsamındaki imalatları madde madde yazın.\n- Her satır \"-\" ile başlarsa madde listesi olur."],
            ['key' => 'malzeme_temini', 'label' => 'Malzeme temini', 'type' => 'text', 'default' => 'Ana malzeme İşveren tarafından, sarf malzemesi, ekipman ve işçilik Taşeron tarafından karşılanır'],
            ['key' => 'gecikme_cezasi_binde', 'label' => 'Günlük gecikme cezası (binde)', 'type' => 'number', 'default' => '1'],
            ['key' => 'gecikme_cezasi_tavan', 'label' => 'Gecikme cezası üst sınırı (%)', 'type' => 'percent', 'default' => '10'],
            ['key' => 'teminat_orani', 'label' => 'Hakediş teminat kesintisi (%)', 'type' => 'percent', 'default' => '5'],
            ['key' => 'garanti_suresi_ay', 'label' => 'Garanti / kesin kabul süresi (ay)', 'type' => 'number', 'default' => '24'],
            ['key' => 'sigorta_hukmu', 'label' => 'Sigorta hükmü', 'type' => 'textarea', 'default' => 'Taşeron, kendi personeli ve ekipmanı için gerekli sigortaları yaptırır. Üçüncü kişilere verilecek zararlardan Taşeron sorumludur.'],
            ['key' => 'birim_fiyatlar', 'label' => 'Birim fiyatlar (Ek-1)', 'type' => 'textarea', 'default' => "- İmalat kalemi — birim — birim fiyat (TL)\n- ..."],
            ['key' => 'ozel_sartlar', 'label' => 'Özel şartlar (Ek-1)', 'type' => 'textarea', 'default' => "- Taşeron'a verilecek dairelerde doğalgaz tesisatı bulunur; abonelik ve kombi Taşeron'a aittir.\n- Bağımsız bölüm devrindeki tapu masrafları Taşeron'a aittir."],
            ['key' => 'teknik_sartname', 'label' => 'Teknik şartname (Ek-2)', 'type' => 'textarea', 'default' => "1. GENEL\nTaşeron, onaylı projelere ve fen kurallarına uyar.\n2. İMALAT ŞARTLARI\n- ..."],
            ['key' => 'nusha', 'label' => 'Nüsha sayısı', 'type' => 'number', 'default' => '2'],
        ];
        $kaba = array_map(function ($f) {
            return match ($f['key']) {
                'is_adi' => ['default' => 'KABA İNŞAAT (KALIP, DONATI, DUVAR)'] + $f,
                'isin_kapsami' => ['default' => self::KABA_KAPSAM] + $f,
                'malzeme_temini' => ['default' => 'Beton, donatı demiri, paspayı ve duvar blokları İşveren tarafından; kalıp malzemesi, tel, çivi, ekipman ve işçilik Taşeron tarafından karşılanır'] + $f,
                'teknik_sartname' => ['default' => self::KABA_SARTNAME] + $f,
                'birim_fiyatlar' => ['default' => "- Kaba inşaat (kalıp + donatı + döküm hazırlığı) — m² — ... TL\n- Duvar örme ve lento — m² — ... TL"] + $f,
                default => $f,
            };
        }, $contractorFields);

        return [
            'daire-satis-taksitli' => [
                'file' => 'daire-satis-taksitli', 'type' => 'customer_sale', 'category' => 'Daire satış',
                'name' => 'Daire Satış Sözleşmesi — Peşinat ve Taksitli',
                'description' => 'Kapora, peşinat ve taksitle konut satışı. Tüketici mevzuatına uygun cayma, fesih tazminatı sınırı ve noterde satış vaadi hükmü içerir.',
                'fields' => $saleFields,
            ],
            'daire-satis-temlik' => [
                'file' => 'daire-satis-temlik', 'type' => 'customer_sale', 'category' => 'Daire satış',
                'name' => 'Daire Satış Sözleşmesi — Taşeron Alacağının Temliki (Barter)',
                'description' => 'Taşerona daire karşılığı verilen alacağın üçüncü kişiye temliki ile yapılan satış. Bedel nakden ödenmez, mahsup edilir.',
                'fields' => [
                    ['key' => 'temlik_eden', 'label' => 'Temlik eden (taşeron)', 'type' => 'text', 'default' => ''],
                    ['key' => 'asil_sozlesme_adi', 'label' => 'Asıl (taşeron) sözleşmenin adı', 'type' => 'text', 'default' => 'Taşeron Sözleşmesi'],
                    ['key' => 'asil_sozlesme_tarihi', 'label' => 'Asıl sözleşme tarihi', 'type' => 'date', 'default' => ''],
                    ['key' => 'nusha', 'label' => 'Nüsha sayısı', 'type' => 'number', 'default' => '3'],
                ],
            ],
            'kat-karsiligi' => [
                'file' => 'kat-karsiligi', 'type' => 'land_share', 'category' => 'Arsa',
                'name' => 'Kat Karşılığı Anahtar Teslim İnşaat Sözleşmesi',
                'description' => 'Arsa sahipleriyle kat karşılığı inşaat. Dağıtım listesi, satışa açma aşamaları, iki yönlü cezai şart, tolerans ve mahal listesi (Ek-1) içerir.',
                'fields' => [
                    ['key' => 'imar_durumu', 'label' => 'İmar durumu', 'type' => 'text', 'default' => 'A/5 (zemin + 4 kat), TAKS %30'],
                    ['key' => 'arsa_payi_orani', 'label' => 'Arsa sahipleri payı (%)', 'type' => 'percent', 'default' => '35'],
                    ['key' => 'yuklenici_payi_orani', 'label' => 'Yüklenici payı (%)', 'type' => 'percent', 'default' => '65'],
                    ['key' => 'dagitim_aciklamasi', 'label' => 'Dağıtım açıklaması', 'type' => 'textarea', 'default' => 'Arsa sahiplerine ... adet 2+1 ve ... adet 3+1, yükleniciye ... adet 2+1 ve ... adet 3+1 daire düşer.'],
                    ['key' => 'arsa_ozel_hususlar', 'label' => 'Arsaya ilişkin özel hususlar', 'type' => 'textarea', 'default' => 'Arsa üzerinde bulunan yapı, tesis, baz istasyonu ve benzeri unsurların kaldırılması ve buna ilişkin tüm masraflar Arsa Sahiplerine aittir.'],
                    ['key' => 'insaat_suresi_ay', 'label' => 'İnşaat süresi (ay)', 'type' => 'number', 'default' => '18'],
                    ['key' => 'tolerans_suresi_ay', 'label' => 'Ek tolerans süresi (ay)', 'type' => 'number', 'default' => '2'],
                    ['key' => 'kis_donemi', 'label' => 'Kış dönemi (süreye dahil değil)', 'type' => 'text', 'default' => '30 Kasım – 1 Nisan'],
                    ['key' => 'ruhsat_suresi_ay', 'label' => 'Ruhsat başvuru süresi (ay)', 'type' => 'number', 'default' => '6'],
                    ['key' => 'gecikme_cezasi_aylik', 'label' => 'Aylık gecikme cezası (daire başı)', 'type' => 'text', 'default' => '20.000 TL'],
                    ['key' => 'gecikme_cezasi_tavan_ay', 'label' => 'Gecikme cezası üst sınırı (ay)', 'type' => 'number', 'default' => '12'],
                    ['key' => 'maktu_ceza_once', 'label' => 'Dönme cezası — yer tesliminden önce', 'type' => 'text', 'default' => '10.000.000 TL'],
                    ['key' => 'maktu_ceza_sonra', 'label' => 'Dönme cezası — yer tesliminden sonra', 'type' => 'text', 'default' => '25.000.000 TL'],
                    ['key' => 'teminat_hukmu', 'label' => 'Teminat hükmü (ek)', 'type' => 'textarea', 'default' => "Arsa Sahiplerinin kanundan doğan diğer hakları saklıdır."],
                    ['key' => 'alan_toleransi', 'label' => 'Alan toleransı (±%)', 'type' => 'percent', 'default' => '8'],
                    ['key' => 'garanti_yil', 'label' => 'Garanti süresi (yıl)', 'type' => 'number', 'default' => '2'],
                    ['key' => 'beton_sinifi', 'label' => 'Beton sınıfı', 'type' => 'text', 'default' => 'C30'],
                    ['key' => 'mantolama_kalinligi', 'label' => 'Mantolama kalınlığı (cm)', 'type' => 'number', 'default' => '10'],
                    ['key' => 'isitma_sistemi', 'label' => 'Isıtma sistemi', 'type' => 'text', 'default' => 'yerden ısıtma'],
                    ['key' => 'noter_suresi', 'label' => 'Noterde düzenleme süresi (gün)', 'type' => 'number', 'default' => '30'],
                    ['key' => 'nusha', 'label' => 'Nüsha sayısı', 'type' => 'number', 'default' => '3'],
                ],
            ],
            'taseron' => [
                'file' => 'taseron', 'type' => 'contractor', 'category' => 'Taşeron',
                'name' => 'Taşeron Sözleşmesi — Nakit ve Daire Karşılığı',
                'description' => 'Tüm iş kolları için taşeron sözleşmesi: iş programı ve gecikme cezası, hakediş ve teminat kesintisi, daire (barter) mahsubu, İSG, garanti ve fesih. Kapsam ve teknik şartname alanlardan doldurulur.',
                'fields' => $contractorFields,
            ],
            'taseron-kaba-insaat' => [
                'file' => 'taseron', 'type' => 'contractor', 'category' => 'Taşeron',
                'name' => 'Kaba İnşaat Taşeron Sözleşmesi (Kalıp, Donatı, Duvar)',
                'description' => 'Taşeron sözleşmesinin kaba inşaat için hazır doldurulmuş hali: kapsam ve toleranslı teknik şartname dahil.',
                'fields' => $kaba,
            ],
            'malzeme-alim' => [
                'file' => 'malzeme-alim', 'type' => 'supplier', 'category' => 'Tedarik',
                'name' => 'Malzeme Alım ve Teslimat Sözleşmesi',
                'description' => 'Beton, demir, tuğla ve benzeri malzeme alımı: kalite ve test, teslim programı, gecikme cezası, ayıplı mal ve ödeme.',
                'fields' => [
                    ['key' => 'malzeme_cinsi', 'label' => 'Malzeme cinsi', 'type' => 'text', 'default' => 'HAZIR BETON'],
                    ['key' => 'miktar_fiyat', 'label' => 'Malzeme, miktar ve birim fiyatlar', 'type' => 'textarea', 'default' => "- C30/37 hazır beton — tahmini ... m³ — ... TL/m³\n- Pompa hizmeti — ... TL/sefer"],
                    ['key' => 'miktar_toleransi', 'label' => 'Miktar değişim payı (%)', 'type' => 'percent', 'default' => '20'],
                    ['key' => 'fiyat_sabitligi', 'label' => 'Fiyat sabitliği', 'type' => 'text', 'default' => 'sözleşme süresince sabittir, hiçbir gerekçeyle artırılamaz'],
                    ['key' => 'kalite_sartlari', 'label' => 'Ek kalite şartları', 'type' => 'textarea', 'default' => 'Beton TS EN 206 standardına uygun olur; her dökümde yapı denetim gözetiminde küp/silindir numune alınır.'],
                    ['key' => 'teslim_yeri', 'label' => 'Teslim yeri', 'type' => 'text', 'default' => 'Proje şantiyesi'],
                    ['key' => 'teslim_programi', 'label' => 'Teslim programı', 'type' => 'text', 'default' => 'Alıcı\'nın en az 24 saat önceden yapacağı siparişe göre'],
                    ['key' => 'nakliye', 'label' => 'Nakliye kime ait', 'type' => 'text', 'default' => 'Satıcı\'ya aittir'],
                    ['key' => 'gecikme_cezasi_yuzde', 'label' => 'Günlük gecikme cezası (%)', 'type' => 'percent', 'default' => '1'],
                    ['key' => 'odeme_sartlari', 'label' => 'Ödeme şartları', 'type' => 'textarea', 'default' => 'Ödemeler ay sonunda kesilen fatura üzerinden, faturayı izleyen 30 gün içinde yapılır.'],
                    ['key' => 'nusha', 'label' => 'Nüsha sayısı', 'type' => 'number', 'default' => '2'],
                ],
            ],
        ];
    }

    public static function body(string $slug): ?string
    {
        $meta = self::all()[$slug] ?? null;
        if (!$meta) return null;
        $path = resource_path('contract-templates/' . $meta['file'] . '.html');
        return is_file($path) ? file_get_contents($path) : null;
    }
}
