# BelconCORE

İnşaat firması için proje, CRM ve ön muhasebe uygulaması. Arayüz metinleri ve commit mesajları Türkçedir.

## Önce okuyun

- **Depo herkese açık (public).** Gerçek müşteri ya da lead verisi (ad, telefon, e-posta), Google Sheet bağlantısı veya kimliği, şifre ve token koda, teste, fixture'a ya da belgeye **yazılmaz**. Testlerde uydurma veri kullanın, örneğin `530 111 22 33` ve "Ayşe Örnek". Push etmeden önce diff'i kontrol edin.
- **`main`'e push edildiğinde canlıya otomatik deploy olur.** Backend container'ı açılırken `php artisan migrate --force` çalışır. Migration'lar ekleyici ve geri alınabilir olmalı. Veri silen ya da dönüştüren işlemler `--dry-run` destekler.
- Plan ve kararlar `docs/YOL-HARITASI-CRM-MUHASEBE.md` dosyasındadır. Kararı değiştiren bir iş yaparsanız oraya not düşün.

## Yapı

- `backend/`: Laravel 12, PostgreSQL, Redis, Sanctum, spatie/permission, dompdf.
- `frontend/`: Next 16 App Router, shadcn/radix, zustand, Tailwind.
- `docker-compose.yml`: backend (nginx, php-fpm, queue worker ve scheduler supervisord içinde), frontend, postgres, redis, günlük yedek.

## Konvansiyonlar

- **Proje kapsamı:** İstekte `X-Project-Id` başlığı gelir. `project.access` middleware'i bunu `active_project_id` olarak isteğe ekler. Modellerde `ProjectScope` global scope'u vardır. Kuyrukta ve komutlarda `withoutGlobalScopes()` ile açık `project_id` kullanın.
- **Yanıt biçimi** `['data' => ...]` şeklindedir. Liste uç noktaları `per_page` ile sayfalanır, ortak yardımcı `Controller::perPage()`.
- **İş mantığı** `app/Services/` altında, controller'lar ince tutulur.
- **Frontend:** API çağrıları `@/lib/api` (axios) üzerinden yapılır, proje başlığı otomatik eklenir. Durum yönetimi zustand store'larıyla. CRM sabitleri `@/lib/crm.ts`, muhasebe seçim bileşenleri `@/components/accounting/AccountingSelects.tsx` içindedir.

## Modüller

- **CRM** (`app/Services/Crm`):
  - `LeadIngestService` dış kaynaktan gelen lead'i mükerrersiz alır. Eşleme sırası başvuru no, telefon (son 10 hane), e-posta. Yalnızca eksik notları ekler, ilerletilmiş durumu geri almaz.
  - `Sheet/*` Google Sheet aktarımını yapar. `leads:sync-sheet` her 10 dakikada çalışır.
  - `crm:sla-check` aranmayan lead'ler için uyarı üretir.
  - Eşleme kuralları `config/crm_import_map.php` içindedir.
- **Muhasebe** (`app/Services/Accounting`):
  - `CashLink`: ödeme, taksit, çek, hakediş ve ortak hareketleri `finance_account_id` seçilince otomatik kasa/banka hareketi üretir.
  - `PeriodLock` ve `LocksPeriod` trait'i dönem kilidini uygular.
  - `ReportService` raporları, `PartnerSettlementService` ortak hesaplarını üretir.

## Komutlar

```
cd backend && php artisan test                              # bellek içi SQLite
cd backend && php artisan leads:import-sheet <csv> --project=ID --dry-run
cd frontend && npx tsc --noEmit -p . && npx next build
```
