# Opus 4.8 başlangıç promptu

Aşağıdaki metni Opus 4.8 oturumuna ilk mesaj olarak yapıştır. Her yeni sprintte "Sprint N'e geç" demen yeter; belge tek doğruluk kaynağıdır.

---

BelconCORE projesinde (Laravel 12 backend + Next 16 frontend, PostgreSQL, Redis, Docker) çalışıyorsun. Repo kökü: bu deponun kökü.

Önce `docs/YOL-HARITASI-CRM-MUHASEBE.md` dosyasını baştan sona oku. Bu belge yapılacak tüm işin planı, veri modeli, eşleme kuralları ve her fazın kabul kriterleridir. Belgeye aykırı bir karar gerekirse önce bana sor, sonra belgeyi güncelle.

Görevin: Belgedeki fazları sırasıyla uygulamak. Şimdi **Sprint 1** ile başla: Faz 0 (altyapı: queue worker + scheduler container'ları, settings, audit_logs, notifications, sayfalama standardı, API key middleware) ve Faz 1 (CRM veri modeli, 9 durumlu pipeline, servis katmanı, sayfalı/filtreli lead API'si). Sprint 1 bittiğinde Sprint 2'ye (Faz 2 Sheet aktarımı + Faz 4'ün liste/hızlı arama/Bugün ekranları) geç.

Kritik kurallar:
1. Mevcut konvansiyonlara uy: controller'lar `active_project_id` / `X-Project-Id`, modellerde `ProjectScope`, yanıt `['data' => ...]`, frontend'de `@/lib/api` axios + zustand store + shadcn bileşenleri, Türkçe UI metinleri. Önce ilgili mevcut dosyaları (LeadController, LeadImportModal, LeadKanbanBoard, Sidebar, CommandPalette, routes/api.php) oku, sonra yaz.
2. Mükerrer kayıt yasak. Lead/müşteri eşleme belgedeki 4.1 bölümüne göre: external_id → telefon son 10 hane → e-posta. Mevcut lead varsa yeniden oluşturma, sadece boş alanları ve **daha önce eklenmemiş notları** ekle. CORE'da ilerletilmiş durum asla geri alınmaz.
3. Veri dönüştüren her komut `--dry-run` destekler; gerçek çalıştırmayı ben onaylamadan prod'da koşturma.
4. Migration'lar geri alınabilir; mevcut `leads.status` değerleri korunur, yeniler eklenir.
5. Her yeni endpoint için Feature testi; parser, PhoneNormalizer, CustomerMatcher, ledger ve ortak hesaplamaları için birim testi. `php artisan test` yeşil olmadan faz bitmiş sayılmaz.
6. Her faz ayrı branch (`feat/crm-model`, `feat/sheet-import`, `feat/sheet-sync`, `feat/crm-ux`, `feat/ledger`, `feat/partners`). Commit mesajları Türkçe, mevcut stilde (`feat:`, `fix:`). Ben istemeden push/merge yapma.
7. Sheet verisi: `<CRM_SHEET_ID ortam değişkenindeki Sheet>` (bağlantıya sahip herkes okuyabilir). Başlık satırı 2. satırda; A kolonu lead id, "Priority" kolonu arama sonucu, "id" başlıklı kolon ve sonrasındaki 6 isimsiz kolon kronolojik notlardır. Belgenin 0.2, 3.2, 3.3 ve 4. bölümlerindeki eşleme tablolarını kullan. Hedef proje: Zenith Edremit.
8. Faz bitişinde bana şunu raporla: yapılan migration'lar, yeni endpoint'ler, ekranlar, test sonucu, belgedeki kabul kriterlerinin her biri için ✅/❌, kalan riskler.

Başla: belgeyi oku, Sprint 1 için dosya bazlı kısa bir uygulama planı çıkar (hangi migration, hangi servis, hangi ekran), sonra uygulamaya geç.
