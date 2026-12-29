<?php

namespace App\Services\Demo;

use App\Enums\AccountTypeCodeEnum;
use App\Enums\ImportSourceTypeEnum;
use App\Enums\ImportStatusEnum;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\Category;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Models\RecurringEntry;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\TransactionTemplate;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Accounts\AccountOpeningBalanceService;
use App\Services\BudgetPlanningService;
use App\Services\CreditDebts\CreditDebtItemService;
use App\Services\CreditDebts\CreditDebtPaymentService;
use App\Services\Imports\ImportReadyRowsService;
use App\Services\Imports\ProcessGenericCsvImportService;
use App\Services\Recurring\CompoundRecurringEntryService;
use App\Services\Recurring\RecurringEntryManagementService;
use App\Services\Recurring\RecurringEntryPostingService;
use App\Services\Recurring\TransactionRefundService;
use App\Services\Salary\SalaryEmploymentService;
use App\Services\SharedExpenses\DirectSharedExpenseService;
use App\Services\SharedExpenses\SharedExpenseSettlementService;
use App\Services\Sharing\AccountInvitationService;
use App\Services\Sharing\AccountMembershipService;
use App\Services\Support\StoreSupportRequest;
use App\Services\Transactions\TransactionMutationService;
use App\Services\UserProvisioningService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Builds a demo household through the same services the web pages use, so that
 * balances, occurrences, obligations and ledgers agree with each other.
 * Dates are relative to today and amounts are deterministic.
 */
class DemoDataGenerator
{
    private User $user;

    private CarbonImmutable $today;

    /** First day covered by the demo history. */
    private CarbonImmutable $start;

    public function __construct(
        private UserProvisioningService $provisioning,
        private AccountOpeningBalanceService $openingBalances,
        private TransactionMutationService $transactions,
        private RecurringEntryManagementService $recurring,
        private RecurringEntryPostingService $posting,
        private SalaryEmploymentService $salaries,
        private CompoundRecurringEntryService $compounds,
        private BudgetPlanningService $budgets,
        private CreditDebtItemService $creditDebts,
        private CreditDebtPaymentService $creditDebtPayments,
        private DirectSharedExpenseService $sharedExpenses,
        private SharedExpenseSettlementService $settlements,
        private AccountInvitationService $invitations,
        private AccountMembershipService $memberships,
        private StoreSupportRequest $supportRequests,
        private ProcessGenericCsvImportService $importParser,
        private ImportReadyRowsService $importReadyRows,
        private TransactionRefundService $refunds,
    ) {}

    public function generate(string $email, string $partnerEmail, string $password): void
    {
        $this->today = CarbonImmutable::today();
        $this->start = $this->today->subMonths(11)->startOfMonth();

        $this->user = $this->createUser($email, 'Marco', 'Demo', $password);
        $partner = $this->createUser($partnerEmail, 'Giulia', 'Demo', $password);

        UserYear::query()->firstOrCreate(
            ['user_id' => $this->user->id, 'year' => $this->start->year],
            ['is_closed' => false],
        );

        $accounts = $this->createAccounts();
        $references = $this->createReferences();

        // Recurring income goes first: balances are checked on every movement.
        $this->createRecurring($accounts);
        $this->createHistory($accounts, $references);
        $this->createImport($accounts['main']);
        $this->createRefund($accounts['card']);
        $this->createBudgets();
        if (config('features.credits_debts.enabled')) {
            $this->createCreditsAndDebts($accounts, $references);
        }
        $this->createSharedExpenses($accounts, $references);
        $this->createTemplates($accounts);
        $this->shareAccount($accounts['shared'], $partner);
        $this->createSupportRequest();
    }

