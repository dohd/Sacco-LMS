<?php

use App\Http\Controllers\AccountingPeriods\AccountingPeriodsController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MemberCredentialSetupController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\Memberships\MemberKycController;
use App\Http\Controllers\Memberships\MemberExitRequestsController;
use App\Http\Controllers\ChartOfAccounts\ChartOfAccountsController;
use App\Http\Controllers\ConfigController;
use App\Http\Controllers\Documents\DocumentsController;
use App\Http\Controllers\Dividends\DividendAllocationsController;
use App\Http\Controllers\Dividends\DividendDeductionsController;
use App\Http\Controllers\Dividends\DividendRunsController;
use App\Http\Controllers\PilotImports\PilotImportsController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\JournalEntries\JournalEntriesController;
use App\Http\Controllers\LoanApplications\LoanApplicationsController;
use App\Http\Controllers\LoanDisbursements\LoanDisbursementsController;
use App\Http\Controllers\LoanProducts\LoanProductsController;
use App\Http\Controllers\LoanRepayments\LoanRepaymentsController;
use App\Http\Controllers\LoanRepaymentSchedules\LoanRepaymentSchedulesController;
use App\Http\Controllers\Loans\LoansController;
use App\Http\Controllers\Memberships\MembershipsController;
use App\Http\Controllers\Reports\ReportsController;
use App\Http\Controllers\Nominations\NominationsController;
use App\Http\Controllers\SavingsAccounts\SavingsAccountsController;
use App\Http\Controllers\SavingsProducts\SavingsProductsController;
use App\Http\Controllers\SavingsTransactions\SavingsTransactionsController;
use App\Http\Controllers\SavingsWithdrawals\SavingsWithdrawalsController;
use App\Http\Controllers\ShareAccounts\ShareAccountsController;
use App\Http\Controllers\ShareProducts\ShareProductsController;
use App\Http\Controllers\ShareTransactions\ShareTransactionsController;
use App\Http\Controllers\Users\UsersController;
use App\Http\Controllers\SelectOptionsController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Authentication
Auth::routes(['reset' => false]);
Route::middleware('guest')->group(function () {
    Route::get('forgot-password', [PasswordRecoveryController::class, 'showLinkRequestForm'])->name('password.request');
    Route::post('forgot-password', [PasswordRecoveryController::class, 'sendResetLinkEmail'])->middleware('throttle:6,1')->name('password.email');
    Route::get('reset-password/{token}', [PasswordRecoveryController::class, 'showResetForm'])->name('password.reset');
    Route::post('reset-password', [PasswordRecoveryController::class, 'reset'])->name('password.update');
});

Route::get('/', [LoginController::class, 'index']);
Route::get('logout', [LoginController::class, 'logout']);
Route::middleware('auth')->group(function () {
    Route::get('member/complete-setup', [MemberCredentialSetupController::class, 'show'])->name('member.credentials.show');
    Route::post('member/complete-setup', [MemberCredentialSetupController::class, 'update'])->name('member.credentials.update');
    Route::get('member/kyc', [MemberKycController::class, 'show'])->name('member.kyc.show');
    Route::post('member/kyc', [MemberKycController::class, 'store'])->name('member.kyc.store');
    Route::get('member/kyc-pending', [MemberKycController::class, 'pending'])->name('member.kyc.pending');
});

