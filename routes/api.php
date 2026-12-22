<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EquipmentController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\IngredientController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PromoterController;
use App\Http\Controllers\Api\RecipeController;
use App\Http\Controllers\Api\RecipeTemplateController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\TariffBillController;
use App\Http\Controllers\Api\SupplierInvoiceController;
use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\TariffController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
 * API di FOOD COST: stessi percorsi e metodi dell'originale (apps/api/src/routes), con prefisso /api.
 * Le rotte con segmento {id} accettano solo UUID: la verifica è nei controller, con gli stessi messaggi dell'originale.
 */

Route::get('/health', fn () => ['ok' => true]);
// Cron dell'hosting (Aruba: "Processi Cron" che richiama un indirizzo): fa avanzare i lavori e la pulizia.
Route::get('/cron', [SystemController::class, 'cron']);

// NUOVO: coefficiente di redditività (solo amministratore)
Route::get('/profitability', [\App\Http\Controllers\Api\ProfitabilityController::class, 'show']);
Route::put('/profitability/settings', [\App\Http\Controllers\Api\ProfitabilityController::class, 'updateSettings']);
Route::post('/profitability/fixed-costs', [\App\Http\Controllers\Api\ProfitabilityController::class, 'storeFixedCost']);
Route::put('/profitability/fixed-costs/{id}', [\App\Http\Controllers\Api\ProfitabilityController::class, 'updateFixedCost']);
Route::delete('/profitability/fixed-costs/{id}', [\App\Http\Controllers\Api\ProfitabilityController::class, 'destroyFixedCost']);
Route::put('/profitability/prices/{recipeId}', [\App\Http\Controllers\Api\ProfitabilityController::class, 'updatePrice']);
Route::post('/system/deploy', [SystemController::class, 'deploy']);
Route::post('/system/first-admin', [SystemController::class, 'firstAdmin']);

// NUOVO: richiesta di attivazione pubblica (link del promotore) e controllo del codice promo
Route::get('/public/promo/{code}', [\App\Http\Controllers\Api\SignupRequestController::class, 'checkCode']);
Route::post('/public/signup-requests', [\App\Http\Controllers\Api\SignupRequestController::class, 'store']);
// NUOVO: area Ordini — configurazione (menu, postazioni, sale e tavoli, menu digitale)
Route::prefix('/orders/setup')->controller(\App\Http\Controllers\Api\OrderSetupController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('/sources', 'sources');
    Route::post('/stations', 'storeStation');
    Route::put('/stations/{id}', 'updateStation');
    Route::delete('/stations/{id}', 'destroyStation');
    Route::post('/sections', 'storeSection');
    Route::put('/sections/{id}', 'updateSection');
    Route::delete('/sections/{id}', 'destroySection');
    Route::post('/items', 'storeItem');
    Route::put('/items/{id}', 'updateItem');
    Route::patch('/items/{id}/availability', 'availability');
    Route::delete('/items/{id}', 'destroyItem');
    Route::post('/areas', 'storeArea');
    Route::put('/areas/{id}', 'updateArea');
    Route::delete('/areas/{id}', 'destroyArea');
    Route::post('/tables', 'storeTables');
    Route::put('/tables/{id}', 'updateTable');
    Route::delete('/tables/{id}', 'destroyTable');
    Route::put('/settings', 'updateSettings');
    Route::post('/reorder/{what}', 'reorder');
    Route::get('/guests', 'guests');
});
// NUOVO: area Ordini — servizio (sala, cucina e bancone, PIN, tablet di servizio)
Route::prefix('/orders')->controller(\App\Http\Controllers\Api\OrderServiceController::class)->group(function () {
    Route::get('/floor', 'floor');
    Route::get('/menu', 'menu');
    Route::post('/sessions', 'open');
    Route::get('/sessions/{id}', 'show');
    Route::patch('/sessions/{id}', 'update');
    Route::post('/sessions/{id}/tables', 'addTables');
    Route::delete('/sessions/{id}/tables/{tableId}', 'removeTable');
    Route::post('/sessions/{id}/send', 'send');
    Route::post('/sessions/{id}/go', 'go');
    Route::post('/sessions/{id}/served', 'served');
    Route::get('/sessions/{id}/bill', 'billPreview');
    Route::post('/sessions/{id}/close', 'close');
    Route::post('/items/{itemId}/cancel', 'cancelItem');
    Route::get('/kitchen', 'kitchen');
    Route::post('/kitchen/status', 'kitchenStatus');
    Route::put('/pin', 'setOwnPin');
    Route::get('/staff', 'staff');
    Route::put('/staff/{userId}/pin', 'setStaffPin');
    Route::post('/device/enable', 'enableDevice');
    Route::post('/device/disable', 'disableDevice');
    Route::post('/device/whoami', 'whoami');
    Route::post('/gifts/redeem', 'redeemGift');
});
// NUOVO: statistiche di vendita (area Ordini)
Route::get('/sales/stats', [\App\Http\Controllers\Api\SalesController::class, 'stats']);
// NUOVO: promemoria mensile fatture e bollette
Route::get('/reminders/current', [\App\Http\Controllers\Api\ReminderController::class, 'current']);
Route::post('/reminders/seen', [\App\Http\Controllers\Api\ReminderController::class, 'seen']);
Route::post('/reminders/done', [\App\Http\Controllers\Api\ReminderController::class, 'done']);
// NUOVO: menu digitale pubblico (QR), senza login
Route::get('/public/menu/t/{qr}', [\App\Http\Controllers\Api\PublicMenuController::class, 'showTable']);
Route::get('/public/menu/{token}', [\App\Http\Controllers\Api\PublicMenuController::class, 'show']);
Route::post('/public/menu/{token}/guests', [\App\Http\Controllers\Api\PublicMenuController::class, 'register']);
// NUOVO: «Invita un collega» (codice e link del ristoratore)
Route::get('/referral', [\App\Http\Controllers\Api\ReferralController::class, 'show']);
Route::post('/referral', [\App\Http\Controllers\Api\ReferralController::class, 'store']);