    private function createUser(string $email, string $name, string $surname, string $password): User
    {
        $user = User::query()->create([
            'email' => $email,
            'name' => $name,
            'surname' => $surname,
            'password' => Hash::make($password),
            'base_currency_code' => 'EUR',
            'locale' => 'it',
            'format_locale' => 'it-IT',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $this->provisioning->provisionApplicationUser($user, 'it', 'it-IT');
    }

    /**
     * @return array{main: Account, savings: Account, shared: Account, card: Account, cash: Account}
     */
    private function createAccounts(): array
    {
        $main = $this->account('Conto principale', AccountTypeCodeEnum::PAYMENT_ACCOUNT, 6500, default: true);

        // Provisioned without opening balance or date, unlike the accounts created here.
        $cash = Account::query()->where('user_id', $this->user->id)
            ->whereRelation('accountType', 'code', AccountTypeCodeEnum::CASH_ACCOUNT->value)
            ->firstOrFail();
        $this->openingBalances->sync($cash, 100, 'positive', $this->start->toDateString(), $this->user);

        return [
            'main' => $main,
            'savings' => $this->account('Conto risparmio', AccountTypeCodeEnum::SAVINGS_ACCOUNT, 8000),
            'shared' => $this->account('Conto casa', AccountTypeCodeEnum::PAYMENT_ACCOUNT, 1500),
            'card' => $this->account('Carta di credito', AccountTypeCodeEnum::CREDIT_CARD, 0, [
                'credit_limit' => 3000,
                'linked_payment_account_id' => $main->id,
                'statement_closing_day' => 28,
                'payment_day' => 15,
                'auto_pay' => true,
            ]),
            'cash' => $cash->refresh(),
        ];
    }

    /**
     * @param  array<string, mixed>  $creditCard
     */
    private function account(string $name, AccountTypeCodeEnum $type, float $opening, array $creditCard = [], bool $default = false): Account
    {
        $accountType = AccountType::query()->where('code', $type->value)->firstOrFail();

        if ($default) {
            Account::query()->where('user_id', $this->user->id)->update(['is_default' => false]);
        }

        $account = Account::query()->create([
            'user_id' => $this->user->id,
            'account_type_id' => $accountType->id,
            'name' => $name,
            'currency' => 'EUR',
            'currency_code' => 'EUR',
            'opening_balance' => 0,
            'current_balance' => 0,
            'opening_balance_date' => $this->start->toDateString(),
            'is_manual' => true,
            'is_active' => true,
            'is_reported' => true,
            'is_default' => $default,
            'settings' => $creditCard === [] ? null : ['credit_card' => $creditCard],
        ]);

        $this->openingBalances->sync($account, $opening, 'positive', $this->start->toDateString(), $this->user);

        // A zero opening balance clears the date, which still bounds the movements.
        $account->refresh()->forceFill(['opening_balance_date' => $this->start->toDateString()])->save();

        return $account;
    }

    /**
     * Tracked items used as transaction references and as counterparties.
     *
     * @return array<string, TrackedItem>
     */
    private function createReferences(): array
    {
        $definitions = [
            'car' => ['Fiat Panda', false],
            'home' => ['Casa', false],
            'employer' => ['Acme S.p.A.', false],
            'loan' => ['Finanziaria Demo', false],
            'friend' => ['Luca Bianchi', true],
            'sister' => ['Sara Demo', true],
        ];

        return array_map(fn (array $definition): TrackedItem => TrackedItem::query()->create([
            'user_id' => $this->user->id,
            'name' => $definition[0],
            'slug' => Str::slug($definition[0]),
            'is_active' => true,
            'is_shared_expense_counterpart' => $definition[1],
        ]), $definitions);
    }

    private function category(string $slug): Category
    {
        return Category::query()
            ->where('user_id', $this->user->id)
            ->whereNull('account_id')
            ->where('slug', $slug)
            ->firstOrFail();
    }

    /** A date in the given month, or null when it has not happened yet. */
    private function past(CarbonImmutable $month, int $day): ?string
    {
        $date = $month->setDay(min($day, $month->daysInMonth));

        return $date->lte($this->today) ? $date->toDateString() : null;
    }

    /**
     * Variable day-to-day movements and monthly transfers over the last twelve months.
     *
     * @param  array<string, Account>  $accounts
     * @param  array<string, TrackedItem>  $references
     */
    private function createHistory(array $accounts, array $references): void
    {
        $spending = [
            ['main', 'alimentari', 4, 82.40, 'Spesa settimanale', null],
            ['main', 'alimentari', 18, 96.15, 'Spesa supermercato', null],
            ['card', 'ristoranti-e-bar', 9, 46.00, 'Cena fuori', null],
            ['card', 'shopping', 14, 64.90, 'Abbigliamento', null],
            ['main', 'auto-manutenzioni', 16, 55.00, 'Carburante e lavaggio', 'car'],
            ['cash', 'trasporti', 7, 12.00, 'Biglietti bus', null],
            ['main', 'farmacia', 22, 18.70, 'Farmacia', null],
            ['shared', 'alimentari', 11, 120.30, 'Spesa per la casa', 'home'],
        ];
        $transfers = [['savings', 2, 250], ['shared', 2, 450], ['cash', 3, 100]];

        for ($month = $this->start; $month->lte($this->today); $month = $month->addMonth()) {
            foreach ($transfers as [$destination, $day, $amount]) {
                if ($date = $this->past($month, $day)) {
                    $this->transactions->store($this->user, [
                        'type_key' => 'transfer',
                        'account_id' => $accounts['main']->id,
                        'destination_account_id' => $accounts[$destination]->id,
                        'transaction_date' => $date,
                        'amount' => $amount,
                        'description' => 'Giroconto mensile',
                        'notes' => null,
                    ]);
                }
            }

            foreach ($spending as $index => [$account, $slug, $day, $amount, $description, $reference]) {
                if ($date = $this->past($month, $day)) {
                    $this->transactions->storeGeneratedStandardTransaction(
                        user: $this->user,
                        account: $accounts[$account],
                        direction: 'expense',
                        amount: round($amount * (1 + (($month->month * 7 + $index * 3) % 21 - 10) / 100), 2),
                        transactionDate: $date,
                        categoryId: $this->category($slug)->id,
                        trackedItemId: $reference ? $references[$reference]->id : null,
                        description: $description,
                    );
                }
            }
        }
    }

    /**
     * A CSV import left partly to review: valid rows are imported, a repeated
     * row and one with an unknown category stay pending.
     */
    private function createImport(Account $account): void
    {
        // Import rows must belong to the year being managed.
        $date = fn (int $daysAgo): string => $this->today->subDays($daysAgo)->max($this->today->startOfYear())->format('d/m/Y');
        $groceries = $this->category('alimentari')->name;
        $restaurants = $this->category('ristoranti-e-bar')->name;

        $rows = [
            ['Conto', 'Data', 'Tipo', 'Importo', 'Dettaglio', 'Categoria'],
            [$account->name, $date(6), 'expense', '23,50', 'Panificio', $groceries],
            [$account->name, $date(5), 'expense', '31,80', 'Pizzeria da Mario', $restaurants],
            [$account->name, $date(4), 'expense', '14,20', 'Mercato rionale', $groceries],
            [$account->name, $date(4), 'expense', '14,20', 'Mercato rionale', $groceries],
            [$account->name, $date(3), 'expense', '42,00', 'Spesa da classificare', 'Categoria sconosciuta'],
        ];

        $path = "imports/{$this->user->id}/demo-estratto-conto.csv";
        Storage::disk('local')->put($path, implode("\n", array_map(fn (array $row): string => implode(';', $row), $rows))."\n");

        $format = ImportFormat::ensureGenericCsvV1();

        $import = Import::query()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'import_format_id' => $format->id,
            'original_filename' => 'demo-estratto-conto.csv',
            'stored_filename' => $path,
            'mime_type' => 'text/csv',
            'source_type' => ImportSourceTypeEnum::CSV,
            'parser_key' => $format->code,
            'status' => ImportStatusEnum::UPLOADED,
            'meta' => ['management_year' => $this->today->year, 'import_format_code' => $format->code],
        ]);

        $this->importReadyRows->execute($this->importParser->execute($import, $this->today->year));
    }