Route::group(['middleware' => ['auth', 'member.credentials']], function() {
    Route::get('select-options/{type}', SelectOptionsController::class)->name('select_options');
    // Dashboard
    Route::get('dashboard', [HomeController::class, 'index'])->name('home');

    // Private documents (authorised per record)
    Route::get('documents', [DocumentsController::class, 'show'])->name('documents.show');

    // MVP operational and financial reports.
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('trial-balance', [ReportsController::class, 'trialBalance'])->name('trial_balance');
        Route::get('daily-transactions', [ReportsController::class, 'dailyTransactionLog'])->name('daily_transactions');
        Route::get('balance-sheet', [ReportsController::class, 'balanceSheet'])->name('balance_sheet');
        Route::get('member-statement', [ReportsController::class, 'memberStatement'])->name('member_statement');
        Route::get('member-listing', [ReportsController::class, 'memberListing'])->name('member_listing');
        Route::get('savings-summary', [ReportsController::class, 'savingsSummary'])->name('savings_summary');
        Route::get('loan-disbursals', [ReportsController::class, 'loanDisbursals'])->name('loan_disbursals');
        Route::get('loan-aging', [ReportsController::class, 'loanAging'])->name('loan_aging');
        Route::get('repayment-schedule-vs-actual', [ReportsController::class, 'repaymentScheduleVsActual'])->name('repayment_vs_actual');
    });

    // Pilot data is validated against existing members and products before load.
    Route::get('pilot-imports', [PilotImportsController::class, 'index'])->name('pilot_imports.index');
    Route::get('pilot-imports/template', [PilotImportsController::class, 'template'])->name('pilot_imports.template');
    Route::post('pilot-imports/preview', [PilotImportsController::class, 'preview'])->name('pilot_imports.preview');
    Route::post('pilot-imports/commit', [PilotImportsController::class, 'commit'])->name('pilot_imports.commit');

    // Memberships
    Route::patch('memberships/approve/{membership}', [MembershipsController::class, 'approve'])->name('memberships.approve');
    Route::patch('memberships/reject/{membership}', [MembershipsController::class, 'reject'])->name('memberships.reject');
    Route::patch('memberships/review/{membership}', [MembershipsController::class, 'review'])->name('memberships.review');
    Route::patch('memberships/{membership}/verify-kyc', [MembershipsController::class, 'verifyKyc'])->name('memberships.verify_kyc');
    Route::delete('memberships/{membership}/documents/{field}', [MembershipsController::class, 'detachDocument'])->name('memberships.documents.detach');
    Route::resource('memberships', MembershipsController::class);

    Route::get('member-exits', [MemberExitRequestsController::class, 'index'])->name('member_exits.index');
    Route::get('member-exits/create', [MemberExitRequestsController::class, 'create'])->name('member_exits.create');
    Route::post('member-exits', [MemberExitRequestsController::class, 'store'])->name('member_exits.store');
    Route::get('member-exits/{memberExit}', [MemberExitRequestsController::class, 'show'])->name('member_exits.show');
    Route::post('member-exits/{memberExit}/clear', [MemberExitRequestsController::class, 'clear'])->name('member_exits.clear');
    Route::post('member-exits/{memberExit}/approve', [MemberExitRequestsController::class, 'approve'])->name('member_exits.approve');
    Route::post('member-exits/{memberExit}/reject', [MemberExitRequestsController::class, 'reject'])->name('member_exits.reject');

    Route::patch('nominations/approve/{nomination}', [NominationsController::class, 'approve'])->name('nominations.approve');
    Route::patch('nominations/reject/{nomination}', [NominationsController::class, 'reject'])->name('nominations.reject');
    Route::resource('nominations', NominationsController::class);


    // Loans
    Route::patch('loan_products/status/{loanProduct}', [LoanProductsController::class, 'status'])->name('loan_products.status');
    Route::resource('loan_products', LoanProductsController::class);

    Route::get('loan_guarantors', [\App\Http\Controllers\LoanGuarantors\LoanGuarantorsController::class, 'index'])->name('loan_guarantors.index');
    Route::patch('loan_applications/{application}/approve', [LoanApplicationsController::class, 'approve'])->name('loan_applications.approve');
    Route::get('loan_applications/top-up-quote', [LoanApplicationsController::class, 'topUpQuote'])->name('loan_applications.top_up_quote');
    Route::patch('loan_applications/{application}/workflow', [LoanApplicationsController::class, 'workflow'])->name('loan_applications.workflow');
    Route::patch('loan_applications/{application}/guarantors/{guarantor}/consent', [LoanApplicationsController::class, 'recordGuarantorConsent'])->name('loan_applications.guarantor_consent');
    Route::post('loan_applications/{application}/guarantors/{guarantor}/replace', [LoanApplicationsController::class, 'replaceGuarantor'])->name('loan_applications.guarantor_replace');
    Route::patch('loan_applications/{application}/verify-security', [LoanApplicationsController::class, 'verifySecurity'])->name('loan_applications.verify_security');
    Route::resource('loan_applications', LoanApplicationsController::class)->parameters(['loan_applications' => 'application']);

    Route::post('loans/{loan}/guarantors/{guarantor}/invoke', [LoansController::class, 'invokeGuarantee'])->name('loans.guarantors.invoke');
    Route::post('loans/{loan}/write-off', [LoansController::class, 'writeOff'])->name('loans.write_off');
    Route::post('loans/{loan}/restructure', [LoansController::class, 'restructure'])->name('loans.restructure');
    Route::get('loan-restructures/{restructure}', [LoansController::class, 'showRestructure'])->name('loan_restructures.show');
    Route::resource('loans', LoansController::class);

    Route::post('loan_disbursements/reverse/{id}', [LoanDisbursementsController::class, 'reverse'])->name('loan_disbursements.reverse');
    Route::post('loan_disbursements/process/{id}', [LoanDisbursementsController::class, 'process'])->name('loan_disbursements.process');
    Route::post('loan_disbursements/approve/{id}', [LoanDisbursementsController::class, 'approve'])->name('loan_disbursements.approve');
    Route::post('loan_disbursements/submit_for_approval/{id}', [LoanDisbursementsController::class, 'submit'])->name('loan_disbursements.submit');
    Route::resource('loan_disbursements', LoanDisbursementsController::class);

    Route::resource('loan_repayment_schedules', LoanRepaymentSchedulesController::class);

    Route::post('loan_repayments/reverse/{id}', [LoanRepaymentsController::class, 'reverse'])->name('loan_repayments.reverse');
    Route::post('loan_repayments/confirm/{id}', [LoanRepaymentsController::class, 'confirm'])->name('loan_repayments.confirm');
    Route::get('loan_repayments/early-settlement-quote', [LoanRepaymentsController::class, 'earlySettlementQuote'])->name('loan_repayments.early_settlement_quote');
    Route::get('loan_repayments/overpayment-quote', [LoanRepaymentsController::class, 'overpaymentQuote'])->name('loan_repayments.overpayment_quote');
    Route::resource('loan_repayments', LoanRepaymentsController::class);

    // Savings
    Route::resource('savings_products', SavingsProductsController::class);
    Route::post('savings_accounts/{savingsAccount}/transition', [SavingsAccountsController::class, 'transition'])->name('savings_accounts.transition');
    Route::resource('savings_accounts', SavingsAccountsController::class);

    Route::post('savings_transactions/confirm/{id}', [SavingsTransactionsController::class, 'confirm'])->name('savings_transactions.confirm');
    Route::post('savings_transactions/reverse/{id}', [SavingsTransactionsController::class, 'reverse'])->name('savings_transactions.reverse');
    Route::resource('savings_transactions', SavingsTransactionsController::class);

    Route::post('savings_withdrawals/reject/{id}', [SavingsWithdrawalsController::class, 'reject'])->name('savings_withdrawals.reject');
    Route::post('savings_withdrawals/pay/{id}', [SavingsWithdrawalsController::class, 'pay'])->name('savings_withdrawals.pay');
    Route::post('savings_withdrawals/approve/{id}', [SavingsWithdrawalsController::class, 'approve'])->name('savings_withdrawals.approve');
    Route::resource('savings_withdrawals', SavingsWithdrawalsController::class);

    // Accounting
    Route::post('accounting_periods/lock/{id}', [AccountingPeriodsController::class, 'lock'])->name('accounting_periods.lock');
    Route::post('accounting_periods/close/{id}', [AccountingPeriodsController::class, 'close'])->name('accounting_periods.close');
    Route::resource('accounting_periods', AccountingPeriodsController::class);

    Route::get('chart_of_accounts/parent_accounts', [ChartOfAccountsController::class, 'getParentAccounts'])->name('chart_of_accounts.parent_accounts');
    Route::get('chart_of_accounts/account_code', [ChartOfAccountsController::class, 'getAccountCode'])->name('chart_of_accounts.account_code');
    Route::resource('chart_of_accounts', ChartOfAccountsController::class);

    Route::patch('journal_entries/{id}/post', [JournalEntriesController::class, 'post'])->name('journal_entries.post');
    Route::post('journal_entries/{id}/reverse', [JournalEntriesController::class, 'reverse'])->name('journal_entries.reverse');
    Route::resource('journal_entries', JournalEntriesController::class);

    // Shares
    Route::post('share_products/toggle_status/{id}', [ShareProductsController::class, 'toggleStatus'])->name('share_products.toggle_status');
    Route::resource('share_products', ShareProductsController::class);

    Route::post('share_accounts/close/{id}', [ShareAccountsController::class, 'close'])->name('share_accounts.close');
    Route::post('share_accounts/{id}/transition', [ShareAccountsController::class, 'transition'])->name('share_accounts.transition');
    Route::resource('share_accounts', ShareAccountsController::class);

    Route::post('share_transactions/confirm/{id}', [ShareTransactionsController::class, 'confirm'])->name('share_transactions.confirm');
    Route::post('share_transactions/reverse/{id}', [ShareTransactionsController::class, 'reverse'])->name('share_transactions.reverse');
    Route::resource('share_transactions', ShareTransactionsController::class);

    // Dividends
    Route::resource('dividend_runs', DividendRunsController::class);
    Route::post('dividend_runs/{dividend_run}/calculate', [DividendRunsController::class, 'calculate'])->name('dividend_runs.calculate');
    Route::post('dividend_runs/{dividend_run}/approve', [DividendRunsController::class, 'approve'])->name('dividend_runs.approve');
    Route::post('dividend_runs/{dividend_run}/post', [DividendRunsController::class, 'post'])->name('dividend_runs.post');
    Route::post('dividend_runs/{dividend_run}/cancel', [DividendRunsController::class, 'cancel'])->name('dividend_runs.cancel');
    Route::resource('dividend_allocations', DividendAllocationsController::class);
    Route::post('dividend_allocations/{dividend_allocation}/pay', [DividendAllocationsController::class, 'pay'])->name('dividend_allocations.pay');
    Route::post('dividend_allocations/{dividend_allocation}/reverse-payment', [DividendAllocationsController::class, 'reversePayment'])->name('dividend_allocations.reverse_payment');
    Route::resource('dividend_deductions', DividendDeductionsController::class)->except(['show']);

    // User
    Route::post('users/activate/{id}', [UsersController::class, 'activate'])->name('users.activate');
    Route::post('users/deactivate/{id}', [UsersController::class, 'deactivate'])->name('users.deactivate');

    Route::post('users/delete_profile_pic/{user}', [UsersController::class, 'delete_profile_pic'])->name('users.delete_profile_pic');
    Route::post('users/update_active_profile/{user}', [UsersController::class, 'update_active_profile'])->name('users.update_active_profile');
    Route::get('users/active_profile', [UsersController::class, 'active_profile'])->name('users.active_profile');
    Route::resource('users', UsersController::class);

    // Configuration
    Route::get('settings', [ConfigController::class, 'create'])->name('settings.create');
    Route::post('settings/update', [ConfigController::class, 'update'])->name('settings.update');
    Route::get('clear-cache', [ConfigController::class, 'clear_cache'])->name('config.clear_cache');
    Route::get('site-down', [ConfigController::class, 'site_down'])->name('config.site_down');
});