// Accesso e sessione
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::get('/auth/me', [AuthController::class, 'show']);
Route::post('/auth/tour', [AuthController::class, 'tour']);
Route::post('/auth/company', [AuthController::class, 'company']);
Route::post('/auth/password/change', [AuthController::class, 'changePassword']);
Route::post('/auth/password/forgot', [AuthController::class, 'forgot']);
Route::post('/auth/password/reset', [AuthController::class, 'reset']);
Route::get('/auth/invitations/{token}', [AuthController::class, 'invitation']);
Route::post('/auth/invitations/accept', [AuthController::class, 'acceptInvitation']);

// Utenti e aziende
Route::get('/users/catalog', [UserController::class, 'catalog']);
Route::get('/users', [UserController::class, 'index']);
Route::post('/users/invitations', [UserController::class, 'invite']);
Route::delete('/users/invitations/{id}', [UserController::class, 'deleteInvitation']);
Route::post('/users/invitations/{id}/resend', [UserController::class, 'resendInvitation']); // NUOVO (D44)
Route::patch('/users/{id}', [UserController::class, 'update']);
Route::post('/companies', [CompanyController::class, 'store']);
Route::get('/companies/current', [CompanyController::class, 'current']);
Route::patch('/companies/current', [CompanyController::class, 'updateCurrent']);

// Ingredienti
Route::get('/ingredients', [IngredientController::class, 'index']);
Route::get('/ingredients/categories', [IngredientController::class, 'categories']);
Route::get('/ingredients/duplicates', [IngredientController::class, 'duplicates']);
Route::post('/ingredients/merge', [IngredientController::class, 'merge']);
Route::get('/ingredients/merge-preview', [IngredientController::class, 'mergePreview']); // NUOVO (D54) — «Sono lo stesso prodotto»
Route::post('/ingredients/merge-manual', [IngredientController::class, 'mergeManual']);
Route::get('/ingredients/format-check', [IngredientController::class, 'formatCheck']); // NUOVO (R31)
Route::post('/ingredients/format-fix', [IngredientController::class, 'formatFix']);
Route::post('/ingredients/bulk', [IngredientController::class, 'bulk']); // NUOVO (D46)
Route::post('/ingredients/duplicates/ignore', [IngredientController::class, 'ignoreDuplicates']);
Route::get('/ingredients/category-settings', [IngredientController::class, 'categorySettings']);
Route::put('/ingredients/category-settings', [IngredientController::class, 'updateCategorySetting']);
Route::get('/ingredients/suppliers', [IngredientController::class, 'suppliers']);
Route::get('/ingredients/agents', [IngredientController::class, 'agents']);
Route::get('/ingredients/{id}', [IngredientController::class, 'show']);
Route::post('/ingredients', [IngredientController::class, 'store']);
Route::patch('/ingredients/{id}', [IngredientController::class, 'update']);
Route::post('/ingredients/{id}/prices', [IngredientController::class, 'addPrice']);
Route::post('/ingredients/{id}/reviewed', [IngredientController::class, 'reviewed']); // NUOVO (D48)
Route::post('/ingredients/{id}/prices/align', [IngredientController::class, 'alignPrices']);
Route::delete('/ingredients/{id}/prices/{priceId}', [IngredientController::class, 'deletePrice']);
Route::put('/ingredients/{id}/favorite', [IngredientController::class, 'favorite']);
Route::post('/ingredients/{id}/archive', [IngredientController::class, 'archive']);
Route::post('/ingredients/{id}/restore', [IngredientController::class, 'restore']);
Route::delete('/ingredients/{id}', [IngredientController::class, 'destroy']);

