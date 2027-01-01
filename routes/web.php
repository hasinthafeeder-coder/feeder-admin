<?php

use App\Http\Controllers\Company\CompanyBankAccountController;
use App\Http\Controllers\Expense\CompanyExpenseController;
use App\Http\Controllers\FileProxyController;
use App\Http\Controllers\Meeting\MeetingCheckInController;
use App\Http\Controllers\Meeting\MeetingController;
use App\Http\Controllers\Meeting\MeetingReportController;
use App\Http\Controllers\Notification\NotificationController;
use App\Http\Controllers\Finance\FinancialOverviewController;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Order\OrderPaymentReviewController;
use App\Http\Controllers\Payment\CourierPaymentUpdateController;
use App\Http\Controllers\Product\ProductApprovalController;
use App\Http\Controllers\Product\ProductCategoryController;
use App\Http\Controllers\Product\ProductController;
use App\Http\Controllers\Report\DeliveryServicesReportController;
use App\Http\Controllers\Reseller\ResellerApprovalController;
use App\Http\Controllers\Reseller\ResellerBulkMarketController;
use App\Http\Controllers\Reseller\ResellerClassificationController;
use App\Http\Controllers\Reseller\ResellerController;
use App\Http\Controllers\Reseller\SriLankaBankCatalogController;
use App\Http\Controllers\Reseller\ResellerFinancialController;
use App\Http\Controllers\Reseller\ResellerIntroducerBonusExceptionController;
use App\Http\Controllers\Reseller\ResellerMarketAccessController;
use App\Http\Controllers\Reseller\ResellerMonthlyOrderTargetController;
use App\Http\Controllers\Reseller\ResellerSupplierAssignmentController;
use App\Http\Controllers\Settings\FinancialSettingsController;
use App\Http\Controllers\Settlement\IntroducerBonusMonthlyGenerationController;
use App\Http\Controllers\Settlement\IntroducerBonusSettlementController;
use App\Http\Controllers\Settlement\ResellerDailySettlementGenerationController;
use App\Http\Controllers\Settlement\ResellerMinusReportController;
use App\Http\Controllers\Settlement\ResellerPlusReportController;
use App\Http\Controllers\Settlement\ResellerSettlementController;
use App\Http\Controllers\Settlement\SupplierDailySettlementGenerationController;
use App\Http\Controllers\Settlement\SupplierSettlementController;
use App\Http\Controllers\Stock\StockController;
use App\Http\Controllers\Supplier\SupplierApprovalController;
use App\Http\Controllers\Supplier\SupplierClassificationController;
use App\Http\Controllers\Supplier\SupplierController;
use App\Http\Controllers\Supplier\SupplierCourierAccountController;
use App\Http\Controllers\Supplier\SupplierTypeController;
use App\Http\Controllers\Team\TeamTreeController;
use App\Http\Controllers\Testing\SupplierBarcodeTestSheetController;
use App\Http\Controllers\Courier\CourierUserController;
use App\Http\Controllers\CourierTicket\CourierTicketController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Dashboard\DashboardTablesController;
use App\Http\Controllers\Employee\EmployeeUiController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/auth.php';

