<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Removes what the database would not cascade from a user being deleted:
 * restricted references, append-only history and rows with no foreign key.
 * Must run inside the transaction that deletes the user.
 */
class EraseUserDataService
{
    public function erase(User $user): void
    {
        $accounts = DB::table('accounts')->where('user_id', $user->id)->pluck('id');
        $transactions = DB::table('transactions')->where('user_id', $user->id)->orWhereIn('account_id', $accounts)->pluck('id');
        $categories = DB::table('categories')->where('user_id', $user->id)->pluck('id');
        $entries = DB::table('recurring_entries')->where('user_id', $user->id)->pluck('id');
        $occurrences = DB::table('recurring_entry_occurrences')->whereIn('recurring_entry_id', $entries)->pluck('id');
        $trackedItems = DB::table('tracked_items')->where('user_id', $user->id)->orWhereIn('account_id', $accounts)->pluck('id');

        $this->eraseCounterpartyHistory($user, $trackedItems);
        $this->eraseAliases($user, $trackedItems);

        DB::table('credit_debt_items')->where('user_id', $user->id)->orWhereIn('counterparty_id', $trackedItems)->delete();

        $compounds = DB::table('compound_recurring_entries')
            ->where('user_id', $user->id)
            ->orWhereIn('account_id', $accounts)
            ->orWhereIn('category_id', $categories)
            ->pluck('id');
        DB::table('compound_recurring_components')->whereIn('compound_recurring_entry_id', $compounds)->orWhereIn('recurring_entry_id', $entries)->delete();
        DB::table('compound_recurring_entries')->whereIn('id', $compounds)->delete();

        $refunds = DB::table('recurring_plan_refunds')->where('user_id', $user->id)->orWhereIn('transaction_id', $transactions)->pluck('id');
        DB::table('recurring_plan_refund_payments')
            ->whereIn('recurring_plan_refund_id', $refunds)
            ->orWhereIn('transaction_id', $transactions)
            ->orWhereIn('occurrence_id', $occurrences)
            ->delete();
        DB::table('recurring_plan_refunds')->whereIn('id', $refunds)->delete();

        DB::table('recurring_payment_events')->whereIn('occurrence_id', $occurrences)->orWhereIn('transaction_id', $transactions)->delete();
        $this->reassignPaymentEvents($user);

        $this->eraseSalary($user, $entries, $occurrences);

        DB::table('budgets')->where('user_id', $user->id)->orWhereIn('category_id', $categories)->delete();
        DB::table('transaction_splits')->whereIn('transaction_id', $transactions)->orWhereIn('category_id', $categories)->delete();
        DB::table('transaction_training_samples')->where('user_id', $user->id)->orWhereIn('category_id', $categories)->delete();

        $this->eraseUnconstrained($user);
    }

    /**
     * @param  Collection<int, int>  $trackedItems
     */
    private function eraseCounterpartyHistory(User $user, Collection $trackedItems): void
    {
        $relations = DB::table('counterparty_relations')->where('user_id', $user->id)->orWhereIn('counterparty_id', $trackedItems)->pluck('id');

        $this->permit('relation', $relations);

        $this->deleteChains('counterparty_allocation_entries', $relations, ['reversal_of_id']);
        DB::table('counterparty_operations')->whereIn('relation_id', $relations)->delete();
        $this->deleteChains('counterparty_ledger_entries', $relations, ['reversal_of_id']);
        $this->deleteChains('counterparty_payments', $relations, ['revision_of_id', 'return_of_id']);
        $this->deleteChains('counterparty_obligations', $relations, ['revision_of_id']);
        DB::table('counterparty_source_links')->whereIn('relation_id', $relations)->delete();
        DB::table('counterparty_relations')->whereIn('id', $relations)->delete();
        DB::table('counterparty_sync_issues')->where('user_id', $user->id)->delete();

        $this->revoke('relation', $relations);
    }

    /**
     * Rows that correct other rows of their table go before the corrected ones:
     * the references between them are restricted row by row.
     *
     * @param  Collection<int, int>  $relations
     * @param  list<string>  $references
     */
    private function deleteChains(string $table, Collection $relations, array $references): void
    {
        do {
            $rows = DB::table($table)->whereIn('relation_id', $relations)->get(['id', ...$references]);
            $referenced = $rows->flatMap(fn (object $row): array => array_map(fn (string $column): ?int => $row->{$column}, $references))->filter()->flip();
            $leaves = $rows->pluck('id')->reject(fn (int $id): bool => $referenced->has($id));

            DB::table($table)->whereIn('id', $leaves)->delete();
        } while ($leaves->isNotEmpty());
    }