// Utenze
Route::get('/tariffs', [TariffController::class, 'index']);
Route::post('/tariffs/bill-preview', [TariffController::class, 'billPreview']);
Route::get('/tariffs/{id}', [TariffController::class, 'show']);
Route::post('/tariffs', [TariffController::class, 'store']);
Route::patch('/tariffs/{id}', [TariffController::class, 'update']);
Route::post('/tariffs/{id}/versions', [TariffController::class, 'addVersion']);
Route::delete('/tariffs/{id}/versions/{versionId}', [TariffController::class, 'deleteVersion']);
Route::put('/tariffs/{id}/versions/{versionId}', [TariffController::class, 'updateVersion']);
Route::delete('/tariffs/{id}', [TariffController::class, 'destroy']);
Route::post('/tariffs/{id}/archive', [TariffController::class, 'archive']);
Route::post('/tariffs/{id}/restore', [TariffController::class, 'restore']);
// NUOVO — bollette delle utenze (archivio e lettura automatica)
Route::get('/tariffs/{id}/bills', [TariffBillController::class, 'index']);
Route::post('/tariffs/{id}/bills', [TariffBillController::class, 'upload']);
Route::get('/tariffs/{id}/bills/{billId}/file', [TariffBillController::class, 'file']);
Route::delete('/tariffs/{id}/bills/{billId}', [TariffBillController::class, 'destroy']);

// Strumenti
Route::get('/equipment', [EquipmentController::class, 'index']);
Route::get('/equipment/{id}', [EquipmentController::class, 'show']);
Route::post('/equipment', [EquipmentController::class, 'store']);
Route::patch('/equipment/{id}', [EquipmentController::class, 'update']);
Route::post('/equipment/{id}/archive', [EquipmentController::class, 'archive']);
Route::post('/equipment/{id}/restore', [EquipmentController::class, 'restore']);
Route::delete('/equipment/{id}', [EquipmentController::class, 'destroy']);

// Dipendenti
Route::get('/employees', [EmployeeController::class, 'index']);
Route::post('/employees/cost-preview', [EmployeeController::class, 'costPreview']);
Route::get('/employees/{id}', [EmployeeController::class, 'show']);
Route::post('/employees', [EmployeeController::class, 'store']);
Route::patch('/employees/{id}', [EmployeeController::class, 'update']);
Route::post('/employees/{id}/costs', [EmployeeController::class, 'addCost']);
Route::delete('/employees/{id}/costs/{configId}', [EmployeeController::class, 'deleteCost']);
Route::post('/employees/{id}/archive', [EmployeeController::class, 'archive']);
Route::post('/employees/{id}/restore', [EmployeeController::class, 'restore']);