    /** Part of the latest card purchase is returned. */
    private function createRefund(Account $card): void
    {
        $purchase = Transaction::query()
            ->where('account_id', $card->id)
            ->where('category_id', $this->category('shopping')->id)
            ->latest('transaction_date')
            ->first();

        if ($purchase === null) {
            return;
        }

        $this->refunds->refund($purchase, [
            'amount' => round((float) $purchase->amount / 2, 2),
            'transaction_date' => $this->today->toDateString(),
            'description' => 'Reso parziale',
        ]);
    }

    /**
     * Salary, subscriptions, an installment plan and a compound entry. Due
     * occurrences are posted as transactions, future ones stay planned.
     *
     * @param  array<string, Account>  $accounts
     */
    private function createRecurring(array $accounts): void
    {
        $base = [
            'direction' => 'expense',
            'currency' => 'EUR',
            'entry_type' => 'recurring',
            'status' => 'active',
            'recurrence_type' => 'monthly',
            'recurrence_interval' => 1,
            'end_mode' => 'never',
            'auto_generate_occurrences' => true,
            'auto_create_transaction' => false,
            'is_active' => true,
            'reminder_days_before' => [3],
        ];

        $entries = [
            $this->salaries->create($this->user, [
                ...$base,
                'direction' => 'income',
                'title' => 'Stipendio Acme',
                'account_id' => $accounts['main']->id,
                'category_id' => $this->category('stipendio')->id,
                'start_date' => $this->start->setDay(27)->toDateString(),
                'expected_amount' => 2350,
                'salary' => ['name' => 'Acme S.p.A.', 'kind' => 'ordinary'],
            ]),
        ];

        $definitions = [
            ['Affitto', 'main', 'spese', 5, 720, []],
            ['Luce e gas', 'shared', 'bollette', 20, 95, ['is_amount_variable' => true]],
            ['Netflix', 'card', 'streaming', 8, 13.99, []],
            ['Software e app', 'card', 'app-e-software', 12, 9.99, []],
        ];

        foreach ($definitions as [$title, $account, $slug, $day, $amount, $extra]) {
            $category = $this->category($slug);

            $entries[] = $this->recurring->store($this->user, [
                ...$base,
                ...$extra,
                'title' => $title,
                'account_id' => $accounts[$account]->id,
                'category_id' => $category->is_selectable ? $category->id : $this->leafOf($category)->id,
                'start_date' => $this->start->setDay($day)->toDateString(),
                'expected_amount' => $amount,
            ]);
        }

        // Three discounted payments, then the full price.
        $entries[] = $this->recurring->store($this->user, [
            ...$base,
            'title' => 'Palestra',
            'account_id' => $accounts['main']->id,
            'category_id' => $this->category('tempo-libero')->id,
            'start_date' => $this->today->subMonths(5)->startOfMonth()->setDay(3)->toDateString(),
            'expected_amount' => 19.90,
            'promotion' => ['amount' => '19.90', 'normal_amount' => '39.90', 'duration' => 'payments', 'payments' => 3, 'outcome' => 'normal'],
        ]);

        $entries[] = $this->recurring->store($this->user, [
            ...$base,
            'entry_type' => 'installment',
            'title' => 'Rate lavatrice',
            'account_id' => $accounts['main']->id,
            'category_id' => $this->category('shopping')->id,
            'start_date' => $this->today->subMonths(3)->max($this->start)->startOfMonth()->setDay(15)->toDateString(),
            'total_amount' => 600,
            'installments_count' => 10,
            'end_mode' => 'after_occurrences',
        ]);

        foreach ($entries as $entry) {
            $entry->occurrences()
                ->whereDate('expected_date', '<=', $this->today)
                ->whereNull('converted_transaction_id')
                ->orderBy('expected_date')
                ->get()
                ->each(fn ($occurrence) => $this->posting->post($occurrence, $this->user));
        }

        $this->createManualCosts();

        $this->compounds->create($this->user, [
            'name' => 'Costi auto',
            'account_uuid' => $accounts['main']->uuid,
            'category_uuid' => $this->category('auto-assicurazione')->uuid,
            'direction' => 'expense',
            'components' => [
                ['name' => 'Assicurazione', 'date' => $this->today->addMonth()->toDateString(), 'amount' => '420.00'],
                ['name' => 'Bollo', 'date' => $this->today->addMonths(2)->toDateString(), 'amount' => '180.00'],
            ],
        ]);
    }

