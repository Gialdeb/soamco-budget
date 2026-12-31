<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BroadcastAuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\FeatureController;
use App\Http\Controllers\Api\V1\PasswordCodeController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PushTokenController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\Shared\AccountController;
use App\Http\Controllers\Api\V1\Shared\AccountInvitationOnboardingController;
use App\Http\Controllers\Api\V1\Shared\AccountReportExportController;
use App\Http\Controllers\Api\V1\Shared\AccountSharingController;
use App\Http\Controllers\Api\V1\Shared\AutomaticPaymentVerificationController;
use App\Http\Controllers\Api\V1\Shared\BankController;
use App\Http\Controllers\Api\V1\Shared\BrandCatalogController;
use App\Http\Controllers\Api\V1\Shared\BudgetPlanningController;
use App\Http\Controllers\Api\V1\Shared\CategoryController;
use App\Http\Controllers\Api\V1\Shared\ChangelogFeedController;
use App\Http\Controllers\Api\V1\Shared\CompoundRecurringEntryController;
use App\Http\Controllers\Api\V1\Shared\ContextualHelpController;
use App\Http\Controllers\Api\V1\Shared\CounterpartyPaymentController;
use App\Http\Controllers\Api\V1\Shared\CreditDebtController;
use App\Http\Controllers\Api\V1\Shared\CreditDebtPaymentController;
use App\Http\Controllers\Api\V1\Shared\EntrySearchController;
use App\Http\Controllers\Api\V1\Shared\ExchangeRateController;
use App\Http\Controllers\Api\V1\Shared\ExportController;
use App\Http\Controllers\Api\V1\Shared\HelpCenterArticleController;
use App\Http\Controllers\Api\V1\Shared\HelpCenterController;
use App\Http\Controllers\Api\V1\Shared\HelpCenterSectionController;
use App\Http\Controllers\Api\V1\Shared\ImpersonationConsentController;
use App\Http\Controllers\Api\V1\Shared\ImportController;
use App\Http\Controllers\Api\V1\Shared\MonthlyRecapController;
use App\Http\Controllers\Api\V1\Shared\MoveTrackedItemMovementsController;
use App\Http\Controllers\Api\V1\Shared\NotificationInboxController;
use App\Http\Controllers\Api\V1\Shared\OnboardingController;
use App\Http\Controllers\Api\V1\Shared\ProfileSettingsController;
use App\Http\Controllers\Api\V1\Shared\RecurringEntryController;
use App\Http\Controllers\Api\V1\Shared\RecurringEntryManualCostController;
use App\Http\Controllers\Api\V1\Shared\RecurringEntryOccurrenceController;
use App\Http\Controllers\Api\V1\Shared\RecurringEntryPriceConditionsController;
use App\Http\Controllers\Api\V1\Shared\RecurringEntryTransactionController;
use App\Http\Controllers\Api\V1\Shared\RecurringPlanRefundController;
use App\Http\Controllers\Api\V1\Shared\ReportController;
use App\Http\Controllers\Api\V1\Shared\SalaryEmploymentController;
use App\Http\Controllers\Api\V1\Shared\SharedCategoryController;
use App\Http\Controllers\Api\V1\Shared\SharedExpenseController;
use App\Http\Controllers\Api\V1\Shared\SharedExpenseSettlementController;
use App\Http\Controllers\Api\V1\Shared\SupportRequestController;
use App\Http\Controllers\Api\V1\Shared\TrackedItemController;
use App\Http\Controllers\Api\V1\Shared\TrackedItemLogoController;
use App\Http\Controllers\Api\V1\Shared\TransactionsController;
use App\Http\Controllers\Api\V1\Shared\TransactionTemplateController;
use App\Http\Controllers\Api\V1\Shared\UserCurrencyController;
use App\Http\Controllers\Api\V1\Shared\UserYearController;
use App\Http\Controllers\Api\V1\TwoFactorController;
use App\Http\Middleware\AnswerWebActionsAsApi;
use App\Http\Middleware\SetApplicationLocaleMiddleware;
use Illuminate\Support\Facades\Route;

