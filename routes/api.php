<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\CylinderSizeController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\CylinderPurchaseController;
use App\Http\Controllers\Api\CashEntryController;
use App\Http\Controllers\Api\CommitteeController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\SupplierPaymentController;
use App\Http\Controllers\Api\SupplierLedgerController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockTransferController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SalePriceController;
use App\Http\Controllers\Api\GasSaleController;
use App\Http\Controllers\Api\CustomerPaymentController;
use App\Http\Controllers\Api\CylinderReturnController;
use App\Http\Controllers\Api\CustomerLedgerController;
use App\Http\Controllers\Api\CylinderUsageController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\OpenCylinderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductStockController;
use App\Http\Controllers\Api\ProductSaleController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\DayBookController;
use App\Http\Controllers\Api\MilkEntryController;
use App\Http\Controllers\Api\MilkPartyController;
use App\Http\Controllers\Api\MilkReportController;

/*
| Permissions: ->middleware('permission:page.action'). Pages and actions are listed in config/rbac.php.
| "a|b" means either permission is enough (e.g. a salesman needs the customer list inside the sale form).
| The Owner (super admin) passes every check.
*/

// ---------- Public: login (max 5 tries per minute, to stop password guessing) ----------
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

// ---------- Everything below needs a valid login token ----------
// user.branch: a user tied to a branch only works in that branch (branch_id is forced to theirs)
Route::middleware(['auth:sanctum', 'user.branch', 'once'])->group(function () {

Route::get('/me', [AuthController::class, 'me']);
Route::post('/logout', [AuthController::class, 'logout']);

// Lists used as dropdowns in many forms: every logged-in user can read them
Route::get('/cylinder-sizes', [CylinderSizeController::class, 'index']);
Route::get('/branches', [BranchController::class, 'index']);

Route::prefix('cylinder-sizes')->controller(CylinderSizeController::class)->group(function () {
    Route::get('/show/{id}', 'show')->middleware('permission:stock.view');
    Route::post('/store', 'store')->middleware('permission:stock.create');
    Route::put('/update/{id}', 'update')->middleware('permission:stock.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:stock.delete');
});

Route::prefix('suppliers')->controller(SupplierController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:suppliers.view|gas-purchases.create|cylinder-purchases.create');
    Route::post('/store', 'store')->middleware('permission:suppliers.create');
    Route::get('/show/{id}', 'show')->middleware('permission:suppliers.view');
    Route::put('/update/{id}', 'update')->middleware('permission:suppliers.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:suppliers.delete');
});

Route::prefix('customers')->controller(CustomerController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:customers.view|cylinder-sales.create|gas-sales.create|products.sell');
    Route::post('/store', 'store')->middleware('permission:customers.create');
    Route::get('/show/{id}', 'show')->middleware('permission:customers.view');
    Route::put('/update/{id}', 'update')->middleware('permission:customers.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:customers.delete');
});

Route::prefix('expenses')->controller(ExpenseController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:expenses.view');
    Route::post('/store', 'store')->middleware('permission:expenses.create');
    Route::get('/show/{id}', 'show')->middleware('permission:expenses.view');
    Route::put('/update/{id}', 'update')->middleware('permission:expenses.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:expenses.delete');
});

// Cash In / Out: people, home, bank and branch to branch (only counted in the Day Book)
Route::prefix('cash-entries')->controller(CashEntryController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:cash-entries.view');
    Route::post('/store', 'store')->middleware('permission:cash-entries.create');
    Route::put('/update/{id}', 'update')->middleware('permission:cash-entries.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:cash-entries.delete');
});

// Gas (refill) purchase
Route::prefix('purchases')->controller(PurchaseController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:gas-purchases.view');
    Route::post('/store', 'store')->middleware('permission:gas-purchases.create');
    Route::get('/show/{id}', 'show')->middleware('permission:gas-purchases.view');
    Route::get('/next-number', 'nextNumber')->middleware('permission:gas-purchases.create|cylinder-purchases.create');
    Route::put('/update/{id}', 'update')->middleware('permission:gas-purchases.update');
    // Admin sets the price of stock a branch user saved without price
    Route::post('/set-price/{id}', 'setPrice')->middleware('permission:gas-purchases.price');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:gas-purchases.delete');
});

// New cylinders bought (filled or empty) from the plant or any vendor
Route::prefix('cylinder-purchases')->controller(CylinderPurchaseController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:cylinder-purchases.view');
    Route::post('/store', 'store')->middleware('permission:cylinder-purchases.create');
    Route::get('/show/{id}', 'show')->middleware('permission:cylinder-purchases.view');
    Route::put('/update/{id}', 'update')->middleware('permission:cylinder-purchases.update');
    Route::post('/set-price/{id}', 'setPrice')->middleware('permission:cylinder-purchases.price');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:cylinder-purchases.delete');
});