// Ricette e snapshot
// NUOVO (D50) — catalogo di ricette modello
Route::get('/recipe-templates', [RecipeTemplateController::class, 'index']);
Route::get('/recipe-templates/proposals', [RecipeTemplateController::class, 'proposals']);
Route::post('/recipe-templates/propose', [RecipeTemplateController::class, 'propose']);
Route::post('/recipe-templates/slots/{id}', [RecipeTemplateController::class, 'resolveSlot']);
Route::get('/recipe-templates/{id}', [RecipeTemplateController::class, 'show']);
Route::get('/recipe-templates/{id}/photo', [RecipeTemplateController::class, 'photo']); // NUOVO (D51)
Route::get('/recipes/{id}/photo', [RecipeTemplateController::class, 'recipePhoto']);
Route::post('/recipes/{id}/photo', [RecipeTemplateController::class, 'recipePhotoUpload']);
Route::delete('/recipes/{id}/photo', [RecipeTemplateController::class, 'recipePhotoDelete']);
Route::post('/recipe-templates/{id}/use', [RecipeTemplateController::class, 'use']);
Route::get('/recipes', [RecipeController::class, 'index']);
Route::get('/recipes/categories', [RecipeController::class, 'categories']);
Route::get('/recipes/options', [RecipeController::class, 'options']);
Route::post('/recipes/preview', [RecipeController::class, 'preview']);
Route::get('/recipes/{id}', [RecipeController::class, 'show']);
Route::post('/recipes', [RecipeController::class, 'store']);
Route::put('/recipes/{id}', [RecipeController::class, 'update']);
Route::post('/recipes/{id}/duplicate', [RecipeController::class, 'duplicate']);
Route::post('/recipes/{id}/archive', [RecipeController::class, 'archive']);
Route::post('/recipes/{id}/restore', [RecipeController::class, 'restore']);
Route::post('/recipes/{id}/activate', [RecipeController::class, 'activate']);
Route::post('/recipes/{id}/draft', [RecipeController::class, 'toDraft']);
Route::get('/recipes/{id}/valuation', [RecipeController::class, 'valuation']);
Route::get('/recipes/{id}/revisions', [RecipeController::class, 'revisions']);
Route::get('/recipes/{id}/revisions/{revisionId}', [RecipeController::class, 'revision']);
Route::post('/recipes/{id}/snapshots', [RecipeController::class, 'snapshot']);
Route::delete('/recipes/{id}', [RecipeController::class, 'destroy']);
Route::get('/snapshots/{id}', [RecipeController::class, 'showSnapshot']);

