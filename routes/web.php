<?php

declare(strict_types=1);

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\CashController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EstablishmentController;
use App\Http\Controllers\EstablishmentSwitchController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\MfaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfflineController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderRequestController;
use App\Http\Controllers\PreparationController;
use App\Http\Controllers\PublicOrderController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockReceiptController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\TableController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TenantSwitchController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\TreasuryController;
use App\Http\Controllers\TrialController;
use App\Http\Controllers\WelcomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', [WelcomeController::class, 'index'])->name('home');
Route::get('/essai', [TrialController::class, 'index'])->name('trial.index');

Route::get('/commander/{establishment}', [PublicOrderController::class, 'show'])
    ->name('public.order.show');
Route::get('/borne/{establishment}', [PublicOrderController::class, 'kiosk'])
    ->name('public.order.kiosk');
Route::post('/commander/{establishment}', [PublicOrderController::class, 'store'])
    ->middleware('throttle:public-ordering')
    ->name('public.order.store');
Route::get('/commander/{establishment}/demande/{token}', [PublicOrderController::class, 'confirmation'])
    ->name('public.order.confirmation');

Route::middleware('guest')->group(function (): void {
    Route::post('/essai/prepare', [TrialController::class, 'prepare'])->name('trial.prepare');
    Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->name('google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])
        ->middleware('throttle:registration')
        ->name('google.callback');
    Route::get('/auth/google/complete', [GoogleAuthController::class, 'completionForm'])->name('google.complete');
    Route::post('/auth/google/complete', [GoogleAuthController::class, 'complete'])
        ->middleware('throttle:registration')
        ->name('google.complete.store');
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])
        ->middleware('throttle:registration')
        ->name('register.store');
});