Route::prefix('supplier-payments')->controller(SupplierPaymentController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:supplier-payments.view');
    Route::post('/store', 'store')->middleware('permission:supplier-payments.create');
    Route::get('/show/{id}', 'show')->middleware('permission:supplier-payments.view');
    Route::put('/update/{id}', 'update')->middleware('permission:supplier-payments.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:supplier-payments.delete');
});

Route::prefix('supplier-ledger')->controller(SupplierLedgerController::class)->group(function () {
    Route::get('/show/{id}', 'show')->middleware('permission:suppliers.view');
});

// Cylinder transfer between branches: one sends, the other receives or rejects
Route::prefix('stock-transfers')->controller(StockTransferController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:stock.view|stock.transfer');
    Route::post('/store', 'store')->middleware('permission:stock.transfer');
    Route::post('/receive/{id}', 'close')->defaults('status', 'received')->middleware('permission:stock.transfer');
    Route::post('/reject/{id}', 'close')->defaults('status', 'rejected')->middleware('permission:stock.transfer');
    Route::post('/cancel/{id}', 'close')->defaults('status', 'cancelled')->middleware('permission:stock.transfer');
});

Route::prefix('stocks')->controller(StockController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:stock.view|cylinder-sales.create|gas-sales.create');
    Route::post('/opening', 'opening')->middleware('permission:stock.create');
    Route::put('/update/{id}', 'update')->middleware('permission:stock.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:stock.delete');
});

Route::prefix('branches')->controller(BranchController::class)->group(function () {
    Route::post('/store', 'store')->middleware('permission:branches.create');
    Route::get('/show/{id}', 'show')->middleware('permission:branches.view');
    Route::put('/update/{id}', 'update')->middleware('permission:branches.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:branches.delete');
});

// Cylinder sale
// One sale price for every branch: gas per kg and each cylinder
Route::prefix('sale-prices')->controller(SalePriceController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:sale-prices.view');
    Route::get('/current', 'current'); // every user: the sale forms fill these prices in
    Route::post('/store', 'store')->middleware('permission:sale-prices.update');
});

Route::prefix('sales')->controller(SaleController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:cylinder-sales.view');
    Route::post('/store', 'store')->middleware('permission:cylinder-sales.create');
    Route::get('/show/{id}', 'show')->middleware('permission:cylinder-sales.view');
    Route::put('/update/{id}', 'update')->middleware('permission:cylinder-sales.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:cylinder-sales.delete');
});

Route::prefix('gas-sales')->controller(GasSaleController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:gas-sales.view');
    Route::post('/store', 'store')->middleware('permission:gas-sales.create');
    Route::get('/show/{id}', 'show')->middleware('permission:gas-sales.view');
    Route::put('/update/{id}', 'update')->middleware('permission:gas-sales.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:gas-sales.delete');
});

Route::prefix('customer-payments')->controller(CustomerPaymentController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:customer-payments.view');
    Route::post('/store', 'store')->middleware('permission:customer-payments.create');
    Route::get('/show/{id}', 'show')->middleware('permission:customer-payments.view');
    Route::put('/update/{id}', 'update')->middleware('permission:customer-payments.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:customer-payments.delete');
});

// Empty cylinders returned by a customer (from the customer ledger)
Route::prefix('cylinder-returns')->controller(CylinderReturnController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:customer-payments.view');
    Route::post('/store', 'store')->middleware('permission:customer-payments.create');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:customer-payments.delete');
});

Route::prefix('customer-ledger')->controller(CustomerLedgerController::class)->group(function () {
    Route::get('/show/{id}', 'show')->middleware('permission:customers.view');
});

Route::prefix('cylinder-usages')->controller(CylinderUsageController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:stock.view');
    Route::post('/store', 'store')->middleware('permission:stock.create');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:stock.delete');
});

// Shop cylinders opened to sell loose gas (panel on the Gas Sale page)
Route::prefix('open-cylinders')->controller(OpenCylinderController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:stock.view|gas-sales.create');
    Route::post('/store', 'store')->middleware('permission:stock.create|gas-sales.create');
    Route::post('/empty/{id}', 'markEmpty')->middleware('permission:stock.update|gas-sales.create');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:stock.delete');
});

// Product categories (part of the Products page)
Route::prefix('categories')->controller(CategoryController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:products.view');
    Route::post('/store', 'store')->middleware('permission:products.create');
    Route::put('/update/{id}', 'update')->middleware('permission:products.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:products.delete');
});