// Importazioni
// NUOVO — assistenza: richieste dei ristoratori e console del supporto
Route::get('/support/info', [SupportController::class, 'info']);
Route::get('/support/tickets', [SupportController::class, 'index']);
Route::post('/support/tickets', [SupportController::class, 'store']);
Route::get('/support/tickets/{id}', [SupportController::class, 'show']);
Route::post('/support/tickets/{id}/messages', [SupportController::class, 'reply']);
Route::post('/support/tickets/{id}/close', [SupportController::class, 'close']);
Route::get('/support/tickets/{id}/attachments/{messageId}', [SupportController::class, 'attachmentFile']);
Route::get('/platform/support', [SupportController::class, 'platformIndex']);
Route::get('/platform/support/{id}', [SupportController::class, 'show']);
Route::post('/platform/support/{id}/messages', [SupportController::class, 'platformReply']);
Route::post('/platform/support/{id}/status', [SupportController::class, 'platformStatus']);
// NUOVO — avvisi di variazione dei costi (ricette e prodotti non ancora rivisti dall'utente)
Route::get('/alerts', [AlertController::class, 'index']);
Route::post('/alerts/seen', [AlertController::class, 'seen']);
// NUOVO — fatture elettroniche dei fornitori (XML / P7M / ZIP) caricate dalla pagina Importazioni
Route::get('/supplier-invoices', [SupplierInvoiceController::class, 'index']);
Route::post('/supplier-invoices', [SupplierInvoiceController::class, 'upload']);
Route::post('/supplier-invoices/quick/plan', [SupplierInvoiceController::class, 'quickPlan']); // NUOVO (D46)
Route::post('/supplier-invoices/quick/apply', [SupplierInvoiceController::class, 'quickApply']);
// NUOVO (D57): ordini ai fornitori e anagrafica fornitori
Route::get('/purchase-orders/catalog', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'catalog']);
Route::post('/purchase-orders/send', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'send']);
Route::get('/purchase-orders', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'index']);
Route::get('/purchase-orders/{id}', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'show']);
Route::get('/purchase-orders/{id}/pdf', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'pdf']);
Route::get('/suppliers', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'suppliers']);
Route::put('/suppliers', [\App\Http\Controllers\Api\PurchaseOrderController::class, 'saveSupplier']);
// NUOVO (D49): magazzino
Route::get('/stock/summary', [\App\Http\Controllers\Api\StockController::class, 'summary']);
Route::put('/stock/min/{id}', [\App\Http\Controllers\Api\StockController::class, 'minStock']);
Route::get('/stock/movements', [\App\Http\Controllers\Api\StockController::class, 'movements']);
Route::post('/stock/movements', [\App\Http\Controllers\Api\StockController::class, 'addMovement']);
Route::delete('/stock/movements/{id}', [\App\Http\Controllers\Api\StockController::class, 'deleteMovement']);
Route::get('/stock/counts', [\App\Http\Controllers\Api\StockController::class, 'counts']);
Route::post('/stock/counts', [\App\Http\Controllers\Api\StockController::class, 'openCount']);
Route::get('/stock/counts/{id}', [\App\Http\Controllers\Api\StockController::class, 'showCount']);
Route::put('/stock/counts/{id}/lines', [\App\Http\Controllers\Api\StockController::class, 'setCountLine']);
Route::post('/stock/counts/{id}/close', [\App\Http\Controllers\Api\StockController::class, 'closeCount']);
Route::delete('/stock/counts/{id}', [\App\Http\Controllers\Api\StockController::class, 'deleteCount']);
Route::get('/stock/differences', [\App\Http\Controllers\Api\StockController::class, 'differences']);
Route::get('/stock/sellables', [\App\Http\Controllers\Api\StockController::class, 'sellables']);
Route::get('/stock/sales', [\App\Http\Controllers\Api\StockController::class, 'sales']);
Route::post('/stock/sales', [\App\Http\Controllers\Api\StockController::class, 'addSales']);
Route::delete('/stock/sales/{id}', [\App\Http\Controllers\Api\StockController::class, 'deleteSale']);
Route::get('/stock/sales/template', [\App\Http\Controllers\Api\StockController::class, 'salesTemplate']);
Route::post('/stock/sales/import', [\App\Http\Controllers\Api\StockController::class, 'importSales']);
// NUOVO (D47): ricezione automatica dai provider di fatturazione elettronica (prima di /{id})
Route::get('/supplier-invoices/connections', [\App\Http\Controllers\Api\EInvoiceController::class, 'index']);
Route::post('/supplier-invoices/connections/fic/authorize', [\App\Http\Controllers\Api\EInvoiceController::class, 'ficAuthorize']);
Route::put('/supplier-invoices/connections/fic/company', [\App\Http\Controllers\Api\EInvoiceController::class, 'ficCompany']);
Route::put('/supplier-invoices/connections/{provider}', [\App\Http\Controllers\Api\EInvoiceController::class, 'save']);
Route::post('/supplier-invoices/connections/{provider}/sync', [\App\Http\Controllers\Api\EInvoiceController::class, 'sync']);
Route::delete('/supplier-invoices/connections/{provider}', [\App\Http\Controllers\Api\EInvoiceController::class, 'destroy']);
Route::get('/public/einvoice/fic/callback', [\App\Http\Controllers\Api\EInvoiceController::class, 'ficCallback']);
Route::get('/supplier-invoices/{id}', [SupplierInvoiceController::class, 'show']);
Route::get('/supplier-invoices/{id}/file', [SupplierInvoiceController::class, 'file']);
Route::post('/supplier-invoices/{id}/confirm', [SupplierInvoiceController::class, 'confirm']);
Route::delete('/supplier-invoices/{id}', [SupplierInvoiceController::class, 'destroy']);
// NUOVO: listino dei fornitori (data, nome, prezzo, iva, U.M., sconti, fornitore)
Route::post('/imports/pricelist/preview', [\App\Http\Controllers\Api\PriceListController::class, 'preview']);
Route::post('/imports/pricelist/apply', [\App\Http\Controllers\Api\PriceListController::class, 'apply']);
Route::get('/imports/fields/{type}', [ImportController::class, 'fields']);
Route::get('/imports/templates/{file}', [ImportController::class, 'template']);
Route::get('/imports', [ImportController::class, 'index']);
Route::post('/imports', [ImportController::class, 'upload']);
Route::get('/imports/{id}', [ImportController::class, 'show']);
Route::post('/imports/{id}/preview', [ImportController::class, 'preview']);
Route::post('/imports/{id}/validate', [ImportController::class, 'validateImport']);
Route::get('/imports/{id}/rows', [ImportController::class, 'rows']);
Route::post('/imports/{id}/confirm', [ImportController::class, 'confirm']);
Route::post('/imports/{id}/cancel', [ImportController::class, 'cancel']);
Route::get('/imports/{id}/report.csv', [ImportController::class, 'report']);

