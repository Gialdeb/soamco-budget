<?php

namespace App\Services\Transactions;

use App\Enums\CategoryGroupTypeEnum;
use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Enums\TransactionSourceTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Http\Requests\Transactions\StoreTransactionRequest;
use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCardCycleCharge;
use App\Models\CreditDebtPayment;
use App\Models\RecurringEntryOccurrence;
use App\Models\SharedExpenseLedgerEntry;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounts\AccessibleAccountsQuery;
use App\Services\Accounts\AccountBalanceConstraintService;
use App\Services\Categories\CategoryFoundationService;
use App\Services\Counterparties\CounterpartyBankMutation;
use App\Services\Counterparties\SharedCounterpartyShadowService;
use App\Services\Recurring\AllocateOccurrencePaymentService;
use App\Services\Recurring\ManageOccurrencePaymentService;
use App\Services\Recurring\UpdateRecurringOccurrenceAmountService;
use App\Services\SharedExpenses\SharedExpenseAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TransactionMutationService
{
    public function __construct(
        protected AccessibleAccountsQuery $accessibleAccountsQuery,
        protected BalanceAdjustmentService $balanceAdjustmentService,
        protected OperationalTransactionCategoryResolver $operationalTransactionCategoryResolver,
        protected CategoryFoundationService $categoryFoundationService,
        protected TransactionExchangeSnapshotService $transactionExchangeSnapshotService,
        protected AccountBalanceConstraintService $accountBalanceConstraintService,
        protected SharedExpenseAllocation $sharedExpenseAllocation,
        protected SharedCounterpartyShadowService $counterpartyShadow,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function store(User $user, array $validated): Transaction|SharedExpenseLedgerEntry
    {
        if (! empty($validated['payment_occurrence_uuid']) && ($this->isTransferPayload($validated) || $this->isBalanceAdjustmentPayload($validated) || ($validated['is_shared_expense'] ?? false))) {
            throw ValidationException::withMessages(['amount' => __('ui.this_transaction_or_occurrence_cannot_be_allocated_1c160612')]);
        }
        if ($this->isTransferPayload($validated)) {
            return $this->storeTransfer($user, $validated);
        }

        if ($this->isBalanceAdjustmentPayload($validated)) {
            return $this->storeBalanceAdjustment($user, $validated);
        }

        return DB::transaction(function () use ($user, $validated): Transaction|SharedExpenseLedgerEntry {
            $account = $this->accessibleAccount($user, (int) $validated['account_id'], true);
            if ($this->isSharedExpensePaidByCounterparty($validated)) {
                return $this->storeCounterpartySharedExpense($user, $account, $validated);
            }
            $categoryId = $this->resolvedCategoryIdForAccount($account, (int) $validated['category_id']);
            $amount = round((float) $validated['amount'], 2);
            $direction = $this->directionFromTypeKey((string) $validated['type_key']);

            $this->ensureNoConcurrentDuplicate(
                accountId: $account->id,
                transactionDate: (string) $validated['transaction_date'],
                direction: $direction,
                amount: $amount,
                description: $validated['description'] ?? null,
                isTransfer: false,
            );

            $transaction = Transaction::query()->create([
                'user_id' => $account->user_id,
                'created_by_user_id' => $user->id,
                'updated_by_user_id' => $user->id,
                'account_id' => $account->id,
                'scope_id' => $validated['scope_id'] ?? null,
                'category_id' => $categoryId,
                'tracked_item_id' => $validated['tracked_item_id'] ?? null,
                'shared_expense_counterparty_id' => $this->sharedExpenseCounterpartyId($user, $validated),
                ...$this->sharedExpenseAllocationAttributes($validated, (string) $validated['amount']),
                'transaction_date' => $validated['transaction_date'],
                'direction' => $direction,
                'kind' => TransactionKindEnum::MANUAL->value,
                'amount' => $amount,
                'currency' => $this->accountCurrencyCode($account),
                ...$this->exchangeSnapshotAttributes($account, $amount, (string) $validated['transaction_date']),
                'description' => $validated['description'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'source_type' => TransactionSourceTypeEnum::MANUAL->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $validated['transaction_date'],
            ]);

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates([
                $this->cycleCandidateForAccountAndDate($account, (string) $validated['transaction_date']),
            ]);

            if (! empty($validated['payment_occurrence_uuid'])) {
                $occurrence = RecurringEntryOccurrence::query()
                    ->where('uuid', $validated['payment_occurrence_uuid'])
                    ->whereHas('recurringEntry', fn ($query) => $query->where('user_id', $user->id))
                    ->firstOrFail();
                $payments = app(AllocateOccurrencePaymentService::class);
                if (! empty($validated['payment_type'])) {
                    $payments->recordPayment($occurrence, $transaction, $user, (string) $validated['amount'], $validated['payment_type'], isset($validated['final_total_amount']) ? (string) $validated['final_total_amount'] : null);
                } elseif ($occurrence->recurringEntry->is_amount_variable
                    && $occurrence->recurringEntry->salarySchedule === null
                    && ! ($validated['payment_is_partial'] ?? false)
                    && ! $occurrence->paymentAllocations()->exists()) {
                    $payments->recordVariablePayment($occurrence, $transaction, $user);
                } else {
                    $payments->allocate($occurrence, $transaction, $user, (string) $validated['amount']);
                }
            }

            return $transaction->fresh(['account', 'category', 'trackedItem', 'createdByUser', 'updatedByUser']);
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function sharedExpenseCounterpartyId(User $user, array $validated): ?int
    {
        if (! (bool) ($validated['is_shared_expense'] ?? false)) {
            return null;
        }

        $counterpartyId = $validated['shared_expense_counterparty_id'] ?? null;

        return TrackedItem::query()
            ->whereKey($counterpartyId)
            ->where('user_id', $user->id)
            ->where('is_shared_expense_counterpart', true)
            ->where('is_active', true)
            ->value('id');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, int|string|null>
     */
    protected function sharedExpenseAllocationAttributes(array $validated, string $amount): array
    {
        if (! (bool) ($validated['is_shared_expense'] ?? false)) {
            return [
                'shared_expense_paid_by' => null,
                'shared_expense_my_share_cents' => null,
                'shared_expense_counterparty_share_cents' => null,
            ];
        }

        $allocation = $this->sharedExpenseAllocation->normalize(
            $amount,
            $validated['shared_expense_paid_by'] ?? null,
            $validated['shared_expense_my_share'] ?? null,
            $validated['shared_expense_counterparty_share'] ?? null,
        );

        return [
            'shared_expense_paid_by' => $allocation['paid_by'],
            'shared_expense_my_share_cents' => $allocation['my_share_cents'],
            'shared_expense_counterparty_share_cents' => $allocation['counterparty_share_cents'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(User $user, Transaction $transaction, array $validated): Transaction|SharedExpenseLedgerEntry
    {
        $this->ensureNoLinkedObligation($transaction);
        if ($this->isMovePayload($validated)) {
            return $this->move($user, $transaction, $validated);
        }

        if ($this->isTransferPayload($validated) || $transaction->is_transfer) {
            return $this->updateTransferAware($user, $transaction, $validated);
        }

        return DB::transaction(function () use ($user, $transaction, $validated): Transaction|SharedExpenseLedgerEntry {
            $originalAccountId = $transaction->account_id;
            $originalTransactionDate = $transaction->transaction_date?->toDateString();
            $account = $this->accessibleAccount($user, (int) $validated['account_id'], true);
            if ($this->isSharedExpensePaidByCounterparty($validated)) {
                if ($transaction->kind !== TransactionKindEnum::SCHEDULED || $transaction->recurringOccurrence === null) {
                    $this->ensureDeletionAllowed($transaction);
                } elseif ($transaction->refundTransaction()->exists()) {
                    throw ValidationException::withMessages(['transaction' => __('transactions.validation.delete_refunded_original_blocked')]);
                }
                if ($transaction->sharedExpenseSettlement()->exists()) {
                    throw ValidationException::withMessages([
                        'transaction' => __('transactions.validation.delete_blocked'),
                    ]);
                }

                return $this->counterpartyShadow->convert($transaction, function () use ($user, $transaction, $account, $validated, $originalAccountId, $originalTransactionDate): SharedExpenseLedgerEntry {
                    $occurrence = RecurringEntryOccurrence::withHistoricalPlan()
                        ->where(function ($query) use ($transaction): void {
                            $query->where('converted_transaction_id', $transaction->id)->orWhere('matched_transaction_id', $transaction->id);
                        })->lockForUpdate()->first();
                    $ledgerEntry = $this->storeCounterpartySharedExpense($user, $account, $validated);
                    if ($occurrence !== null) {
                        $occurrence->forceFill(['converted_transaction_id' => null, 'matched_transaction_id' => null])->save();
                        $ledgerEntry->update(['recurring_entry_occurrence_id' => $occurrence->id]);
                    }
                    $originalAccount = $this->accessibleAccount($user, (int) $originalAccountId, true);
                    $transaction->forceDelete();
                    $this->recalculateAffectedAccounts([$originalAccount]);
                    $this->reconcileProcessedCreditCardCyclesForCandidates([
                        $this->cycleCandidateForAccountAndDateId((int) $originalAccountId, $originalTransactionDate),
                    ]);

                    return $ledgerEntry;
                });
            }
            if ($transaction->kind === TransactionKindEnum::SCHEDULED
                && $transaction->shared_expense_counterparty_id !== null
                && round((float) $validated['amount'], 2) !== (float) $transaction->amount
                && ($entry = $transaction->recurringOccurrence?->recurringEntry) !== null) {
                $allocation = $this->sharedExpenseAllocation->rescale(
                    number_format((float) $validated['amount'], 2, '.', ''),
                    $entry->shared_expense_my_share_cents,
                    $entry->shared_expense_counterparty_share_cents,
                );
                $validated['shared_expense_my_share'] = number_format($allocation['my_share_cents'] / 100, 2, '.', '');
                $validated['shared_expense_counterparty_share'] = number_format($allocation['counterparty_share_cents'] / 100, 2, '.', '');
            }

            $categoryId = $this->resolvedCategoryIdForAccount($account, (int) $validated['category_id']);
            $amount = round((float) $validated['amount'], 2);
            $direction = $this->directionFromTypeKey((string) $validated['type_key']);

            $this->ensureNoConcurrentDuplicate(
                accountId: $account->id,
                transactionDate: (string) $validated['transaction_date'],
                direction: $direction,
                amount: $amount,
                description: $validated['description'] ?? null,
                isTransfer: false,
                ignoreTransactionId: $transaction->id,
            );

            $paymentOccurrence = $transaction->recurring_entry_occurrence_id === null ? null : $transaction->recurringOccurrence;
            $paymentHistory = app(ManageOccurrencePaymentService::class);
            $paymentBefore = $paymentOccurrence === null ? null : $paymentHistory->snapshot($paymentOccurrence);

            $transaction->fill([
                'user_id' => $account->user_id,
                'updated_by_user_id' => $user->id,
                'account_id' => $account->id,
                'scope_id' => $validated['scope_id'] ?? null,
                'category_id' => $categoryId,
                'tracked_item_id' => $validated['tracked_item_id'] ?? null,
                'shared_expense_counterparty_id' => $this->sharedExpenseCounterpartyId($user, $validated),
                ...$this->sharedExpenseAllocationAttributes($validated, (string) $validated['amount']),
                'transaction_date' => $validated['transaction_date'],
                'direction' => $direction,
                'kind' => $transaction->recurring_entry_occurrence_id !== null && $transaction->kind === TransactionKindEnum::SCHEDULED ? TransactionKindEnum::SCHEDULED->value : TransactionKindEnum::MANUAL->value,
                'amount' => $amount,
                'currency' => $this->accountCurrencyCode($account),
                ...$this->exchangeSnapshotAttributes($account, $amount, (string) $validated['transaction_date']),
                'description' => $validated['description'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'value_date' => $validated['transaction_date'],
            ]);
            if (! empty($validated['confirm_shared_review']) && $transaction->shared_expense_counterparty_id !== null && in_array($transaction->status, [TransactionStatusEnum::DRAFT, TransactionStatusEnum::AUTO_CATEGORIZED, TransactionStatusEnum::REVIEW_NEEDED], true)) {
                $transaction->status = TransactionStatusEnum::CONFIRMED;
            }
            app(UpdateRecurringOccurrenceAmountService::class)->synchronizeTransactionAmount($transaction);
            $transaction->save();
            if ($paymentOccurrence !== null && $paymentBefore !== null && $transaction->wasChanged(['amount', 'transaction_date', 'account_id'])) {
                $paymentHistory->recordChange($paymentOccurrence, $user, $paymentBefore, 'correct');
            }

            if ($originalAccountId !== $account->id) {
                $this->recalculateAffectedAccounts([
                    $this->accessibleAccount($user, (int) $originalAccountId, true),
                ]);
            }

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates([
                $this->cycleCandidateForAccountAndDateId((int) $originalAccountId, $originalTransactionDate),
                $this->cycleCandidateForAccountAndDate($account, (string) $validated['transaction_date']),
            ]);

            return $transaction->fresh(['account', 'category', 'trackedItem', 'createdByUser', 'updatedByUser']);
        });
    }

    /** @param array<string, mixed> $validated */
    protected function isSharedExpensePaidByCounterparty(array $validated): bool
    {
        return (bool) ($validated['is_shared_expense'] ?? false)
            && ($validated['shared_expense_paid_by'] ?? null) === SharedExpenseAllocation::PAID_BY_COUNTERPARTY;
    }

    /** @param array<string, mixed> $validated */
    protected function storeCounterpartySharedExpense(User $user, Account $account, array $validated, ?SharedExpenseLedgerEntry $entry = null): SharedExpenseLedgerEntry
    {
        $counterpartyId = $this->sharedExpenseCounterpartyId($user, $validated);
        if ($counterpartyId === null) {
            throw ValidationException::withMessages([
                'shared_expense_counterparty_uuid' => __('ui.select_an_active_counterparty_870532ce'),
            ]);
        }

        $allocation = $this->sharedExpenseAllocationAttributes($validated, (string) $validated['amount']);

        $entry ??= new SharedExpenseLedgerEntry;
        $entry->fill([
            'user_id' => $user->id,
            'counterparty_id' => $counterpartyId,
            'entry_date' => $validated['transaction_date'],
            'title' => $validated['description'] ?? '',
            'currency' => $this->accountCurrencyCode($account),
            'total_cents' => $this->sharedExpenseAllocation->toCents((string) $validated['amount']),
            'paid_by' => $allocation['shared_expense_paid_by'],
            'my_share_cents' => $allocation['shared_expense_my_share_cents'],
            'counterparty_share_cents' => $allocation['shared_expense_counterparty_share_cents'],
            'status' => 'recorded',
            'transaction_context' => array_intersect_key($validated, array_flip([
                'account_id', 'account_uuid', 'category_id', 'category_uuid', 'scope_id', 'scope_uuid',
                'tracked_item_id', 'tracked_item_uuid', 'type_key', 'notes',
            ])),
        ]);
        $entry->save();

        return $entry;
    }

    /** @param array<string, mixed> $validated */
    public function updateSharedLedger(User $user, SharedExpenseLedgerEntry $entry, array $validated): Transaction|SharedExpenseLedgerEntry
    {
        return DB::transaction(function () use ($user, $entry, $validated): Transaction|SharedExpenseLedgerEntry {
            $entry = SharedExpenseLedgerEntry::query()->where('user_id', $user->id)
                ->whereNull('recurring_entry_occurrence_id')
                ->lockForUpdate()->findOrFail($entry->id);
            $account = $this->accessibleAccount($user, (int) $validated['account_id'], true);
            if ($this->isSharedExpensePaidByCounterparty($validated)) {
                return $this->storeCounterpartySharedExpense($user, $account, $validated, $entry);
            }

            if (! (bool) ($validated['is_shared_expense'] ?? false)
                || ($validated['shared_expense_paid_by'] ?? null) !== SharedExpenseAllocation::PAID_BY_SELF
                || ! in_array($validated['type_key'], ['expense', 'bill', 'debt', 'saving'], true)) {
                throw ValidationException::withMessages(['shared_expense_paid_by' => __('ui.select_a_payer_for_the_shared_expense_fc570456')]);
            }

            return $this->counterpartyShadow->convert($entry, function () use ($user, $validated, $entry): Transaction {
                $transaction = $this->store($user, $validated);
                $entry->delete();

                return $transaction;
            });
        });
    }

    /**
     * @return array{source: Transaction, destination: Transaction}
     */
    public function storeGeneratedCreditCardSettlementBetweenAccounts(
        Account $sourceAccount,
        Account $destinationAccount,
        float $amount,
        string $transactionDate,
        ?int $actingUserId = null,
        ?string $description = null,
        ?string $notes = null,
    ): array {
        $settlementCategory = $this->creditCardSettlementCategory((int) $sourceAccount->user_id);

        return $this->storeGeneratedTransferPairBetweenAccounts(
            sourceAccount: $sourceAccount,
            destinationAccount: $destinationAccount,
            amount: $amount,
            transactionDate: $transactionDate,
            actingUserId: $actingUserId,
            category: $settlementCategory,
            kind: TransactionKindEnum::CREDIT_CARD_SETTLEMENT,
            description: $description,
            notes: $notes,
        );
    }

    public function storeGeneratedStandardTransaction(
        User $user,
        Account $account,
        string $direction,
        float $amount,
        string $transactionDate,
        ?int $categoryId = null,
        ?int $trackedItemId = null,
        ?string $description = null,
        ?string $notes = null,
    ): Transaction {
        return DB::transaction(function () use ($user, $account, $direction, $amount, $transactionDate, $categoryId, $trackedItemId, $description, $notes): Transaction {
            $roundedAmount = round($amount, 2);

            $this->ensureNoConcurrentDuplicate(
                accountId: $account->id,
                transactionDate: $transactionDate,
                direction: $direction,
                amount: $roundedAmount,
                description: $description,
                isTransfer: false,
            );

            $transaction = Transaction::query()->create([
                'user_id' => $account->user_id,
                'created_by_user_id' => $user->id,
                'updated_by_user_id' => $user->id,
                'account_id' => $account->id,
                'category_id' => $categoryId,
                'tracked_item_id' => $trackedItemId,
                'transaction_date' => $transactionDate,
                'direction' => $direction,
                'kind' => TransactionKindEnum::MANUAL->value,
                'amount' => $roundedAmount,
                'currency' => $this->accountCurrencyCode($account),
                ...$this->exchangeSnapshotAttributes($account, $roundedAmount, $transactionDate),
                'description' => $description ?: null,
                'notes' => $notes ?: null,
                'source_type' => TransactionSourceTypeEnum::GENERATED->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $transactionDate,
                'is_transfer' => false,
            ]);

            $this->recalculateAffectedAccounts([$account]);

            return $transaction->fresh(['account', 'category', 'trackedItem', 'createdByUser', 'updatedByUser']);
        });
    }

    /**
     * @return array{source: Transaction, destination: Transaction}
     */
    protected function storeGeneratedTransferPairBetweenAccounts(
        Account $sourceAccount,
        Account $destinationAccount,
        float $amount,
        string $transactionDate,
        ?int $actingUserId,
        Category $category,
        TransactionKindEnum $kind,
        ?string $description,
        ?string $notes,
    ): array {
        return DB::transaction(function () use (
            $sourceAccount,
            $destinationAccount,
            $amount,
            $transactionDate,
            $actingUserId,
            $category,
            $kind,
            $description,
            $notes,
        ): array {
            $roundedAmount = round($amount, 2);
            $resolvedActingUserId = $actingUserId ?? (int) $sourceAccount->user_id;

            $this->ensureNoConcurrentDuplicate(
                accountId: (int) $sourceAccount->id,
                transactionDate: $transactionDate,
                direction: TransactionDirectionEnum::EXPENSE->value,
                amount: $roundedAmount,
                description: $description,
                isTransfer: true,
            );
            $this->ensureNoConcurrentDuplicate(
                accountId: (int) $destinationAccount->id,
                transactionDate: $transactionDate,
                direction: TransactionDirectionEnum::INCOME->value,
                amount: $roundedAmount,
                description: $description,
                isTransfer: true,
            );

            $sourceTransaction = Transaction::query()->create([
                'user_id' => $sourceAccount->user_id,
                'created_by_user_id' => $resolvedActingUserId,
                'updated_by_user_id' => $resolvedActingUserId,
                'account_id' => $sourceAccount->id,
                'category_id' => $category->id,
                'tracked_item_id' => null,
                'transaction_date' => $transactionDate,
                'direction' => TransactionDirectionEnum::EXPENSE->value,
                'kind' => $kind->value,
                'amount' => $roundedAmount,
                'currency' => $this->accountCurrencyCode($sourceAccount),
                ...$this->exchangeSnapshotAttributes($sourceAccount, $roundedAmount, $transactionDate),
                'description' => $description ?: null,
                'notes' => $notes ?: null,
                'source_type' => TransactionSourceTypeEnum::GENERATED->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $transactionDate,
                'is_transfer' => true,
            ]);

            $destinationTransaction = Transaction::query()->create([
                'user_id' => $destinationAccount->user_id,
                'created_by_user_id' => $resolvedActingUserId,
                'updated_by_user_id' => $resolvedActingUserId,
                'account_id' => $destinationAccount->id,
                'category_id' => $category->id,
                'tracked_item_id' => null,
                'transaction_date' => $transactionDate,
                'direction' => TransactionDirectionEnum::INCOME->value,
                'kind' => $kind->value,
                'amount' => $roundedAmount,
                'currency' => $this->accountCurrencyCode($destinationAccount),
                ...$this->exchangeSnapshotAttributes($destinationAccount, $roundedAmount, $transactionDate),
                'description' => $description ?: null,
                'notes' => $notes ?: null,
                'source_type' => TransactionSourceTypeEnum::GENERATED->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $transactionDate,
                'is_transfer' => true,
                'related_transaction_id' => $sourceTransaction->id,
            ]);

            $sourceTransaction->forceFill([
                'related_transaction_id' => $destinationTransaction->id,
            ])->save();

            $this->recalculateAffectedAccounts([$sourceAccount, $destinationAccount]);

            return [
                'source' => $sourceTransaction->fresh(['relatedTransaction']),
                'destination' => $destinationTransaction->fresh(['relatedTransaction']),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function move(User $user, Transaction $transaction, array $validated): Transaction
    {
        return DB::transaction(function () use ($user, $transaction, $validated): Transaction {
            $account = $this->accessibleAccount($user, (int) $transaction->account_id, true);

            $this->ensureNoConcurrentDuplicate(
                accountId: $account->id,
                transactionDate: (string) $validated['transaction_date'],
                direction: $transaction->direction instanceof TransactionDirectionEnum
                    ? $transaction->direction->value
                    : (string) $transaction->direction,
                amount: round((float) $transaction->amount, 2),
                description: $transaction->description,
                isTransfer: false,
                ignoreTransactionId: $transaction->id,
            );

            $transaction->fill([
                'updated_by_user_id' => $user->id,
                'transaction_date' => $validated['transaction_date'],
                'value_date' => $validated['transaction_date'],
                ...$this->exchangeSnapshotAttributes(
                    $account,
                    round((float) $transaction->amount, 2),
                    (string) $validated['transaction_date'],
                ),
            ]);
            $transaction->save();

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates([
                $this->cycleCandidateForAccountAndDate($account, (string) $validated['transaction_date']),
            ]);

            return $transaction->fresh(['account', 'category', 'trackedItem', 'createdByUser', 'updatedByUser']);
        });
    }

    protected function resolvedCategoryIdForAccount(Account $account, int $categoryId): int
    {
        $category = $this->operationalTransactionCategoryResolver->findCategoryForAccount($account, $categoryId);

        return $category instanceof Category
            ? (int) $category->id
            : $categoryId;
    }

    public function destroy(User $user, Transaction $transaction, bool $allowCreditDebtLinked = false): void
    {
        DB::transaction(function () use ($user, $transaction, $allowCreditDebtLinked): void {
            $this->ensureDeletionAllowed($transaction, $allowCreditDebtLinked);

            if ($transaction->is_transfer) {
                $pair = $this->resolveTransferPair($transaction);
                $accounts = [
                    $this->accessibleAccount($user, (int) $pair['current']->account_id, true),
                ];
                $pair['current']->forceFill([
                    'updated_by_user_id' => $user->id,
                ])->save();

                if ($pair['linked'] instanceof Transaction) {
                    $accounts[] = $this->accessibleAccount($user, (int) $pair['linked']->account_id, true);
                    $pair['linked']->forceFill([
                        'updated_by_user_id' => $user->id,
                    ])->save();
                    $pair['linked']->delete();
                }

                $pair['current']->delete();
                $this->recalculateAffectedAccounts($accounts);
                $this->reconcileProcessedCreditCardCyclesForCandidates(
                    $this->cycleCandidatesForTransactions([$pair['current'], $pair['linked']]),
                );

                return;
            }

            $account = $this->accessibleAccount($user, (int) $transaction->account_id, true);
            $transaction->forceFill([
                'updated_by_user_id' => $user->id,
            ])->save();

            $transaction->delete();

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates(
                $this->cycleCandidatesForTransactions([$transaction]),
            );
        });
    }

    public function restore(User $user, Transaction $transaction): void
    {
        DB::transaction(function () use ($user, $transaction): void {
            $this->ensureRestoreAllowed($transaction);

            if ($transaction->is_transfer) {
                $pair = $this->resolveTransferPair($transaction);
                $accounts = [
                    $this->accessibleAccount($user, (int) $pair['current']->account_id, true),
                ];

                $pair['current']->forceFill([
                    'updated_by_user_id' => $user->id,
                ]);
                $pair['current']->restore();

                if ($pair['linked'] instanceof Transaction) {
                    $accounts[] = $this->accessibleAccount($user, (int) $pair['linked']->account_id, true);
                    $pair['linked']->forceFill([
                        'updated_by_user_id' => $user->id,
                    ]);
                    $pair['linked']->restore();
                }

                $this->recalculateAffectedAccounts($accounts);
                $this->reconcileProcessedCreditCardCyclesForCandidates(
                    $this->cycleCandidatesForTransactions([$pair['current'], $pair['linked']]),
                );

                return;
            }

            $account = $this->accessibleAccount($user, (int) $transaction->account_id, true);

            $transaction->forceFill([
                'updated_by_user_id' => $user->id,
            ]);
            $transaction->restore();

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates(
                $this->cycleCandidatesForTransactions([$transaction]),
            );
        });
    }

    public function forceDelete(User $user, Transaction $transaction): void
    {
        DB::transaction(function () use ($user, $transaction): void {
            $this->ensureForceDeleteAllowed($transaction);

            if ($transaction->is_transfer) {
                $pair = $this->resolveTransferPair($transaction);
                $accounts = [
                    $this->accessibleAccount($user, (int) $pair['current']->account_id, true),
                ];

                if ($pair['linked'] instanceof Transaction) {
                    $accounts[] = $this->accessibleAccount($user, (int) $pair['linked']->account_id, true);
                    $pair['linked']->forceDelete();
                }

                $pair['current']->forceDelete();
                $this->recalculateAffectedAccounts($accounts);
                $this->reconcileProcessedCreditCardCyclesForCandidates(
                    $this->cycleCandidatesForTransactions([$pair['current'], $pair['linked']]),
                );

                return;
            }

            $account = $this->accessibleAccount($user, (int) $transaction->account_id, true);

            $transaction->forceDelete();

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates(
                $this->cycleCandidatesForTransactions([$transaction]),
            );
        });
    }

    public function forceDeleteCreditDebtPaymentTransaction(User $user, CreditDebtPayment $payment): void
    {
        DB::transaction(function () use ($user, $payment): void {
            if ($payment->user_id !== $user->id) {
                abort(404);
            }

            if ($payment->transaction_id === null) {
                return;
            }

            $transaction = Transaction::withTrashed()->find($payment->transaction_id);

            if (! $transaction instanceof Transaction) {
                return;
            }

            if ($transaction->user_id !== $user->id) {
                abort(404);
            }

            $this->ensureCreditDebtPaymentTransactionCanBeForceDeleted($transaction, $payment);
            $this->ensureDeletionAllowed($transaction, allowCreditDebtLinked: true);

            $account = $this->accessibleAccount($user, (int) $transaction->account_id, true);
            $transaction->forceFill([
                'updated_by_user_id' => $user->id,
            ])->save();

            $transaction->forceDelete();

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates(
                $this->cycleCandidatesForTransactions([$transaction]),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function storeTransfer(User $user, array $validated): Transaction
    {
        return DB::transaction(function () use ($user, $validated): Transaction {
            $sourceAccount = $this->accessibleAccount($user, (int) $validated['account_id'], true);
            $destinationAccount = $this->accessibleAccount($user, (int) $validated['destination_account_id'], true);
            $transferCategory = $this->transferCategory($sourceAccount->user_id);
            $amount = round((float) $validated['amount'], 2);

            $this->ensureNoConcurrentDuplicate(
                accountId: $sourceAccount->id,
                transactionDate: (string) $validated['transaction_date'],
                direction: TransactionDirectionEnum::EXPENSE->value,
                amount: $amount,
                description: $validated['description'] ?? null,
                isTransfer: true,
            );
            $this->ensureNoConcurrentDuplicate(
                accountId: $destinationAccount->id,
                transactionDate: (string) $validated['transaction_date'],
                direction: TransactionDirectionEnum::INCOME->value,
                amount: $amount,
                description: $validated['description'] ?? null,
                isTransfer: true,
            );

            $sourceTransaction = Transaction::query()->create([
                'user_id' => $sourceAccount->user_id,
                'created_by_user_id' => $user->id,
                'updated_by_user_id' => $user->id,
                'account_id' => $sourceAccount->id,
                'category_id' => $transferCategory->id,
                'tracked_item_id' => null,
                'transaction_date' => $validated['transaction_date'],
                'direction' => TransactionDirectionEnum::EXPENSE->value,
                'kind' => TransactionKindEnum::MANUAL->value,
                'amount' => $amount,
                'currency' => $this->accountCurrencyCode($sourceAccount),
                ...$this->exchangeSnapshotAttributes($sourceAccount, $amount, (string) $validated['transaction_date']),
                'description' => $validated['description'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'source_type' => TransactionSourceTypeEnum::MANUAL->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $validated['transaction_date'],
                'is_transfer' => true,
            ]);

            $destinationTransaction = Transaction::query()->create([
                'user_id' => $destinationAccount->user_id,
                'created_by_user_id' => $user->id,
                'updated_by_user_id' => $user->id,
                'account_id' => $destinationAccount->id,
                'category_id' => $transferCategory->id,
                'tracked_item_id' => null,
                'transaction_date' => $validated['transaction_date'],
                'direction' => TransactionDirectionEnum::INCOME->value,
                'kind' => TransactionKindEnum::MANUAL->value,
                'amount' => $amount,
                'currency' => $this->accountCurrencyCode($destinationAccount),
                ...$this->exchangeSnapshotAttributes($destinationAccount, $amount, (string) $validated['transaction_date']),
                'description' => $validated['description'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'source_type' => TransactionSourceTypeEnum::MANUAL->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $validated['transaction_date'],
                'is_transfer' => true,
                'related_transaction_id' => $sourceTransaction->id,
            ]);

            $sourceTransaction->forceFill([
                'related_transaction_id' => $destinationTransaction->id,
            ])->save();

            $this->recalculateAffectedAccounts([$sourceAccount, $destinationAccount]);
            $this->reconcileProcessedCreditCardCyclesForTransactions([$sourceTransaction, $destinationTransaction]);

            return $sourceTransaction->fresh(['account', 'category', 'trackedItem', 'relatedTransaction.account', 'createdByUser', 'updatedByUser']);
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function updateTransferAware(User $user, Transaction $transaction, array $validated): Transaction|SharedExpenseLedgerEntry
    {
        return DB::transaction(function () use ($user, $transaction, $validated): Transaction|SharedExpenseLedgerEntry {
            if (! $this->isTransferPayload($validated) && $transaction->is_transfer) {
                return $this->convertTransferToStandard($user, $transaction, $validated);
            }

            $currentTransaction = $transaction;
            $linkedTransaction = null;
            $sourceTransaction = $currentTransaction;
            $destinationTransaction = null;

            if ($transaction->is_transfer) {
                $pair = $this->resolveTransferPair($transaction);
                $currentTransaction = $pair['current'];
                $linkedTransaction = $pair['linked'];

                if ($linkedTransaction instanceof Transaction) {
                    $sourceTransaction = $currentTransaction->direction === TransactionDirectionEnum::EXPENSE
                        ? $currentTransaction
                        : $linkedTransaction;
                    $destinationTransaction = $currentTransaction->direction === TransactionDirectionEnum::INCOME
                        ? $currentTransaction
                        : $linkedTransaction;
                }
            }

            $sourceAccount = $this->accessibleAccount($user, (int) $validated['account_id'], true);
            $destinationAccount = $this->accessibleAccount($user, (int) $validated['destination_account_id'], true);
            $transferCategory = $this->transferCategory($sourceAccount->user_id);
            $amount = round((float) $validated['amount'], 2);

            $affectedAccounts = [];
            $originalCycleCandidates = $this->cycleCandidatesForTransactions([$sourceTransaction, $destinationTransaction]);

            $this->ensureNoConcurrentDuplicate(
                accountId: $sourceAccount->id,
                transactionDate: (string) $validated['transaction_date'],
                direction: TransactionDirectionEnum::EXPENSE->value,
                amount: $amount,
                description: $validated['description'] ?? null,
                isTransfer: true,
                ignoreTransactionId: $sourceTransaction->id,
            );

            $affectedAccounts[] = $this->accessibleAccount($user, (int) $sourceTransaction->account_id, true);

            if ($destinationTransaction instanceof Transaction) {
                $this->ensureNoConcurrentDuplicate(
                    accountId: $destinationAccount->id,
                    transactionDate: (string) $validated['transaction_date'],
                    direction: TransactionDirectionEnum::INCOME->value,
                    amount: $amount,
                    description: $validated['description'] ?? null,
                    isTransfer: true,
                    ignoreTransactionId: $destinationTransaction->id,
                );

                $affectedAccounts[] = $this->accessibleAccount($user, (int) $destinationTransaction->account_id, true);
            }

            // A transfer between own accounts is never scoped or shared with a counterparty.
            $unshared = [
                'scope_id' => null,
                'shared_expense_counterparty_id' => null,
                'shared_expense_paid_by' => null,
                'shared_expense_my_share_cents' => null,
                'shared_expense_counterparty_share_cents' => null,
            ];

            $sourceTransaction->fill([
                ...$unshared,
                'user_id' => $sourceAccount->user_id,
                'updated_by_user_id' => $user->id,
                'account_id' => $sourceAccount->id,
                'category_id' => $transferCategory->id,
                'tracked_item_id' => null,
                'transaction_date' => $validated['transaction_date'],
                'direction' => TransactionDirectionEnum::EXPENSE->value,
                'kind' => TransactionKindEnum::MANUAL->value,
                'amount' => $amount,
                'currency' => $this->accountCurrencyCode($sourceAccount),
                ...$this->exchangeSnapshotAttributes($sourceAccount, $amount, (string) $validated['transaction_date']),
                'description' => $validated['description'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'value_date' => $validated['transaction_date'],
                'is_transfer' => true,
            ]);
            $sourceTransaction->save();

            if (! ($destinationTransaction instanceof Transaction)) {
                $destinationTransaction = new Transaction([
                    'created_by_user_id' => $user->id,
                    'kind' => TransactionKindEnum::MANUAL->value,
                    'source_type' => TransactionSourceTypeEnum::MANUAL->value,
                    'status' => TransactionStatusEnum::CONFIRMED->value,
                ]);
            }

            $destinationTransaction->fill([
                ...$unshared,
                'user_id' => $destinationAccount->user_id,
                'updated_by_user_id' => $user->id,
                'created_by_user_id' => $destinationTransaction->exists
                    ? $destinationTransaction->created_by_user_id
                    : $user->id,
                'account_id' => $destinationAccount->id,
                'category_id' => $transferCategory->id,
                'tracked_item_id' => null,
                'transaction_date' => $validated['transaction_date'],
                'direction' => TransactionDirectionEnum::INCOME->value,
                'kind' => TransactionKindEnum::MANUAL->value,
                'amount' => $amount,
                'currency' => $this->accountCurrencyCode($destinationAccount),
                ...$this->exchangeSnapshotAttributes($destinationAccount, $amount, (string) $validated['transaction_date']),
                'description' => $validated['description'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'value_date' => $validated['transaction_date'],
                'source_type' => TransactionSourceTypeEnum::MANUAL->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'is_transfer' => true,
                'related_transaction_id' => $sourceTransaction->id,
            ]);
            $destinationTransaction->save();

            $sourceTransaction->forceFill([
                'related_transaction_id' => $destinationTransaction->id,
            ])->save();

            $affectedAccounts[] = $sourceAccount;
            $affectedAccounts[] = $destinationAccount;

            $this->recalculateAffectedAccounts($affectedAccounts);
            $this->reconcileProcessedCreditCardCyclesForCandidates([
                ...$originalCycleCandidates,
                ...$this->cycleCandidatesForTransactions([$sourceTransaction, $destinationTransaction]),
            ]);

            return $transaction->fresh(['account', 'category', 'trackedItem', 'relatedTransaction.account', 'createdByUser', 'updatedByUser']);
        });
    }

    /**
     * Drop the other side of the transfer, then edit the remaining movement as a
     * standard one so that scope, sharing and category rules apply to it.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function convertTransferToStandard(User $user, Transaction $transaction, array $validated): Transaction|SharedExpenseLedgerEntry
    {
        $pair = $this->resolveTransferPair($transaction);
        $currentTransaction = $pair['current'];
        $linkedTransaction = $pair['linked'];
        $linkedAccount = null;

        if ($linkedTransaction instanceof Transaction) {
            $linkedAccount = $this->accessibleAccount($user, (int) $linkedTransaction->account_id, true);
            $linkedTransaction->forceFill([
                'updated_by_user_id' => $user->id,
            ])->save();
            $linkedTransaction->delete();
        }

        $currentTransaction->forceFill([
            'is_transfer' => false,
            'related_transaction_id' => null,
        ])->save();

        $result = $this->update($user, $currentTransaction, $validated);

        if ($linkedAccount instanceof Account) {
            $this->recalculateAffectedAccounts([$linkedAccount]);
            $this->reconcileProcessedCreditCardCyclesForCandidates(
                $this->cycleCandidatesForTransactions([$linkedTransaction]),
            );
        }

        return $result;
    }

    protected function recalculateAccountBalances(Account $account): void
    {
        $hasOpeningBalanceTransaction = Transaction::query()->notRectified()
            ->where('account_id', $account->id)
            ->where('kind', TransactionKindEnum::OPENING_BALANCE->value)
            ->exists();
        $runningBalance = $hasOpeningBalanceTransaction
            ? 0.0
            : (float) ($account->opening_balance ?? 0.0);

        $transactions = Transaction::query()->notRectified()
            ->where('account_id', $account->id)
            ->orderBy('transaction_date')
            ->orderByRaw(
                'case when kind = ? then 0 else 1 end asc',
                [TransactionKindEnum::OPENING_BALANCE->value]
            )
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        /** @var Transaction $transaction */
        foreach ($transactions as $transaction) {
            $runningBalance += $this->signedAmount($transaction);
            $this->accountBalanceConstraintService->ensureBalanceAllowed(
                $account,
                $runningBalance,
                $transaction->transaction_date?->toDateString(),
            );

            $transaction->forceFill([
                'balance_after' => round($runningBalance, 2),
            ])->save();
        }

        $this->accountBalanceConstraintService->ensureBalanceAllowed($account, $runningBalance);

        $account->forceFill([
            'current_balance' => round($runningBalance, 2),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function isMovePayload(array $validated): bool
    {
        return ($validated['type_key'] ?? null) === StoreTransactionRequest::MOVE_TYPE_KEY;
    }

    public function recalculateAccount(Account $account): void
    {
        $this->recalculateAccountBalances($account);
    }

    /**
     * @param  array<int, Account>  $accounts
     */
    protected function recalculateAffectedAccounts(array $accounts): void
    {
        foreach (
            collect($accounts)->unique(fn (Account $account): int => $account->id) as $account
        ) {
            $this->recalculateAccountBalances($account);
        }
    }

    /**
     * @return array{
     *     currency_code: string,
     *     base_currency_code: string,
     *     exchange_rate: string,
     *     exchange_rate_date: string,
     *     converted_base_amount: string,
     *     exchange_rate_source: string
     * }
     */
    protected function exchangeSnapshotAttributes(Account $account, float $amount, string $transactionDate): array
    {
        return $this->transactionExchangeSnapshotService->buildForAccount(
            $account,
            $amount,
            $transactionDate,
        );
    }

    protected function accountCurrencyCode(Account $account): string
    {
        return (string) ($account->currency_code ?: $account->currency);
    }

    protected function accessibleAccount(User $user, int $accountId, bool $requireEdit = false): Account
    {
        $account = $this->accessibleAccountsQuery->findAccessibleAccount($user, $accountId, $requireEdit);

        if ($account instanceof Account) {
            return $account;
        }

        throw ValidationException::withMessages([
            'account_uuid' => $requireEdit
                ? __('transactions.validation.account_read_only')
                : __('transactions.validation.account_unavailable'),
        ]);
    }

    protected function signedAmount(Transaction $transaction): float
    {
        $amount = (float) $transaction->amount;

        return match ($transaction->direction) {
            TransactionDirectionEnum::INCOME => $amount,
            TransactionDirectionEnum::EXPENSE => $amount * -1,
            default => 0.0,
        };
    }

    protected function directionFromTypeKey(string $typeKey): string
    {
        return $typeKey === CategoryGroupTypeEnum::INCOME->value
            ? TransactionDirectionEnum::INCOME->value
            : TransactionDirectionEnum::EXPENSE->value;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function storeBalanceAdjustment(User $user, array $validated): Transaction
    {
        return DB::transaction(function () use ($user, $validated): Transaction {
            $account = $this->accessibleAccount($user, (int) $validated['account_id'], true);
            $preview = $this->balanceAdjustmentService->preview(
                $account,
                (string) $validated['transaction_date'],
                (float) $validated['desired_balance']
            );

            if ((float) $preview['absolute_amount'] <= 0.0) {
                throw ValidationException::withMessages([
                    'desired_balance' => __('transactions.validation.balance_adjustment_no_difference'),
                ]);
            }

            $transaction = Transaction::query()->create([
                'user_id' => $account->user_id,
                'created_by_user_id' => $user->id,
                'updated_by_user_id' => $user->id,
                'account_id' => $account->id,
                'scope_id' => null,
                'category_id' => null,
                'tracked_item_id' => null,
                'transaction_date' => $validated['transaction_date'],
                'direction' => $preview['direction'],
                'kind' => TransactionKindEnum::BALANCE_ADJUSTMENT->value,
                'amount' => $preview['absolute_amount'],
                'currency' => $this->accountCurrencyCode($account),
                ...$this->exchangeSnapshotAttributes(
                    $account,
                    round((float) $preview['absolute_amount'], 2),
                    (string) $validated['transaction_date'],
                ),
                'description' => $validated['description'] ?: __('transactions.balance_adjustment.detail'),
                'notes' => $validated['notes'] ?: null,
                'source_type' => TransactionSourceTypeEnum::ADJUSTMENT->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'value_date' => $validated['transaction_date'],
            ]);

            $this->recalculateAffectedAccounts([$account]);
            $this->reconcileProcessedCreditCardCyclesForCandidates([
                $this->cycleCandidateForAccountAndDate($account, (string) $validated['transaction_date']),
            ]);

            return $transaction->fresh(['account', 'category', 'trackedItem', 'createdByUser', 'updatedByUser']);
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function isTransferPayload(array $validated): bool
    {
        return ($validated['type_key'] ?? null) === CategoryGroupTypeEnum::TRANSFER->value;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function isBalanceAdjustmentPayload(array $validated): bool
    {
        return ($validated['type_key'] ?? null) === 'balance_adjustment';
    }

    protected function transferCategory(int $ownerUserId): Category
    {
        return $this->categoryFoundationService->ensureInternalTransferCategoryForUserId($ownerUserId);
    }

    protected function creditCardSettlementCategory(int $ownerUserId): Category
    {
        return $this->categoryFoundationService->ensureCreditCardSettlementCategoryForUserId($ownerUserId);
    }

    /**
     * @param  array<int, array{account_id:int|null, transaction_date:string|null}>  $candidates
     */
    protected function reconcileProcessedCreditCardCyclesForCandidates(array $candidates): void
    {
        $referenceDate = CarbonImmutable::today(config('app.timezone'))->toDateString();

        foreach ($this->processedCycleChargesForCandidates($candidates) as $cycleCharge) {
            $this->reconcileProcessedCreditCardCycleCharge($cycleCharge, $referenceDate);
        }
    }

    /**
     * @param  array<int, Transaction|null>  $transactions
     */
    public function reconcileProcessedCreditCardCyclesForTransactions(array $transactions): void
    {
        $this->reconcileProcessedCreditCardCyclesForCandidates(
            $this->cycleCandidatesForTransactions($transactions),
        );
    }

    /**
     * @param  array<int, array{account_id:int|null, transaction_date:string|null}>  $candidates
     * @return Collection<int, CreditCardCycleCharge>
     */
    protected function processedCycleChargesForCandidates(array $candidates): Collection
    {
        $cycleCharges = collect();

        foreach ($candidates as $candidate) {
            $accountId = isset($candidate['account_id']) && is_numeric($candidate['account_id'])
                ? (int) $candidate['account_id']
                : null;
            $transactionDate = $candidate['transaction_date'] ?? null;

            if ($accountId === null || $transactionDate === null) {
                continue;
            }

            $account = Account::query()
                ->with('accountType:id,code')
                ->find($accountId);

            if (! $account instanceof Account || ! $account->isCreditCard()) {
                continue;
            }

            $cycleChargeId = $this->processedCycleChargeIdForAccountAndDate($account->id, $transactionDate);

            if ($cycleChargeId !== null) {
                $cycleCharge = CreditCardCycleCharge::query()->find($cycleChargeId);

                if ($cycleCharge instanceof CreditCardCycleCharge) {
                    $cycleCharges->push($cycleCharge);
                }
            }
        }

        return $cycleCharges->unique('id')->values();
    }

    protected function reconcileProcessedCreditCardCycleCharge(
        CreditCardCycleCharge $cycleCharge,
        string $referenceDate,
    ): void {
        $creditCardAccount = Account::query()
            ->with('accountType:id,code')
            ->findOrFail($cycleCharge->credit_card_account_id);

        $balanceAtCycleEnd = round(
            $this->balanceAdjustmentService->theoreticalBalanceAt(
                $creditCardAccount,
                $cycleCharge->cycle_end_date->toDateString(),
            ),
            2,
        );
        $postCycleRefundSignedAmount = $this->postCycleRefundSignedAmountForCycleCharge($cycleCharge);
        $targetChargedAmount = round(max(($balanceAtCycleEnd + $postCycleRefundSignedAmount) * -1, 0), 2);
        $currentChargedAmount = $this->currentCreditCardCycleChargedAmount($cycleCharge);
        $deltaAmount = round($targetChargedAmount - $currentChargedAmount, 2);

        $linkedPaymentAccount = $this->linkedPaymentAccountForCycleCharge($cycleCharge);
        $description = __('transactions.credit_card.autopay.description', [
            'account' => $creditCardAccount->name,
            'date' => $cycleCharge->cycle_end_date->format('d/m/Y'),
        ]);

        $meta = is_array($cycleCharge->meta) ? $cycleCharge->meta : [];
        $settlementPair = $this->synchronizeCreditCardSettlementPairForCycleCharge(
            $cycleCharge,
            $linkedPaymentAccount,
            $creditCardAccount,
            $targetChargedAmount,
            $description,
        );
        $adjustmentAmountTotal = round($targetChargedAmount - (float) $cycleCharge->charged_amount, 2);
        $adjustments = collect(data_get($meta, 'adjustments', []));

        if (abs($deltaAmount) >= 0.01) {
            $adjustments->push([
                'delta_amount' => $deltaAmount,
                'previous_amount' => $currentChargedAmount,
                'new_amount' => $targetChargedAmount,
                'payment_transaction_id' => $settlementPair['payment_transaction_id'],
                'card_settlement_transaction_id' => $settlementPair['card_settlement_transaction_id'],
                'processed_at' => CarbonImmutable::parse($referenceDate)->toISOString(),
                'transaction_date' => $referenceDate,
            ]);
        }

        $cycleCharge->forceFill([
            'payment_transaction_id' => $settlementPair['payment_transaction_id'],
            'card_settlement_transaction_id' => $settlementPair['card_settlement_transaction_id'],
            'balance_at_cycle_end' => $balanceAtCycleEnd,
            'meta' => [
                ...$meta,
                'adjustment_amount_total' => $adjustmentAmountTotal,
                'current_charged_amount' => $targetChargedAmount,
                'last_reconciled_balance_at_cycle_end' => $balanceAtCycleEnd,
                'post_cycle_refund_signed_amount' => $postCycleRefundSignedAmount,
                'last_reconciled_at' => CarbonImmutable::parse($referenceDate)->toISOString(),
                'adjustments' => $adjustments->values()->all(),
            ],
        ])->save();
    }

    /**
     * @return array{payment_transaction_id:int|null, card_settlement_transaction_id:int|null}
     */
    protected function synchronizeCreditCardSettlementPairForCycleCharge(
        CreditCardCycleCharge $cycleCharge,
        Account $linkedPaymentAccount,
        Account $creditCardAccount,
        float $targetChargedAmount,
        string $description,
    ): array {
        $this->purgeCreditCardAdjustmentTransactions($cycleCharge);

        $paymentTransaction = $cycleCharge->paymentTransaction()->withTrashed()->first();
        $cardSettlementTransaction = $cycleCharge->cardSettlementTransaction()->withTrashed()->first();

        if ($targetChargedAmount <= 0) {
            if ($paymentTransaction instanceof Transaction) {
                $paymentTransaction->forceDelete();
            }

            if ($cardSettlementTransaction instanceof Transaction) {
                $cardSettlementTransaction->forceDelete();
            }

            $this->recalculateAffectedAccounts([$linkedPaymentAccount, $creditCardAccount]);

            return [
                'payment_transaction_id' => null,
                'card_settlement_transaction_id' => null,
            ];
        }

        if (! $paymentTransaction instanceof Transaction || ! $cardSettlementTransaction instanceof Transaction) {
            $transferPair = $this->storeGeneratedCreditCardSettlementBetweenAccounts(
                $linkedPaymentAccount,
                $creditCardAccount,
                $targetChargedAmount,
                $cycleCharge->payment_due_date->toDateString(),
                (int) $creditCardAccount->user_id,
                $description,
                __('transactions.credit_card.autopay.notes'),
            );

            return [
                'payment_transaction_id' => (int) $transferPair['source']->id,
                'card_settlement_transaction_id' => (int) $transferPair['destination']->id,
            ];
        }

        $paymentTransaction->forceFill([
            'amount' => $targetChargedAmount,
            'transaction_date' => $cycleCharge->payment_due_date->toDateString(),
            'value_date' => $cycleCharge->payment_due_date->toDateString(),
            'description' => $description,
            'notes' => __('transactions.credit_card.autopay.notes'),
        ])->save();

        $cardSettlementTransaction->forceFill([
            'amount' => $targetChargedAmount,
            'transaction_date' => $cycleCharge->payment_due_date->toDateString(),
            'value_date' => $cycleCharge->payment_due_date->toDateString(),
            'description' => $description,
            'notes' => __('transactions.credit_card.autopay.notes'),
        ])->save();

        $this->recalculateAffectedAccounts([$linkedPaymentAccount, $creditCardAccount]);

        return [
            'payment_transaction_id' => (int) $paymentTransaction->id,
            'card_settlement_transaction_id' => (int) $cardSettlementTransaction->id,
        ];
    }

    protected function purgeCreditCardAdjustmentTransactions(CreditCardCycleCharge $cycleCharge): void
    {
        $adjustmentTransactionIds = collect(data_get($cycleCharge->meta, 'adjustments', []))
            ->flatMap(fn (array $adjustment): array => [
                $adjustment['payment_transaction_id'] ?? null,
                $adjustment['card_settlement_transaction_id'] ?? null,
            ])
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($adjustmentTransactionIds->isEmpty()) {
            return;
        }

        Transaction::withTrashed()
            ->whereIn('id', $adjustmentTransactionIds->all())
            ->orderByDesc('id')
            ->get()
            ->each(function (Transaction $transaction): void {
                $transaction->forceDelete();
            });
    }

    protected function postCycleRefundSignedAmountForCycleCharge(CreditCardCycleCharge $cycleCharge): float
    {
        return round(
            Transaction::query()
                ->with('refundedTransaction')
                ->where('account_id', $cycleCharge->credit_card_account_id)
                ->where('kind', TransactionKindEnum::REFUND->value)
                ->whereDate('transaction_date', '>', $cycleCharge->cycle_end_date->toDateString())
                ->whereNotNull('refunded_transaction_id')
                ->get()
                ->filter(function (Transaction $refund) use ($cycleCharge): bool {
                    $originalTransaction = $refund->refundedTransaction;

                    if (! $originalTransaction instanceof Transaction) {
                        return false;
                    }

                    return $this->processedCycleChargeIdForAccountAndDate(
                        (int) $originalTransaction->account_id,
                        $originalTransaction->transaction_date->toDateString(),
                    ) === $cycleCharge->id;
                })
                ->sum(fn (Transaction $refund): float => $this->signedAmount($refund)),
            2,
        );
    }

    protected function currentCreditCardCycleChargedAmount(CreditCardCycleCharge $cycleCharge): float
    {
        $meta = is_array($cycleCharge->meta) ? $cycleCharge->meta : [];

        return round((float) $cycleCharge->charged_amount + (float) data_get($meta, 'adjustment_amount_total', 0), 2);
    }

    protected function linkedPaymentAccountForCycleCharge(CreditCardCycleCharge $cycleCharge): Account
    {
        return Account::query()->findOrFail($cycleCharge->linked_payment_account_id);
    }

    protected function processedCycleChargeIdForAccountAndDate(int $accountId, string $transactionDate): ?int
    {
        return CreditCardCycleCharge::query()
            ->where('credit_card_account_id', $accountId)
            ->whereDate('cycle_end_date', '>=', $transactionDate)
            ->orderBy('cycle_end_date')
            ->value('id');
    }

    /**
     * @return array{account_id:int|null, transaction_date:string|null}
     */
    protected function cycleCandidateForTransaction(?Transaction $transaction): array
    {
        if (! $transaction instanceof Transaction || $transaction->isCreditCardSettlement()) {
            return [];
        }

        $candidates = [[
            'account_id' => (int) $transaction->account_id,
            'transaction_date' => $transaction->transaction_date?->toDateString(),
        ]];

        if ($transaction->kind === TransactionKindEnum::REFUND && $transaction->refunded_transaction_id !== null) {
            $refundedTransaction = $transaction->relationLoaded('refundedTransaction')
                ? $transaction->refundedTransaction
                : Transaction::withTrashed()->find($transaction->refunded_transaction_id);

            if ($refundedTransaction instanceof Transaction) {
                $candidates[] = [
                    'account_id' => (int) $refundedTransaction->account_id,
                    'transaction_date' => $refundedTransaction->transaction_date?->toDateString(),
                ];
            }
        }

        return collect($candidates)
            ->unique(fn (array $candidate): string => sprintf(
                '%s|%s',
                (string) ($candidate['account_id'] ?? ''),
                (string) ($candidate['transaction_date'] ?? ''),
            ))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, Transaction|null>  $transactions
     * @return array<int, array{account_id:int|null, transaction_date:string|null}>
     */
    protected function cycleCandidatesForTransactions(array $transactions): array
    {
        return collect($transactions)
            ->flatMap(fn (?Transaction $transaction): array => $this->cycleCandidateForTransaction($transaction))
            ->all();
    }

    /**
     * @return array{account_id:int|null, transaction_date:string|null}
     */
    protected function cycleCandidateForAccountAndDate(Account $account, string $transactionDate): array
    {
        return $this->cycleCandidateForAccountAndDateId((int) $account->id, $transactionDate);
    }

    /**
     * @return array{account_id:int|null, transaction_date:string|null}
     */
    protected function cycleCandidateForAccountAndDateId(?int $accountId, ?string $transactionDate): array
    {
        return [
            'account_id' => $accountId,
            'transaction_date' => $transactionDate,
        ];
    }

    protected function ensureNoConcurrentDuplicate(
        int $accountId,
        string $transactionDate,
        string $direction,
        float $amount,
        ?string $description,
        bool $isTransfer,
        ?int $ignoreTransactionId = null,
    ): void {
        $normalizedDescription = $this->normalizeDescription($description);

        $duplicates = Transaction::query()
            ->where('account_id', $accountId)
            ->whereDate('transaction_date', $transactionDate)
            ->where('direction', $direction)
            ->where('amount', $amount)
            ->where('is_transfer', $isTransfer)
            ->when(
                $ignoreTransactionId !== null,
                fn ($query) => $query->whereKeyNot($ignoreTransactionId),
            )
            ->get(['id', 'description']);

        $hasDuplicate = $duplicates->contains(function (Transaction $transaction) use ($normalizedDescription): bool {
            return $this->normalizeDescription($transaction->description) === $normalizedDescription;
        });

        if ($hasDuplicate) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.duplicate_transaction_detected'),
            ]);
        }
    }

    protected function normalizeDescription(?string $description): string
    {
        return Str::lower(trim(preg_replace('/\s+/u', ' ', $description ?? '') ?? ''));
    }

    /**
     * @return array{current: Transaction, linked: Transaction|null}
     */
    protected function resolveTransferPair(Transaction $transaction): array
    {
        $linkedTransaction = null;

        if ($transaction->related_transaction_id !== null) {
            $linkedTransaction = Transaction::withTrashed()
                ->find($transaction->related_transaction_id);
        }

        if (! $linkedTransaction instanceof Transaction) {
            $linkedTransaction = Transaction::withTrashed()
                ->where('related_transaction_id', $transaction->id)
                ->first();
        }

        return [
            'current' => $transaction,
            'linked' => $linkedTransaction instanceof Transaction ? $linkedTransaction : null,
        ];
    }

    public function ensureNoLinkedObligation(Transaction $transaction): void
    {
        app(CounterpartyBankMutation::class)->assertGenericMutationAllowed($transaction);
        if ($transaction->creditDebtPayment()->exists() || $transaction->sharedExpenseSettlement()->exists()) {
            throw ValidationException::withMessages(['transaction' => __('transactions.validation.linked_obligation_locked')]);
        }
    }

    protected function ensureDeletionAllowed(Transaction $transaction, bool $allowCreditDebtLinked = false): void
    {
        app(CounterpartyBankMutation::class)->assertGenericMutationAllowed($transaction);
        if ($transaction->sharedExpenseSettlement()->exists()) {
            throw ValidationException::withMessages(['transaction' => __('transactions.validation.linked_obligation_locked')]);
        }
        if ($transaction->refundTransaction()->exists()) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.delete_refunded_original_blocked'),
            ]);
        }

        if (! $allowCreditDebtLinked && $transaction->creditDebtPayment()->exists()) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.delete_credit_debt_payment_blocked'),
            ]);
        }

        if (in_array($transaction->kind, [TransactionKindEnum::MANUAL, TransactionKindEnum::BALANCE_ADJUSTMENT], true)) {
            return;
        }

        if ($transaction->kind === TransactionKindEnum::CREDIT_CARD_SETTLEMENT) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.delete_credit_card_settlement_blocked'),
            ]);
        }

        if ($transaction->kind === TransactionKindEnum::SCHEDULED) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.delete_scheduled_blocked'),
            ]);
        }

        if ($transaction->kind === TransactionKindEnum::OPENING_BALANCE) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.delete_opening_balance_blocked'),
            ]);
        }

        // Refunds are the only remaining kind.
        throw ValidationException::withMessages([
            'transaction' => __('transactions.validation.delete_refund_blocked'),
        ]);
    }

    protected function ensureCreditDebtPaymentTransactionCanBeForceDeleted(Transaction $transaction, CreditDebtPayment $payment): void
    {
        if ((int) $transaction->id !== (int) $payment->transaction_id) {
            throw ValidationException::withMessages([
                'payment' => __('credit_debts.validation.payment_transaction_mismatch'),
            ]);
        }

        if ($transaction->source_type !== TransactionSourceTypeEnum::GENERATED) {
            throw ValidationException::withMessages([
                'payment' => __('credit_debts.validation.payment_transaction_mismatch'),
            ]);
        }

        if (! $transaction->creditDebtPayment()->whereKey($payment->id)->exists()) {
            throw ValidationException::withMessages([
                'payment' => __('credit_debts.validation.payment_transaction_mismatch'),
            ]);
        }
    }

    protected function ensureRestoreAllowed(Transaction $transaction): void
    {
        $this->ensureNoLinkedObligation($transaction);
        if (! $transaction->trashed()) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.restore_not_deleted'),
            ]);
        }

        if ($transaction->kind === TransactionKindEnum::CREDIT_CARD_SETTLEMENT) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.restore_credit_card_settlement_blocked'),
            ]);
        }

        if (! in_array($transaction->kind, [TransactionKindEnum::MANUAL, TransactionKindEnum::BALANCE_ADJUSTMENT], true)) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.restore_blocked'),
            ]);
        }
    }

    protected function ensureForceDeleteAllowed(Transaction $transaction): void
    {
        $this->ensureNoLinkedObligation($transaction);
        if (! $transaction->trashed()) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.force_delete_not_deleted'),
            ]);
        }

        if ($transaction->refundTransaction()->exists()) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.delete_refunded_original_blocked'),
            ]);
        }

        if ($transaction->kind === TransactionKindEnum::CREDIT_CARD_SETTLEMENT) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.force_delete_credit_card_settlement_blocked'),
            ]);
        }

        if (! in_array($transaction->kind, [TransactionKindEnum::MANUAL, TransactionKindEnum::BALANCE_ADJUSTMENT], true)) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.force_delete_blocked'),
            ]);
        }
    }
}