    /** Costs paid before the plan was tracked, typed in by hand. */
    private function createManualCosts(): void
    {
        $subscription = RecurringEntry::query()->where('user_id', $this->user->id)->where('title', 'Netflix')->firstOrFail();

        foreach ([3 => '12.99', 2 => '12.99', 1 => '13.99'] as $monthsBefore => $amount) {
            $subscription->manualCosts()->create([
                'date' => $this->start->subMonths($monthsBefore)->setDay(8)->toDateString(),
                'amount' => $amount,
                'currency' => $subscription->currency,
            ]);
        }
    }

    private function leafOf(Category $category): Category
    {
        return Category::query()
            ->where('parent_id', $category->id)
            ->where('is_selectable', true)
            ->orderBy('sort_order')
            ->firstOrFail();
    }

    private function createBudgets(): void
    {
        $plan = [
            'stipendio' => 2350, 'alimentari' => 320, 'ristoranti-e-bar' => 80, 'shopping' => 120,
            'trasporti' => 30, 'farmacia' => 25, 'auto-manutenzioni' => 70, 'streaming' => 14,
        ];

        foreach ($plan as $slug => $amount) {
            $category = $this->category($slug);

            foreach (range(1, 12) as $month) {
                $this->budgets->updateCell($this->user, [
                    'year' => $this->today->year,
                    'month' => $month,
                    'category_id' => $category->id,
                    'amount' => $amount,
                ]);
            }
        }
    }

