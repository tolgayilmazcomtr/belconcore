# BelconCORE Yol Haritası — CRM (Meta Leads) + İnşaat Muhasebesi + Ortaklar

**Hazırlayan:** Fable 5.1 (analiz + plan) · **Uygulayacak:** Opus 4.8 · **Tarih:** 14 Aralık 2026
**Kapsam:** Bu belge uygulanacak işlerin tam listesidir. Her faz kendi başına teslim edilebilir; sıralama bağımlılıklara göre verilmiştir. Fazların sonundaki **Kabul kriterleri** bitti/bitmedi kararının ölçüsüdür.

---

## 0. Mevcut durum (tespitler)

### 0.1 Kod tabanı
- Backend: Laravel 12, Sanctum, spatie/permission, PostgreSQL, Redis (queue tanımlı ama **worker, Jobs klasörü ve scheduler yok**; `routes/console.php` boş).
- Frontend: Next 16 App Router, shadcn/radix, zustand, tanstack-table/query, xlsx, @hello-pangea/dnd.
- Çoklu proje: `ProjectScope` global scope, `X-Project-Id` header / `active_project_id`.
- CRM bugün: `leads` (title, description, source, status[new,contacted,qualified,proposal,won,lost], expected_value, assigned_to, customer_id, unit_id), `customers`, `activities` (lead'e bağlı not/çağrı), `offers`. Kanban + Başak CRM Excel import var.
- **CRM darboğazları:**
  - `GET /leads` sayfalama yok, tüm kayıtları döner; 3.000 lead ile Kanban kullanılmaz hale gelir.
  - Lead'de telefon/e-posta yok (müşteriye bağlı), arama yok, filtre yok, toplu işlem yok.
  - Takip tarihi, arama sonucu, kayıp nedeni, kampanya/reklam bilgisi, Meta lead id gibi alanlar yok.
  - Müşteri tekilleştirme sadece import'ta var; normal akışta mükerrer müşteri oluşabilir.
  - Durum geçmişi, atama kuralı, bildirim, SLA yok.
- Muhasebe bugün: cariler, satış/alış faturaları + ödemeler, kasa/banka + hareketler, maliyet kalemleri (plan/gerçek), sözleşme + taksitler (müşteri ve taşeron), çek/senet, stok, şantiye ilerleme. Raporlar (~100 satırlık sayfalar) **tamamen istemci tarafında, 1000 kayıt limitiyle** hesaplanıyor.
- **Muhasebe darboğazları:** birleşik defter yok (fatura ödemesi ile kasa hareketi birbirinden kopuk), cari bakiye alanı tutarlılık garantisi olmadan tutuluyor, hakediş/kesinti yok, bütçe kodu (iş kalemi) bazlı taahhüt yok, nakit akış tahmini yok, döviz yok, ekstre/PDF yok, Excel export yok, ortak kavramı hiç yok.

### 0.2 Google Sheet ("Zenith-Leads 2026") analizi
Dosya Meta Lead Ads → otomasyon (Zapier/Make/n8n) ile doldurulan tek sayfa. Satış ekibi takip notlarını aynı sayfaya elle yazıyor.

| Ölçüm | Değer |
|---|---|
| Toplam satır | 2.994 |
| Benzersiz lead (Meta `l:` id) | 1.904 |
| Mükerrer satır | 1.090 (aynı lead ikinci kez yazılmış; genellikle yeni satır notları taşıyor, 1 tanesi birebir aynı) |
| Benzersiz telefon | 1.871 (32 telefon birden fazla kez form doldurmuş) |
| Takip notu olan lead | 838 |
| Arama sonucu (Priority kolonu) olan lead | 1.003 |
| Tarih aralığı | 07.07.2026 – 14.12.2026 (aylık 180–530 lead) |
| Platform | ig 2.847 / fb 147 |
| Form | tek form `f:2263961351009141` ("06.07.26"), kampanya `c:120252743667530440` |

Kolon yapısı (başlık satırı 2. satırda, A kolonu başlığı boş):
`[lead_id], created_time, ad_id, ad_name, adset_id, adset_name, campaign_id, campaign_name, form_id, form_name, is_organic, platform, amaç(oturum_için|yatırım_için|sadece_bilgi_almak_istiyorum), görüşme_tercihi(önce_fiyat_ve_ödeme|telefon_ile_bilgi|satış_ofisinde_görüşmek), adı_soyadı, telefon_numarası, e-posta, lead_status, Priority, [id], [boş×6]`

- **Priority kolonu aslında arama sonucu:** `görüşüldü` (varyantları: "görüşüldü ", "görüşüldü-", "Görüşüldü", "görüşüldü."), `High Intent`, `cvp yok`/`cevap yok`, `meşgul`, `ulaşılamadı`/`ulaşılamıyor`/`ulaşılmadı.`, `yanlış no`/`yanlış numara`/`hatalı no`/`yanlış nu`/`eksik nu`, `yanlış talep`, `kayıp`.
- **"id" başlıklı kolon ve sonrasındaki 6 isimsiz kolon = kronolojik takip notları** (ör. "katalog iletildi", "bütçe uygun değil", "hatırlatma", "20sinde gelecekler 20.10", "teklif iletilecek"). Serbest metin; tarih bazen notun içinde.
- Telefon formatları karışık: `p:+905xxxxxxxxx` (2.744), `p:5xx...` (116), `p:0xxx...` (82), yurt dışı (+3x, +1, +5x) ~30.
- 19 satırda kampanya/adset adı yerine Meta "yetki yok" hata metni var (id'ler sağlam).
- created_time iki farklı saat diliminde (-05:00 ve +03:00) → UTC'ye normalize edilmeli.

---

## 1. Hedef mimari (özet)

```
Meta Lead Ads ──Zapier/Make──▶ Google Sheet ──her 10 dk: leads:sync-sheet──▶ SheetLeadParser ──▶ LeadIngestService
                                                                                            │  (dedup, müşteri eşleme,
n8n/Zapier doğrudan (opsiyonel) ──▶ /api/integrations/leads (API key) ─────────────────────┤   atama, bildirim)
Google Sheet (tek seferlik) ──────▶ artisan leads:import-sheet ─────────────────────────────┘
                                                                                            ▼
                                                                          leads + activities + lead_status_histories
                                                                                            ▼
                             Liste/Kanban/Bugün görevleri/Raporlar  ◀── sayfalı, filtreli API
```
Muhasebe tarafında: tüm para hareketleri **tek defter** (`ledger_entries`) üzerinden geçer; cari, kasa/banka, ortak ve iş kalemi bakiyeleri bu defterden türetilir. Raporlar sunucu tarafında hesaplanır, Excel/PDF olarak dışa aktarılır.

---

## 2. Faz 0 — Altyapı (ön koşul, ~2 gün)

- [ ] Queue worker: `php artisan queue:work redis` için Docker servisi (`backend-worker`) + `supervisor` veya `restart: unless-stopped`. `QUEUE_CONNECTION=redis` zaten compose'da.
- [ ] Scheduler: `schedule:run` her dakika (ayrı `backend-scheduler` servisi veya cron). `routes/console.php` içine schedule tanımları.
- [ ] `app/Jobs`, `app/Services`, `app/Notifications`, `app/Console/Commands` klasörleri.
- [ ] `settings` tablosu (project_id nullable, key, value json) → entegrasyon anahtarları ve CRM ayarları (pipeline etiketleri, atama kuralı, SLA dakikası).
- [ ] `audit_logs` tablosu (user_id, project_id, model, model_id, action, before, after, ip) + `Auditable` trait; lead, offer, invoice, payment, partner_transactions, ledger için aktif.
- [ ] `notifications` (Laravel database notifications) + frontend'de zil ikonu/okunmamış sayacı.
- [ ] Genel `PaginatedResponse` kuralı: tüm liste endpoint'leri `per_page` (varsayılan 50, max 500) destekler; frontend `useInfiniteQuery`/sayfalama ile çalışır.
- [ ] Sanctum'dan bağımsız **API key** middleware (`integrations` tablosu: name, project_id, hashed_key, last_used_at) — n8n/Zapier için.

**Kabul:** worker ve scheduler container'ları ayakta; bir test job çalışıyor; audit log bir lead güncellemesini kaydediyor.

---

## 3. Faz 1 — CRM veri modeli (3–4 gün)

### 3.1 Migration'lar
`leads` tablosuna ekle:
```
full_name string nullable            -- lead geldiği andaki ad (müşteriye kopyalanır)
phone string nullable, phone_normalized string(15) nullable index   -- son 10 hane
email string nullable
external_source enum(meta, sheet, basak, manual, api) default manual
external_id string nullable          -- Meta leadgen id (l:...), unique (project_id, external_source, external_id)
platform string nullable             -- ig / fb
campaign_id, campaign_name, adset_id, adset_name, ad_id, ad_name, form_id, form_name  (string nullable)
purpose enum(residence, investment, info) nullable        -- amaç
contact_preference enum(price_first, phone, office_visit) nullable
form_answers json nullable           -- ham form cevapları (gelecekteki yeni sorular için)
priority enum(low, normal, high) default normal           -- "High Intent" → high
last_outcome string nullable         -- son arama sonucu (bkz. 3.3)
contact_attempts unsignedSmallInteger default 0
first_contact_at, last_contact_at timestamp nullable
next_follow_up_at timestamp nullable index
lost_reason string nullable
tags json nullable
score smallInteger default 0
submitted_at timestamp nullable      -- Meta created_time (UTC)
is_duplicate_of foreignId(leads) nullable  -- aynı telefon tekrar başvurusu
```
İndeksler: (project_id, status), (project_id, assigned_to, next_follow_up_at), (project_id, phone_normalized), (project_id, submitted_at).

Yeni tablolar:
- `lead_status_histories` (lead_id, from_status, to_status, user_id, note, created_at).
- `lead_sources` (project_id, type[meta_form|api|sheet], external_id (form_id), name, default_assignee_id, assignment_strategy[round_robin|fixed|none], field_mapping json, is_active) — **Meta form → proje eşlemesi** buradan okunur.
- `meta_lead_events` (leadgen_id unique, page_id, form_id, payload json, status[pending|processed|failed|duplicate], error, processed_at) — ham webhook kaydı, yeniden işlenebilir.
- `activities` tablosuna: `outcome string nullable`, `occurred_at timestamp nullable`, `duration_sec`, `channel enum(phone, whatsapp, sms, email, visit, other)`; `type` listesine `call`, `whatsapp`, `visit`, `follow_up`, `status_change`, `system`.
- `customers` tablosuna: `phone_normalized` (index), `source`, `kvkk_consent_at`, `notes`; unique (project_id, phone_normalized) **değil** (eski veri kirli) → uygulama katmanında eşleme + "Mükerrerleri birleştir" aracı.

### 3.2 Pipeline (status) — genişletilmiş
Mevcut 6 durum korunur, 3 durum eklenir; sıra Kanban sırasıdır:

| status | Etiket | Sheet eşlemesi |
|---|---|---|
| new | Yeni | Priority boş |
| unreachable | Ulaşılamadı | cvp yok, cevap yok, meşgul, ulaşılamadı, ulaşılamıyor |
| contacted | Görüşüldü | görüşüldü (tüm varyantlar) |
| follow_up | Takipte | notlarda "takip", "hatırlatma", "gelecek", "arayacak", "katalog iletildi" |
| appointment | Randevu / Ofis | notlarda "randevu", "ofise", "gelecekler", "rand alacak" |
| proposal | Teklif | "teklif iletildi" |
| won | Satış | — |
| lost | Kayıp | kayıp, yanlış talep, "bütçe uygun değil", "uygun değil", "istemiyor" |
| invalid | Geçersiz | yanlış no, hatalı no, yanlış nu, eksik nu |

Eşleme kuralı önceliği: `invalid` > `lost` > `proposal` > `appointment` > `follow_up` > `contacted` > `unreachable` > `new`. `High Intent` durumu değiştirmez, `priority=high` yapar.

### 3.3 Arama sonucu (outcome) sözlüğü
`answered, no_answer, busy, unreachable, wrong_number, not_interested, callback_requested, info_sent, appointment_set, visited, offer_sent` — Türkçe etiketler frontend sözlüğünde. Sheet'teki serbest metinler bu sözlüğe normalize edilir (bkz. Faz 2 eşleme tablosu), orijinal metin aktivite notunda saklanır.

### 3.4 Servis katmanı
- `App\Services\Crm\PhoneNormalizer` (TR: son 10 hane, 5 ile başlamalı; yurt dışı: E.164 sakla, normalized=null + flag).
- `App\Services\Crm\CustomerMatcher` (phone_normalized → email → ad+soyad fuzzy; proje içinde).
- `App\Services\Crm\LeadIngestService::ingest(LeadDTO)`: dedup (external_id) → müşteri eşle/oluştur → tekrar başvuru ise `is_duplicate_of` + aktivite "Tekrar form doldurdu" → atama (`AssignmentService`) → `LeadCreated` event → bildirim.
- `App\Services\Crm\AssignmentService`: `lead_sources.assignment_strategy`; round-robin sayaç `settings`'te.
- `LeadObserver`: status değişiminde `lead_status_histories` + aktivite; `contacted`'a ilk geçişte `first_contact_at`.

### 3.5 API
- `GET /leads` → sayfalı; filtreler: `status[]`, `assigned_to`, `priority`, `source`, `campaign_id`, `ad_id`, `purpose`, `search` (ad/telefon/e-posta/not; `phone_normalized` ile), `submitted_from/to`, `follow_up` (overdue|today|week|none), `has_notes`, `attempts_min`, `tags[]`, `sort`.
- `GET /leads/board` → her status için `count` + ilk N kart (Kanban için), `GET /leads/board/{status}?page=` kolon içi sayfalama.
- `GET /leads/stats` → sayaçlar (yeni-aranmamış, bugün takip, gecikmiş takip, high intent aranmamış).
- `POST /leads/{lead}/log-call` → {outcome, note, next_follow_up_at?, new_status?} tek istekte aktivite + alanlar + durum güncellemesi.
- `POST /leads/bulk` → {ids[], action: assign|status|tag|delete, payload}.
- `POST /leads/{lead}/merge/{other}`; `GET /customers/duplicates`; `POST /customers/merge`.
- `GET /leads/{lead}/timeline` → aktiviteler + durum geçmişi + teklifler birleşik.
- `GET /leads/export` → filtreli Excel (Laravel Excel / maatwebsite veya `openspout`).

**Kabul:** 5.000 sentetik lead ile `GET /leads?per_page=50` < 300 ms; Kanban kolon sayıları doğru; status geçişi geçmişe yazılıyor; telefon arama 10 hane üzerinden eşleşiyor.

---

### 3.6 Uygulama notları (Sprint 1, 14.12.2026)
- **Pipeline 10 durum:** mevcut kayıtlarda kullanılan `qualified` ("Nitelikli") korunarak 3.2'deki 9 duruma eklendi. Kanban'da `follow_up` ile `appointment` arasında durur.
- **Durum değişimi** yalnızca `lead_status_histories`'e yazılır; ayrıca `status_change` aktivitesi oluşturulmaz. Zaman çizelgesi uç noktası ikisini birleştirir.
- **Tekrar başvuru** (aynı telefon, farklı başvuru no): 4.1 "mükerrer yasak" kuralı 3.4'teki `is_duplicate_of` yaklaşımının önüne geçer. Yeni lead açılmaz, mevcut lead'e "Tekrar başvuru" sistem notu düşülür. `is_duplicate_of` kolonu yalnızca elle işaretleme için durur.
- **Not tekilleştirme:** normalize metin birebir eşleşmesi; 15 karakterden uzun notlarda mevcut (birleşik) notun içinde geçmesi de "var" sayılır. Kısa notlar ("cvp yok") yalnızca birebir eşleşir.
- **Queue worker + scheduler** ayrı container yerine backend container'ındaki supervisord'a eklendi (migration bir kez koşar).
- **`meta_lead_events` tablosu** Meta webhook'u Ek A'ya (yedek) taşındığı için oluşturulmadı.
- **Sayfalama:** `GET /leads` varsayılan 50, üst sınır 5000 (eski rapor ekranları için). `GET /customers` yalnızca `per_page`/`page` verilirse sayfalanır; müşteri seçim kutuları tam liste almaya devam eder (Sprint 4'te arama-destekli seçiciye geçilecek).
- **Testler** bellek içi SQLite üzerinde koşar (`phpunit.xml`).

## 4. Faz 2 — Google Sheet tek seferlik aktarım (1–2 gün)

Komut: `php artisan leads:import-sheet {path.csv} --project={id} --source=sheet --dry-run`

Adımlar:
1. CSV'yi oku; başlık satırını `created_time` içeren satırdan bul (2. satır). A kolonu = Meta lead id, S (`Priority`) = sonuç, T (`id` başlıklı) + U..Z = takip notları (sırayla).
2. **Mükerrer birleştir:** aynı lead id'li satırları grupla; alanlar için en dolu/en son satır, notlar için tüm satırların birleşimi (tekrar edenler atılır, sıra korunur).
3. Telefonu normalize et (`p:` önekini at, PhoneNormalizer). 19 satırdaki "yetki yok" kampanya/adset metinlerini null'a çevir (id'leri tut).
4. `created_time` → UTC `submitted_at`; lead `created_at` = submitted_at.
5. Priority + notlar → `status`, `priority`, `last_outcome`, `lost_reason` (3.2–3.3 kuralları). Eşleme tablosu `config/crm_import_map.php` içinde tutulur; bilinmeyen metinler raporlanır, lead `contacted`/`follow_up` olarak kalır, not aynen aktarılır.
6. Her not → `activities` (type=note, subject "Sheet notu #n", occurred_at: notun içinde `dd.mm` yakalanırsa o tarih, yoksa submitted_at + n dakika → sıra korunur). Priority metni de ilk aktivite olarak eklenir (type=call, outcome).
7. Müşteri: CustomerMatcher ile eşle/oluştur; ad "adı_soyadı"dan bölünür. 32 tekrar başvuran telefon → ikinci lead `is_duplicate_of` ilkine bağlanır (silinmez).
8. `form_answers` json'a amaç + görüşme tercihi + ham başlık/değer çiftleri.
9. `--dry-run` raporu: oluşacak lead/müşteri sayısı, eşlenemeyen sonuç metinleri listesi, hatalı telefonlar. Gerçek çalıştırma transaction içinde, idempotent (external_id unique → tekrar çalıştırmak güvenli; `--update-notes` ile yalnızca yeni notları ekler).
10. Aktarım sonrası Sheet'e dokunulmaz; otomasyon Faz 3 devreye alınınca durdurulur. Geçiş döneminde `leads:import-sheet --since=...` ile fark aktarımı yapılabilir.

Frontend: mevcut `LeadImportModal`'a "Meta/Sheet export" formatı tanıma eklenir (başlıkta `created_time` ve `telefon_numarası` varsa) → aynı backend servisini `POST /leads/import?format=meta_sheet` ile kullanır. Böylece kullanıcı ileride Excel'i elle de yükleyebilir.

**Kabul:** 1.904 lead, 838'inde notlar sıralı; Kanban kolon dağılımı bu belgedeki eşlemeyle tutarlı; dry-run'da bilinmeyen sonuç metni ≤ %2; komutu ikinci kez çalıştırmak 0 yeni kayıt üretiyor.

---

### 4.1 Mevcut CORE kayıtlarıyla birleştirme (MÜKERRER YASAK)
CORE'da bu lead'lerin bir kısmı zaten var (Başak CRM aktarımı ve elle girilenler). Aktarım **upsert** mantığıyla çalışır; hiçbir koşulda ikinci lead/müşteri açılmaz.

Eşleme anahtarı sırası (proje içinde):
1. `leads.external_id` = Sheet lead id (daha önce Sheet'ten aktarılmışsa).
2. `phone_normalized` (son 10 hane) — hem `leads.phone` hem bağlı `customers.phone` üzerinden.
3. E-posta (küçük harf, trim).
4. Hiçbiri yoksa → yeni müşteri + yeni lead.

Eşleşme bulunduğunda:
- **Lead varsa:** lead yeniden oluşturulmaz. Boş olan alanlar doldurulur (`external_id`, `platform`, kampanya/reklam alanları, `purpose`, `contact_preference`, `submitted_at`, `form_answers`); dolu alanlara dokunulmaz. `status` yalnızca mevcut `new` ise Sheet'ten gelen durumla güncellenir, aksi halde korunur (CORE'daki durum daha güncel sayılır). `priority=high` ise işlenir.
- **Notlar:** Sheet'teki her not için lead'in mevcut aktiviteleri taranır; `normalize(notes)` (küçük harf, boşluk/noktalama sadeleştirme) eşleşen aktivite varsa **eklenmez**, yoksa `type=note`, `source=sheet` ile eklenir. Başak CRM aktarımından gelen "Başak CRM Notu/Yorumları" aktivitelerinin içinde Sheet notu metin olarak geçiyorsa da eklenmez (substring kontrolü).
- **Arama sonucu (Priority):** lead'de `last_outcome` boşsa yazılır; `contact_attempts` 0 ise notlardaki "cvp yok/meşgul/ulaşılamadı" sayısıyla doldurulur.
- **Aynı telefonla birden fazla mevcut lead** varsa en yeni açık (won/lost olmayan) lead'e bağlanır; yoksa en yeni lead'e; durum raporda listelenir.
- Müşteri varsa yalnızca boş `email`/`first_name`/`last_name` doldurulur.

Dry-run raporu şu dört sayıyı verir: *yeni lead*, *mevcut lead'e eklenen not sayısı*, *atlanan (zaten var) not*, *eşleşen müşteri*. Gerçek çalıştırma öncesi bu rapor kullanıcıya gösterilir.

---

### 4.2 Uygulama notları ve gerçek veri provası (Sprint 2, 14.12.2026)
Komut: `php artisan leads:import-sheet [csv] --project=ID [--dry-run] [--since=Y-m-d] [--assign] [--notify]`. CSV verilmezse `config/crm.php` içindeki Sheet indirilir. Arayüzden: `POST /leads/import-sheet` (önce `dry_run=1`). Eşleme kuralları `config/crm_import_map.php`.

Gerçek Sheet ile yerel deneme veritabanında prova sonucu:

| Ölçüm | Değer |
|---|---|
| Sheet satırı / benzersiz lead | 2.994 / 1.904 |
| Birleştirilen mükerrer satır | 1.090 |
| Aynı telefonla tekrar başvuru (yeni lead açılmadı) | 34 |
| Eklenen not | 2.183 |
| Tanınmayan arama sonucu (Priority) | %0,3 (hedef ≤ %2) |
| Tanınmayan metin (notlar dahil) | %1,1 |
| İkinci çalıştırmada yeni lead / not | 0 / 0 |

Durum dağılımı: new 964, follow_up 393, lost 231, appointment 146, unreachable 73, contacted 50, invalid 35, proposal 11.
- "High Intent" durum değil öncelik olarak işlenir ve not olarak eklenmez.
- Metin karşılaştırması Türkçe karakterlere duyarsızdır (görüşüldü = gorusuldu); 7+ harfli tek kelimelerde 1 harflik yazım hatası tolere edilir.
- Varsayılan olarak geçmiş aktarımda satışçı ataması ve bildirim yapılmaz (`--assign`, `--notify` ile açılır).

### 4.2.1 Canlı aktarım düzeltmeleri (14.12.2026)
- **Başlık tespiti:** bilinen kolon adlarıyla en çok eşleşen ve veri satırı olmayan satır başlık sayılır. Bir veri satırının sağına yapıştırılmış başlık kalıntısı artık yanlış başlık seçtirmez ve not olarak eklenmez. Priority veya telefon kolonu bulunamazsa rapor uyarır ve aktarım butonu kilitlenir.
- **Sıfırdan aktarım (`replace`):** projedeki lead'ler silinir, teklifi olanlar korunur, müşteri kartları yeniden kullanılır. Yalnızca Admin yapabilir, gerçek çalıştırmada `SİL` onayı gerekir.
- **Not öncesi dönem:** Sheet'te not tutulmaya başlanan an otomatik bulunur (canlı veride 30.09.2026). Öncesinde gelip notu olmayan lead'ler "Görüşüldü" olur, `not-oncesi-donem` etiketi ve zaman çizelgesi notu alır. Deneme sayısı ve sonuç uydurulmaz.
- **Elle eklenen satırlar:** başvuru no'su olmayan ama telefon/e-postası olan satırlar aktarılır. "1" gibi yer tutucular boş sayılır, tarih Sheet'te önceki tarihli satırdan tahmin edilir ("Tahmini tarih" notu). Meta'dan da gelen kişiye birleşir.
- **Meta test lead'leri** ("<test lead: dummy data…>", test@meta.com) atlanır.

### 4.3 Lead'i başka projeye aktarma (kullanıcı isteği, 14.12.2026)
`POST /leads/{lead}/transfer {project_id, note?}` — ör. Zenith reklamından gelip Nest ile ilgilenen müşteri.
- Lead notları, arama geçmişi ve kampanya bilgisiyle hedef projeye taşınır; müşteri hedef projede eşlenir/oluşturulur. `transferred_from_project_id` kaynak projeyi tutar, zaman çizelgesine "Proje aktarımı" notu düşer.
- Hedef projede aynı kişi (başvuru no / telefon / e-posta) varsa yeni kayıt açılmaz, mevcut lead'le birleştirilir.
- Kaynak projenin Sheet senkronu aktarılmış lead'i tanır: aynı kişiyi kaynak projeye yeniden eklemez, yeni notları aktarılan lead'e yazar.
- Teklifi olan lead aktarılmaz. Atanan satışçının hedef projeye erişimi yoksa atama kaldırılır. Kullanıcının hedef projeye erişimi olmalıdır.

---

## 5. Faz 3 — Google Sheet'ten otomatik senkron (2 gün) — SEÇİLEN YOL

**Karar (14 Aralık 2026):** Meta uygulaması/webhook kurulumuyla uğraşılmayacak. Mevcut Zapier/Make otomasyonu Sheet'e yazmaya devam eder; CORE Sheet'i **periyodik okur**, yeni lead'leri ve yeni notları içeri alır. Sheet tek yönlü kaynaktır (CORE Sheet'e yazmaz). Meta webhook seçeneği Ek A'da yedek olarak duruyor.

### 5.1 Erişim — ek yetki gerekmiyor
Dosya "**bağlantıya sahip herkes görüntüleyebilir**" durumunda (doğrulandı). Bu yüzden servis hesabı, OAuth veya API anahtarı gerekmez; CSV dışa aktarma adresi doğrudan okunur:

```
<CRM_SHEET_ID ortam değişkenindeki Sheet>
```
Yedek seçenek (link paylaşımı ileride kapatılırsa): Google Sheets API v4 + servis hesabı; servis hesabı e-postası Sheet'e "Görüntüleyen" olarak eklenir. Kod her iki okuyucuyu da `SheetReader` arayüzü arkasında destekler (`settings.crm.sheet_reader = csv_export | sheets_api`).

### 5.2 Zamanlanmış komut
`php artisan leads:sync-sheet` — `routes/console.php` içinde **her 10 dakika** (`->everyTenMinutes()->withoutOverlapping()`).

Adımlar:
1. CSV'yi indir (timeout 30 sn, 3 deneme). İçerik SHA-256'sı `settings.crm.sheet_last_hash` ile aynıysa bitir (değişiklik yok).
2. Faz 2'deki aynı **ayrıştırıcı + birleştirme servisi** (`SheetLeadParser`, `LeadIngestService`) çalışır: başlık satırı bul, mükerrer satırları lead id'ye göre birleştir, telefon normalize et, Priority ve notları eşle.
3. Her lead için **upsert** (bkz. 4.1): `external_id` varsa mevcut lead; yoksa telefon/e-posta ile eşle; yoksa yeni lead oluştur → atama + bildirim ("Yeni lead" rozet, high intent vurgulu).
4. Mevcut lead'ler için yalnızca **yeni notlar** eklenir (normalize edilmiş metin karşılaştırması). Satış ekibi Sheet'e not yazmaya devam etse bile CORE'a düşer; hedef ekibin notu artık CORE'da yazması, bu yüzden CORE'da yazılan notlar Sheet'le çakışmaz (Sheet'ten gelen notlar `source=sheet` etiketli).
5. Durum kuralı: Sheet'ten gelen durum yalnızca lead CORE'da `new` iken uygulanır; CORE'da ilerletilmiş durum asla geri alınmaz.
6. Sonuç `sheet_sync_runs` tablosuna yazılır (started_at, finished_at, rows, new_leads, new_notes, skipped, errors json). Son 50 çalışma Ayarlar ekranında görünür; 3 ardışık hata → yöneticiye bildirim.
7. `--full` bayrağı hash kontrolünü atlar; `--dry-run` rapor üretir.

Gecikme: en fazla 10 dakika (ayarlanabilir, 5 dk'ya düşürülebilir). Otomasyonun Sheet'e yazma gecikmesi buna eklenir.

### 5.2.1 Uygulama (14.12.2026)
`leads:sync-sheet` her 10 dakikada scheduler ile çalışır. Hedef proje, arayüzden "Kayıtlı Google Sheet" ile gerçek aktarım yapılan projedir (`settings: crm.sheet_project_id`, alternatif `CRM_SHEET_PROJECT_ID`). Değişiklik yoksa (SHA-256) hiçbir şey yapılmaz. Uyarı varsa hash kaydedilmez, bir sonraki turda tekrar denenir. Durum `GET /leads/sheet-sync` ile aktarım penceresinde gösterilir. `sheet_sync_runs` tablosu yerine son çalışma `settings` içinde tutulur.

### 5.3 Ayarlar ekranı (`/settings/integrations`)
- Sheet URL/ID, sekme (gid), okuyucu tipi, senkron aralığı, hedef proje, varsayılan atama stratejisi.
- "Şimdi senkronla" butonu, son çalışma özeti, hata listesi, "bağlantıyı test et" (ilk 5 satırı önizler, kolon eşlemesini gösterir).
- Kolon eşlemesi otomatik (başlık adına göre) + elle düzeltme: *lead id, tarih, ad, telefon, e-posta, amaç, tercih, arama sonucu, not kolonları (çoklu)*. Sheet'e yeni kolon eklenirse eşleme ekranı uyarır.

### 5.4 Geçiş planı
1. Faz 2 komutu ile geçmişi aktar (dry-run → gerçek).
2. Senkron komutunu aç; ilk çalıştırma 0 yeni lead üretmeli (idempotentlik kanıtı).
3. Satış ekibi notları CORE'da yazmaya başlar; Sheet yalnızca otomasyonun yazdığı ham lead akışı olarak kalır. Sheet'teki "Priority" ve not kolonları artık kullanılmaz (geriye dönük uyumluluk için okunmaya devam eder).

**Kabul:** Sheet'e eklenen yeni satır ≤ 10 dk içinde CRM'de ve atanan kişiye bildirim gitti; aynı satır ikinci senkronda tekrar oluşmadı; Sheet'e sonradan eklenen not CORE'daki lead'e tek kez düştü; CORE'da `contacted` yapılan lead Sheet'te boş kalsa da `new`'a dönmedi.

---

## 6. Faz 4 — CRM kullanım deneyimi: 3.000 lead'de kaybolmamak (5–6 gün)

Sayfalar/bileşenler (Next App Router, shadcn):

1. **`/crm` Liste görünümü (varsayılan)** — tanstack-table, sunucu sayfalı, sütun seçimi, sıralama, kalıcı filtre çubuğu: durum, atanan, öncelik, kaynak/kampanya/reklam, amaç, takip durumu, tarih, "notu var/yok", "aranmamış". Tek tık **hazır görünümler**: *Bugün aranacaklar*, *Yeni & aranmamış*, *High Intent & aranmamış*, *Gecikmiş takip*, *2+ kez ulaşılamadı*, *Bana atananlar*. Görünümler kullanıcı başına kaydedilir (`settings` user scope).
2. **Kanban** — sütun başlığında sayı + toplam; sütun içi "daha fazla yükle"; sürükle-bırak status değiştirince hızlı not isteyebilir (`lost` için zorunlu kayıp nedeni).
3. **Hızlı Arama Kaydı (`LogCallModal`)** — lead satırından tek tık: sonuç butonları (Cevap yok / Meşgul / Görüşüldü / Yanlış no …), kısa not, "tekrar ara" hızlı seçimler (1 saat, yarın 10:00, 3 gün, tarih seç), yeni durum önerisi (sonuca göre otomatik; değiştirilebilir). Klavye: `L` tuşu.
4. **Lead detay paneli** — üstte ad/telefon/WhatsApp/e-posta/kopyala; kaynak kartı (platform, kampanya, reklam, form, amaç, tercih, başvuru tarihi); **zaman çizelgesi** (notlar, aramalar, durum değişimleri, teklifler, sistem olayları); tekrar başvuru/aynı telefonlu diğer lead'ler; hızlı teklif; üniteye bağlama.
5. **Bugün ekranı (`/crm/today`)** — kullanıcının gecikmiş + bugünkü takipleri, yeni atananlar, SLA'yı aşanlar; satırdan arama kaydı.
6. **Toplu işlemler** — seçili lead'lere ata / durum / etiket / dışa aktar.
7. **Mükerrer yönetimi** — `/customers/duplicates`: aynı telefonlu müşteriler, birleştir (lead, teklif, sözleşme ilişkileri taşınır).
8. **Müşteriler sayfası** — sunucu arama/sayfalama; müşteri kartında tüm lead'ler, teklifler, sözleşmeler, ödemeler (360°).
9. **Satış performans raporları (`/crm/reports`)** — sunucu endpoint'leri `GET /crm/reports/{funnel|by-source|by-user|response-time|lost-reasons|daily}`:
   - Huni: yeni → ulaşıldı → randevu → teklif → satış (adet, oran).
   - Kampanya/reklam seti/kreatif bazında lead, ulaşma oranı, satış; (opsiyonel) Meta Insights API'den harcama çekilerek **lead maliyeti ve satış maliyeti**.
   - Satışçı bazında: atanan, ilk arama süresi (medyan), arama sayısı, dönüşüm.
   - Kayıp nedenleri dağılımı; amaç (oturum/yatırım/bilgi) dağılımı.
   - Günlük/haftalık lead akışı grafiği. Tümü Excel'e aktarılır.
10. **Dashboard CRM kartları** — bugün aranacak, gecikmiş, SLA aşımı, bu hafta lead, high intent bekleyen.

**Kabul:** Satışçı sabah `/crm/today`'e girip 3 tıkla arama kaydı düşebiliyor; liste 3.000 lead'de akıcı (sunucu sayfalı); yönetici kampanya bazında dönüşümü görüyor.

---

### 6.1 Sprint 2'de tamamlananlar (14.12.2026)
- `/crm` varsayılan **Liste** görünümü (sunucu sayfalı, durum/öncelik/takip filtreleri, sıralama, toplu ata/durum/etiket, CSV export, satırdan görüşme kaydı ve WhatsApp). Kanban seçeneği korunur, tercih tarayıcıda hatırlanır.
- **Görüşme Kaydet** penceresi: kanal, 11 sonuç butonu, not, hızlı takip seçimleri, önerilen yeni durum (geri gitmez), kayıp nedeni.
- **Bugün** ekranı (`/crm/today`, kısayol G+O): gecikmiş takipler, bugünkü takipler, aranmamış yeniler (High Intent önce); "Bana atananlar / Tüm ekip".
- **Lead detay paneli**: gerçek zaman çizelgesi (not, arama, durum değişimi, teklif), hızlı not, ara / WhatsApp / kopyala, kaynak kartı (kampanya, reklam, form, amaç, tercih, form cevapları), **Başka Projeye Aktar**. `/crm?lead=ID` ile doğrudan açılır.
- **Meta / Sheet aktarım penceresi** (Admin ve Proje Yöneticisi): kayıtlı Sheet veya dosya → deneme raporu → onayla aktar.
- Kalan Faz 4 işleri (Sprint 4): kaydedilmiş kullanıcı görünümleri, mükerrer müşteri ekranı, müşteri 360°, CRM raporları, `L` klavye kısayolu, dashboard CRM kartları.

### 6.2 CRM toparlaması (14.12.2026)
- **Bildirim zili:** CRM bildirimleri (yeni lead, aranmayan lead, özet) üst menüdeki panelin başında; okunmamış sayısı rozette. Dakikada bir kontrol, yeni bildirimde köşe uyarısı. Başka projedeki lead'e tıklanınca proje otomatik değişir.
- **Aranmayan lead uyarısı:** `crm:sla-check` her 10 dk, 09:00–20:00 (TR). Son 48 saatte gelip süresinde (varsayılan 30 dk) aranmayan lead için yöneticilere ve atanan kişiye bir kez bildirim (`leads.sla_alerted_at`).
- **Özet bildirim:** Senkronla gelen ve atanmamış yeni lead'ler için yöneticilere tek bildirim.
- **Entegrasyonlar sayfası** (`/settings/integrations`): Sheet senkron durumu ve geçmişi, "Şimdi senkronla", atama kuralı (otomatik / sabit / sırayla / yok), uyarı süresi, n8n/Zapier API anahtarları.
- **Mükerrer müşteriler sayfası** (`/customers/duplicates`).
- **CRM Özeti** (`/crm/dashboard`) ve **WhatsApp hazır mesajları** tamamlandı.
- Ertelenen: Meta Insights ile reklam maliyeti, kaydedilmiş kullanıcı görünümleri, müşteri 360° kartının ayrıntılı hali.

## 7. Faz 5 — İnşaat muhasebesi: eksiksiz çekirdek (8–10 gün)

### 7.1 Birleşik defter (ledger) — tüm modülün omurgası
- `ledger_entries` (project_id, date, type[income|expense|transfer|capital|withdrawal|adjustment], amount, currency, fx_rate, amount_try, finance_account_id, counter_finance_account_id, counterparty_type+id (accounting_account | partner | user | contractor), category_id, cost_item_id, unit_id, contract_id, installment_id, invoice_id, check_id, description, document_path, created_by). Soft delete + audit.
- Mevcut `finance_transactions`, `accounting_payments`, çek tahsil/ödeme, taksit ödemesi **tek servis** üzerinden (`LedgerService::post`) defter kaydı oluşturur. Cari bakiye, kasa/banka bakiye, ortak bakiye **hesaplanır**, alan olarak saklanmaz (veya cache + yeniden hesap komutu `ledger:rebuild`).
- Geçiş: mevcut `finance_transactions` ve `accounting_payments` tek seferlik komutla deftere taşınır; eski endpoint'ler servis üzerinden çalışmaya devam eder.

### 7.2 Gider kategorileri / iş kalemleri (bütçe kodları)
- `cost_categories` ağaç yapısı (Kaba inşaat › Beton › C30 …) — `cost_items` buna bağlanır. Her gider kaydı bir iş kalemine bağlanabilir → **bütçe vs taahhüt vs gerçekleşen** tablosu (planlanan, sözleşmeye bağlanan, faturalanan, ödenen, kalan).
- m² maliyet raporu (toplam gerçekleşen / proje brüt m², `cost_settings` genişletilir).

### 7.3 Taşeron hakediş
- `progress_payments` (contract_id, no, period_start/end, gross_amount, previous_total, kesintiler json: stopaj %, teminat %, avans mahsubu, ceza, KDV tevkifat oranı, net_payable, status[draft|approved|paid], approved_by, document). `progress_payment_items` (cost_item_id, quantity_this_period, unit_price, amount). Onaylandığında taşeron carisine borç, ödendiğinde deftere gider.
- Hakediş PDF (dompdf şablonu) ve taşeron ekstresi.

### 7.4 Satın alma zinciri (hafif)
- `purchase_orders` (tedarikçi, kalemler, beklenen tarih, status) → `goods_receipts` (irsaliye; stok girişi oluşturur) → alış faturası ile eşleştirme. Üçlü eşleşmeyen faturalar raporu.

### 7.5 Satış tarafı (daire bazlı)
- Birim satış kartı: sözleşme bedeli, ödeme planı, tahsil edilen, kalan, gecikmiş taksitler, çekler, tapu/teslim durumu. `units` ↔ `contracts(type=customer_sale)` tek doğruluk kaynağı.
- Müşteri ekstresi PDF + "ödeme hatırlatma" listesi (vadesi 7 gün içinde) → CRM bildirimine bağlanır.
- Döviz: `currency` + `fx_rate` deftere; TCMB günlük kur çekme komutu (`fx:sync`), USD/EUR satış bedeli TL karşılığı raporlarda.

### 7.6 Belgeler ve kontrol
- Her kayda dosya eki (`attachments` polimorfik; S3 flysystem zaten var).
- Gider onayı: `settings.accounting.expense_approval_limit` üstü giderler `pending_approval`; mevcut teklif onay akışı paterni kullanılır.
- Dönem kilidi: `period_locks` (project_id, locked_until) — kilitli tarihe kayıt/silme engeli.

### 7.7 Raporlar (hepsi sunucu tarafı, tarih aralığı + proje, Excel/PDF export)
`GET /accounting/reports/{key}`:
- `pnl` — proje gelir-gider özeti (kategori kırılımı, aylık).
- `cashflow` — gerçekleşen + **tahmin** (bekleyen taksitler, çekler, hakediş planı, planlı maliyet) 12 ay ileri.
- `receivables-aging`, `payables-aging` — 0-30/31-60/61-90/90+ yaşlandırma, cari bazında.
- `budget-variance` — iş kalemi bazlı plan/taahhüt/gerçek.
- `unit-sales` — daire bazlı satış-tahsilat-kalan; doluluk.
- `contractor-statement`, `customer-statement`, `supplier-statement` — ekstre.
- `vat` — satış/alış KDV, oran kırılımı (%1/%10/%20), tevkifat.
- `checks-portfolio` — vade takvimi.
- `daily` — gün sonu (kasa/banka açılış-kapanış, hareketler).
- `cost-per-sqm`.
Mevcut istemci tarafı rapor sayfaları bu endpoint'lere taşınır; `per_page: 1000` limitleri kaldırılır.

**Kabul:** Bir ödeme girildiğinde kasa, cari, fatura kalan ve ilgili raporlar aynı anda tutarlı; `ledger:rebuild` fark üretmiyor; hakediş PDF'i kesintilerle doğru; nakit akış tahmini bekleyen taksit+çek+hakedişi gösteriyor.

---

### 7.8 Uygulama notları (15.12.2026)
**Yaklaşım:** Ayrı bir `ledger_entries` tablosu yerine, mevcut `finance_transactions` tek nakit defteri olarak kullanıldı. Ödeme, taksit, çek ve hakediş kayıtları `finance_account_id` seçildiğinde `CashLink` servisiyle otomatik kasa/banka hareketi üretir (`source_type/source_id` ile bağlı). Kaynak kayıt geri alınırsa veya silinirse hareket de silinir. Bağlı hareket kasa ekranından tek başına silinemez. Böylece çalışan ekranlar bozulmadan tek nakit kaynağı sağlandı.

Yapılanlar:
- **Kasa bağlantısı:** fatura ödemesi (nakit/banka/kredi kartı), sözleşme taksiti (daire ile ödeme hariç), çek tahsili/ödemesi, hakediş ödemesi.
- **İş kalemi etiketi:** `cost_item_id` alanı kasa hareketi, alış faturası, sözleşme ve hakediş kalemlerine eklendi. Bütçe raporunda bütçe, taahhüt, gerçekleşen, ödenen ve kalan bu bağdan hesaplanır. m² ve daire başı maliyet için `cost_settings.gross_area_m2` kullanılır.
- **Dönem kilidi:** `settings: accounting.locked_until`. Kilitli tarihteki kasa hareketi, fatura, ödeme, taksit ödemesi ve hakediş oluşturulamaz, değiştirilemez, silinemez. Yalnızca Admin ve Accounting değiştirebilir.
- **Hakediş** (`progress_payments` ve kalemleri): KDV, tevkifat (2/10–9/10), stopaj, teminat, avans ve diğer kesintiler. Taslak, onaylı ve ödendi aşamaları, sözleşme bazlı kümülatif ilerleme, PDF.
- **Raporlar** (`GET /accounting/reports/{key}`, CSV, ekstre için PDF): gelir-gider (fatura ve nakit bazlı), 12 aylık nakit akış tahmini (taksit, çek, açık fatura, onaylı hakediş; gecikmişler bu aya), alacak/borç yaşlandırma, bütçe & m², daire satış-tahsilat, KDV (oran kırılımlı), cari ekstre.
- **Düzeltilen hatalar:**
  - Taksitten fatura kesmede tip `expense` yazılıyordu, artık `purchase`.
  - Cari bakiye formülü alış ödemelerini ters işliyordu. Mevcut bakiyeler migration ile yeniden hesaplandı.
  - "Ödeme Kaydet" kısmi ödemelerde önceki tutarın üzerine yazıyordu, artık ekliyor.
- **Ertelenen (sonraki tur):** satın alma siparişi ve irsaliye zinciri, TCMB döviz kuru ve döviz raporlama, limit üstü gider onayı, kayıtlara belge eki, `ledger:rebuild` komutu (bakiyeler zaten her değişiklikte yeniden hesaplanıyor).

## 8. Faz 6 — Ortaklar modülü (3–4 gün)

### 8.1 Veri modeli
- `partners` (project_id, name, type[person|company], tax_number, phone, email, iban, accounting_account_id nullable, notes, is_active).
- `partner_shares` (partner_id, share_pct decimal(5,2), effective_from) — pay oranı tarihli; aynı tarihte toplam %100 doğrulaması.
- `partner_transactions` (project_id, partner_id, date, type, amount, currency, fx_rate, amount_try, ledger_entry_id, finance_account_id nullable, counter_partner_id nullable, description, document_path, created_by):

| type | Anlamı | Ortak bakiyesine etkisi (+ = ortağın projeden alacağı) |
|---|---|---|
| capital_in | Ortak projeye para koydu (kasa/bankaya girdi) | + |
| expense_on_behalf | Ortak proje giderini kendi cebinden ödedi | + |
| withdrawal | Ortak projeden para çekti | − |
| income_kept | Proje gelirini (ör. daire satış bedeli) ortak kendi hesabına aldı | − |
| profit_distribution | Kâr payı ödemesi | − |
| in_kind | Ayni katkı (arsa, malzeme) — değerleme ile | + |
| partner_to_partner | Ortaklar arası doğrudan transfer (A, B'ye ödedi) | A +, B − |
| adjustment | Düzeltme | ± |

`capital_in`, `withdrawal`, `income_kept` deftere de yazılır (kasa/banka hareketi); `expense_on_behalf` hem gider (iş kalemi) hem ortak alacağı; `partner_to_partner` kasayı etkilemez.

### 8.2 Hesaplama servisi (`PartnerSettlementService`)
Verilen tarih itibarıyla:
- **Ortak bakiyesi** = Σ(+) − Σ(−) → "ortağın projeden alacağı" (negatifse borcu).
- **Pay bazlı yükümlülük:** Projenin net finansman ihtiyacı (toplam gider − toplam gelir, veya seçilen yöntem: *toplam gider*) × pay% = ortağın olması gereken katkısı. **Fark** = fiili katkı − olması gereken → fazla veren/az veren.
- **Kim kime borçlu:** farklar üzerinden en az transferle denkleştirme (greedy: en çok fazla veren ↔ en çok az veren). Çıktı: "B → A 450.000 ₺".
- **Kâr dağıtım simülasyonu:** güncel P&L (Faz 7.7) + beklenen tahsilat ile tahmini kâr × pay% − zaten alınan dağıtım.
- Pay oranı değişimi: dönemsel hesap (pay değiştiği tarihten itibaren yeni oranla).

### 8.3 API ve ekranlar (`/accounting/partners`, izin `module.partners` → Admin + Accounting)
- Ortak listesi + pay oranı halkası; ortak kartı: özet (koyduğu, çektiği, cebinden ödediği, aldığı gelir, bakiye, pay yükümlülüğü, fark), hareket defteri (filtre, Excel), belge ekleri.
- "Hareket ekle" formu tipe göre alanları gösterir; kasa/banka seçimi defter kaydı üretir.
- **Denkleştirme raporu**: ortak × ortak matrisi + önerilen transferler + "ödendi" işareti (partner_to_partner kaydı oluşturur).
- **Kâr dağıtım raporu** ve PDF (ortaklar toplantısı için).
- Ortak ekstresi PDF.
- Finans hareket formuna "Karşı taraf: Ortak" seçeneği → otomatik `partner_transactions`.

**Kabul:** 3 ortaklı örnek senaryoda (farklı paylar, biri cebinden gider ödemiş, biri daire parasını kendi hesabına almış) bakiye, fark ve "kim kime ne kadar" çıktıları elle hesapla birebir; pay değişimi sonrası dönemsel hesap doğru.

---

### 8.4 Uygulama notları (15.12.2026)
- Tablolar: `partners`, `partner_shares` (tarihli pay), `partner_transactions`. Sermaye, para çekme ve kâr payı seçilen kasaya otomatik işlenir (`source_type = partner`). Bu finansman hareketleri gelir-gider raporuna girmez.
- **Olması gereken katkı:** her proje gideri (kasa gideri + cepten ödenen + ayni katkı), gerçekleştiği tarihteki pay oranıyla paylaştırılır. "Net finansman" yönteminde gelirler (kasa geliri + ortağın kendi aldığı gelir) düşülür. Varsayılan yöntem toplam giderdir. 12.4 kararı için iki yöntem de ekranda seçilebilir.
- **Projede kullanılmayan tutar** (Σ bakiye − paylaştırılan) güncel paylara göre ayrılır. Kalan farklar en az transferle denkleştirilir. "Ödendi" düğmesi ortaklar arası ödeme kaydı oluşturur, kasayı etkilemez.
- **Kabul senaryosu testle doğrulandı:** 3 ortak (%50/%30/%20), biri cebinden gider ödemiş, biri daire parasını kendi almış. Sonuç C→A 200.000 ₺ ve B→A 50.000 ₺. Pay değişimi sonrası dönemsel hesap da doğru.
- Erişim yalnızca Admin ve Accounting rollerinde. PDF çıktısı ortaklar toplantısı için hazır.

## 8b. Faz 7 — Profesyonel muhasebe çekirdeği (uygulandı, Aralık 2026)

**Kararlar (kullanıcı onaylı):** Her proje ayrı muhasebe tutar; cari ve kasa/banka proje bazlıdır. Barter = daire satışı + ödeme.

- **Cari hareket defteri (`account_movements`)** tek doğruluk kaynağıdır. Bakiye = Σborç − Σalacak, pozitif değer carinin bize borcudur. Satış faturası borç, alış faturası alacak, iade ters taraf; tahsilat alacak, ödeme ve barter borç; karşılıksız alınan çek borç, verilen çek alacak. Fatura, eski ödeme ve çek kayıtları `LedgerObserver` ile, fiş satırları `VoucherService` ile deftere yazılır. Mevcut veri deploy sırasında `accounting:rebuild-ledger` ile deftere taşınır; komut tekrar çalıştırılabilir ve elle girilen açılış/virman kayıtlarını korur.
- **Fatura girişi:** satır iskontosu, KDV, tevkifat, stopaj, döviz kuru, iade faturası, maliyet kalemi, etiket, ek dosya, taslak ve iptal. Hesap `InvoiceCalculator` ile backend'de yapılır, frontend aynı formülü önizler. Ödemesi veya mahsubu olan fatura silinemez, iptal edilir.
- **Karma tahsilat/ödeme fişi (TF-/ÖF-YYYY-0001):** tek fişte nakit, banka, kredi kartı, yeni çek/senet, portföyden ciro ve barter satırları. Kasa/banka satırları CashLink ile hareket üretir. Faturalara FIFO veya elle mahsup edilir. Fiş silinince her şey geri alınır; durumu değişmiş çek varsa silinmez.
- **Barter:** taşerona daire verilince daire satılmış olur, `customer_sale` sözleşmesi ve ödenmiş "daire" taksiti oluşur. "Satış faturası kes" seçilirse fatura borcu fişle mahsup edilir, çift borç oluşmaz. Fiş silinince dairenin önceki durumu geri gelir.
- **Cari kartı:** bakiye, vade yaşlandırması, risk limiti, 12 aylık hareket grafiği, yürüyen bakiyeli ekstre (CSV/PDF), açılış bakiyesi, virman, mutabakat mektubu PDF.
- **Hesap özeti:** tüm carilerin borç/alacak/bakiye/vadesi geçmiş listesi, taraf/tür/etiket filtresi, CSV.
- **Güvenlik düzeltmesi:** fatura uç noktaları artık proje erişimini denetler.

## 8c. Faz 8 — Sözleşme modülü (uygulandı, Aralık 2026)

- **Şablonlar** (`contract_templates`, tüm projelerde ortak veya projeye özel): zengin metin + `{{grup.alan}}` yer tutucuları + şablona özel alanlar (`{{alan.anahtar}}`). Sistem şablonları `resources/contract-templates/` altındadır ve `contracts:sync-templates` ile eklenir; kullanıcı düzenlemediği sürece deploy'da güncellenir, düzenlenmişse dokunulmaz ("varsayılana döndür" ile yenilenir).
- **Sistem şablonları:** daire satış (peşinat + taksit), daire satış (taşeron alacağının temliki / barter), kat karşılığı anahtar teslim (mahal listesi ekli), taşeron (nakit + daire karşılığı), kaba inşaat taşeron, malzeme alım. Kullanıcının mevcut sözleşmeleri temel alındı; kişi adları ve kimlik numaraları depoya yazılmadı.
- **Hukuki güçlendirmeler:** tüketiciye konut satışında 14 gün cayma, alıcı feshinde tazminat üst sınırı %2, 36 ay teslim sınırı, noterde düzenleme şeklinde satış vaadine dönüştürme yükümlülüğü, tüketici hakem heyeti/mahkemesi yetkisi. Taşeron şablonunda hakediş teminat kesintisi, İSG rücu, ücret/SGK mahsubu. Eski taşeron metnindeki "faturanın bir kısmı belgesiz" hükmü vergi riski nedeniyle alınmadı. **Şablonların avukat tarafından gözden geçirilmesi önerilir.**
- **Sihirbaz:** müşteri/cari/arsa sahipleri, daire seçimi, ödeme planı üretici, barter daireleri, dağıtım listesi; canlı A4 önizleme ve eksik bilgi listesi. Kayıtta metin sabitlenir (`contracts.body`), değişkenler `contracts.variables`'ta saklanır; elle düzenleme ve yeniden oluşturma revizyon bırakır (`contract_revisions`).
- **Yan etkiler:** ödeme planı → sözleşme taksitleri (ödenmiş/faturalanmış taksitlere dokunulmaz). Satış sözleşmesi taslakta daireyi rezerve, imzalanınca satıldı + müşteriye bağlar, iptalde serbest bırakır. Taşeron barter daireleri imzada rezerve, kat karşılığında arsa sahibi daireleri satışa kapatılır.
- **Çıktı:** PDF (sayfa no, paraf alanı, taslak filigranı) ve Word (.doc, HTML tabanlı; Word/LibreOffice/Google Dokümanlar'da açılır).
- Firma ve proje bilgileri (yetki belge no, ada/parsel, ruhsat, teslim tarihi, mahkeme) proje bazlı `contract_settings` ayarındadır.
- Güvenlik: sözleşme uç noktaları artık aktif projeyi denetler (önceden başka projenin sözleşmesi id ile açılabiliyordu).

## 8d. Muhasebe Sheet / Excel aktarımı (uygulandı, Aralık 2026)

- Ekran: Ön Muhasebe › Sheet / Excel Aktarımı (`/accounting/import`). Excel dosyası tarayıcıda okunur (SheetJS) veya "bağlantıya sahip herkes" paylaşımlı Sheet sunucudan CSV olarak çekilir. Sheet kimliği depoya ve env'e yazılmaz.
- Biçim: GİDER, GELİR (No, Tarih, Cari Adı / Harcama, Tutar, Etiket, Açıklama, İmalat/Daire), ALACAKLAR ve BORÇLAR (Cari, Tutar, Ödenen, Kalan), DASHBOARD (KASA, TOPLAM GELİR/GİDER, ortak bakiyeleri). TR ve EN sayı biçimi ile Excel seri tarihleri okunur.
- Roller (önizlemede değiştirilebilir): ortak → ortak hareketi (sermaye / çekiş, kasaya bağlı); müşteri / tedarikçi → cari + tahsilat / ödeme fişi; borç-avans etiketli gider → ödeme fişi (cari bize borçlanır); diğer cari gideri → faturasız gider faturası + ödeme; gider kalemi → carisiz kasa gideri (kategori = etiket). ALACAKLAR'da satışı olan müşteriye satış bedeli cari borcu (`sale` hareketi) ve satış sözleşmesi; BORÇLAR'da kalanı olan satır açılış alacağı.
- Güvence: kasa, toplam gelir/gider, ortak verilen/çekilen ve alacak kalanları Sheet ile karşılaştırılır; tutmazsa veya aynı veri daha önce aktarıldıysa aktarım yapılmaz. Her aktarım `import_batches` / `import_records` ile izlenir ve tek tıkla geri alınır.
- NEST dosyası yerelde (depoya yazılmadan) denendi: kasa, toplam gelir/gider, ortak bakiyeleri ve müşteri kalanları Sheet'teki DASHBOARD ile birebir tuttu. Ortak pay oranları Sheet'te yok; aktarımdan sonra elle girilmeli. Daire satışları fatura değil cari borcu olarak işlendiğinden kâr-zarar raporunda "gelir" olarak görünmez; tapu devrinde fatura kesilince gelire girer.

## 9. Kesişen işler
- [ ] Excel export altyapısı (`openspout/openspout` veya `maatwebsite/excel`) + PDF şablonları (dompdf mevcut) — tüm raporlarda ortak `ExportButton`.
- [ ] Rol/izinler: `module.partners`, ayrıca aksiyon izinleri `leads.assign`, `leads.bulk`, `leads.delete`, `accounting.approve`, `accounting.lock_period`.
- [ ] Performans: tüm liste endpoint'leri sayfalı; `with()` eager loading; N+1 denetimi (`Model::preventLazyLoading` dev'de).
- [ ] Testler: Feature testleri — lead ingest/dedup, webhook imza, sheet import (fixture: anonimleştirilmiş 50 satır), ledger tutarlılığı, ortak denkleştirme.
- [ ] Yedek: günlük `pg_dump` + S3; `storage` yedeği.
- [ ] Dokümantasyon: `docs/` altında modül kılavuzları; CLAUDE.md oluştur (konvansiyonlar: ProjectScope, `active_project_id`, sayfalama, servis katmanı).

---

## 10. Uygulama sırası ve sprintler

| Sprint | İş | Süre |
|---|---|---|
| S1 | Faz 0 altyapı + Faz 1 CRM modeli/API | 1 hafta |
| S2 | Faz 2 Sheet aktarımı (gerçek veriyle prova) + Faz 4'ün liste/hızlı arama/Bugün ekranları | 1 hafta |
| S3 | Faz 3 Sheet senkron komutu + ayarlar ekranı + bildirimler → ekip notları CORE'da yazmaya başlar | 3 gün |
| S4 | Faz 4 kalan (Kanban iyileştirme, raporlar, mükerrer, 360°) | 1 hafta |
| S5–S6 | Faz 5 ledger + iş kalemleri + hakediş + raporlar | 2 hafta |
| S7 | Faz 6 ortaklar | 1 hafta |
| S8 | Kesişen işler, test, dokümantasyon, kullanıcı eğitimi | 1 hafta |

CRM tarafı (S1–S4) muhasebeden bağımsızdır; paralel iki koldan yürütülebilir.

---

## 11. Opus 4.8 için çalışma kuralları
1. Her faz ayrı branch (`feat/crm-model`, `feat/sheet-import`, `feat/meta-webhook`, `feat/ledger`, `feat/partners`); PR açıklamasında bu belgedeki kabul kriterleri işaretlenir.
2. Mevcut konvansiyonlara uy: controller'lar `active_project_id`/`X-Project-Id`, model `ProjectScope`, yanıt `['data' => ...]`, frontend `api` (axios) + zustand store + shadcn bileşenleri; Türkçe UI metinleri.
3. Veri silen/dönüştüren komutlar `--dry-run` ile başlar; Sheet aktarımı önce staging DB'de koşulur, rapor kullanıcıya gösterilir, sonra prod.
4. Migration'lar geri alınabilir; mevcut `leads.status` değerleri korunur (yeni değerler eklenir).
5. Her endpoint için en az bir Feature testi; defter ve ortak hesaplarında birim testi zorunlu.
6. Bu belgeyi değiştiren karar alındığında belge güncellenir (tek doğruluk kaynağı).

---

## 12. Kullanıcıdan netleştirilmesi gerekenler (uygulamayı bloklamaz, varsayımla ilerlenir)
1. **Meta erişimi:** Karar verildi — doğrudan Meta bağlantısı yapılmayacak, CORE Google Sheet'i okuyacak (Ek A yedek).
2. **Sheet lead'lerinin projesi:** tümü "Zenith Edremit" projesi mi? *Varsayım: evet, tek proje.*
3. **Pipeline etiketleri:** 3.2'deki 9 durum satış ekibinin diliyle uyumlu mu? (Örn. "Takipte" yerine "Katalog gönderildi" istenir mi?) *Varsayım: 3.2 tablosu.*
4. **Pay yükümlülüğü yöntemi** (yanıtlanmadı; iki yöntem de uygulandı, varsayılan toplam gider): ortak katkısı toplam gider üzerinden mi, net finansman (gider − gelir) üzerinden mi hesaplanacak? *Varsayım: ikisi de seçilebilir, varsayılan toplam gider.*
5. **Döviz:** satış sözleşmeleri TL dışında yapılıyor mu? *Varsayım: TL ağırlıklı, USD/EUR destek Faz 5'te.*
6. **Hakediş kesinti oranları:** stopaj/teminat standartları (örn. teminat %5–10). *Varsayım: sözleşme bazında girilir.*

---

## Ek A — (Yedek) Meta Lead Ads doğrudan webhook entegrasyonu
İleride Sheet otomasyonundan kurtulmak istenirse uygulanır. Kimlikler: sayfa **Belcon İnşaat**  (Lead Ads şartları kabul edilmiş), reklam hesabı (Zenith reklam hesabı), form `2263961351009141`, kampanya `120252743667530440`.
Gerekenler: Meta Business uygulaması, System User kalıcı token (`leads_retrieval`, `pages_manage_ads`, `pages_read_engagement`, `pages_show_list`), `page/leadgen` webhook aboneliği → `POST /api/webhooks/meta/leadgen` (X-Hub-Signature-256 doğrulama) → `FetchMetaLeadJob` → aynı `LeadIngestService`. 15 dakikalık `GET /{form_id}/leads` taraması emniyet ağı. Kendi sayfanız için App Review gerekmez.