Route::post('/logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::middleware(['auth', 'active', 'tenant'])->group(function (): void {
    Route::get('/mfa/setup', [MfaController::class, 'setup'])->name('mfa.setup');
    Route::post('/mfa/enable', [MfaController::class, 'enable'])
        ->middleware('throttle:mfa')
        ->name('mfa.enable');
    Route::get('/mfa/challenge', [MfaController::class, 'challenge'])->name('mfa.challenge');
    Route::post('/mfa/verify', [MfaController::class, 'verify'])
        ->middleware('throttle:mfa')
        ->name('mfa.verify');
    Route::post('/mfa/disable', [MfaController::class, 'disable'])
        ->middleware('throttle:mfa')
        ->name('mfa.disable');
    Route::post('/mfa/recovery/regenerate', [MfaController::class, 'regenerate'])
        ->middleware('throttle:mfa')
        ->name('mfa.recovery.regenerate');

    Route::middleware('mfa')->group(function (): void {
        Route::get('/dashboard', DashboardController::class)
            ->middleware('permission:dashboard.view')
            ->name('dashboard');
        Route::get('/establishments', [EstablishmentController::class, 'index'])
            ->middleware('permission:establishments.view')
            ->name('establishments.index');
        Route::get('/team', [TeamController::class, 'index'])
            ->middleware('permission:users.view')
            ->name('team.index');
        Route::get('/system', [SystemController::class, 'index'])
            ->middleware('permission:audit.view')
            ->name('system.index');
        Route::get('/employees', [EmployeeController::class, 'index'])
            ->middleware('permission:employees.view')
            ->name('employees.index');
        Route::post('/employees', [EmployeeController::class, 'store'])
            ->middleware('permission:employees.manage')
            ->name('employees.store');
        Route::put('/employees/{employee}', [EmployeeController::class, 'update'])
            ->middleware('permission:employees.manage')
            ->name('employees.update');
        Route::get('/attendance', [AttendanceController::class, 'index'])
            ->middleware('permission:attendance.manage')
            ->name('attendance.index');
        Route::post('/attendance/check-in', [AttendanceController::class, 'checkIn'])
            ->middleware('permission:attendance.manage')
            ->name('attendance.check_in');
        Route::post('/attendance/{attendance}/check-out', [AttendanceController::class, 'checkOut'])
            ->middleware('permission:attendance.manage')
            ->name('attendance.check_out');
        Route::post('/attendance/absent', [AttendanceController::class, 'markAbsent'])
            ->middleware('permission:attendance.manage')
            ->name('attendance.absent');
        Route::post('/attendance/{attendance}/correct', [AttendanceController::class, 'correct'])
            ->middleware('permission:attendance.manage')
            ->name('attendance.correct');
        Route::get('/reports', [ReportController::class, 'index'])
            ->middleware('permission:reports.view')
            ->name('reports.index');
        Route::post('/reports/generate', [ReportController::class, 'generate'])
            ->middleware('permission:reports.view')
            ->name('reports.generate');
        Route::get('/catalog', [CatalogController::class, 'index'])
            ->middleware('permission:catalog.view')
            ->name('catalog.index');
        Route::post('/catalog/categories', [CatalogController::class, 'storeCategory'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.categories.store');
        Route::put('/catalog/categories/{category}', [CatalogController::class, 'updateCategory'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.categories.update');
        Route::delete('/catalog/categories/{category}', [CatalogController::class, 'destroyCategory'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.categories.destroy');
        Route::post('/catalog/products', [CatalogController::class, 'storeProduct'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.products.store');
        Route::put('/catalog/products/{product}', [CatalogController::class, 'updateProduct'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.products.update');
        Route::delete('/catalog/products/{product}', [CatalogController::class, 'destroyProduct'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.products.destroy');
        Route::post('/catalog/products/{product}/stations', [CatalogController::class, 'attachStation'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.products.stations.attach');
        Route::post('/catalog/variants', [CatalogController::class, 'storeVariant'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.variants.store');
        Route::put('/catalog/variants/{variant}', [CatalogController::class, 'updateVariant'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.variants.update');
        Route::post('/catalog/prices', [CatalogController::class, 'storePrice'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.prices.store');
        Route::put('/catalog/prices/{price}', [CatalogController::class, 'updatePrice'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.prices.update');
        Route::post('/catalog/overrides', [CatalogController::class, 'storeOverride'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.overrides.store');
        Route::delete('/catalog/overrides/{override}', [CatalogController::class, 'destroyOverride'])
            ->middleware('permission:catalog.manage')
            ->name('catalog.overrides.destroy');
        Route::get('/recipes', [RecipeController::class, 'index'])
            ->middleware('permission:recipes.view')
            ->name('recipes.index');
        Route::post('/recipes', [RecipeController::class, 'storeRecipe'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.store');
        Route::put('/recipes/{recipe}', [RecipeController::class, 'updateRecipe'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.update');
        Route::delete('/recipes/{recipe}', [RecipeController::class, 'destroyRecipe'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.destroy');
        Route::post('/recipes/versions', [RecipeController::class, 'storeVersion'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.versions.store');
        Route::post('/recipes/versions/{version}/publish', [RecipeController::class, 'publishVersion'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.versions.publish');
        Route::post('/recipes/ingredients', [RecipeController::class, 'storeIngredient'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.ingredients.store');
        Route::delete('/recipes/ingredients/{ingredient}', [RecipeController::class, 'destroyIngredient'])
            ->middleware('permission:recipes.manage')
            ->name('recipes.ingredients.destroy');
        Route::get('/stocks', [StockController::class, 'index'])
            ->middleware('permission:stocks.view')
            ->name('stocks.index');
        Route::post('/stocks/adjust', [StockController::class, 'adjust'])
            ->middleware('permission:stocks.adjust')
            ->name('stocks.adjust');
        Route::get('/stocks/receipts', [StockReceiptController::class, 'index'])
            ->middleware('permission:stocks.view')
            ->name('stocks.receipts.index');
        Route::post('/stocks/receipts', [StockReceiptController::class, 'store'])
            ->middleware('permission:stocks.adjust')
            ->name('stocks.receipts.store');
        Route::get('/inventories', [InventoryController::class, 'index'])
            ->middleware('permission:stocks.view')
            ->name('inventories.index');
        Route::post('/inventories', [InventoryController::class, 'store'])
            ->middleware('permission:inventories.manage')
            ->name('inventories.store');
        Route::post('/inventories/{session}/count', [InventoryController::class, 'count'])
            ->middleware('permission:inventories.manage')
            ->name('inventories.count');
        Route::post('/inventories/{session}/mark-counted', [InventoryController::class, 'markCounted'])
            ->middleware('permission:inventories.manage')
            ->name('inventories.mark_counted');
        Route::post('/inventories/{session}/close', [InventoryController::class, 'close'])
            ->middleware('permission:inventories.manage')
            ->name('inventories.close');
        Route::get('/transfers', [TransferController::class, 'index'])
            ->middleware('permission:stocks.view')
            ->name('transfers.index');
        Route::post('/transfers', [TransferController::class, 'store'])
            ->middleware('permission:transfers.manage')
            ->name('transfers.store');
        Route::post('/transfers/{transfer}/ship', [TransferController::class, 'ship'])
            ->middleware('permission:transfers.manage')
            ->name('transfers.ship');
        Route::post('/transfers/{transfer}/receive', [TransferController::class, 'receive'])
            ->middleware('permission:transfers.manage')
            ->name('transfers.receive');
        Route::get('/suppliers', [SupplierController::class, 'index'])
            ->middleware('permission:suppliers.view')
            ->name('suppliers.index');
        Route::post('/suppliers', [SupplierController::class, 'store'])
            ->middleware('permission:suppliers.manage')
            ->name('suppliers.store');
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])
            ->middleware('permission:suppliers.manage')
            ->name('suppliers.update');
        Route::get('/purchases', [PurchaseController::class, 'index'])
            ->middleware('permission:purchases.view')
            ->name('purchases.index');
        Route::post('/purchases/orders', [PurchaseController::class, 'storeOrder'])
            ->middleware('permission:purchases.manage')
            ->name('purchases.orders.store');
        Route::post('/purchases/orders/{order}/place', [PurchaseController::class, 'placeOrder'])
            ->middleware('permission:purchases.manage')
            ->name('purchases.orders.place');
        Route::post('/purchases/orders/{order}/receive', [PurchaseController::class, 'receiveOrder'])
            ->middleware('permission:purchases.manage')
            ->name('purchases.orders.receive');
        Route::get('/tables', [TableController::class, 'index'])
            ->middleware('permission:tables.view')
            ->name('tables.index');
        Route::post('/tables/zones', [TableController::class, 'storeZone'])
            ->middleware('permission:tables.manage')
            ->name('tables.zones.store');
        Route::post('/tables', [TableController::class, 'storeTable'])
            ->middleware('permission:tables.manage')
            ->name('tables.store');
        Route::post('/tables/move', [TableController::class, 'moveOrder'])
            ->middleware('permission:tables.manage')
            ->name('tables.move');
        Route::post('/tables/groups', [TableController::class, 'groupTables'])
            ->middleware('permission:tables.manage')
            ->name('tables.groups.store');
        Route::post('/tables/{table}/start-cleaning', [TableController::class, 'startCleaning'])
            ->middleware('permission:tables.manage')
            ->name('tables.cleaning.start');
        Route::post('/tables/{table}/finish-cleaning', [TableController::class, 'finishCleaning'])
            ->middleware('permission:tables.manage')
            ->name('tables.cleaning.finish');

        Route::get('/orders', [OrderController::class, 'index'])
            ->middleware('permission:orders.view')
            ->name('orders.index');
        Route::post('/orders', [OrderController::class, 'store'])
            ->middleware('permission:orders.manage')
            ->name('orders.store');
        Route::post('/orders/{order}/send', [OrderController::class, 'send'])
            ->middleware('permission:orders.manage')
            ->name('orders.send');
        Route::post('/orders/{order}/status', [OrderController::class, 'updateStatus'])
            ->middleware('permission:orders.manage')
            ->name('orders.status');
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])
            ->middleware('permission:orders.manage')
            ->name('orders.cancel');
        Route::post('/orders/{order}/server', [OrderController::class, 'changeServer'])
            ->middleware('permission:orders.manage')
            ->name('orders.server');
        Route::post('/orders/{order}/items/{item}/notes', [OrderController::class, 'updateNotes'])
            ->middleware('permission:orders.manage')
            ->name('orders.items.notes');
        Route::post('/orders/{order}/split', [OrderController::class, 'split'])
            ->middleware('permission:sales.create')
            ->name('orders.split');

        Route::post('/order-requests/{orderRequest}/accept', [OrderRequestController::class, 'accept'])
            ->middleware('permission:orders.manage')
            ->name('order-requests.accept');
        Route::post('/order-requests/{orderRequest}/reject', [OrderRequestController::class, 'reject'])
            ->middleware('permission:orders.manage')
            ->name('order-requests.reject');

        Route::get('/deliveries', [DeliveryController::class, 'index'])
            ->middleware('permission:orders.view')
            ->name('deliveries.index');
        Route::post('/deliveries', [DeliveryController::class, 'store'])
            ->middleware('permission:orders.manage')
            ->name('deliveries.store');
        Route::post('/deliveries/{delivery}/assign', [DeliveryController::class, 'assign'])
            ->middleware('permission:orders.manage')
            ->name('deliveries.assign');
        Route::post('/deliveries/{delivery}/status', [DeliveryController::class, 'updateStatus'])
            ->middleware('permission:orders.manage')
            ->name('deliveries.status');
        Route::post('/deliveries/{delivery}/cancel', [DeliveryController::class, 'cancel'])
            ->middleware('permission:orders.manage')
            ->name('deliveries.cancel');

        Route::get('/kitchen', [PreparationController::class, 'kitchen'])
            ->middleware('permission:kitchen.manage')
            ->name('kitchen.index');
        Route::post('/kitchen/tickets/{ticket}/status', [PreparationController::class, 'updateKitchen'])
            ->middleware('permission:kitchen.manage')
            ->name('kitchen.tickets.status');
        Route::get('/bar', [PreparationController::class, 'bar'])
            ->middleware('permission:bar.manage')
            ->name('bar.index');
        Route::post('/bar/tickets/{ticket}/status', [PreparationController::class, 'updateBar'])
            ->middleware('permission:bar.manage')
            ->name('bar.tickets.status');

        Route::get('/cash', [CashController::class, 'index'])
            ->middleware('permission:cash.view')
            ->name('cash.index');
        Route::post('/cash/open', [CashController::class, 'open'])
            ->middleware('permission:cash.open')
            ->name('cash.open');
        Route::post('/cash/{session}/close', [CashController::class, 'close'])
            ->middleware('permission:cash.close')
            ->name('cash.close');

        Route::get('/sales', [SaleController::class, 'index'])
            ->middleware('permission:sales.view')
            ->name('sales.index');
        Route::post('/sales/{sale}/validate', [SaleController::class, 'validate'])
            ->middleware('permission:sales.create')
            ->name('sales.validate');
        Route::post('/sales/{sale}/refund', [SaleController::class, 'refund'])
            ->middleware('permission:sales.refund')
            ->name('sales.refund');

        Route::get('/expenses', [ExpenseController::class, 'index'])
            ->middleware('permission:expenses.manage')
            ->name('expenses.index');
        Route::post('/expenses/categories', [ExpenseController::class, 'storeCategory'])
            ->middleware('permission:expenses.manage')
            ->name('expenses.categories.store');
        Route::post('/expenses', [ExpenseController::class, 'store'])
            ->middleware('permission:expenses.manage')
            ->name('expenses.store');
        Route::post('/expenses/{expense}/pay', [ExpenseController::class, 'pay'])
            ->middleware('permission:expenses.manage')
            ->name('expenses.pay');
        Route::post('/expenses/{expense}/cancel', [ExpenseController::class, 'cancel'])
            ->middleware('permission:expenses.manage')
            ->name('expenses.cancel');

        Route::get('/treasury', [TreasuryController::class, 'index'])
            ->middleware('permission:treasury.view')
            ->name('treasury.index');
        Route::post('/treasury/accounts', [TreasuryController::class, 'storeAccount'])
            ->middleware('permission:expenses.manage')
            ->name('treasury.accounts.store');
        Route::post('/treasury/transactions', [TreasuryController::class, 'storeTransaction'])
            ->middleware('permission:expenses.manage')
            ->name('treasury.transactions.store');

        Route::get('/documents', [DocumentController::class, 'index'])
            ->middleware('permission:documents.view')
            ->name('documents.index');
        Route::get('/documents/{document}/pdf', [DocumentController::class, 'pdf'])
            ->middleware('permission:documents.view')
            ->name('documents.pdf');
        Route::post('/documents/{document}/print', [DocumentController::class, 'print'])
            ->middleware('permission:documents.print')
            ->name('documents.print');

        Route::get('/settings', [SettingsController::class, 'index'])
            ->middleware('permission:settings.manage')
            ->name('settings.index');
        Route::put('/settings', [SettingsController::class, 'update'])
            ->middleware('permission:settings.manage')
            ->name('settings.update');
        Route::put('/settings/ordering', [SettingsController::class, 'updateOrdering'])
            ->middleware('permission:settings.manage')
            ->name('settings.ordering.update');
        Route::get('/settings/ordering/qr-sheet', [SettingsController::class, 'qrSheet'])
            ->middleware('permission:settings.manage')
            ->name('settings.ordering.qr-sheet');
        Route::post('/settings/stations', [SettingsController::class, 'storeStation'])
            ->middleware('permission:settings.manage')
            ->name('settings.stations.store');
        Route::put('/settings/stations/{station}', [SettingsController::class, 'updateStation'])
            ->middleware('permission:settings.manage')
            ->name('settings.stations.update');
        Route::post('/settings/printers', [SettingsController::class, 'storePrinter'])
            ->middleware('permission:printers.manage')
            ->name('settings.printers.store');
        Route::put('/settings/printers/{printer}', [SettingsController::class, 'updatePrinter'])
            ->middleware('permission:printers.manage')
            ->name('settings.printers.update');
        Route::get('/notifications', [NotificationController::class, 'index'])
            ->middleware('permission:notifications.view')
            ->name('notifications.index');
        Route::post('/notifications/preferences', [NotificationController::class, 'updatePreferences'])
            ->middleware('permission:notifications.view')
            ->name('notifications.preferences');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])
            ->middleware('permission:notifications.view')
            ->name('notifications.read');
        Route::get('/offline', [OfflineController::class, 'index'])
            ->middleware('permission:sales.create')
            ->name('offline.index');

        Route::post('/switch/tenant', TenantSwitchController::class)->name('switch.tenant');
        Route::post('/switch/establishment', EstablishmentSwitchController::class)->name('switch.establishment');
    });
});