Route::prefix('products')->controller(ProductController::class)->group(function () {
    // Sale forms need the product list (with stock) to add products to a bill
    Route::get('/', 'index')->middleware('permission:products.view|products.sell|cylinder-sales.create|gas-sales.create|cylinder-sales.update|gas-sales.update');
    Route::post('/store', 'store')->middleware('permission:products.create');
    Route::get('/show/{id}', 'show')->middleware('permission:products.view');
    Route::put('/update/{id}', 'update')->middleware('permission:products.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:products.delete');
});

// Branch-wise product stock: stock in / stock out and history
Route::prefix('products')->controller(ProductStockController::class)->group(function () {
    Route::post('/stock/{id}', 'store')->middleware('permission:products.update');
    Route::get('/stock-history/{id}', 'history')->middleware('permission:products.view');
});

// Product sale: only products sold (spare parts), started from the Products page
Route::prefix('product-sales')->controller(ProductSaleController::class)->group(function () {
    Route::post('/store', 'store')->middleware('permission:products.sell');
    Route::get('/show/{id}', 'show')->middleware('permission:products.sell|products.view');
});

// Staff logins
Route::prefix('users')->controller(UserController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:users.view');
    Route::post('/store', 'store')->middleware('permission:users.create');
    Route::get('/show/{id}', 'show')->middleware('permission:users.view');
    Route::put('/update/{id}', 'update')->middleware('permission:users.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:users.delete');
});

// Roles and their permissions
Route::prefix('roles')->controller(RoleController::class)->group(function () {
    // Users page needs the role list for its dropdown
    Route::get('/', 'index')->middleware('permission:roles.view|users.create|users.update');
    Route::get('/permissions', 'permissions')->middleware('permission:roles.view');
    Route::post('/store', 'store')->middleware('permission:roles.create');
    Route::get('/show/{id}', 'show')->middleware('permission:roles.view');
    Route::put('/update/{id}', 'update')->middleware('permission:roles.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:roles.delete');
});

// Day Book: the branch closes the day and sends it, the manager approves or sends it back (shown on the dashboard)
Route::prefix('day-book')->controller(DayBookController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:day-book.view|day-book.approve');
    Route::post('/send', 'send')->middleware('permission:day-book.close');
    Route::get('/list', 'list')->middleware('permission:day-book.view|day-book.approve');
    Route::get('/show/{id}', 'show')->middleware('permission:day-book.view|day-book.approve');
    Route::post('/approve/{id}', 'approve')->middleware('permission:day-book.approve');
    Route::post('/review/{id}', 'review')->middleware('permission:day-book.approve');
    // Main branch only: open a closed day again
    Route::post('/reopen/{id}', 'reopen')->middleware('permission:day-book.approve');
    Route::get('/notifications', 'notifications')->middleware('permission:day-book.view|day-book.close|day-book.approve');
});

// ---------- Milk (separate business, same cash drawer) ----------
// Purchase, sale and waste share one controller; customers and suppliers share another
Route::prefix('milk')->group(function () {
    foreach (['sales' => ['sale', 'milk-sales'], 'purchases' => ['purchase', 'milk-purchases'], 'wastes' => ['waste', 'milk-sales']] as $path => [$kind, $page]) {
        Route::prefix($path)->controller(MilkEntryController::class)->group(function () use ($kind, $page) {
            Route::get('/', 'index')->defaults('kind', $kind)->middleware("permission:$page.view");
            Route::post('/store', 'store')->defaults('kind', $kind)->middleware("permission:$page.create");
            Route::put('/update/{id}', 'update')->defaults('kind', $kind)->middleware("permission:$page.update");
            Route::delete('/delete/{id}', 'destroy')->defaults('kind', $kind)->middleware("permission:$page.delete");
        });
    }

    foreach (['customers' => ['customer', 'milk-sales'], 'suppliers' => ['supplier', 'milk-purchases']] as $path => [$type, $page]) {
        Route::prefix($path)->controller(MilkPartyController::class)->group(function () use ($type, $page) {
            Route::get('/', 'index')->defaults('type', $type)->middleware("permission:$page.view");
            Route::post('/store', 'store')->defaults('type', $type)->middleware("permission:$page.create");
            Route::put('/update/{id}', 'update')->defaults('type', $type)->middleware("permission:$page.update");
            Route::delete('/delete/{id}', 'destroy')->defaults('type', $type)->middleware("permission:$page.delete");
            Route::get('/ledger/{id}', 'ledger')->defaults('type', $type)->middleware("permission:$page.view");
            Route::post('/payment/{id}', 'pay')->defaults('type', $type)->middleware("permission:$page.create");
            Route::delete('/payment/{id}', 'deletePayment')->defaults('type', $type)->middleware("permission:$page.delete");
        });
    }

    Route::get('/rates', [MilkReportController::class, 'rates'])->middleware('permission:milk-sales.view');
    Route::post('/rates', [MilkReportController::class, 'saveRates'])->middleware('permission:milk-sales.update');
    // Shows purchase cost and profit, so it goes with the purchase permission
    Route::get('/report', [MilkReportController::class, 'index'])->middleware('permission:milk-purchases.view');
});