// Cruscotto
Route::get('/dashboard', [DashboardController::class, 'show']);

// NUOVO: console del superadmin (piattaforma SaaS)
Route::prefix('platform')->group(function () {
    Route::get('/overview', [PlatformController::class, 'overview']);
    Route::get('/companies', [PlatformController::class, 'companies']);
    Route::post('/companies', [PlatformController::class, 'createCompany']);
    Route::get('/companies/{id}', [PlatformController::class, 'company']);
    Route::patch('/companies/{id}', [PlatformController::class, 'updateCompany']);
    Route::post('/companies/{id}/demo-data', [PlatformController::class, 'demoData']); // NUOVO (D42)
    Route::post('/companies/{id}/demo-menu-recipes', [PlatformController::class, 'demoMenuRecipes']); // NUOVO (D45)
    Route::delete('/companies/{id}/demo-menu-recipes', [PlatformController::class, 'removeDemoMenuRecipes']); // NUOVO (D55)
    Route::get('/mail-log', [PlatformController::class, 'mailLog']); // NUOVO (D44)
    Route::post('/invitations/{id}/send', [PlatformController::class, 'sendInvitation']);
    Route::post('/invitations/{id}/renew', [PlatformController::class, 'renewInvitation']);
    Route::get('/recipes', [PlatformController::class, 'recipes']);
    Route::get('/recipe-templates', [RecipeTemplateController::class, 'adminIndex']); // NUOVO (D50)
    Route::get('/recipe-templates/{id}', [RecipeTemplateController::class, 'adminShow']);
    Route::put('/recipe-templates/{id}', [RecipeTemplateController::class, 'adminUpdate']);
    Route::post('/recipe-templates/{id}/photo', [RecipeTemplateController::class, 'adminPhotoUpload']); // NUOVO (D51)
    Route::post('/recipe-templates/{id}/photo/generate', [RecipeTemplateController::class, 'adminPhotoGenerate']);
    Route::post('/recipe-templates/{id}/photo/accept', [RecipeTemplateController::class, 'adminPhotoAccept']);
    Route::delete('/recipe-templates/{id}/photo', [RecipeTemplateController::class, 'adminPhotoDelete']);
    Route::get('/ingredients', [PlatformController::class, 'ingredients']);
    Route::get('/product-groups', [PlatformController::class, 'productGroups']); // NUOVO (D58)
    Route::get('/suppliers', [PlatformController::class, 'suppliers']);
    Route::get('/price-stats', [PlatformController::class, 'priceStats']);
    Route::get('/comparison-groups', [PlatformController::class, 'groups']);
    Route::post('/comparison-groups', [PlatformController::class, 'createGroup']);
    Route::get('/comparison-groups/{id}', [PlatformController::class, 'showGroup']);
    Route::patch('/comparison-groups/{id}', [PlatformController::class, 'updateGroup']);
    Route::delete('/comparison-groups/{id}', [PlatformController::class, 'deleteGroup']);
    // NUOVO: promotori e codici promo (referral)
    Route::get('/promoters', [PromoterController::class, 'index']);
    Route::post('/promoters', [PromoterController::class, 'store']);
    Route::get('/promoters/{id}', [PromoterController::class, 'show']);
    Route::patch('/promoters/{id}', [PromoterController::class, 'update']);
    Route::get('/users', [PromoterController::class, 'users']);
    Route::get('/signup-requests', [\App\Http\Controllers\Api\SignupRequestController::class, 'index']);
    Route::post('/signup-requests/{id}/approve', [\App\Http\Controllers\Api\SignupRequestController::class, 'approve']);
    Route::post('/signup-requests/{id}/reject', [\App\Http\Controllers\Api\SignupRequestController::class, 'reject']);
});

