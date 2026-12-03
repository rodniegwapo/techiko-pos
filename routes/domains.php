<?php

use App\Http\Controllers\Domains\AiUsageController;
use App\Http\Controllers\Domains\AssistantController;
use App\Http\Controllers\Domains\AssistantConversationController;
use App\Http\Controllers\Domains\CashOnHandController;
use App\Http\Controllers\Domains\CategoryController;
use App\Http\Controllers\Domains\CreditController;
use App\Http\Controllers\Domains\CustomerController;
use App\Http\Controllers\Domains\DashboardController;
use App\Http\Controllers\Domains\DiningTableController;
use App\Http\Controllers\Domains\DrawerExplainController;
use App\Http\Controllers\Domains\DomainSettingsController;
use App\Http\Controllers\Domains\ExpenseCategoryController;
use App\Http\Controllers\Domains\ExpenseController;
use App\Http\Controllers\Domains\Finance\BalanceItemsController;
use App\Http\Controllers\Domains\Finance\MonthlyReviewController;
use App\Http\Controllers\Domains\Finance\OtherIncomeController;
use App\Http\Controllers\Domains\Finance\PayablesController;
use App\Http\Controllers\Domains\FinanceController;
use App\Http\Controllers\Domains\Inventory\InventoryController;
use App\Http\Controllers\Domains\Inventory\InventoryLocationController;
use App\Http\Controllers\Domains\Inventory\StockAdjustmentController;
use App\Http\Controllers\Domains\LoyaltyController;
use App\Http\Controllers\Domains\LoyaltyTierController;
use App\Http\Controllers\Domains\ManualBillingController;
use App\Http\Controllers\Domains\ModifierGroupController;
use App\Http\Controllers\Domains\PaymentCardTypeController;
use App\Http\Controllers\Domains\PayMongoQrPhController;
use App\Http\Controllers\Domains\ProductController;
use App\Http\Controllers\Domains\ProfitLossController;
use App\Http\Controllers\Domains\PurchaseOrderController;
use App\Http\Controllers\Domains\RecurringExpenseController;
use App\Http\Controllers\Domains\RegisterShiftController;
use App\Http\Controllers\Domains\SaleController;
use App\Http\Controllers\Domains\SaleDiscountController;
use App\Http\Controllers\Domains\SaleImportController;
use App\Http\Controllers\Domains\SalesHistoryController;
use App\Http\Controllers\Domains\SharedCatalogLookupController;
use App\Http\Controllers\Domains\SubscriptionOnHoldController;
use App\Http\Controllers\Domains\SubscriptionRenewalController;
use App\Http\Controllers\Domains\TabController;
use App\Http\Controllers\Domains\TimeclockController;
use App\Http\Controllers\Domains\TimesheetController;
use App\Http\Controllers\Domains\UserController;
use App\Http\Controllers\Domains\UserPinController;
use App\Http\Controllers\Domains\VatReportController;
use App\Http\Controllers\Domains\WalletCashMovementController;
use App\Http\Controllers\Domains\WalletExplainController;
use App\Http\Controllers\Domains\WalletPagesController;
use App\Http\Controllers\MandatoryDiscountController;
use App\Http\Controllers\Products\DiscountController;
use App\Http\Controllers\TerminalController;
use App\Http\Controllers\VoidLogController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// What a locked organization's users see (needs no page permission; the controller checks they belong to it).
Route::prefix('domains/{domain:name_slug}')
    ->middleware(['auth', 'verified'])
    ->name('domains.')
    ->group(function () {
        Route::get('/subscription-on-hold', SubscriptionOnHoldController::class)->name('subscription-on-hold');
        // "Pay now" from that page (PayMongo QR Ph); the controller checks who may pay.
        Route::post('/renew', [SubscriptionRenewalController::class, 'start'])->middleware('throttle:10,1')->name('renew.start');
        Route::get('/renew/status', [SubscriptionRenewalController::class, 'status'])->name('renew.status');
    });

