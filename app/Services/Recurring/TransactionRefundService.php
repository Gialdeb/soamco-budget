<?php

namespace App\Services\Recurring;

use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Enums\TransactionSourceTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\RecurringEntryOccurrence;
use App\Models\Transaction;
use App\Services\Transactions\TransactionExchangeSnapshotService;
use App\Services\Transactions\TransactionMutationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionRefundService
{
    public function __construct(
        protected TransactionMutationService $transactionMutationService,
        protected TransactionExchangeSnapshotService $transactionExchangeSnapshotService,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function refund(Transaction $transaction, array $attributes = []): Transaction
    {
        $transaction->ensureNoPlanRefund();
        $transaction->refresh();
        $this->transactionMutationService->ensureNoLinkedObligation($transaction);
        $transaction->load('refundTransaction', 'recurringOccurrence');
        $refundAmount = isset($attributes['amount']) ? round((float) $attributes['amount'], 2) : round((float) $transaction->amount, 2);

        if ($transaction->kind === TransactionKindEnum::REFUND) {
            throw ValidationException::withMessages([
                'transaction' => __('ui.a_refund_transaction_cannot_be_refunded_6c25b3e9'),
            ]);
        }

        if ($transaction->kind === TransactionKindEnum::OPENING_BALANCE) {
            throw ValidationException::withMessages([
                'transaction' => __('ui.an_opening_balance_cannot_be_refunded_2437ffa4'),
            ]);
        }

        if ($transaction->refundTransaction instanceof Transaction) {
            throw ValidationException::withMessages([
                'transaction' => __('ui.this_transaction_has_already_been_refunded_c8019dc6'),
            ]);
        }

        if ($transaction->recurringOccurrence !== null && ! $this->isLatestConvertedOccurrence($transaction->recurringOccurrence)) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.recurring_refund_only_latest_occurrence'),
            ]);
        }

        if ($refundAmount <= 0 || $refundAmount > round((float) $transaction->amount, 2)) {
            throw ValidationException::withMessages([
                'transaction' => __('ui.the_refund_amount_must_be_greater_than_zero_and_cannot_exceed_th_0670b481'),
            ]);
        }

        return DB::transaction(function () use ($transaction, $attributes, $refundAmount): Transaction {
            $refund = Transaction::query()->create([
                'user_id' => $transaction->user_id,
                'account_id' => $transaction->account_id,
                'scope_id' => $transaction->scope_id,
                'category_id' => $transaction->category_id,
                'merchant_id' => $transaction->merchant_id,
                'tracked_item_id' => $transaction->tracked_item_id,
                'transaction_date' => $attributes['transaction_date'] ?? $transaction->transaction_date,
                'value_date' => $attributes['value_date'] ?? $transaction->value_date ?? $transaction->transaction_date,
                'direction' => $transaction->direction === TransactionDirectionEnum::EXPENSE
                    ? TransactionDirectionEnum::INCOME->value
                    : TransactionDirectionEnum::EXPENSE->value,
                'kind' => TransactionKindEnum::REFUND->value,
                'amount' => $refundAmount,
                'currency' => $transaction->currency,
                ...$this->transactionExchangeSnapshotService->buildForAccount(
                    $transaction->account()->with('user:id,base_currency_code')->firstOrFail(),
                    $refundAmount,
                    (string) ($attributes['transaction_date'] ?? $transaction->transaction_date?->toDateString()),
                ),
                'description' => $attributes['description'] ?? $transaction->description,
                'notes' => $attributes['notes'] ?? $transaction->notes,
                'source_type' => TransactionSourceTypeEnum::GENERATED->value,
                'status' => TransactionStatusEnum::CONFIRMED->value,
                'refunded_transaction_id' => $transaction->id,
            ]);

            if ($transaction->recurringOccurrence !== null) {
                $occurrence = $transaction->recurringOccurrence->newQuery()->withHistoricalPlan()->lockForUpdate()->findOrFail($transaction->recurringOccurrence->id);
                $occurrence->synchronizeSettlementState();
            }

            $this->transactionMutationService->recalculateAccount($refund->account);
            $this->transactionMutationService->reconcileProcessedCreditCardCyclesForTransactions([$transaction, $refund]);

            return $refund->fresh(['refundedTransaction']);
        });
    }

    public function undo(Transaction $refund): Transaction
    {
        $refund->ensureNoPlanRefund();
        $refund->refresh();
        $refund->load('refundedTransaction.recurringOccurrence');

        if ($refund->kind !== TransactionKindEnum::REFUND) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.undo_refund_blocked'),
            ]);
        }

        $originalTransaction = $refund->refundedTransaction;

        if (! $originalTransaction instanceof Transaction) {
            throw ValidationException::withMessages([
                'transaction' => __('transactions.validation.undo_refund_blocked'),
            ]);
        }

        $this->transactionMutationService->ensureNoLinkedObligation($originalTransaction);

        return DB::transaction(function () use ($refund, $originalTransaction): Transaction {
            $occurrence = $originalTransaction->recurringOccurrence?->newQuery()->withHistoricalPlan()->lockForUpdate()->find($originalTransaction->recurringOccurrence->id);
            if ($occurrence !== null && (int) round((float) $refund->amount * 100) > $occurrence->remainingPaymentCents()) {
                throw ValidationException::withMessages(['transaction' => __('transactions.validation.undo_refund_blocked')]);
            }
            $refund->forceDelete();
            $occurrence?->synchronizeSettlementState();

            $this->transactionMutationService->recalculateAccount($originalTransaction->account);
            $this->transactionMutationService->reconcileProcessedCreditCardCyclesForTransactions([$originalTransaction, $refund]);

            return $originalTransaction->fresh(['refundTransaction']);
        });
    }

    protected function isLatestConvertedOccurrence(RecurringEntryOccurrence $occurrence): bool
    {
        $latestConvertedOccurrenceId = $occurrence->newQuery()->withHistoricalPlan()
            ->where('recurring_entry_id', $occurrence->recurring_entry_id)
            ->whereNotNull('converted_transaction_id')
            ->orderByRaw('COALESCE(due_date, expected_date) desc')
            ->orderByDesc('sequence_number')
            ->orderByDesc('id')
            ->value('id');

        return $latestConvertedOccurrenceId === $occurrence->id;
    }
}