Route::middleware(['auth', 'portal.account.accessible:ADMIN'])->group(function () {
    Route::get('/no-access', function () {
        return view('pages.auth.no-access');
    })->name('portal.no-access');

    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware('permission:dashboard.view')
        ->name('dashboard');

    Route::get('/dashboard/total-sales', [DashboardController::class, 'totalSales'])
        ->middleware('permission:dashboard.view')
        ->name('dashboard.total-sales');

    Route::get('/dashboard/profit', [DashboardController::class, 'profit'])
        ->middleware(['permission:dashboard.view', 'permission:finance.overview.view'])
        ->name('dashboard.profit');

    Route::get('/dashboard/top-products', [DashboardTablesController::class, 'topProducts'])
        ->middleware('permission:dashboard.view')
        ->name('dashboard.top-products');

    Route::get('/dashboard/seller-ranking', [DashboardTablesController::class, 'sellerRanking'])
        ->middleware('permission:dashboard.view')
        ->name('dashboard.seller-ranking');

    Route::get('/dashboard/supplier-details', [DashboardTablesController::class, 'supplierDetails'])
        ->middleware('permission:dashboard.view')
        ->name('dashboard.supplier-details');

    // Temporary UI prototype with fictional data. The permission is deliberately not
    // registered, so only a Super Admin (who passes every permission check) can open it.
    Route::view('/dashboard-test', 'pages.dashboard-test.index')
        ->middleware('permission:dashboard-test.preview')
        ->name('dashboard-test');

    // Reseller Management Routes
    Route::prefix('resellers')
        ->name('resellers.')
        ->group(function () {

            Route::get('/', [ResellerController::class, 'index'])
                ->middleware('permission:resellers.view')
                ->name('index');

            Route::get('/banks', [SriLankaBankCatalogController::class, 'banks'])
                ->middleware('permission:resellers.view')
                ->name('banks');

            Route::get('/banks/{bankCode}/branches', [SriLankaBankCatalogController::class, 'branches'])
                ->where('bankCode', '[A-Za-z0-9]+')
                ->middleware('permission:resellers.view')
                ->name('banks.branches');

            Route::post('/bulk/markets/grant', [ResellerBulkMarketController::class, 'grant'])
                ->middleware('permission:resellers.markets.update')
                ->name('bulk.markets.grant');

            Route::post('/bulk/markets/revoke', [ResellerBulkMarketController::class, 'revoke'])
                ->middleware('permission:resellers.markets.update')
                ->name('bulk.markets.revoke');

            Route::get('/{user}', [ResellerController::class, 'show'])
                ->middleware('permission:resellers.view')
                ->name('show');

            Route::post('/{user}/approve', [ResellerApprovalController::class, 'approve'])
                ->middleware('permission:resellers.approve')
                ->name('approve');

            Route::post('/{user}/reject', [ResellerApprovalController::class, 'reject'])
                ->middleware('permission:resellers.reject')
                ->name('reject');

            Route::post('/{user}/suspend', [ResellerApprovalController::class, 'suspend'])
                ->middleware('permission:resellers.suspend')
                ->name('suspend');

            Route::post('/{user}/activate', [ResellerApprovalController::class, 'activate'])
                ->middleware('permission:resellers.approve')
                ->name('activate');

            Route::post('/{user}/delete', [ResellerApprovalController::class, 'delete'])
                ->middleware('permission:resellers.reject')
                ->name('delete');

            Route::post('/{user}/referral/activate', [ResellerController::class, 'activateReferralLink'])
                ->middleware('permission:referrals.activate')
                ->name('referral.activate');

            Route::post('/{user}/referral/deactivate', [ResellerController::class, 'deactivateReferralLink'])
                ->middleware('permission:referrals.deactivate')
                ->name('referral.deactivate');

            Route::post('/{user}/introducer-bonus-exception', [ResellerIntroducerBonusExceptionController::class, 'update'])
                ->middleware('permission:resellers.introducer_bonus_exception.update')
                ->name('introducer-bonus-exception.update');

            Route::post('/{user}/financial/service-charge', [ResellerFinancialController::class, 'updateServiceCharge'])
                ->middleware('permission:resellers.financial.update')
                ->name('financial.service-charge.update');

            Route::post('/{user}/financial/base-non-delivery-fine', [ResellerFinancialController::class, 'updateBaseNonDeliveryFine'])
                ->middleware('permission:resellers.financial.update')
                ->name('financial.base-non-delivery-fine.update');

            Route::post('/{user}/monthly-target-receipts/{receipt}/approve', [ResellerMonthlyOrderTargetController::class, 'approveReceipt'])
                ->middleware('permission:resellers.monthly_target_fine.review')
                ->name('monthly-target-receipts.approve');

            Route::post('/{user}/monthly-target-receipts/{receipt}/reject', [ResellerMonthlyOrderTargetController::class, 'rejectReceipt'])
                ->middleware('permission:resellers.monthly_target_fine.review')
                ->name('monthly-target-receipts.reject');

            Route::put('/{user}/markets', [ResellerMarketAccessController::class, 'update'])
                ->middleware('permission:resellers.markets.update')
                ->name('markets.update');

            Route::put('/{user}/company-classification', [ResellerClassificationController::class, 'update'])
                ->middleware('permission:resellers.approve')
                ->name('company-classification.update');

            Route::delete('/{user}/financial/service-charge', [ResellerFinancialController::class, 'clearServiceCharge'])
                ->middleware('permission:resellers.financial.update')
                ->name('financial.service-charge.clear');

            Route::delete('/{user}/financial/base-non-delivery-fine', [ResellerFinancialController::class, 'clearBaseNonDeliveryFine'])
                ->middleware('permission:resellers.financial.update')
                ->name('financial.base-non-delivery-fine.clear');

            Route::post('/{user}/suppliers', [ResellerSupplierAssignmentController::class, 'store'])
                ->middleware('permission:resellers.suppliers.assign')
                ->name('suppliers.store');

            Route::delete('/{user}/suppliers/{supplier}', [ResellerSupplierAssignmentController::class, 'destroy'])
                ->middleware('permission:resellers.suppliers.assign')
                ->name('suppliers.destroy');
        });

    Route::prefix('settings')
        ->name('settings.')
        ->middleware('permission:settings.view')
        ->group(function () {
            Route::get('/financial', [FinancialSettingsController::class, 'index'])
                ->name('financial');

            Route::post('/financial', [FinancialSettingsController::class, 'update'])
                ->middleware('permission:settings.financial.update')
                ->name('financial.update');
        });

    Route::prefix('expenses')
        ->name('expenses.')
        ->group(function () {
            Route::get('/', [CompanyExpenseController::class, 'index'])
                ->middleware('permission:expenses.view')
                ->name('index');

            Route::get('/create', [CompanyExpenseController::class, 'create'])
                ->middleware('permission:expenses.create')
                ->name('create');

            Route::post('/', [CompanyExpenseController::class, 'store'])
                ->middleware('permission:expenses.create')
                ->name('store');

            Route::get('/{expense}', [CompanyExpenseController::class, 'show'])
                ->middleware('permission:expenses.view')
                ->name('show');

            Route::post('/{expense}/void', [CompanyExpenseController::class, 'voidExpense'])
                ->middleware('permission:expenses.void')
                ->name('void');
        });

    Route::prefix('notifications')
        ->name('notifications.')
        ->group(function () {
            Route::get('/', [NotificationController::class, 'index'])
                ->middleware('permission:notifications.view')
                ->name('index');

            Route::get('/create', [NotificationController::class, 'create'])
                ->middleware('permission:notifications.create')
                ->name('create');

            Route::post('/', [NotificationController::class, 'store'])
                ->middleware('permission:notifications.create')
                ->name('store');

            Route::get('/{notification}', [NotificationController::class, 'show'])
                ->middleware('permission:notifications.view')
                ->name('show');

            Route::get('/{notification}/edit', [NotificationController::class, 'edit'])
                ->middleware('permission:notifications.create')
                ->name('edit');

            Route::put('/{notification}', [NotificationController::class, 'update'])
                ->middleware('permission:notifications.create')
                ->name('update');
        });

    Route::prefix('meetings')
        ->name('meetings.')
        ->group(function () {
            Route::get('/', [MeetingController::class, 'index'])
                ->middleware('permission:meetings.view')
                ->name('index');

            Route::get('/create', [MeetingController::class, 'create'])
                ->middleware('permission:meetings.manage')
                ->name('create');

            Route::post('/', [MeetingController::class, 'store'])
                ->middleware('permission:meetings.manage')
                ->name('store');

            Route::get('/check-in', [MeetingCheckInController::class, 'show'])
                ->middleware('permission:meetings.check_in')
                ->name('check-in');

            Route::post('/check-in/scan', [MeetingCheckInController::class, 'scan'])
                ->middleware('permission:meetings.check_in')
                ->name('check-in.scan');

            Route::post('/check-in/manual', [MeetingCheckInController::class, 'manual'])
                ->middleware('permission:meetings.check_in')
                ->name('check-in.manual');

            Route::get('/compliance', [MeetingReportController::class, 'compliance'])
                ->middleware('permission:meetings.reports.view')
                ->name('compliance');

            Route::get('/{meeting}', [MeetingController::class, 'show'])
                ->middleware('permission:meetings.view')
                ->name('show');

            Route::get('/{meeting}/edit', [MeetingController::class, 'edit'])
                ->middleware('permission:meetings.manage')
                ->name('edit');

            Route::put('/{meeting}', [MeetingController::class, 'update'])
                ->middleware('permission:meetings.manage')
                ->name('update');

            Route::post('/{meeting}/cancel', [MeetingController::class, 'cancel'])
                ->middleware('permission:meetings.manage')
                ->name('cancel');

            Route::post('/{meeting}/excuses', [MeetingController::class, 'storeExcuse'])
                ->middleware('permission:meetings.excuses.manage')
                ->name('excuses.store');
        });

    Route::get('/finance/overview', [FinancialOverviewController::class, 'index'])
            ->middleware('permission:finance.overview.view')
            ->name('finance.overview');

    Route::get('/reports/delivery-services', [DeliveryServicesReportController::class, 'index'])
        ->middleware('permission:reports.delivery-services')
        ->name('reports.delivery-services');

    // Supplier Management Routes
    Route::prefix('suppliers')
        ->name('suppliers.')
        ->group(function () {

            Route::get('/', [SupplierController::class, 'index'])
                ->middleware('permission:suppliers.view')
                ->name('index');

            Route::get('/{user}', [SupplierController::class, 'show'])
                ->middleware('permission:suppliers.view')
                ->name('show');

            Route::put('/{user}/supplier-type', [SupplierTypeController::class, 'update'])
                ->middleware('permission:suppliers.approve')
                ->name('supplier-type.update');

            Route::put('/{user}/company-classification', [SupplierClassificationController::class, 'update'])
                ->middleware('permission:suppliers.approve')
                ->name('company-classification.update');

            Route::post('/{user}/approve', [SupplierApprovalController::class, 'approve'])
                ->middleware('permission:suppliers.approve')
                ->name('approve');

            Route::post('/{user}/reject', [SupplierApprovalController::class, 'reject'])
                ->middleware('permission:suppliers.reject')
                ->name('reject');

            Route::post('/{user}/suspend', [SupplierApprovalController::class, 'suspend'])
                ->middleware('permission:suppliers.suspend')
                ->name('suspend');

            Route::post('/{user}/activate', [SupplierApprovalController::class, 'activate'])
                ->middleware('permission:suppliers.approve')
                ->name('activate');

            Route::post('/{user}/delete', [SupplierApprovalController::class, 'delete'])
                ->middleware('permission:suppliers.reject')
                ->name('delete');

            Route::prefix('/{user}/courier-accounts')
                ->name('courier-accounts.')
                ->group(function () {
                    Route::get('/create', [SupplierCourierAccountController::class, 'create'])
                        ->middleware('permission:suppliers.courier_accounts.create')
                        ->name('create');

                    Route::post('/', [SupplierCourierAccountController::class, 'store'])
                        ->middleware('permission:suppliers.courier_accounts.create')
                        ->name('store');

                    Route::get('/{courierAccount}/edit', [SupplierCourierAccountController::class, 'edit'])
                        ->middleware('permission:suppliers.courier_accounts.update')
                        ->name('edit');

                    Route::put('/{courierAccount}', [SupplierCourierAccountController::class, 'update'])
                        ->middleware('permission:suppliers.courier_accounts.update')
                        ->name('update');

                    Route::post('/{courierAccount}/activate', [SupplierCourierAccountController::class, 'activate'])
                        ->middleware('permission:suppliers.courier_accounts.activate')
                        ->name('activate');

                    Route::post('/{courierAccount}/deactivate', [SupplierCourierAccountController::class, 'deactivate'])
                        ->middleware('permission:suppliers.courier_accounts.activate')
                        ->name('deactivate');

                    Route::post('/{courierAccount}/set-default', [SupplierCourierAccountController::class, 'setDefault'])
                        ->middleware('permission:suppliers.courier_accounts.update')
                        ->name('set-default');

                    Route::post('/{courierAccount}/clear-default', [SupplierCourierAccountController::class, 'clearDefault'])
                        ->middleware('permission:suppliers.courier_accounts.update')
                        ->name('clear-default');

                    Route::post('/{courierAccount}/test', [SupplierCourierAccountController::class, 'test'])
                        ->middleware('permission:suppliers.courier_accounts.test')
                        ->name('test');
                });
        });

    Route::prefix('companies')
        ->name('companies.')
        ->middleware('permission:companies.view')
        ->group(function () {

            Route::post(
                '/{company}/bank-accounts',
                [CompanyBankAccountController::class, 'store']
            )
                ->middleware('permission:companies.update')
                ->name('bank-accounts.store');

            Route::put(
                '/bank-accounts/{bankAccount}',
                [CompanyBankAccountController::class, 'update']
            )
                ->middleware('permission:companies.update')
                ->name('bank-accounts.update');

            Route::delete(
                '/bank-accounts/{bankAccount}',
                [CompanyBankAccountController::class, 'destroy']
            )
                ->middleware('permission:companies.update')
                ->name('bank-accounts.destroy');
        });

    Route::get('/orders', [OrderController::class, 'index'])
        ->middleware('permission:orders.view')
        ->name('orders.index');

    Route::prefix('orders/payment-reviews')
        ->name('orders.payment-reviews.')
        ->group(function () {
            Route::get('/', [OrderPaymentReviewController::class, 'index'])
                ->middleware('permission:orders.payment.review')
                ->name('index');

            Route::get('/{submission}', [OrderPaymentReviewController::class, 'show'])
                ->middleware('permission:orders.payment.review')
                ->name('show');

            Route::post('/{submission}/approve', [OrderPaymentReviewController::class, 'approve'])
                ->middleware('permission:orders.payment.approve')
                ->name('approve');

            Route::post('/{submission}/reject', [OrderPaymentReviewController::class, 'reject'])
                ->middleware('permission:orders.payment.reject')
                ->name('reject');
        });

    /*
    | Phase 2B — Courier Payment Update (upload + read-only preview) + Settlement UI shells.
    */
    Route::get('/payments/courier-update', [CourierPaymentUpdateController::class, 'index'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.update');

    Route::get('/payments/courier-update/template', [CourierPaymentUpdateController::class, 'template'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.template');

    Route::post('/payments/courier-update/file-summary', [CourierPaymentUpdateController::class, 'fileSummary'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.file-summary');

    Route::post('/payments/courier-update/preview', [CourierPaymentUpdateController::class, 'preview'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.preview');

    Route::get('/payments/courier-update/imports/{import}', [CourierPaymentUpdateController::class, 'show'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.imports.show');

    Route::get('/payments/courier-update/imports/{import}/summary', [CourierPaymentUpdateController::class, 'summary'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.imports.summary');

    Route::get('/payments/courier-update/imports/{import}/original', [CourierPaymentUpdateController::class, 'downloadOriginal'])
        ->middleware('permission:orders.view')
        ->name('payments.courier.imports.original');

    Route::post('/payments/courier-update/imports/{import}/confirm', [CourierPaymentUpdateController::class, 'confirm'])
        ->middleware('permission:orders.bulk-delivery-update')
        ->name('payments.courier.imports.confirm');

    Route::post('/payments/courier-update/imports/{import}/rows/{rowNumber}/apply', [CourierPaymentUpdateController::class, 'apply'])
        ->middleware('permission:orders.bulk-delivery-update')
        ->whereNumber('rowNumber')
        ->name('payments.courier.imports.apply');

    Route::prefix('settlements/suppliers')
        ->middleware('permission:settlements.suppliers.view')
        ->group(function () {
            // Canonical hub + backwards-compatible route name.
            Route::get('/', [SupplierSettlementController::class, 'batches'])
                ->name('settlements.suppliers');

            Route::get('/batches', [SupplierSettlementController::class, 'batches'])
                ->name('settlements.suppliers.batches');

            Route::get('/daily-generation', [SupplierDailySettlementGenerationController::class, 'show'])
                ->middleware('permission:settlements.suppliers.generate')
                ->name('settlements.suppliers.daily-generation');

            Route::post('/daily-generation', [SupplierDailySettlementGenerationController::class, 'store'])
                ->middleware('permission:settlements.suppliers.generate')
                ->name('settlements.suppliers.daily-generation.run');

            // Former mock preview deep link — keep name for backwards compatibility.
            Route::get('/batches/preview', static fn () => redirect()->route('settlements.suppliers.batches'))
                ->name('settlements.suppliers.batches.preview');

            Route::post('/batches/preview', [SupplierSettlementController::class, 'previewGeneration'])
                ->middleware('permission:settlements.suppliers.generate')
                ->name('settlements.suppliers.batches.preview.run');

            Route::post('/batches/generate', [SupplierSettlementController::class, 'generate'])
                ->middleware('permission:settlements.suppliers.generate')
                ->name('settlements.suppliers.batches.generate');

            Route::post('/batches/generate-eligible', [SupplierSettlementController::class, 'generateEligible'])
                ->middleware('permission:settlements.suppliers.generate')
                ->name('settlements.suppliers.batches.generate-eligible');

            Route::get('/batches/{batch}/print', [SupplierSettlementController::class, 'printBatch'])
                ->name('settlements.suppliers.batches.print');

            Route::get('/batches/{batch}/suppliers/{company}', [SupplierSettlementController::class, 'showBatchSupplier'])
                ->name('settlements.suppliers.batches.suppliers.show');

            Route::get('/batches/{batch}/suppliers/{company}/invoices/{invoice}/print', [SupplierSettlementController::class, 'printSupplierInvoice'])
                ->name('settlements.suppliers.batches.suppliers.invoices.print');

            Route::get('/batches/{batch}/suppliers/{company}/invoices/{invoice}/pdf', [SupplierSettlementController::class, 'downloadSupplierInvoicePdf'])
                ->name('settlements.suppliers.batches.suppliers.invoices.pdf');

            Route::post('/batches/{batch}/suppliers/{company}/invoices/{invoice}/payments', [SupplierSettlementController::class, 'recordPayment'])
                ->middleware('permission:settlements.suppliers.payments.record')
                ->name('settlements.suppliers.batches.suppliers.invoices.payments.record');

            Route::post('/batches/{batch}/settle', [SupplierSettlementController::class, 'settleBatch'])
                ->middleware('permission:settlements.suppliers.payments.record')
                ->name('settlements.suppliers.batches.settle');

            Route::get('/batches/{batch}/exports/{export}/download', [SupplierSettlementController::class, 'downloadBatchExport'])
                ->name('settlements.suppliers.batches.exports.download');

            Route::post('/batches/{batch}/lock', [SupplierSettlementController::class, 'lockBatch'])
                ->middleware('permission:settlements.suppliers.lock')
                ->name('settlements.suppliers.batches.lock');

            Route::post('/batches/{batch}/bank-exports/prepare', [SupplierSettlementController::class, 'prepareBankExport'])
                ->middleware('permission:settlements.suppliers.bank_exports.prepare')
                ->name('settlements.suppliers.batches.bank-exports.prepare');

            Route::get('/batches/{batch}', [SupplierSettlementController::class, 'showBatch'])
                ->name('settlements.suppliers.batches.show');

            // Kept for backwards-compatible deep links; removed from primary navigation.
            Route::get('/bank-accounts', [SupplierSettlementController::class, 'bankAccounts'])
                ->name('settlements.suppliers.bank-accounts');

            Route::get('/bank-exports', [SupplierSettlementController::class, 'bankExports'])
                ->name('settlements.suppliers.bank-exports');

            Route::get('/bank-exports/{export}', [SupplierSettlementController::class, 'showBankExport'])
                ->name('settlements.suppliers.bank-exports.show');

            Route::get('/payments', [SupplierSettlementController::class, 'payments'])
                ->name('settlements.suppliers.payments');

            Route::get('/payments/{payment}', [SupplierSettlementController::class, 'showPayment'])
                ->name('settlements.suppliers.payments.show');
        });

    Route::middleware('permission:settlements.resellers.view')
        ->prefix('settlements/resellers')
        ->group(function () {
            Route::get('/', [ResellerSettlementController::class, 'batches'])
                ->name('settlements.resellers');

            Route::get('/batches', [ResellerSettlementController::class, 'batches'])
                ->name('settlements.resellers.batches');

            Route::get('/daily-generation', [ResellerDailySettlementGenerationController::class, 'show'])
                ->middleware('permission:settlements.resellers.generate')
                ->name('settlements.resellers.daily-generation');

            Route::post('/daily-generation', [ResellerDailySettlementGenerationController::class, 'store'])
                ->middleware('permission:settlements.resellers.generate')
                ->name('settlements.resellers.daily-generation.run');

            Route::post('/batches/preview', [ResellerSettlementController::class, 'previewGeneration'])
                ->middleware('permission:settlements.resellers.generate')
                ->name('settlements.resellers.batches.preview.run');

            Route::post('/batches/generate', [ResellerSettlementController::class, 'generate'])
                ->middleware('permission:settlements.resellers.generate')
                ->name('settlements.resellers.batches.generate');

            Route::post('/batches/generate-plus', [ResellerSettlementController::class, 'generatePlus'])
                ->middleware('permission:settlements.resellers.generate')
                ->name('settlements.resellers.batches.generate-plus');

            Route::post('/batches/generate-minus', [ResellerSettlementController::class, 'generateMinus'])
                ->middleware('permission:settlements.resellers.generate')
                ->name('settlements.resellers.batches.generate-minus');

            Route::get('/batches/{batch}', [ResellerSettlementController::class, 'showBatch'])
                ->name('settlements.resellers.batches.show');

            Route::get('/batches/{batch}/print', [ResellerSettlementController::class, 'printBatch'])
                ->name('settlements.resellers.batches.print');

            Route::post('/batches/{batch}/lock', [ResellerSettlementController::class, 'lockBatch'])
                ->middleware('permission:settlements.resellers.lock')
                ->name('settlements.resellers.batches.lock');

            Route::post('/batches/{batch}/settle', [ResellerSettlementController::class, 'settleBatch'])
                ->middleware('permission:settlements.resellers.payments.record')
                ->name('settlements.resellers.batches.settle');

            Route::get('/batches/{batch}/invoices/{invoice}', [ResellerSettlementController::class, 'showInvoice'])
                ->name('settlements.resellers.batches.invoices.show');

            Route::get('/batches/{batch}/invoices/{invoice}/print', [ResellerSettlementController::class, 'printInvoice'])
                ->name('settlements.resellers.batches.invoices.print');

            Route::get('/batches/{batch}/invoices/{invoice}/pdf', [ResellerSettlementController::class, 'downloadInvoicePdf'])
                ->name('settlements.resellers.batches.invoices.pdf');

            Route::post('/batches/{batch}/invoices/{invoice}/payments', [ResellerSettlementController::class, 'recordPayment'])
                ->middleware('permission:settlements.resellers.payments.record')
                ->name('settlements.resellers.batches.invoices.payments.record');

            Route::get('/payments', [ResellerSettlementController::class, 'payments'])
                ->name('settlements.resellers.payments');

            Route::get('/payments/{payment}', [ResellerSettlementController::class, 'showPayment'])
                ->name('settlements.resellers.payments.show');
        });

    Route::middleware('permission:settlements.introducer_bonus.view')
        ->prefix('settlements/introducer-bonus')
        ->group(function () {
            Route::get('/', [IntroducerBonusSettlementController::class, 'index'])
                ->name('settlements.introducer-bonus');

            Route::get('/batches', [IntroducerBonusSettlementController::class, 'index'])
                ->name('settlements.introducer-bonus.batches');

            Route::get('/resellers/{resellerUuid}', [IntroducerBonusSettlementController::class, 'showReseller'])
                ->name('settlements.introducer-bonus.resellers.show');

            Route::get('/monthly-generation', [IntroducerBonusMonthlyGenerationController::class, 'show'])
                ->middleware('permission:settlements.introducer_bonus.generate')
                ->name('settlements.introducer-bonus.monthly-generation');

            Route::post('/monthly-generation', [IntroducerBonusMonthlyGenerationController::class, 'store'])
                ->middleware('permission:settlements.introducer_bonus.generate')
                ->name('settlements.introducer-bonus.monthly-generation.run');

            Route::match(['GET', 'POST'], '/batches/preview', [IntroducerBonusSettlementController::class, 'preview'])
                ->middleware('permission:settlements.introducer_bonus.generate')
                ->name('settlements.introducer-bonus.batches.preview');

            Route::post('/batches/generate', [IntroducerBonusSettlementController::class, 'generate'])
                ->middleware('permission:settlements.introducer_bonus.generate')
                ->name('settlements.introducer-bonus.batches.generate');

            Route::get('/batches/{batch}', [IntroducerBonusSettlementController::class, 'show'])
                ->name('settlements.introducer-bonus.batches.show');

            Route::post('/batches/{batch}/rebuild', [IntroducerBonusSettlementController::class, 'rebuild'])
                ->middleware('permission:settlements.introducer_bonus.generate')
                ->name('settlements.introducer-bonus.batches.rebuild');

            Route::post('/batches/{batch}/payment', [IntroducerBonusSettlementController::class, 'recordPayment'])
                ->middleware('permission:settlements.introducer_bonus.payments.record')
                ->name('settlements.introducer-bonus.batches.payment');
        });

    Route::get('/settlements/resellers/plus-report', [ResellerPlusReportController::class, 'index'])
        ->middleware('permission:settlements.resellers.view')
        ->name('settlements.resellers.plus-report');

    Route::get('/settlements/resellers/minus-report', [ResellerMinusReportController::class, 'index'])
        ->middleware('permission:settlements.resellers.payments.view')
        ->name('settlements.resellers.minus-report');

    Route::prefix('product-categories')
        ->name('product-categories.')
        ->group(function () {
            Route::get('/', [ProductCategoryController::class, 'index'])
                ->middleware('permission:product_categories.view')
                ->name('index');

            Route::post('/', [ProductCategoryController::class, 'store'])
                ->middleware('permission:product_categories.create')
                ->name('store');

            Route::put('/{productCategory}', [ProductCategoryController::class, 'update'])
                ->middleware('permission:product_categories.update')
                ->name('update');

            Route::delete('/{productCategory}', [ProductCategoryController::class, 'destroy'])
                ->middleware('permission:product_categories.delete')
                ->name('destroy');

            Route::post('/{productCategory}/activate', [ProductCategoryController::class, 'activate'])
                ->middleware('permission:product_categories.update')
                ->name('activate');

            Route::post('/{productCategory}/deactivate', [ProductCategoryController::class, 'deactivate'])
                ->middleware('permission:product_categories.update')
                ->name('deactivate');
        });

    Route::prefix('products')
        ->name('products.')
        ->group(function () {
            Route::get('/', [ProductController::class, 'index'])
                ->middleware('permission:products.view')
                ->name('index');

            Route::get('/list', [ProductController::class, 'index'])
                ->middleware('permission:products.view')
                ->name('list');

            Route::get('/barcode-test-sheet', [SupplierBarcodeTestSheetController::class, 'index'])
                ->middleware('permission:products.view')
                ->name('barcode-test-sheet');

            Route::get('/barcode-test-sheet/suppliers', [SupplierBarcodeTestSheetController::class, 'suppliers'])
                ->middleware('permission:products.view')
                ->name('barcode-test-sheet.suppliers');

            Route::get('/barcode-test-sheet/barcodes', [SupplierBarcodeTestSheetController::class, 'barcodes'])
                ->middleware('permission:products.view')
                ->name('barcode-test-sheet.barcodes');

            Route::prefix('approvals')
                ->name('approvals.')
                ->group(function () {
                    Route::get('/', [ProductApprovalController::class, 'index'])
                        ->middleware('permission:products.review')
                        ->name('index');

                    Route::get('/{product}', [ProductApprovalController::class, 'show'])
                        ->middleware('permission:products.review')
                        ->name('show');

                    Route::post('/{product}/approve', [ProductApprovalController::class, 'approve'])
                        ->middleware('permission:products.approve')
                        ->name('approve');

                    Route::post('/{product}/reject', [ProductApprovalController::class, 'reject'])
                        ->middleware('permission:products.reject')
                        ->name('reject');
                });

            Route::get('/{product}', [ProductController::class, 'show'])
                ->middleware('permission:products.view')
                ->name('show');

            Route::get('/{product}/details', [ProductController::class, 'show'])
                ->middleware('permission:products.view')
                ->name('details');

            Route::get('/{product}/edit', [ProductController::class, 'edit'])
                ->middleware('permission:products.update')
                ->name('edit');

            Route::put('/{product}', [ProductController::class, 'update'])
                ->middleware('permission:products.update')
                ->name('update');

            Route::delete('/{product}', [ProductController::class, 'destroy'])
                ->middleware('permission:products.delete')
                ->name('destroy');

            Route::post('/{product}/deactivate', [ProductController::class, 'deactivate'])
                ->middleware('permission:products.update')
                ->name('deactivate');

            Route::post('/{product}/activate', [ProductController::class, 'activate'])
                ->middleware('permission:products.update')
                ->name('activate');
        });

    Route::prefix('stock')
        ->name('stock.')
        ->group(function () {
            Route::get('/', [StockController::class, 'index'])
                ->middleware('permission:stock.view')
                ->name('index');
        });

    Route::get('/files/{uuid}/thumbnail/{size?}', [FileProxyController::class, 'thumbnail'])
        ->where([
            'uuid' => '[A-Za-z0-9]+',
            'size' => 'sm|md|lg',
        ])
        ->name('files.thumbnail');

    Route::get('/files/{uuid}/view', [FileProxyController::class, 'view'])
        ->where('uuid', '[A-Za-z0-9]+')
        ->name('files.view');

    Route::get('/files/{uuid}/download', [FileProxyController::class, 'download'])
        ->where('uuid', '[A-Za-z0-9]+')
        ->name('files.download');

    Route::prefix('team-structure')
        ->middleware('permission:team.structure.view')
        ->group(function () {
            Route::get('/', [TeamTreeController::class, 'index'])
                ->name('team.structure');

            Route::get('/root', [TeamTreeController::class, 'root'])
                ->name('team.structure.root');

            Route::get('/search', [TeamTreeController::class, 'search'])
                ->name('team.structure.search');

            Route::get('/nodes/{user}/children', [TeamTreeController::class, 'children'])
                ->name('team.structure.children');

            Route::get('/nodes/{user}/path', [TeamTreeController::class, 'path'])
                ->name('team.structure.path');
        });

    Route::prefix('employees')->group(function () {
        Route::get('/', [EmployeeUiController::class, 'index'])
            ->middleware('permission:employees.view')
            ->name('ui.employees.index');

        Route::get('/create', [EmployeeUiController::class, 'create'])
            ->middleware('permission:employees.create')
            ->name('ui.employees.create');

        Route::post('/', [EmployeeUiController::class, 'store'])
            ->middleware('permission:employees.create')
            ->name('ui.employees.store');

        Route::get('/{employee}', [EmployeeUiController::class, 'show'])
            ->middleware('permission:employees.view')
            ->where('employee', '[A-Za-z0-9-]+')
            ->name('ui.employees.show');

        Route::get('/{employee}/edit', [EmployeeUiController::class, 'edit'])
            ->middleware('permission:employees.update')
            ->where('employee', '[A-Za-z0-9-]+')
            ->name('ui.employees.edit');

        Route::match(['put', 'patch'], '/{employee}', [EmployeeUiController::class, 'update'])
            ->middleware('permission:employees.update')
            ->where('employee', '[A-Za-z0-9-]+')
            ->name('ui.employees.update');

        Route::post('/{employee}/activate', [EmployeeUiController::class, 'activate'])
            ->middleware('permission:employees.activate')
            ->where('employee', '[A-Za-z0-9-]+')
            ->name('ui.employees.activate');

        Route::post('/{employee}/deactivate', [EmployeeUiController::class, 'deactivate'])
            ->middleware('permission:employees.deactivate')
            ->where('employee', '[A-Za-z0-9-]+')
            ->name('ui.employees.deactivate');

        Route::post('/{employee}/permissions', [EmployeeUiController::class, 'updatePermissions'])
            ->middleware('permission:employees.permissions.update')
            ->where('employee', '[A-Za-z0-9-]+')
            ->name('ui.employees.permissions.update');
    });

    // Courier User Management (Admin only)
    Route::prefix('courier-users')->group(function () {
        Route::get('/', [CourierUserController::class, 'index'])
            ->middleware('permission:courier_users.view')
            ->name('ui.courier-users.index');

        Route::get('/create', [CourierUserController::class, 'create'])
            ->middleware('permission:courier_users.create')
            ->name('ui.courier-users.create');

        Route::post('/', [CourierUserController::class, 'store'])
            ->middleware('permission:courier_users.create')
            ->name('ui.courier-users.store');

        Route::get('/{courierUser}/edit', [CourierUserController::class, 'edit'])
            ->middleware('permission:courier_users.update')
            ->where('courierUser', '[A-Za-z0-9-]+')
            ->name('ui.courier-users.edit');

        Route::match(['put', 'patch'], '/{courierUser}', [CourierUserController::class, 'update'])
            ->middleware('permission:courier_users.update')
            ->where('courierUser', '[A-Za-z0-9-]+')
            ->name('ui.courier-users.update');

        Route::post('/{courierUser}/activate', [CourierUserController::class, 'activate'])
            ->middleware('permission:courier_users.activate')
            ->where('courierUser', '[A-Za-z0-9-]+')
            ->name('ui.courier-users.activate');

        Route::post('/{courierUser}/deactivate', [CourierUserController::class, 'deactivate'])
            ->middleware('permission:courier_users.deactivate')
            ->where('courierUser', '[A-Za-z0-9-]+')
            ->name('ui.courier-users.deactivate');

        Route::post('/{courierUser}/reset-password', [CourierUserController::class, 'resetPassword'])
            ->middleware('permission:courier_users.update')
            ->where('courierUser', '[A-Za-z0-9-]+')
            ->name('ui.courier-users.reset-password');
    });

    // Courier Tickets Dashboard & Investigation
    Route::prefix('courier-tickets')->name('courier-tickets.')->group(function () {
        Route::get('/', [CourierTicketController::class, 'index'])
            ->middleware('permission:courier_tickets.view|courier_tickets.admin.view')
            ->name('index');

        Route::get('/{ticket}', [CourierTicketController::class, 'show'])
            ->middleware('permission:courier_tickets.view|courier_tickets.admin.view')
            ->where('ticket', '[A-Za-z0-9-]+')
            ->name('show');

        Route::post('/{ticket}/start-investigation', [CourierTicketController::class, 'startInvestigation'])
            ->middleware('permission:courier_tickets.update')
            ->where('ticket', '[A-Za-z0-9-]+')
            ->name('start-investigation');

        Route::post('/{ticket}/comments', [CourierTicketController::class, 'storeComment'])
            ->middleware('permission:courier_tickets.update')
            ->where('ticket', '[A-Za-z0-9-]+')
            ->name('comments.store');

        Route::post('/{ticket}/propose-resolution', [CourierTicketController::class, 'proposeResolution'])
            ->middleware('permission:courier_tickets.resolve')
            ->where('ticket', '[A-Za-z0-9-]+')
            ->name('propose-resolution');

        Route::post('/{ticket}/admin-close', [CourierTicketController::class, 'adminClose'])
            ->middleware('permission:courier_tickets.admin.close')
            ->where('ticket', '[A-Za-z0-9-]+')
            ->name('admin-close');

        Route::get('/{ticket}/attachments/{attachment}', [CourierTicketController::class, 'showAttachment'])
            ->middleware('permission:courier_tickets.view|courier_tickets.admin.view')
            ->where(['ticket' => '[A-Za-z0-9-]+', 'attachment' => '[A-Za-z0-9-]+'])
            ->name('attachments.show');
    });
});