// NUOVO — licenze: modelli, licenze delle aziende, incassi (superadmin) e licenza dell'azienda (titolare)
Route::get('/license', [\App\Http\Controllers\Api\LicenseController::class, 'mine']);
Route::get('/platform/licenses/plans', [\App\Http\Controllers\Api\LicenseController::class, 'plans']);
Route::post('/platform/licenses/plans', [\App\Http\Controllers\Api\LicenseController::class, 'storePlan']);
Route::put('/platform/licenses/plans/{id}', [\App\Http\Controllers\Api\LicenseController::class, 'updatePlan']);
Route::put('/platform/licenses/settings', [\App\Http\Controllers\Api\LicenseController::class, 'settings']);
Route::get('/platform/licenses/payments', [\App\Http\Controllers\Api\LicenseController::class, 'payments']);
Route::put('/platform/licenses/{id}', [\App\Http\Controllers\Api\LicenseController::class, 'update']);
Route::post('/platform/licenses/{id}/renew', [\App\Http\Controllers\Api\LicenseController::class, 'renew']);
Route::post('/platform/licenses/{id}/cancel', [\App\Http\Controllers\Api\LicenseController::class, 'cancel']);
Route::get('/platform/companies/{id}/licenses', [\App\Http\Controllers\Api\LicenseController::class, 'company']);
Route::post('/platform/companies/{id}/licenses', [\App\Http\Controllers\Api\LicenseController::class, 'assign']);
Route::put('/platform/companies/{id}/license-grace', [\App\Http\Controllers\Api\LicenseController::class, 'companyGrace']);

// NUOVO — sito pubblico (landing, testi legali, registrazione alla prova) e sue impostazioni
Route::get('/public/site', [\App\Http\Controllers\Api\PublicSiteController::class, 'site']);
Route::get('/public/legal/{page}', [\App\Http\Controllers\Api\PublicSiteController::class, 'legal']);
Route::post('/public/signup', [\App\Http\Controllers\Api\PublicSiteController::class, 'signup']);
Route::post('/public/signup/confirm', [\App\Http\Controllers\Api\PublicSiteController::class, 'confirm']);
Route::get('/platform/site-settings', [\App\Http\Controllers\Api\PublicSiteController::class, 'settings']);
Route::put('/platform/site-settings', [\App\Http\Controllers\Api\PublicSiteController::class, 'saveSettings']);

// NUOVO (D41): consenso dell'Assistente AI e app collegate
Route::get('/oauth/requests/{id}', [\App\Http\Controllers\Api\OAuthConsentController::class, 'show']);
Route::post('/oauth/requests/{id}/approve', [\App\Http\Controllers\Api\OAuthConsentController::class, 'approve']);
Route::post('/oauth/requests/{id}/deny', [\App\Http\Controllers\Api\OAuthConsentController::class, 'deny']);
Route::get('/oauth/connections', [\App\Http\Controllers\Api\OAuthConsentController::class, 'connections']);
Route::delete('/oauth/connections/{grantId}', [\App\Http\Controllers\Api\OAuthConsentController::class, 'disconnect']);

// NUOVO (D43): Agenda (prenotazioni e clienti)
Route::prefix('/agenda')->controller(\App\Http\Controllers\Api\AgendaController::class)->group(function () {
    Route::get('/day', 'day');
    Route::get('/range', 'range');
    Route::get('/settings', 'settings');
    Route::put('/settings', 'saveSettings');
    Route::post('/reservations', 'store');
    Route::patch('/reservations/{id}', 'update');
    Route::post('/reservations/{id}/email', 'resend');
    Route::get('/reservations/{id}/menu.pdf', 'menuPdf');
});
Route::prefix('/customers')->controller(\App\Http\Controllers\Api\AgendaController::class)->group(function () {
    Route::get('/', 'customers');
    Route::post('/', 'storeCustomer');
    Route::get('/{id}', 'customer');
    Route::patch('/{id}', 'updateCustomer');
    Route::delete('/{id}', 'destroyCustomer');
});
// NUOVO (D45): Menu degustazione (servizio «menus»)
Route::prefix('/menus')->controller(\App\Http\Controllers\Api\MenuController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('/options', 'options');
    Route::post('/preview', 'preview');
    Route::get('/branding', 'branding');
    Route::put('/branding', 'saveBranding');
    Route::post('/', 'store');
    Route::get('/{id}', 'show');
    Route::put('/{id}', 'update');
    Route::get('/{id}/pdf', 'pdf');
    Route::post('/{id}/duplicate', 'duplicate');
    Route::post('/{id}/archive', 'archive');
    Route::post('/{id}/restore', 'restore');
    Route::delete('/{id}', 'destroy');
});
Route::get('/public/customer-data/{token}', [\App\Http\Controllers\Api\PublicCustomerDataController::class, 'show']);
Route::post('/public/customer-data/{token}/erase', [\App\Http\Controllers\Api\PublicCustomerDataController::class, 'erase']);