    /**
     * @param  Collection<int, int>  $trackedItems
     */
    private function eraseAliases(User $user, Collection $trackedItems): void
    {
        $erased = DB::table('tracked_item_aliases')
            ->whereIn('source_tracked_item_id', $trackedItems)
            ->orWhereIn('canonical_tracked_item_id', $trackedItems)
            ->pluck('id');
        $this->permit('alias', $erased);
        DB::table('tracked_item_aliases')->whereIn('id', $erased)->delete();
        $this->revoke('alias', $erased);

        // Merged by this user in a catalog that stays: it now belongs to its owner.
        $kept = DB::table('tracked_item_aliases')
            ->join('tracked_items', 'tracked_items.id', '=', 'tracked_item_aliases.canonical_tracked_item_id')
            ->where('tracked_item_aliases.created_by_user_id', $user->id)
            ->pluck('tracked_items.user_id', 'tracked_item_aliases.id');
        $this->permit('alias', $kept->keys());

        foreach ($kept as $alias => $owner) {
            DB::table('tracked_item_aliases')->where('id', $alias)->update(['created_by_user_id' => $owner]);
        }

        $this->revoke('alias', $kept->keys());
    }

    /**
     * Payments this user recorded on someone else's plans stay with the plan.
     */
    private function reassignPaymentEvents(User $user): void
    {
        DB::table('recurring_payment_events')
            ->join('recurring_entry_occurrences', 'recurring_entry_occurrences.id', '=', 'recurring_payment_events.occurrence_id')
            ->join('recurring_entries', 'recurring_entries.id', '=', 'recurring_entry_occurrences.recurring_entry_id')
            ->where('recurring_payment_events.actor_id', $user->id)
            ->pluck('recurring_entries.user_id', 'recurring_payment_events.id')
            ->each(fn (int $owner, int $event) => DB::table('recurring_payment_events')->where('id', $event)->update(['actor_id' => $owner]));
    }

    /**
     * @param  Collection<int, int>  $entries
     * @param  Collection<int, int>  $occurrences
     */
    private function eraseSalary(User $user, Collection $entries, Collection $occurrences): void
    {
        $employments = DB::table('salary_employments')->where('user_id', $user->id)->pluck('id');
        $schedules = DB::table('salary_schedules')->whereIn('salary_employment_id', $employments)->orWhereIn('recurring_entry_id', $entries)->pluck('id');

        DB::table('salary_occurrence_details')
            ->whereIn('salary_schedule_id', $schedules)
            ->orWhereIn('salary_employment_id', $employments)
            ->orWhereIn('recurring_entry_occurrence_id', $occurrences)
            ->delete();
        DB::table('salary_schedules')->whereIn('id', $schedules)->update(['parent_schedule_id' => null]);
        DB::table('salary_schedules')->whereIn('id', $schedules)->delete();
    }

    /** Personal rows that reference the user without a foreign key. */
    private function eraseUnconstrained(User $user): void
    {
        $type = $user->getMorphClass();

        DB::table('personal_access_tokens')->where('tokenable_type', $type)->where('tokenable_id', $user->id)->delete();
        DB::table('notifications')->where('notifiable_type', $type)->where('notifiable_id', $user->id)->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        DB::table(config('activitylog.table_name', 'activity_log'))
            ->where(fn ($query) => $query->where('causer_type', $type)->where('causer_id', $user->id))
            ->orWhere(fn ($query) => $query->where('subject_type', $type)->where('subject_id', $user->id))
            ->delete();
    }

    /**
     * @param  Collection<int, int>  $records
     */
    private function permit(string $kind, Collection $records): void
    {
        foreach ($records->chunk(500) as $chunk) {
            DB::table('erasure_permits')->insert($chunk->map(fn (int $id): array => ['kind' => $kind, 'record_id' => $id])->values()->all());
        }
    }

    /**
     * @param  Collection<int, int>  $records
     */
    private function revoke(string $kind, Collection $records): void
    {
        DB::table('erasure_permits')->where('kind', $kind)->whereIn('record_id', $records)->delete();
    }
}
