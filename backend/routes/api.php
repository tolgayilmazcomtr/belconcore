<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\SceneLabelController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\TemplateConfigController;
use App\Http\Controllers\AccountingAccountController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\AccountingPaymentController;
use App\Http\Controllers\FinanceAccountController;
use App\Http\Controllers\CostItemController;
use App\Http\Controllers\CheckController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\SiteProgressController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\LeadSourceController;
use App\Http\Controllers\NotificationController;

// Public Auth Routes
Route::post('/login', [AuthController::class, 'login']);

// Dış sistem entegrasyonları (n8n / Zapier / Make) — X-Api-Key ile
Route::middleware(['api.key:leads:write', 'throttle:120,1'])->group(function () {
    Route::post('/integrations/leads', [IntegrationController::class, 'ingestLead']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/user/profile', [AuthController::class, 'updateProfile']);
    
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // Bildirimler
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead']);

    // Kullanıcı & Rol Yönetimi (Admin only - controller içinde kontrol edilir)
    Route::get('users', [UserController::class, 'index']);
    Route::post('users', [UserController::class, 'store']);
    Route::put('users/{id}', [UserController::class, 'update']);
    Route::delete('users/{id}', [UserController::class, 'destroy']);
    Route::get('roles', [UserController::class, 'roles']);
    Route::put('roles/{id}/permissions', [UserController::class, 'updateRolePermissions']);
    Route::post('roles/init-defaults', [UserController::class, 'initRoleDefaults']);
    Route::get('users/{id}/projects', [UserController::class, 'getUserProjects']);
    Route::put('users/{id}/projects', [UserController::class, 'updateUserProjects']);

    // Proje Yönetimi
    Route::post('projects/{id}/logo', [ProjectController::class, 'uploadLogo']);
    Route::apiResource('projects', ProjectController::class);

    // Seçili Proje İçi Modüller (Blok ve Bağımsız Bölüm)
    // PDF endpoints - project.access dışında, doğrudan auth ile erişilir
        Route::get('offers/{offer}/pdf', [OfferController::class, 'generatePdf']);
        Route::get('accounting/invoices/{id}/pdf', [InvoiceController::class, 'generatePdf']);

        Route::middleware('project.access')->group(function () {
        Route::apiResource('blocks', BlockController::class);
        Route::apiResource('scene-labels', SceneLabelController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::post('units/bulk', [UnitController::class, 'storeBulk']);
        Route::get('presentation/units', [UnitController::class, 'presentation']);
        Route::apiResource('units', UnitController::class);
        
        // CRM & Sales
        Route::get('customers/duplicates', [CustomerController::class, 'duplicates']);
        Route::post('customers/merge', [CustomerController::class, 'merge']);
        Route::apiResource('customers', CustomerController::class);
        Route::get('crm/dashboard', [\App\Http\Controllers\CrmDashboardController::class, 'index']);
        Route::get('crm/settings', [\App\Http\Controllers\CrmSettingsController::class, 'show']);
        Route::put('crm/settings', [\App\Http\Controllers\CrmSettingsController::class, 'update']);
        Route::get('leads/board', [LeadController::class, 'board']);
        Route::get('leads/board/{status}', [LeadController::class, 'boardColumn']);
        Route::get('leads/stats', [LeadController::class, 'stats']);
        Route::get('leads/assignees', [LeadController::class, 'assignees']);
        Route::get('leads/export', [LeadController::class, 'export']);
        Route::post('leads/bulk', [LeadController::class, 'bulk']);
        Route::post('leads/import', [LeadController::class, 'import']);
        Route::post('leads/import-sheet', [LeadController::class, 'importSheet']);
        Route::get('leads/sheet-sync', [LeadController::class, 'sheetSyncStatus']);
        Route::get('leads/import-sheet/{jobId}', [LeadController::class, 'importSheetStatus']);
        Route::put('leads/{lead}/status', [LeadController::class, 'updateStatus']);
        Route::post('leads/{lead}/log-call', [LeadController::class, 'logCall']);
        Route::get('leads/{lead}/timeline', [LeadController::class, 'timeline']);
        Route::post('leads/{lead}/merge/{other}', [LeadController::class, 'merge']);
        Route::post('leads/{lead}/transfer', [LeadController::class, 'transfer']);
        Route::post('leads/{lead}/whatsapp', [LeadController::class, 'logWhatsapp']);
        Route::post('leads/sheet-sync/run', [LeadController::class, 'runSheetSync']);

        // Hazır mesajlar (WhatsApp)
        Route::get('message-templates', [\App\Http\Controllers\MessageTemplateController::class, 'index']);
        Route::post('message-templates', [\App\Http\Controllers\MessageTemplateController::class, 'store']);
        Route::put('message-templates/{id}', [\App\Http\Controllers\MessageTemplateController::class, 'update']);
        Route::delete('message-templates/{id}', [\App\Http\Controllers\MessageTemplateController::class, 'destroy']);
        Route::apiResource('leads', LeadController::class);

        // Lead kaynakları & otomatik atama
        Route::apiResource('lead-sources', LeadSourceController::class)->only(['index', 'store', 'update', 'destroy']);

        // Entegrasyon API anahtarları (Admin)
        Route::get('integrations', [IntegrationController::class, 'index']);
        Route::post('integrations', [IntegrationController::class, 'store']);
        Route::delete('integrations/{id}', [IntegrationController::class, 'destroy']);
        Route::apiResource('activities', ActivityController::class);
        
        Route::post('offers/{offer}/approve', [OfferController::class, 'approve']);
        Route::post('offers/{offer}/reject', [OfferController::class, 'reject']);
        Route::apiResource('offers', OfferController::class);

        // Muhasebe (Accounting)
        // Cari kartı, hesap özeti, açılış / virman / mutabakat
        Route::get('accounting/accounts/balances', [\App\Http\Controllers\AccountCardController::class, 'balances']);
        Route::get('accounting/accounts/{id}/card', [\App\Http\Controllers\AccountCardController::class, 'card']);
        Route::get('accounting/accounts/{id}/movements', [\App\Http\Controllers\AccountCardController::class, 'movements']);
        Route::post('accounting/accounts/{id}/opening', [\App\Http\Controllers\AccountCardController::class, 'opening']);
        Route::post('accounting/accounts/{id}/transfer', [\App\Http\Controllers\AccountCardController::class, 'transfer']);
        Route::delete('accounting/accounts/{id}/movements/{movementId}', [\App\Http\Controllers\AccountCardController::class, 'deleteMovement']);
        Route::get('accounting/accounts/{id}/reconciliation', [\App\Http\Controllers\AccountCardController::class, 'reconciliation']);
        Route::apiResource('accounting/accounts', AccountingAccountController::class);

        // Tahsilat / ödeme fişleri
        Route::get('accounting/vouchers/portfolio-checks', [\App\Http\Controllers\VoucherController::class, 'portfolioChecks']);
        Route::get('accounting/vouchers/{id}/pdf', [\App\Http\Controllers\VoucherController::class, 'pdf']);
        Route::get('accounting/vouchers', [\App\Http\Controllers\VoucherController::class, 'index']);
        Route::post('accounting/vouchers', [\App\Http\Controllers\VoucherController::class, 'store']);
        Route::get('accounting/vouchers/{id}', [\App\Http\Controllers\VoucherController::class, 'show']);
        Route::put('accounting/vouchers/{id}', [\App\Http\Controllers\VoucherController::class, 'update']);
        Route::delete('accounting/vouchers/{id}', [\App\Http\Controllers\VoucherController::class, 'destroy']);
        Route::get('accounting/invoices/item-suggestions', [InvoiceController::class, 'itemSuggestions']);
        Route::post('accounting/invoices/{id}/cancel', [InvoiceController::class, 'cancel']);
        Route::post('accounting/invoices/{id}/attachment', [InvoiceController::class, 'uploadAttachment']);
        Route::delete('accounting/invoices/{id}/attachment', [InvoiceController::class, 'deleteAttachment']);
        Route::apiResource('accounting/invoices', InvoiceController::class);
        Route::get('accounting/payments', [AccountingPaymentController::class, 'index']);
        Route::post('accounting/payments', [AccountingPaymentController::class, 'store']);
        Route::delete('accounting/payments/{id}', [AccountingPaymentController::class, 'destroy']);

        // Maliyet Takip
        Route::get('costs/summary',  [CostItemController::class, 'summary']);
        Route::get('costs/settings', [CostItemController::class, 'getSettings']);
        Route::put('costs/settings', [CostItemController::class, 'updateSettings']);
        Route::post('costs/reorder', [CostItemController::class, 'reorder']);
        Route::get('costs',          [CostItemController::class, 'index']);
        Route::post('costs',         [CostItemController::class, 'store']);
        Route::put('costs/{id}',     [CostItemController::class, 'update']);
        Route::delete('costs/{id}',  [CostItemController::class, 'destroy']);

        // Sözleşme & Ödeme Planı
        // Sözleşme modülü: şablonlar, sihirbaz, metin, revizyon, PDF/Word
        Route::get('contract-templates/variables', [\App\Http\Controllers\ContractDocumentController::class, 'variables']);
        Route::post('contract-templates/preview', [\App\Http\Controllers\ContractDocumentController::class, 'previewTemplate']);
        Route::get('contract-templates', [\App\Http\Controllers\ContractDocumentController::class, 'templates']);
        Route::post('contract-templates', [\App\Http\Controllers\ContractDocumentController::class, 'storeTemplate']);
        Route::get('contract-templates/{id}', [\App\Http\Controllers\ContractDocumentController::class, 'showTemplate'])->whereNumber('id');
        Route::put('contract-templates/{id}', [\App\Http\Controllers\ContractDocumentController::class, 'updateTemplate'])->whereNumber('id');
        Route::delete('contract-templates/{id}', [\App\Http\Controllers\ContractDocumentController::class, 'destroyTemplate'])->whereNumber('id');
        Route::post('contract-templates/{id}/duplicate', [\App\Http\Controllers\ContractDocumentController::class, 'duplicateTemplate'])->whereNumber('id');
        Route::post('contract-templates/{id}/reset', [\App\Http\Controllers\ContractDocumentController::class, 'resetTemplate'])->whereNumber('id');
        Route::get('contract-settings', [\App\Http\Controllers\ContractDocumentController::class, 'settings']);
        Route::put('contract-settings', [\App\Http\Controllers\ContractDocumentController::class, 'updateSettings']);
        Route::post('contracts/compose/preview', [\App\Http\Controllers\ContractDocumentController::class, 'composePreview']);
        Route::post('contracts/compose', [\App\Http\Controllers\ContractDocumentController::class, 'compose']);
        Route::put('contracts/{id}/compose', [\App\Http\Controllers\ContractDocumentController::class, 'recompose'])->whereNumber('id');
        Route::get('contracts/{id}/document', [\App\Http\Controllers\ContractDocumentController::class, 'show'])->whereNumber('id');
        Route::put('contracts/{id}/body', [\App\Http\Controllers\ContractDocumentController::class, 'updateBody'])->whereNumber('id');
        Route::put('contracts/{id}/status', [\App\Http\Controllers\ContractDocumentController::class, 'status'])->whereNumber('id');
        Route::get('contracts/{id}/revisions', [\App\Http\Controllers\ContractDocumentController::class, 'revisions'])->whereNumber('id');
        Route::post('contracts/{id}/revisions/{revisionId}/restore', [\App\Http\Controllers\ContractDocumentController::class, 'restoreRevision'])->whereNumber('id');
        Route::get('contracts/{id}/duplicate', [\App\Http\Controllers\ContractDocumentController::class, 'duplicate'])->whereNumber('id');
        Route::get('contracts/{id}/pdf', [\App\Http\Controllers\ContractDocumentController::class, 'pdf'])->whereNumber('id');
        Route::get('contracts/{id}/word', [\App\Http\Controllers\ContractDocumentController::class, 'word'])->whereNumber('id');
        // Muhasebe Sheet / Excel aktarımı
        Route::post('accounting/import/preview', [\App\Http\Controllers\AccountingImportController::class, 'preview']);
        Route::post('accounting/import', [\App\Http\Controllers\AccountingImportController::class, 'store']);
        Route::get('accounting/import/batches', [\App\Http\Controllers\AccountingImportController::class, 'batches']);
        Route::post('accounting/import/batches/{id}/revert', [\App\Http\Controllers\AccountingImportController::class, 'revert'])->whereNumber('id');
        Route::get('contracts/summary', [ContractController::class, 'summary']);
        Route::apiResource('contracts', ContractController::class);
        Route::get('contracts/{contract}/installments', [ContractController::class, 'installments']);
        Route::post('contracts/{contract}/installments', [ContractController::class, 'storeInstallment']);
        Route::put('contracts/{contract}/installments/{installment}', [ContractController::class, 'updateInstallment']);
        Route::delete('contracts/{contract}/installments/{installment}', [ContractController::class, 'destroyInstallment']);
        Route::post('contracts/{contract}/installments/{installment}/invoice', [ContractController::class, 'invoiceInstallment']);
        Route::post('contracts/{contract}/document', [ContractController::class, 'uploadDocument']);
        Route::delete('contracts/{contract}/document', [ContractController::class, 'deleteDocument']);

        // Şantiye İlerleme
        Route::get('site-progress',        [SiteProgressController::class, 'index']);
        Route::post('site-progress',       [SiteProgressController::class, 'store']);
        Route::put('site-progress/{id}',   [SiteProgressController::class, 'update']);
        Route::delete('site-progress/{id}',[SiteProgressController::class, 'destroy']);

        // Çek & Senet Yönetimi
        Route::get('checks/summary',  [CheckController::class, 'summary']);
        Route::post('checks/{id}/copy', [CheckController::class, 'copy']);
        Route::apiResource('checks', CheckController::class);

        // Stok & Depo Yönetimi
        Route::get('stock/summary',                         [StockController::class, 'summary']);
        Route::get('stock/categories',                      [StockController::class, 'categories']);
        Route::get('stock/warehouses',                      [StockController::class, 'warehouses']);
        Route::post('stock/warehouses',                     [StockController::class, 'storeWarehouse']);
        Route::put('stock/warehouses/{id}',                 [StockController::class, 'updateWarehouse']);
        Route::delete('stock/warehouses/{id}',              [StockController::class, 'destroyWarehouse']);
        Route::get('stock/items',                           [StockController::class, 'items']);
        Route::post('stock/items',                          [StockController::class, 'storeItem']);
        Route::put('stock/items/{id}',                      [StockController::class, 'updateItem']);
        Route::delete('stock/items/{id}',                   [StockController::class, 'destroyItem']);
        Route::get('stock/movements',                       [StockController::class, 'movements']);
        Route::post('stock/movements',                      [StockController::class, 'storeMovement']);
        Route::put('stock/movements/{id}',                  [StockController::class, 'updateMovement']);
        Route::delete('stock/movements/{id}',               [StockController::class, 'destroyMovement']);

        // Muhasebe raporları (sunucu taraflı) ve dönem kilidi
        Route::get('accounting/reports/{key}', [\App\Http\Controllers\AccountingReportController::class, 'show']);
        Route::get('accounting/period-lock', [\App\Http\Controllers\AccountingReportController::class, 'periodLock']);
        Route::put('accounting/period-lock', [\App\Http\Controllers\AccountingReportController::class, 'updatePeriodLock']);

        // Taşeron hakedişleri
        Route::get('progress-payments', [\App\Http\Controllers\ProgressPaymentController::class, 'index']);
        Route::get('contracts/{contract}/progress-payments', [\App\Http\Controllers\ProgressPaymentController::class, 'forContract']);
        Route::post('contracts/{contract}/progress-payments', [\App\Http\Controllers\ProgressPaymentController::class, 'store']);
        Route::put('progress-payments/{id}', [\App\Http\Controllers\ProgressPaymentController::class, 'update']);
        Route::delete('progress-payments/{id}', [\App\Http\Controllers\ProgressPaymentController::class, 'destroy']);
        Route::post('progress-payments/{id}/approve', [\App\Http\Controllers\ProgressPaymentController::class, 'approve']);
        Route::post('progress-payments/{id}/unapprove', [\App\Http\Controllers\ProgressPaymentController::class, 'unapprove']);
        Route::post('progress-payments/{id}/pay', [\App\Http\Controllers\ProgressPaymentController::class, 'pay']);
        Route::post('progress-payments/{id}/unpay', [\App\Http\Controllers\ProgressPaymentController::class, 'unpay']);
        Route::get('progress-payments/{id}/pdf', [\App\Http\Controllers\ProgressPaymentController::class, 'pdf']);

        // Ortaklar (yalnızca Admin / Accounting)
        Route::get('partners/settlement', [\App\Http\Controllers\PartnerController::class, 'settlement']);
        Route::post('partners/settle', [\App\Http\Controllers\PartnerController::class, 'settle']);
        Route::put('partners/shares', [\App\Http\Controllers\PartnerController::class, 'updateShares']);
        Route::get('partners/{id}/statement', [\App\Http\Controllers\PartnerController::class, 'statement']);
        Route::get('partners', [\App\Http\Controllers\PartnerController::class, 'index']);
        Route::post('partners', [\App\Http\Controllers\PartnerController::class, 'store']);
        Route::put('partners/{id}', [\App\Http\Controllers\PartnerController::class, 'update']);
        Route::delete('partners/{id}', [\App\Http\Controllers\PartnerController::class, 'destroy']);
        Route::get('partner-transactions', [\App\Http\Controllers\PartnerController::class, 'transactions']);
        Route::post('partner-transactions', [\App\Http\Controllers\PartnerController::class, 'storeTransaction']);
        Route::put('partner-transactions/{id}', [\App\Http\Controllers\PartnerController::class, 'updateTransaction']);
        Route::delete('partner-transactions/{id}', [\App\Http\Controllers\PartnerController::class, 'destroyTransaction']);

        // Finans – Kasa & Bankalar
        Route::get('finance/accounts',                        [FinanceAccountController::class, 'indexAccounts']);
        Route::post('finance/accounts',                       [FinanceAccountController::class, 'storeAccount']);
        Route::put('finance/accounts/{account}',              [FinanceAccountController::class, 'updateAccount']);
        Route::delete('finance/accounts/{account}',           [FinanceAccountController::class, 'destroyAccount']);
        Route::get('finance/summary',                         [FinanceAccountController::class, 'summary']);
        Route::get('finance/transactions',                    [FinanceAccountController::class, 'indexTransactions']);
        Route::post('finance/transactions',                   [FinanceAccountController::class, 'storeTransaction']);
        Route::delete('finance/transactions/{transaction}',   [FinanceAccountController::class, 'destroyTransaction']);
        });

    // Şablon Editörü
    Route::get('template-configs/{type}', [TemplateConfigController::class, 'show']);
    Route::post('template-configs', [TemplateConfigController::class, 'store']);

});