    /**
     * One partially repaid debt and one open credit.
     *
     * @param  array<string, Account>  $accounts
     * @param  array<string, TrackedItem>  $references
     */
    private function createCreditsAndDebts(array $accounts, array $references): void
    {
        $debt = $this->creditDebts->create($this->user, [
            'type' => 'debit',
            'description' => 'Prestito arredamento',
            'total_amount' => '1200.00',
            'currency_code' => 'EUR',
            'reference_id' => $references['loan']->id,
            'account_id' => $accounts['main']->id,
            'category_id' => $this->category('shopping')->id,
            'due_date' => $this->today->addMonths(6)->toDateString(),
        ]);
        $this->creditDebtPayments->create($this->user, $debt, [
            'amount' => '400.00',
            'account_id' => $accounts['main']->id,
            'paid_at' => $this->today->subDays(10)->max($this->start)->toDateString(),
        ]);

        $this->creditDebts->create($this->user, [
            'type' => 'credit',
            'description' => 'Anticipo regalo di gruppo',
            'total_amount' => '150.00',
            'currency_code' => 'EUR',
            'reference_id' => $references['friend']->id,
            'account_id' => $accounts['main']->id,
            'category_id' => $this->category('altre-entrate')->id,
            'due_date' => $this->today->addMonth()->toDateString(),
        ]);
    }

    /**
     * @param  array<string, Account>  $accounts
     * @param  array<string, TrackedItem>  $references
     */
    private function createSharedExpenses(array $accounts, array $references): void
    {
        $date = fn (int $daysAgo): string => $this->today->subDays($daysAgo)->max($this->start)->toDateString();

        $expenses = [
            ['friend', 'Weekend in montagna', '240.00', 'self', 25],
            ['friend', 'Biglietti concerto', '90.00', 'counterparty', 14],
            ['sister', 'Regalo per i genitori', '130.00', 'self', 8],
        ];

        foreach ($expenses as [$counterparty, $title, $amount, $paidBy, $daysAgo]) {
            $half = number_format((float) $amount / 2, 2, '.', '');

            $this->sharedExpenses->create($this->user, [
                'counterparty_uuid' => $references[$counterparty]->uuid,
                'title' => $title,
                'amount' => $amount,
                'paid_by' => $paidBy,
                'my_share' => $half,
                'counterparty_share' => $half,
                'entry_date' => $date($daysAgo),
                'account_uuid' => $accounts['main']->uuid,
                'category_uuid' => $this->category('tempo-libero')->uuid,
            ]);
        }

        $this->settlements->record($this->user, $references['friend'], [
            'amount' => '50.00',
            'account_uuid' => $accounts['main']->uuid,
            'category_uuid' => null,
            'settled_at' => $date(2),
            'reference' => null,
        ]);
    }

    /**
     * @param  array<string, Account>  $accounts
     */
    private function createTemplates(array $accounts): void
    {
        foreach ([['Caffè', 'cash', 'ristoranti-e-bar', 1.30], ['Spesa', 'main', 'alimentari', 50]] as $position => [$name, $account, $slug, $amount]) {
            $template = new TransactionTemplate([
                'name' => $name,
                'direction' => 'expense',
                'account_id' => $accounts[$account]->id,
                'category_id' => $this->category($slug)->id,
                'default_amount' => $amount,
                'sort_order' => $position + 1,
            ]);
            $template->user_id = $this->user->id;
            $template->save();
        }
    }

    private function shareAccount(Account $account, User $partner): void
    {
        $created = $this->invitations->createInvitation($account, $this->user, $partner->email, 'editor');

        $this->memberships->acceptInvitation($created['invitation']->fresh(), $partner, $created['plain_token']);
    }

    private function createSupportRequest(): void
    {
        $this->supportRequests->handle($this->user, [
            'category' => 'general_support',
            'subject' => 'Richiesta di esempio',
            'message' => 'Questo è un ticket di assistenza creato dai dati demo.',
        ]);
    }
}