Route::prefix('domains/{domain:name_slug}')
    ->middleware(['auth', 'verified', 'domain.unlocked', 'user.permission', 'role.access', 'location.area'])
    ->name('domains.')
    ->group(function () {
        // Organization settings (Sales VAT, etc.)
        Route::get('/settings', [DomainSettingsController::class, 'index'])->name('settings.index');
        Route::patch('/settings', [DomainSettingsController::class, 'update'])->name('settings.update');

        // AI assistant in the chat drawer (how-to help within the user's permissions)
        // Changes it prepared run only when the user confirms them; each also needs that change's own permission.
        Route::middleware('domain.feature:ai')->prefix('assistant')->name('assistant.')->group(function () {
            Route::post('/ask', [AssistantController::class, 'ask'])->name('ask');
            Route::post('/actions/{token}/confirm', [AssistantController::class, 'confirm'])->where('token', '[A-Za-z0-9]{40}')->name('actions.confirm');
            Route::post('/actions/{token}/cancel', [AssistantController::class, 'cancel'])->where('token', '[A-Za-z0-9]{40}')->name('actions.cancel');

            // The user's own saved chats (kept 90 days)
            Route::get('/conversations', [AssistantConversationController::class, 'index'])->name('conversations.index');
            Route::get('/conversations/{conversation}', [AssistantConversationController::class, 'show'])->whereNumber('conversation')->name('conversations.show');
            Route::delete('/conversations/{conversation}', [AssistantConversationController::class, 'destroy'])->whereNumber('conversation')->name('conversations.destroy');
        });

        // The organization's plan and this month's AI credits (credits only, no costs).
        Route::get('/ai-usage', [AiUsageController::class, 'index'])->middleware('domain.feature:ai')->name('ai-usage.index');

        Route::get('/billing/gcash', function (Request $request) {
            $domain = $request->route('domain');

            return redirect()->route('domains.billing.servicing.index', [
                'domain' => is_string($domain) ? $domain : $domain->name_slug,
            ], 302);
        })->name('billing.gcash.legacy');

        Route::get('/billing/servicing', [ManualBillingController::class, 'index'])->name('billing.servicing.index');
        Route::post('/billing/servicing/manual-gcash', [ManualBillingController::class, 'store'])->name('billing.servicing.manual_gcash');
        Route::post('/billing/paymongo/qrph', [PayMongoQrPhController::class, 'store'])->name('billing.paymongo.qrph.store');
        Route::get('/billing/paymongo/status', [PayMongoQrPhController::class, 'status'])->name('billing.paymongo.status');

        // Dashboard (Organization-specific)
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        // Dashboard API routes (Organization-specific)
        Route::prefix('dashboard')->name('dashboard.')->group(function () {
            Route::post('/sales-chart', [DashboardController::class, 'getSalesChartData'])->name('sales-chart');
        });

        // Selling screens and cart API: not available while the active store is a warehouse.
        Route::middleware('location.sellable')->group(function () {
            // Sales (Organization-specific)
            Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
            Route::get('/sales/products', [SaleController::class, 'products'])->name('sales.products');
            Route::get('/sales/offline-catalog', [SaleController::class, 'offlineCatalog'])->name('sales.offline-catalog');

            // User-specific sales routes (handles "no sales id yet" case)
            Route::prefix('users/{user}')->name('users.')->group(function () {
                // Create new sale for user (when no sales id yet)
                Route::post('/sales', [SaleController::class, 'createSaleForUser'])->name('sales.create');

                // Add item to user's latest pending sale (auto-finds or creates)
                Route::post('/sales/cart/add', [SaleController::class, 'addItemToUserCart'])->name('sales.cart.add');

                // Get user's current pending sale
                Route::get('/sales/current-pending', [SaleController::class, 'getUserPendingSale'])->name('sales.current-pending');

                // Other cart operations for user's latest sale
                Route::patch('/sales/cart/update-quantity', [SaleController::class, 'updateUserCartQuantity'])->name('sales.cart.update-quantity');
                Route::delete('/sales/cart/remove', [SaleController::class, 'removeFromUserCart'])->name('sales.cart.remove');
                Route::get('/sales/cart/state', [SaleController::class, 'getUserCartState'])->name('sales.cart.state');
            });

            // Sales API routes (Organization-specific)
            Route::prefix('sales')->name('sales.')->group(function () {
                Route::get('/offline-transactions', [SaleController::class, 'offlineTransactionsPage'])->name('offline-transactions');
                // Each synced sale is checked against its own store instead (a warehouse is refused there).
                Route::post('/offline-sync', [SaleController::class, 'offlineSync'])->name('offline-sync')
                    ->withoutMiddleware('location.sellable');
                Route::get('/discounts/current', [SaleController::class, 'getCurrentDiscounts'])->name('discounts.current');

                Route::post('/draft', [SaleController::class, 'storeDraft'])->name('drafts.store');
                Route::get('/oversell-statistics', [SaleController::class, 'getOversellStatistics'])->name('oversell.statistics');

                // Scoped bindings
                Route::scopeBindings()->group(function () {
                    Route::post('/{sale}/sales-items/void', [SaleController::class, 'voidItem'])->name('items.void');
                    Route::post('/{sale}/payments', [SaleController::class, 'proceedPayment'])->name('payment.store');
                    Route::patch('/{sale}/loyalty-redemption', [SaleController::class, 'patchLoyaltyRedemption'])->name('loyalty-redemption');
                    // Cart management - database-driven
                    Route::post('/{sale}/cart/add', [SaleController::class, 'addItemToCart'])->name('cart.add');
                    Route::delete('/{sale}/cart/remove', [SaleController::class, 'removeItemFromCart'])->name('cart.remove');
                    Route::patch('/{sale}/cart/update-quantity', [SaleController::class, 'updateItemQuantity'])->name('cart.update-quantity');
                    Route::get('/{sale}/cart/state', [SaleController::class, 'getCartState'])->name('cart.state');

                    // Discounts - database-driven
                    Route::get('/{sale}/discounts', [SaleDiscountController::class, 'getSaleDiscounts'])->name('discounts.sale');
                    Route::patch('/{sale}/discounts', [SaleDiscountController::class, 'updateSaleDiscounts'])->name('discounts.update');
                    Route::delete('/{sale}/discounts', [SaleDiscountController::class, 'removeSaleDiscounts'])->name('discounts.remove');

                    // Item-level discounts
                    Route::post('/{sale}/items/{saleItem}/discounts', [SaleDiscountController::class, 'applyItemDiscount'])->name('items.discount.apply');
                    Route::delete('/{sale}/items/{saleItem}/discounts', [SaleDiscountController::class, 'removeItemDiscount'])->name('items.discount.remove');
                    Route::get('/{sale}/find-sale-item', [SaleController::class, 'findSaleItem'])->name('find-sale-item');
                    Route::post('/{sale}/assign-customer', [SaleController::class, 'assignCustomer'])->name('sales.assignCustomer');
                    Route::post('/{sale}/process-loyalty', [SaleController::class, 'processLoyalty'])->name('sales.processLoyalty');
                    Route::post('/{sale}/test-order-event', [SaleController::class, 'testOrderEvent'])->name('sales.testOrderEvent');
                });
            });
        });

        // Shared catalog barcode lookup (JSON)
        Route::get('/shared-catalog/lookup', [SharedCatalogLookupController::class, 'lookup'])->name('shared-catalog.lookup');

        // Products (Organization-specific)
        Route::get('products/assignable', [ProductController::class, 'assignable'])
            ->name('products.assignable');
        Route::post('products/{product}/attach-location', [ProductController::class, 'attachLocation'])
            ->name('products.attach-location');

        // Product modifiers (add-ons): option groups such as Size or Add-ons, picked when a product is rung up
        Route::resource('modifier-groups', ModifierGroupController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->names('products.modifier-groups');

        Route::resource('products', ProductController::class)
            ->only(['index', 'store', 'update', 'destroy', 'create', 'edit'])
            ->names('products');

        // Categories (Organization-specific)
        Route::resource('categories', CategoryController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->names('categories');

        // Product Discounts (Organization-specific)
        Route::name('products.')->group(function () {
            Route::resource('discounts', DiscountController::class)
                ->only(['index', 'store', 'update', 'destroy'])
                ->names('discounts');
        });

        // Mandatory Discounts (Organization-specific)
        Route::resource('mandatory-discounts', MandatoryDiscountController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->names('mandatory-discounts');

        // Loyalty Program (Organization-specific)
        Route::get('/loyalty', [LoyaltyController::class, 'index'])->name('loyalty.index');
        Route::get('/loyalty/stats', [LoyaltyController::class, 'stats'])->name('loyalty.stats');
        Route::get('/loyalty/customers', [LoyaltyController::class, 'customers'])->name('loyalty.customers');
        Route::get('/loyalty/analytics', [LoyaltyController::class, 'analytics'])->name('loyalty.analytics');
        Route::post('/loyalty/customers/{customer}/adjust-points', [LoyaltyController::class, 'adjustPoints'])->name('loyalty.adjust-points');

        // Tier Management (Organization-specific)
        Route::apiResource('loyalty/tiers', LoyaltyTierController::class)->names([
            'index' => 'loyalty.tiers.index',
            'store' => 'loyalty.tiers.store',
            'show' => 'loyalty.tiers.show',
            'update' => 'loyalty.tiers.update',
            'destroy' => 'loyalty.tiers.destroy',
        ]);

        // Customers (Organization-specific)
        Route::resource('customers', CustomerController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->names('customers');

        // Finance pages are only open to organizations given Finance (Domain::hasFeature).
        Route::middleware('domain.feature:finance')->group(function () {
            // VAT summary (output VAT from paid sales)
            Route::get('/vat-report/export-json', [VatReportController::class, 'exportJson'])->name('vat-report.export-json');
            Route::get('/vat-report/export', [VatReportController::class, 'export'])->name('vat-report.export');
            Route::get('/vat-report', [VatReportController::class, 'index'])->name('vat-report.index');

            // Profit & Loss (sales, cost of goods, stock losses and expenses → net profit)
            Route::get('/profit-loss', [ProfitLossController::class, 'index'])->name('profit-loss.index');
            Route::get('/profit-loss/export', [ProfitLossController::class, 'export'])->name('profit-loss.export');
        });

        // Sales history (read-only list of completed sales, receipt reprint, CSV)
        Route::get('/sales-history', [SalesHistoryController::class, 'index'])->name('sales-history.index');
        Route::get('/sales-history/export', [SalesHistoryController::class, 'export'])->middleware('domain.feature:sales_history_unlimited')->name('sales-history.export');
        Route::get('/sales-history/{sale}', [SalesHistoryController::class, 'show'])->whereNumber('sale')->name('sales-history.show');
        Route::post('/sales-history/{sale}/void', [SalesHistoryController::class, 'void'])->whereNumber('sale')->name('sales-history.void');

        // Import past (backdated) sales from a CSV: template, check, then confirm
        Route::get('/sales-import', [SaleImportController::class, 'index'])->name('sales-import.index');
        Route::get('/sales-import/template', [SaleImportController::class, 'template'])->name('sales-import.template');
        Route::post('/sales-import/preview', [SaleImportController::class, 'preview'])->name('sales-import.preview');
        Route::post('/sales-import', [SaleImportController::class, 'store'])->name('sales-import.store');

        // Expenses (feed the Profit & Loss report; cash-register expenses also post to the wallet ledger)
        Route::middleware('domain.feature:expenses')->group(function () {
            Route::get('/expenses/export', [ExpenseController::class, 'export'])->name('expenses.export');
            Route::get('/expenses/{expense}/receipt', [ExpenseController::class, 'receipt'])->whereNumber('expense')->name('expenses.receipt');
            Route::post('/expenses/categories', [ExpenseCategoryController::class, 'store'])->name('expenses.categories.store');
            Route::put('/expenses/categories/{category}', [ExpenseCategoryController::class, 'update'])->name('expenses.categories.update');
            Route::delete('/expenses/categories/{category}', [ExpenseCategoryController::class, 'destroy'])->name('expenses.categories.destroy');
            Route::post('/expenses/recurring', [RecurringExpenseController::class, 'store'])->name('expenses.recurring.store');
            Route::put('/expenses/recurring/{recurring}', [RecurringExpenseController::class, 'update'])->name('expenses.recurring.update');
            Route::delete('/expenses/recurring/{recurring}', [RecurringExpenseController::class, 'destroy'])->name('expenses.recurring.destroy');
            Route::resource('expenses', ExpenseController::class)
                ->only(['index', 'store', 'update', 'destroy'])
                ->names('expenses');
        });

        Route::middleware('domain.feature:finance')->group(function () {
            // Finance (owner's money view: dashboard, statements, customer credit, AI explanations).
            // The income statement is the Profit & Loss report; this address forwards to it.
            Route::get('/finance', [FinanceController::class, 'dashboard'])->name('finance.dashboard');
            Route::get('/finance/income-statement', [FinanceController::class, 'incomeStatement'])->name('finance.income-statement');
            Route::get('/finance/receivables', [FinanceController::class, 'receivables'])->name('finance.receivables');
            Route::get('/finance/cash-flow', [FinanceController::class, 'cashFlow'])->name('finance.cash-flow');
            Route::get('/finance/balance-sheet', [FinanceController::class, 'balanceSheet'])->name('finance.balance-sheet');
            Route::post('/finance/explain', [FinanceController::class, 'explain'])->name('finance.explain');

            // Finance records next to Expenses: other income, suppliers and their bills
            Route::prefix('finance')->name('finance.')->group(function () {
                Route::get('/other-income', [OtherIncomeController::class, 'index'])->name('other-income.index');
                Route::post('/other-income', [OtherIncomeController::class, 'store'])->name('other-income.store');
                Route::put('/other-income/{otherIncome}', [OtherIncomeController::class, 'update'])->name('other-income.update');
                Route::delete('/other-income/{otherIncome}', [OtherIncomeController::class, 'destroy'])->name('other-income.destroy');

                Route::get('/payables', [PayablesController::class, 'index'])->name('payables.index');
                Route::post('/suppliers', [PayablesController::class, 'storeSupplier'])->name('suppliers.store');
                Route::put('/suppliers/{supplier}', [PayablesController::class, 'updateSupplier'])->name('suppliers.update');
                Route::post('/bills', [PayablesController::class, 'storeBill'])->name('bills.store');
                Route::put('/bills/{bill}', [PayablesController::class, 'updateBill'])->name('bills.update');
                Route::delete('/bills/{bill}', [PayablesController::class, 'destroyBill'])->name('bills.destroy');
                Route::post('/bills/{bill}/payments', [PayablesController::class, 'storePayment'])->name('bill-payments.store');
                Route::delete('/bill-payments/{payment}', [PayablesController::class, 'destroyPayment'])->name('bill-payments.destroy');

                // Bank and e-wallet balances, loans, equipment and owner investments (balance sheet / cash flow)
                Route::get('/assets-and-loans', [BalanceItemsController::class, 'index'])->name('balance-items.index');
                Route::post('/accounts', [BalanceItemsController::class, 'storeAccount'])->name('accounts.store');
                Route::put('/accounts/{account}', [BalanceItemsController::class, 'updateAccount'])->name('accounts.update');
                Route::post('/accounts/{account}/balances', [BalanceItemsController::class, 'storeAccountBalance'])->name('account-balances.store');
                Route::delete('/account-balances/{balance}', [BalanceItemsController::class, 'destroyAccountBalance'])->name('account-balances.destroy');
                Route::post('/loans', [BalanceItemsController::class, 'storeLoan'])->name('loans.store');
                Route::put('/loans/{loan}', [BalanceItemsController::class, 'updateLoan'])->name('loans.update');
                Route::delete('/loans/{loan}', [BalanceItemsController::class, 'destroyLoan'])->name('loans.destroy');
                Route::post('/loans/{loan}/payments', [BalanceItemsController::class, 'storeLoanPayment'])->name('loan-payments.store');
                Route::delete('/loan-payments/{payment}', [BalanceItemsController::class, 'destroyLoanPayment'])->name('loan-payments.destroy');
                Route::post('/assets', [BalanceItemsController::class, 'storeAsset'])->name('assets.store');
                Route::put('/assets/{asset}', [BalanceItemsController::class, 'updateAsset'])->name('assets.update');
                Route::delete('/assets/{asset}', [BalanceItemsController::class, 'destroyAsset'])->name('assets.destroy');
                Route::post('/owner-investments', [BalanceItemsController::class, 'storeInvestment'])->name('owner-investments.store');
                Route::put('/owner-investments/{investment}', [BalanceItemsController::class, 'updateInvestment'])->name('owner-investments.update');
                Route::delete('/owner-investments/{investment}', [BalanceItemsController::class, 'destroyInvestment'])->name('owner-investments.destroy');
                Route::post('/other-liabilities', [BalanceItemsController::class, 'storeLiability'])->name('other-liabilities.store');
                Route::put('/other-liabilities/{liability}', [BalanceItemsController::class, 'updateLiability'])->name('other-liabilities.update');
                Route::delete('/other-liabilities/{liability}', [BalanceItemsController::class, 'destroyLiability'])->name('other-liabilities.destroy');

                // "Ask about your business" and the monthly business reviews
                Route::post('/ask', [FinanceController::class, 'ask'])->name('ask');
                Route::get('/reviews', [MonthlyReviewController::class, 'index'])->name('reviews.index');
                Route::post('/reviews', [MonthlyReviewController::class, 'generate'])->name('reviews.generate');
            });
        });

        // Cash & wallet: Today's drawer, Cash in & out, Where money is, Drawer history
        Route::prefix('wallet')->name('wallet.')->group(function () {
            Route::get('/drawer', [WalletPagesController::class, 'drawer'])->name('drawer');
            // "Explain my drawer": the AI puts a shift's or the day's figures into words (AI credits).
            Route::post('/drawer/explain', DrawerExplainController::class)->name('drawer.explain');
            Route::post('/explain', WalletExplainController::class)->name('explain');
            Route::get('/cash-in-out', [WalletPagesController::class, 'cashInOut'])->name('cash-in-out');
            Route::get('/balances', [WalletPagesController::class, 'balances'])->name('balances');
            // Where a balance on Where money is comes from: the parts that add up to it, and who added them.
            Route::get('/balances/breakdown', [WalletPagesController::class, 'balanceBreakdown'])->name('balances.breakdown');
            Route::get('/history', [WalletPagesController::class, 'history'])->name('history');
            // The old all-in-one page: sends old links to the right page above.
            Route::get('/money-movement', [PaymentCardTypeController::class, 'moneyMovement'])->name('money-movement');
        });

        // Cash on hand: the business's cash the owner holds; collecting approved shifts into it (owners and admins).
        Route::prefix('wallet/cash-on-hand')->name('cash-on-hand.')->group(function () {
            Route::get('/', [CashOnHandController::class, 'index'])->name('index');
            Route::post('/', [CashOnHandController::class, 'store'])->name('store');
            Route::post('/shifts/{registerShift}', [CashOnHandController::class, 'collect'])->whereNumber('registerShift')->name('collect');
        });

        // Payment card types (Wallet) — domain-scoped
        Route::prefix('payment-card-types')->name('payment-card-types.')->group(function () {
            Route::get('/', [PaymentCardTypeController::class, 'index'])->name('index');
            Route::get('/list', [PaymentCardTypeController::class, 'list'])->name('list');
            Route::post('/', [PaymentCardTypeController::class, 'store'])->name('store');
            Route::get('/{paymentCardType}/details', [PaymentCardTypeController::class, 'details'])->name('details');
            Route::get('/{paymentCardType}/money', [PaymentCardTypeController::class, 'money'])->name('money');
            Route::put('/{paymentCardType}', [PaymentCardTypeController::class, 'update'])->name('update');
            Route::delete('/{paymentCardType}', [PaymentCardTypeController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('wallet/cash-ledger')->name('wallet-cash-ledger.')->group(function () {
            Route::get('/', [WalletCashMovementController::class, 'index'])->name('index');
            Route::post('/', [WalletCashMovementController::class, 'store'])->name('store');
            Route::post('/opening-cash', [WalletCashMovementController::class, 'setOpeningCash'])->name('opening-cash.store');
            Route::post('/counted-cash', [WalletCashMovementController::class, 'submitCountedCash'])->name('counted-cash.store');
            Route::post('/end-shift', [WalletCashMovementController::class, 'endShift'])->name('end-shift');
            // End the shift in one step: cash expenses, the count (a cashier's approved with a manager's PIN), then close.
            Route::post('/close-shift', [WalletCashMovementController::class, 'closeShiftWithCount'])->name('close-shift');
            Route::post('/reopen-shift', [WalletCashMovementController::class, 'reopenShift'])->name('reopen-shift');
        });

        // Each cashier's own shift; Counted money, where managers approve the counts.
        Route::prefix('wallet/shifts')->name('register-shifts.')->group(function () {
            Route::get('/', [WalletPagesController::class, 'counts'])->name('index');
            Route::get('/money-by-user', [RegisterShiftController::class, 'moneyByUser'])->name('money-by-user');
            Route::post('/start', [RegisterShiftController::class, 'start'])->name('start');
            Route::get('/{registerShift}', [RegisterShiftController::class, 'show'])->whereNumber('registerShift')->name('show');
            Route::post('/{registerShift}/end', [RegisterShiftController::class, 'end'])->whereNumber('registerShift')->name('end');
            Route::post('/{registerShift}/reopen', [RegisterShiftController::class, 'reopen'])->whereNumber('registerShift')->name('reopen');
            // Count your own tray during your shift.
            Route::post('/{registerShift}/spot-check', [RegisterShiftController::class, 'spotCheck'])->whereNumber('registerShift')->name('spot-check');
            Route::post('/{registerShift}/approve', [RegisterShiftController::class, 'approve'])->whereNumber('registerShift')->name('approve');
            // A reviewer's new count for an ended shift, any day, without reopening it.
            Route::post('/{registerShift}/recount', [RegisterShiftController::class, 'recount'])->whereNumber('registerShift')->name('recount');
        });

        // Credit Management (Organization-specific)
        Route::prefix('credits')->name('credits.')->group(function () {
            Route::get('/', [CreditController::class, 'index'])->name('index');
            Route::get('/overdue', [CreditController::class, 'overdue'])->name('overdue');
            Route::get('/customers/{customer}', [CreditController::class, 'show'])->name('show');
            Route::get('/customers/{customer}/outstanding-invoices', [CreditController::class, 'outstandingInvoices'])->name('outstanding-invoices');
            Route::post('/customers/{customer}/transactions', [CreditController::class, 'storeTransaction'])->name('transactions.store');
            Route::put('/transactions/{transaction}', [CreditController::class, 'updateTransaction'])->name('transactions.update');
            Route::get('/customers/{customer}/history', [CreditController::class, 'history'])->name('history');
            Route::put('/customers/{customer}/settings', [CreditController::class, 'updateCreditSettings'])->name('settings.update');
        });

        // Users (Organization-specific)
        Route::put('/users/{user}/pin', [UserPinController::class, 'update'])
            ->name('users.pin.update');
        Route::resource('users', UserController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->names('users');

        // User Hierarchy (Organization-specific)
        Route::get('/users/hierarchy', [UserController::class, 'hierarchy'])->name('users.hierarchy');

        // Auto-assign supervisors (Organization-specific)
        Route::post('/supervisors/auto-assign', [UserController::class, 'autoAssignSupervisors'])->name('supervisors.auto-assign');

        // Available supervisors (Organization-specific)
        Route::get('/supervisors/available', [UserController::class, 'availableSupervisors'])->name('supervisors.available');
        Route::get('/supervisors/available/{user}', [UserController::class, 'availableSupervisorsForUser'])->name('supervisors.available-for-user');

        // Assign supervisor (Organization-specific)
        Route::post('/users/{user}/assign-supervisor', [UserController::class, 'assignSupervisor'])->name('users.assign-supervisor');

        // Roles removed - Roles are now global-only

        // Void Logs (Organization-specific)
        Route::get('/void-logs', [VoidLogController::class, 'index'])->name('voids.index');

        // Inventory Management (Organization-specific)
        Route::prefix('inventory')->name('inventory.')->group(function () {
            Route::get('/', [InventoryController::class, 'index'])->name('index');
            Route::get('/products', [InventoryController::class, 'products'])->name('products');
            Route::get('/low-stock', [InventoryController::class, 'lowStock'])->name('low-stock');
            Route::post('/receive', [InventoryController::class, 'receive'])->name('receive');

            // Advanced inventory: stock history, valuation and moving stock between locations (paid plans).
            Route::middleware('domain.feature:advanced_inventory')->group(function () {
                Route::get('/movements', [InventoryController::class, 'movements'])->name('movements');
                Route::get('/valuation', [InventoryController::class, 'valuation'])->name('valuation');
                Route::post('/transfer', [InventoryController::class, 'transfer'])->name('transfer');
            });

            // Search routes
            Route::get('/search/products', [InventoryController::class, 'searchProducts'])->name('search.products');

            Route::resource('adjustments', StockAdjustmentController::class)->names('adjustments');
            Route::post('/adjustments/{adjustment}/submit', [StockAdjustmentController::class, 'submitForApproval'])->name('adjustments.submit');
            Route::post('/adjustments/{adjustment}/approve', [StockAdjustmentController::class, 'approve'])->name('adjustments.approve');
            Route::post('/adjustments/{adjustment}/reject', [StockAdjustmentController::class, 'reject'])->name('adjustments.reject');
            Route::get('/adjustment-products', [StockAdjustmentController::class, 'getProductsForAdjustment'])->name('adjustment-products');

            Route::resource('locations', InventoryLocationController::class)->names('locations');
            Route::post('/locations/{location}/set-default', [InventoryLocationController::class, 'setDefault'])->name('locations.set-default');
            Route::post('/locations/{location}/toggle-status', [InventoryLocationController::class, 'toggleStatus'])->name('locations.toggle-status');
            Route::post('/locations/{location}/switch', [InventoryLocationController::class, 'switch'])->name('locations.switch');
        });

        // Purchasing: order stock from suppliers and receive it (a delivery becomes a supplier bill)
        Route::prefix('purchasing')->name('purchase-orders.')->group(function () {
            Route::get('/', [PurchaseOrderController::class, 'index'])->name('index');
            Route::post('/', [PurchaseOrderController::class, 'store'])->name('store');
            Route::put('/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->whereNumber('purchaseOrder')->name('update');
            Route::post('/{purchaseOrder}/order', [PurchaseOrderController::class, 'order'])->whereNumber('purchaseOrder')->name('order');
            Route::post('/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive'])->whereNumber('purchaseOrder')->name('receive');
            Route::post('/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('purchaseOrder')->name('cancel');
        });

        // Dine-in: tabs on the POS (by table or name, sent to the kitchen) and the stores' tables
        Route::middleware('domain.feature:dine_in')->group(function () {
            Route::middleware('location.sellable')->prefix('tabs')->name('tabs.')->group(function () {
                Route::get('/', [TabController::class, 'index'])->name('index');
                Route::post('/', [TabController::class, 'store'])->name('store');
                Route::post('/leave', [TabController::class, 'leave'])->name('leave');
                // A table cleared after its guests paid, ready for the next ones.
                Route::post('/tables/{diningTable}/ready', [TabController::class, 'ready'])->whereNumber('diningTable')->name('ready');
                Route::patch('/{tab}', [TabController::class, 'update'])->whereNumber('tab')->name('update');
                Route::post('/{tab}/select', [TabController::class, 'select'])->whereNumber('tab')->name('select');
                Route::post('/{tab}/move', [TabController::class, 'move'])->whereNumber('tab')->name('move');
                Route::post('/{tab}/merge', [TabController::class, 'merge'])->whereNumber('tab')->name('merge');
                Route::post('/{tab}/split', [TabController::class, 'split'])->whereNumber('tab')->name('split');
                Route::post('/{tab}/cancel', [TabController::class, 'cancel'])->whereNumber('tab')->name('cancel');
                Route::post('/{tab}/send', [TabController::class, 'send'])->whereNumber('tab')->name('send');
                Route::get('/{tab}/tickets', [TabController::class, 'tickets'])->whereNumber('tab')->name('tickets');
            });

            Route::prefix('dining-tables')->name('dining-tables.')->group(function () {
                Route::get('/', [DiningTableController::class, 'index'])->name('index');
                Route::post('/', [DiningTableController::class, 'store'])->name('store');
                Route::put('/settings', [DiningTableController::class, 'settings'])->name('settings');
                Route::put('/layout', [DiningTableController::class, 'layout'])->name('layout');
                Route::put('/{diningTable}', [DiningTableController::class, 'update'])->whereNumber('diningTable')->name('update');
                Route::delete('/{diningTable}', [DiningTableController::class, 'destroy'])->whereNumber('diningTable')->name('destroy');
            });
        });

        // Timeclock: staff clock in and out on the POS with their own PIN; managers keep the timesheets
        Route::post('/timeclock/punch', [TimeclockController::class, 'punch'])->name('timesheets.punch');
        Route::prefix('timesheets')->name('timesheets.')->group(function () {
            Route::get('/', [TimesheetController::class, 'index'])->name('index');
            Route::get('/export', [TimesheetController::class, 'export'])->name('export');
            Route::post('/', [TimesheetController::class, 'store'])->name('store');
            Route::put('/{timeEntry}', [TimesheetController::class, 'update'])->whereNumber('timeEntry')->name('update');
        });

        // Terminal Setup (Organization-specific)
        Route::post('/setup-terminal', [TerminalController::class, 'setupTerminal'])->name('setup.terminal');
    });