/*
| Mobile API. Controllers stay thin: validation, rules and business logic are
| the same classes the web pages use.
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::middleware(SetApplicationLocaleMiddleware::class)->group(function (): void {
        Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1,api-register')->name('register');
        Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('auth/two-factor', [AuthController::class, 'twoFactor'])->middleware('throttle:5,1,api-two-factor')->name('two-factor');
        Route::post('auth/password/code', [PasswordCodeController::class, 'store'])->middleware('throttle:5,1,api-password-code')->name('password.code');
        Route::post('auth/password/reset', [PasswordCodeController::class, 'update'])->middleware('throttle:5,1,api-password-reset')->name('password.reset');
    });

    // Public on the web too.
    Route::middleware([SetApplicationLocaleMiddleware::class, AnswerWebActionsAsApi::class])->group(function (): void {
        Route::get('help-center', [HelpCenterController::class, 'index'])->name('help-center.index');
        Route::get('help-center/sections/{knowledgeSection:slug}', [HelpCenterSectionController::class, 'show'])->name('help-center.sections.show');
        Route::get('help-center/articles/{knowledgeArticle:slug}', [HelpCenterArticleController::class, 'show'])->name('help-center.articles.show');
        Route::get('changelog', [ChangelogFeedController::class, 'index'])->name('changelog.index');
        Route::get('changelog/{versionLabel}', [ChangelogFeedController::class, 'show'])->name('changelog.show');
    });

    Route::get('avatars/{user:uuid}', [ProfileController::class, 'avatar'])->whereUuid('user')->middleware('signed')->name('avatars.show');

    Route::middleware(['auth:sanctum', 'not_banned', SetApplicationLocaleMiddleware::class])->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('logout');
        Route::put('auth/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1,api-password')->name('password.update');
        Route::post('auth/email/verification-code', [EmailVerificationController::class, 'store'])->middleware('throttle:6,1,api-email-code')->name('email.code');
        Route::post('auth/email/verify', [EmailVerificationController::class, 'update'])->middleware('throttle:6,1,api-email-verify')->name('email.verify');
        Route::get('features', FeatureController::class)->name('features');
        Route::middleware('feature.push-notifications')->group(function (): void {
            Route::post('push-tokens', [PushTokenController::class, 'store'])->name('push-tokens.store');
            Route::delete('push-tokens', [PushTokenController::class, 'remove'])->name('push-tokens.destroy');
        });
        Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::delete('profile', [ProfileController::class, 'destroy'])->middleware('throttle:6,1,api-delete-account')->name('profile.destroy');

        Route::post('profile/avatar', [ProfileController::class, 'storeAvatar'])->middleware('throttle:10,1,api-avatar')->name('profile.avatar.store');
        Route::delete('profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
        Route::get('sessions', [SessionController::class, 'index'])->name('sessions.index');
        Route::delete('sessions', [SessionController::class, 'destroyOthers'])->name('sessions.destroy-others');
        Route::delete('sessions/web/{sessionId}', [SessionController::class, 'destroyWeb'])->name('sessions.web.destroy');
        Route::delete('sessions/app/{tokenId}', [SessionController::class, 'destroyApp'])->whereNumber('tokenId')->name('sessions.app.destroy');
        Route::post('broadcasting/auth', BroadcastAuthController::class)->name('broadcasting.auth');

        // Preferences and invitations, open to unverified accounts like the profile.
        Route::middleware(AnswerWebActionsAsApi::class)->group(function (): void {
            Route::get('preferences', [ProfileSettingsController::class, 'preferences'])->name('preferences.show');
            Route::patch('preferences/locale', [ProfileSettingsController::class, 'updateLocale'])->name('preferences.locale');
            Route::get('preferences/notifications', [ProfileSettingsController::class, 'notificationPreferences'])->name('preferences.notifications.show');
            Route::patch('preferences/notifications', [ProfileSettingsController::class, 'updateNotificationPreferences'])->name('preferences.notifications.update');
            Route::get('account-invitations/{accountInvitation}', [AccountInvitationOnboardingController::class, 'show'])->whereUuid('accountInvitation')->name('account-invitations.show');
            Route::post('account-invitations/{accountInvitation}/accept', [AccountInvitationOnboardingController::class, 'acceptAuthenticated'])->whereUuid('accountInvitation')->name('account-invitations.accept');
        });

        // Financial data needs a verified email, as on the web.
        Route::middleware('verified')->group(function (): void {
            Route::get('dashboard', [DashboardController::class, 'show'])->name('dashboard');

            Route::prefix('two-factor')->name('two-factor-settings.')->middleware('throttle:10,1,api-two-factor-settings')->group(function (): void {
                Route::post('/', [TwoFactorController::class, 'store'])->name('store');
                Route::post('confirm', [TwoFactorController::class, 'confirm'])->name('confirm');
                Route::post('recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('recovery-codes');
                Route::delete('/', [TwoFactorController::class, 'destroy'])->name('destroy');
            });

            // The very same actions, requests and rules as the web pages.
            Route::middleware([AnswerWebActionsAsApi::class, 'role:admin|user'])->group(function (): void {
                Route::get('years', [UserYearController::class, 'index'])->name('years.index');
                Route::post('years', [UserYearController::class, 'store'])->name('years.store');
                Route::patch('years/{userYear:uuid}', [UserYearController::class, 'update'])->whereUuid('userYear')->name('years.update');
                Route::patch('years/{userYear:uuid}/activate', [UserYearController::class, 'activate'])->whereUuid('userYear')->name('years.activate');
                Route::delete('years/{userYear:uuid}', [UserYearController::class, 'destroy'])->whereUuid('userYear')->name('years.destroy');
                Route::patch('profile/currency', [UserCurrencyController::class, 'update'])->name('profile.currency');
                Route::get('profile/impersonation-consent', [ImpersonationConsentController::class, 'show'])->name('profile.impersonation-consent.show');
                Route::patch('profile/impersonation-consent', [ImpersonationConsentController::class, 'update'])->name('profile.impersonation-consent.update');
                Route::get('contextual-help', [ContextualHelpController::class, 'index'])->name('contextual-help.index');
                Route::get('onboarding', [OnboardingController::class, 'show'])->name('onboarding.show');
                Route::post('onboarding', [OnboardingController::class, 'update'])->name('onboarding.update');
                Route::get('exchange-rates', [ExchangeRateController::class, 'edit'])->name('exchange-rates.index');
                Route::get('exports', [ExportController::class, 'edit'])->name('exports.index');
                Route::get('exports/download', [ExportController::class, 'download'])->name('exports.download');

                Route::prefix('banks')->name('banks.')->group(function (): void {
                    Route::get('/', [BankController::class, 'index'])->name('index');
                    Route::post('/', [BankController::class, 'store'])->name('store');
                    Route::patch('{userBank:uuid}', [BankController::class, 'update'])->whereUuid('userBank')->name('update');
                    Route::patch('{userBank:uuid}/toggle-active', [BankController::class, 'toggleActive'])->whereUuid('userBank')->name('toggle-active');
                    Route::delete('{userBank:uuid}', [BankController::class, 'destroy'])->whereUuid('userBank')->name('destroy');
                });

                Route::prefix('quick-actions')->name('quick-actions.')->group(function (): void {
                    Route::get('/', [TransactionTemplateController::class, 'index'])->name('index');
                    Route::get('active', [TransactionTemplateController::class, 'active'])->name('active');
                    Route::post('/', [TransactionTemplateController::class, 'store'])->name('store');
                    Route::patch('reorder', [TransactionTemplateController::class, 'reorder'])->name('reorder');
                    Route::patch('{transactionTemplate:uuid}', [TransactionTemplateController::class, 'update'])->whereUuid('transactionTemplate')->name('update');
                    Route::patch('{transactionTemplate:uuid}/toggle-active', [TransactionTemplateController::class, 'toggleActive'])->whereUuid('transactionTemplate')->name('toggle-active');
                    Route::delete('{transactionTemplate:uuid}', [TransactionTemplateController::class, 'destroy'])->whereUuid('transactionTemplate')->name('destroy');
                });

                Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
                Route::post('accounts', [AccountController::class, 'store'])->name('accounts.store');
                Route::patch('accounts/reorder', [AccountController::class, 'reorder'])->name('accounts.reorder');
                Route::patch('accounts/{account:uuid}/set-default', [AccountController::class, 'setDefault'])->whereUuid('account')->name('accounts.set-default');
                Route::patch('accounts/{account:uuid}', [AccountController::class, 'update'])->whereUuid('account')->name('accounts.update');
                Route::patch('accounts/{account:uuid}/toggle-active', [AccountController::class, 'toggleActive'])->whereUuid('account')->name('accounts.toggle-active');
                Route::delete('accounts/{account:uuid}', [AccountController::class, 'destroy'])->whereUuid('account')->name('accounts.destroy');
                Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
                Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
                Route::patch('categories/reorder', [CategoryController::class, 'reorder'])->name('categories.reorder');
                Route::patch('categories/{category:uuid}', [CategoryController::class, 'update'])->whereUuid('category')->name('categories.update');
                Route::patch('categories/{category:uuid}/toggle-active', [CategoryController::class, 'toggleActive'])->whereUuid('category')->name('categories.toggle-active');
                Route::delete('categories/{category:uuid}', [CategoryController::class, 'destroy'])->whereUuid('category')->name('categories.destroy');
                Route::get('tracked-items', [TrackedItemController::class, 'index'])->name('tracked-items.index');
                Route::post('tracked-items', [TrackedItemController::class, 'store'])->name('tracked-items.store');
                Route::patch('tracked-items/{trackedItem:uuid}', [TrackedItemController::class, 'update'])->whereUuid('trackedItem')->name('tracked-items.update');
                Route::patch('tracked-items/{trackedItem:uuid}/toggle-active', [TrackedItemController::class, 'toggleActive'])->whereUuid('trackedItem')->name('tracked-items.toggle-active');
                Route::delete('tracked-items/{trackedItem:uuid}', [TrackedItemController::class, 'destroy'])->whereUuid('trackedItem')->name('tracked-items.destroy');

                Route::prefix('tracked-items/movements')->name('tracked-items.movements.')->group(function (): void {
                    Route::get('options', [MoveTrackedItemMovementsController::class, 'options'])->name('options');
                    Route::get('preview', [MoveTrackedItemMovementsController::class, 'preview'])->name('preview');
                    Route::get('history', [MoveTrackedItemMovementsController::class, 'history'])->name('history');
                    Route::post('/', [MoveTrackedItemMovementsController::class, 'store'])->name('store');
                    Route::post('{uuid}/restore', [MoveTrackedItemMovementsController::class, 'restore'])->whereUuid('uuid')->name('restore');
                });
                Route::get('brands', [BrandCatalogController::class, 'index'])->middleware('throttle:60,1,api-brands')->name('brands.index');
                Route::post('tracked-items/logo-preview', [TrackedItemLogoController::class, 'preview'])->middleware('throttle:20,1,api-logo-preview')->name('tracked-items.logo-preview');
                Route::get('tracked-item-logos/{websiteIdentity:uuid}', [TrackedItemLogoController::class, 'show'])->whereUuid('websiteIdentity')->name('tracked-item-logos.show');

                Route::post('tracked-items/shared/{account:uuid}/materialize-personal', [TrackedItemController::class, 'materialize'])->whereUuid('account')->name('tracked-items.materialize');

                Route::prefix('shared-categories')->name('shared-categories.')->group(function (): void {
                    Route::get('/', [SharedCategoryController::class, 'index'])->name('index');
                    Route::post('{account:uuid}', [SharedCategoryController::class, 'store'])->whereUuid('account')->name('store');
                    Route::post('{account:uuid}/materialize-personal', [SharedCategoryController::class, 'materialize'])->whereUuid('account')->name('materialize');
                    Route::patch('{account:uuid}/{category:uuid}', [SharedCategoryController::class, 'update'])->whereUuid(['account', 'category'])->name('update');
                    Route::patch('{account:uuid}/{category:uuid}/toggle-active', [SharedCategoryController::class, 'toggleActive'])->whereUuid(['account', 'category'])->name('toggle-active');
                    Route::delete('{account:uuid}/{category:uuid}', [SharedCategoryController::class, 'destroy'])->whereUuid(['account', 'category'])->name('destroy');
                });

                Route::prefix('sharing')->name('sharing.')->group(function (): void {
                    Route::get('accounts/{account}/members', [AccountSharingController::class, 'members'])->name('accounts.members');
                    Route::get('accounts/{account}/invitations', [AccountSharingController::class, 'invitations'])->name('accounts.invitations');
                    Route::post('accounts/{account}/invitations', [AccountSharingController::class, 'invite'])->name('accounts.invitations.store');
                    Route::post('account-invitations/{accountInvitation}/accept', [AccountSharingController::class, 'accept'])->name('account-invitations.accept');
                    Route::post('account-memberships/{accountMembership}/leave', [AccountSharingController::class, 'leave'])->name('account-memberships.leave');
                    Route::post('account-memberships/{accountMembership}/revoke', [AccountSharingController::class, 'revoke'])->name('account-memberships.revoke');
                    Route::post('account-memberships/{accountMembership}/restore', [AccountSharingController::class, 'restore'])->name('account-memberships.restore');
                    Route::patch('account-memberships/{accountMembership}/role', [AccountSharingController::class, 'updateRole'])->name('account-memberships.update-role');
                });

                Route::prefix('credits-debts')->name('credits-debts.')->middleware('feature.credits-debts')->group(function (): void {
                    Route::get('/', [CreditDebtController::class, 'index'])->name('index');
                    Route::post('/', [CreditDebtController::class, 'store'])->name('store');
                    Route::prefix('{creditDebtItem:uuid}')->whereUuid('creditDebtItem')->group(function (): void {
                        Route::get('/', [CreditDebtController::class, 'show'])->name('show');
                        Route::put('/', [CreditDebtController::class, 'update'])->name('update');
                        Route::delete('/', [CreditDebtController::class, 'destroy'])->name('destroy');
                        Route::post('payments', [CreditDebtPaymentController::class, 'store'])->name('payments.store');
                        Route::delete('payments/{payment:uuid}', [CreditDebtPaymentController::class, 'destroy'])->whereUuid('payment')->name('payments.destroy');
                    });
                });

                Route::prefix('counterparties/{relation:uuid}')->whereUuid('relation')->name('counterparties.')->group(function (): void {
                    Route::get('/', [CounterpartyPaymentController::class, 'show'])->name('show');
                    Route::post('activate', [CounterpartyPaymentController::class, 'activate'])->name('activate');
                    Route::post('compensations', [CounterpartyPaymentController::class, 'compensate'])->name('compensations.store');
                    Route::post('compensations/{entry:uuid}/reverse', [CounterpartyPaymentController::class, 'reverseCompensation'])->whereUuid('entry')->name('compensations.reverse');
                    Route::post('payments', [CounterpartyPaymentController::class, 'store'])->name('payments.store');
                    Route::prefix('payments/{payment:uuid}')->whereUuid('payment')->name('payments.')->group(function (): void {
                        Route::patch('/', [CounterpartyPaymentController::class, 'update'])->name('update');
                        Route::delete('/', [CounterpartyPaymentController::class, 'destroy'])->name('destroy');
                        Route::patch('allocations', [CounterpartyPaymentController::class, 'allocations'])->name('allocations');
                        Route::post('returns', [CounterpartyPaymentController::class, 'returnMoney'])->name('returns');
                    });
                });

                Route::prefix('shared-expenses')->name('shared-expenses.')->group(function (): void {
                    Route::get('/', [SharedExpenseController::class, 'index'])->name('index');
                    Route::post('counterparties', [SharedExpenseController::class, 'storeCounterparty'])->name('counterparties.store');
                    Route::delete('ledger/{ledger:uuid}', [SharedExpenseController::class, 'destroyLedger'])->whereUuid('ledger')->name('ledger.destroy');
                    Route::patch('references/{kind}/{uuid}', [SharedExpenseController::class, 'resolveReference'])->whereIn('kind', ['transaction', 'ledger'])->whereUuid('uuid')->name('references.resolve');
                    Route::patch('settlements/{settlement}', [SharedExpenseSettlementController::class, 'update'])->whereUuid('settlement')->name('settlements.update');
                    Route::delete('settlements/{settlement}', [SharedExpenseSettlementController::class, 'destroy'])->whereUuid('settlement')->name('settlements.destroy');
                    Route::post('{counterparty:uuid}/prepare-payments', [SharedExpenseController::class, 'preparePayments'])->whereUuid('counterparty')->name('payments.prepare');
                    Route::post('{counterparty}/settlements', [SharedExpenseSettlementController::class, 'store'])->whereUuid('counterparty')->name('settlements.store');
                });

                Route::prefix('reports')->name('reports.')->middleware('feature.reports')->group(function (): void {
                    Route::get('/', [ReportController::class, 'index'])->name('index');
                    Route::get('kpis', [ReportController::class, 'kpis'])->middleware('feature.reports:kpis')->name('kpis');
                    Route::get('categories', [ReportController::class, 'categories'])->middleware('feature.reports:categories')->name('categories');
                    Route::get('category-analysis', [ReportController::class, 'categoryAnalysis'])->middleware('feature.reports:category_analysis')->name('category-analysis');
                    Route::get('category-analysis/export', [ReportController::class, 'exportCategoryAnalysis'])->middleware('feature.reports:category_analysis')->name('category-analysis.export');
                    Route::get('category-analysis/export/pdf', [ReportController::class, 'exportCategoryAnalysisPdf'])->middleware('feature.reports:category_analysis')->name('category-analysis.export-pdf');
                    Route::get('accounts', [ReportController::class, 'accounts'])->middleware('feature.reports:accounts')->name('accounts');
                    Route::get('accounts/export', AccountReportExportController::class)->middleware('feature.reports:accounts')->name('accounts.export');
                });

                Route::get('budget-planning', [BudgetPlanningController::class, 'index'])->name('budget-planning.index');
                Route::patch('budget-planning/cell', [BudgetPlanningController::class, 'updateCell'])->name('budget-planning.update-cell');
                Route::post('budget-planning/copy-previous-year', [BudgetPlanningController::class, 'copyPreviousYear'])->name('budget-planning.copy-previous-year');

                Route::prefix('monthly-recap/{year}/{month}')->name('monthly-recap.')
                    ->where(['year' => '[1-9][0-9]{0,3}', 'month' => '0?[1-9]|1[0-2]'])
                    ->group(function (): void {
                        Route::get('/', [MonthlyRecapController::class, 'show'])->name('show');
                        Route::get('pdf', [MonthlyRecapController::class, 'pdf'])->name('pdf');
                    });

                Route::prefix('notifications')->name('notifications.')->group(function (): void {
                    Route::get('/', [NotificationInboxController::class, 'index'])->name('index');
                    Route::get('preview', [NotificationInboxController::class, 'preview'])->name('preview');
                    Route::post('mark-all-read', [NotificationInboxController::class, 'markAllAsRead'])->name('mark-all-read');
                    Route::post('{notification}/read', [NotificationInboxController::class, 'markAsRead'])->whereUuid('notification')->name('mark-as-read');
                    Route::delete('{notification}', [NotificationInboxController::class, 'destroy'])->whereUuid('notification')->name('destroy');
                });

                Route::prefix('support')->name('support.')->group(function (): void {
                    Route::get('/', [SupportRequestController::class, 'index'])->name('index');
                    Route::post('requests', [SupportRequestController::class, 'store'])->name('requests.store');
                    Route::post('requests/{supportRequest:uuid}/messages', [SupportRequestController::class, 'reply'])->whereUuid('supportRequest')->name('requests.messages.store');
                });

                Route::get('entry-search', [EntrySearchController::class, 'index'])->name('entry-search');
                Route::get('entry-search/options', [EntrySearchController::class, 'options'])->name('entry-search.options');

                Route::get('transactions', [TransactionsController::class, 'index'])->name('transactions.index');
                Route::post('transactions/tracked-items', [TransactionsController::class, 'storeTrackedItemOption'])->name('transactions.tracked-items.store');
                Route::prefix('transactions/{year}/{month}')->name('transactions.')
                    ->where(['year' => '[1-9][0-9]{0,3}', 'month' => '0?[1-9]|1[0-2]'])
                    ->group(function (): void {
                        Route::get('/', [TransactionsController::class, 'show'])->name('show');
                        Route::post('/', [TransactionsController::class, 'store'])->name('store');
                        Route::patch('shared-ledger/{ledger:uuid}', [TransactionsController::class, 'updateSharedLedger'])->whereUuid('ledger')->name('shared-ledger.update');
                        Route::post('balance-adjustment-preview', [TransactionsController::class, 'previewBalanceAdjustment'])->name('balance-adjustment-preview');
                        Route::post('exchange-preview', [TransactionsController::class, 'previewExchangeSnapshot'])->name('exchange-preview');
                        Route::patch('{transaction:uuid}', [TransactionsController::class, 'update'])->whereUuid('transaction')->name('update');
                        Route::post('{transaction:uuid}/refund', [TransactionsController::class, 'refund'])->whereUuid('transaction')->name('refund');
                        Route::delete('{transaction:uuid}/refund', [TransactionsController::class, 'undoRefund'])->whereUuid('transaction')->name('undo-refund');
                        Route::delete('{transaction:uuid}', [TransactionsController::class, 'destroy'])->whereUuid('transaction')->name('destroy');
                        Route::patch('{transactionUuid}/restore', [TransactionsController::class, 'restore'])->whereUuid('transactionUuid')->name('restore');
                        Route::delete('{transactionUuid}/force', [TransactionsController::class, 'forceDestroy'])->whereUuid('transactionUuid')->name('force-destroy');
                    });

                Route::post('transactions/{transaction:uuid}/payment-confirmation', [AutomaticPaymentVerificationController::class, 'confirm'])->whereUuid('transaction')->name('transactions.payment-confirmation');
                Route::post('transactions/{transaction:uuid}/payment-problem', [AutomaticPaymentVerificationController::class, 'problem'])->whereUuid('transaction')->name('transactions.payment-problem');

                Route::prefix('recurring-entries')->name('recurring-entries.')->group(function (): void {
                    Route::get('/', [RecurringEntryController::class, 'index'])->name('index');
                    Route::post('/', [RecurringEntryController::class, 'store'])->name('store');
                    Route::post('promotion-preview', [RecurringEntryController::class, 'previewPromotion'])->name('promotion-preview');
                    Route::post('exchange-preview', [RecurringEntryController::class, 'previewExchangeSnapshot'])->name('exchange-preview');
                    Route::post('tracked-items', [RecurringEntryController::class, 'storeTrackedItemOption'])->name('tracked-items.store');
                    Route::get('{plan}/refund', [RecurringPlanRefundController::class, 'preview'])->whereUuid('plan')->name('plan-refund.preview');
                    Route::post('{plan}/refund', [RecurringPlanRefundController::class, 'store'])->whereUuid('plan')->name('plan-refund.store');

                    Route::prefix('{recurringEntry:uuid}')->whereUuid('recurringEntry')->group(function (): void {
                        Route::get('/', [RecurringEntryController::class, 'show'])->name('show');
                        Route::patch('/', [RecurringEntryController::class, 'update'])->name('update');
                        Route::delete('/', [RecurringEntryController::class, 'destroy'])->name('destroy');
                        Route::patch('restore', [RecurringEntryController::class, 'restore'])->withTrashed()->name('restore');
                        foreach (['pause', 'interrupt', 'reactivate', 'resume', 'cancel'] as $action) {
                            Route::patch($action, [RecurringEntryController::class, $action])->name($action);
                        }
                        Route::patch('installment-distribution', [RecurringEntryController::class, 'updateInstallmentDistribution'])->name('installment-distribution.update');
                        Route::patch('price-conditions', [RecurringEntryPriceConditionsController::class, 'update'])->name('price-conditions.update');
                        Route::post('manual-costs', [RecurringEntryManualCostController::class, 'store'])->name('manual-costs.store');
                        Route::patch('manual-costs/{manualCost:uuid}', [RecurringEntryManualCostController::class, 'update'])->whereUuid('manualCost')->scopeBindings()->name('manual-costs.update');
                        Route::delete('manual-costs/{manualCost:uuid}', [RecurringEntryManualCostController::class, 'destroy'])->whereUuid('manualCost')->scopeBindings()->name('manual-costs.destroy');

                        Route::prefix('occurrences/{occurrence:uuid}')->whereUuid('occurrence')->name('occurrences.')->group(function (): void {
                            Route::post('manage-payment', [RecurringEntryOccurrenceController::class, 'manage'])->name('manage-payment');
                            Route::post('convert', [RecurringEntryOccurrenceController::class, 'convert'])->name('convert');
                            Route::delete('conversion', [RecurringEntryOccurrenceController::class, 'undoConversion'])->name('undo-conversion');
                            Route::get('payment-candidates', [RecurringEntryOccurrenceController::class, 'paymentCandidates'])->name('payment-candidates');
                            Route::post('payments', [RecurringEntryOccurrenceController::class, 'allocatePayment'])->name('payments.store');
                            Route::patch('amount', [RecurringEntryOccurrenceController::class, 'updateAmount'])->name('amount.update');
                            Route::patch('override', [RecurringEntryOccurrenceController::class, 'update'])->name('override.update');
                            foreach (['skip', 'restore', 'cancel'] as $action) {
                                Route::patch($action, [RecurringEntryOccurrenceController::class, $action])->name($action);
                            }
                        });
                    });
                });
                Route::post('recurring-transactions/{transaction:uuid}/refund', [RecurringEntryTransactionController::class, 'refund'])->whereUuid('transaction')->name('recurring-transactions.refund');

                Route::post('compound-recurring-entries', [CompoundRecurringEntryController::class, 'store'])->name('compound-recurring-entries.store');
                Route::post('compound-recurring-entries/{compoundRecurringEntry:uuid}/components', [CompoundRecurringEntryController::class, 'add'])->whereUuid('compoundRecurringEntry')->name('compound-recurring-entries.components.store');
                Route::patch('recurring-entries/{compoundRecurringEntry:uuid}/components/{component:uuid}/archive', [CompoundRecurringEntryController::class, 'archive'])->whereUuid(['compoundRecurringEntry', 'component'])->name('recurring-entries.components.archive');

                Route::prefix('salary-employments/{salaryEmployment:uuid}')->whereUuid('salaryEmployment')->name('salary-employments.')->group(function (): void {
                    Route::get('/', [SalaryEmploymentController::class, 'show'])->name('show');
                    Route::patch('/', [SalaryEmploymentController::class, 'update'])->name('update');
                    Route::patch('end', [SalaryEmploymentController::class, 'end'])->name('end');
                    Route::patch('occurrences/{detail}', [SalaryEmploymentController::class, 'updateOccurrence'])->whereNumber('detail')->name('occurrences.update');
                    Route::post('occurrences/{detail}/explain', [SalaryEmploymentController::class, 'explain'])->whereNumber('detail')->name('occurrences.explain');
                });

                Route::prefix('imports')->name('imports.')->middleware('feature.imports')->group(function (): void {
                    Route::get('/', [ImportController::class, 'index'])->name('index');
                    Route::post('/', [ImportController::class, 'store'])->name('store');
                    Route::get('template/xlsx', [ImportController::class, 'downloadTemplate'])->name('template');
                    Route::get('{import:uuid}', [ImportController::class, 'show'])->withTrashed()->whereUuid('import')->name('show');
                    Route::delete('{import:uuid}', [ImportController::class, 'destroy'])->whereUuid('import')->name('destroy');
                    Route::post('{import:uuid}/archive', [ImportController::class, 'archive'])->whereUuid('import')->name('archive');
                    Route::post('{import}/restore', [ImportController::class, 'restore'])->whereUuid('import')->name('restore');
                    Route::post('{import:uuid}/import-ready', [ImportController::class, 'importReady'])->whereUuid('import')->name('import-ready');
                    Route::post('{import:uuid}/rollback', [ImportController::class, 'rollback'])->whereUuid('import')->name('rollback');
                    Route::patch('{import:uuid}/rows/{row:uuid}/review', [ImportController::class, 'updateRowReview'])->whereUuid(['import', 'row'])->name('rows.update-review');
                    Route::post('{import:uuid}/rows/{row:uuid}/skip', [ImportController::class, 'skipRow'])->whereUuid(['import', 'row'])->name('rows.skip');
                    Route::post('{import:uuid}/rows/{row:uuid}/approve-duplicate', [ImportController::class, 'approveDuplicateRow'])->whereUuid(['import', 'row'])->name('rows.approve-duplicate');
                });
            });
        });
    });
});