// ---------- Committee (the owner's own, not shop cash) ----------
Route::prefix('committees')->controller(CommitteeController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:committees.view');
    Route::get('/show/{id}', 'show')->middleware('permission:committees.view');
    Route::post('/store', 'store')->middleware('permission:committees.create');
    Route::put('/update/{id}', 'update')->middleware('permission:committees.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:committees.delete');
    // {id} = member: installment received, committee money given (delete: {id} = that entry)
    // {id} = committee: tick sheet of a date, and saving all ticked members
    Route::get('/sheet/{id}', 'sheet')->middleware('permission:committees.view');
    Route::post('/collect-many/{id}', 'collectMany')->middleware('permission:committees.create');
    Route::post('/collect/{id}', 'collect')->middleware('permission:committees.create')->name('committees.collect');
    Route::post('/pay-out/{id}', 'payOut')->middleware('permission:committees.create');
    Route::delete('/pay-out/{id}', 'undoPayOut')->middleware('permission:committees.delete');
    Route::delete('/payment/{id}', 'deletePayment')->middleware('permission:committees.delete');
});

// ---------- Owner's personal loans. 'owner' is no real permission, so only the super admin passes ----------
Route::prefix('owner-ledger')->controller(\App\Http\Controllers\Api\OwnerLedgerController::class)->middleware('permission:owner')->group(function () {
    Route::get('/', 'index');
    Route::post('/parties', 'storeParty');
    Route::post('/parties/{uid}/entries', 'storeEntry');
    Route::put('/parties/{uid}/phone', 'updatePhone');
    Route::delete('/parties/{uid}', 'destroyParty');
    Route::post('/import', 'import');
});

// Dashboard and reports (read only)
Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('permission:dashboard.view');
Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view');

// ---------- Vehicles and their expenses (not shop cash) ----------
Route::prefix('vehicles')->controller(VehicleController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:vehicles.view');
    Route::get('/show/{id}', 'show')->middleware('permission:vehicles.view');
    Route::post('/store', 'store')->middleware('permission:vehicles.create');
    Route::put('/update/{id}', 'update')->middleware('permission:vehicles.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:vehicles.delete');

    Route::post('/expenses/store/{vehicleId}', 'storeExpense')->middleware('permission:vehicles.create');
    Route::put('/expenses/update/{id}', 'updateExpense')->middleware('permission:vehicles.update');
    Route::delete('/expenses/delete/{id}', 'destroyExpense')->middleware('permission:vehicles.delete');

    // Earnings (jobs) and the money received for them
    Route::post('/incomes/store/{vehicleId}', 'storeIncome')->middleware('permission:vehicles.create');
    Route::put('/incomes/update/{id}', 'updateIncome')->middleware('permission:vehicles.update');
    Route::delete('/incomes/delete/{id}', 'destroyIncome')->middleware('permission:vehicles.delete');
    Route::post('/incomes/receive/{incomeId}', 'receive')->middleware('permission:vehicles.create');
    Route::delete('/receipts/delete/{id}', 'destroyReceipt')->middleware('permission:vehicles.delete');
});

// ---------- Assets: what the business owns and what it is worth ----------
Route::prefix('assets')->controller(AssetController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:assets.view');
    Route::post('/store', 'store')->middleware('permission:assets.create');
    Route::put('/update/{id}', 'update')->middleware('permission:assets.update');
    Route::delete('/delete/{id}', 'destroy')->middleware('permission:assets.delete');
});

// ---------- Payroll: staff, salary and advance ----------
Route::prefix('payroll')->controller(PayrollController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:payroll.view');
    Route::get('/show/{id}', 'show')->middleware('permission:payroll.view');
    Route::post('/staff/store', 'store')->middleware('permission:payroll.create');
    Route::put('/staff/update/{id}', 'update')->middleware('permission:payroll.update');
    Route::delete('/staff/delete/{id}', 'destroy')->middleware('permission:payroll.delete');
    Route::post('/pay/{staffId}', 'pay')->middleware('permission:payroll.create');
    Route::delete('/payments/delete/{id}', 'destroyPayment')->middleware('permission:payroll.delete');
});

}); // end of auth:sanctum group
