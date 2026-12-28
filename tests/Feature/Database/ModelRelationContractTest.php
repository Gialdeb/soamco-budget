<?php

use App\Models\Account;
use App\Models\AccountBalanceSnapshot;
use App\Models\AccountInvitation;
use App\Models\AccountMembership;
use App\Models\AccountOpeningBalance;
use App\Models\AccountReconciliation;
use App\Models\AccountType;
use App\Models\AdminInvitation;
use App\Models\Bank;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingTransaction;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ChangelogItem;
use App\Models\ChangelogItemTranslation;
use App\Models\ChangelogRelease;
use App\Models\ChangelogReleaseTranslation;
use App\Models\ChangelogSection;
use App\Models\ChangelogSectionTranslation;
use App\Models\CommunicationCategoryChannelTemplate;
use App\Models\CommunicationTemplate;
use App\Models\CompoundRecurringEntry;
use App\Models\ContextualHelpEntry;
use App\Models\ContextualHelpEntryTranslation;
use App\Models\CounterpartyAllocationEntry;
use App\Models\CounterpartyLedgerEntry;
use App\Models\CounterpartyObligation;
use App\Models\CounterpartyPayment;
use App\Models\CounterpartyRelation;
use App\Models\CreditCardCycleCharge;
use App\Models\CreditDebtItem;
use App\Models\CreditDebtPayment;
use App\Models\Household;
use App\Models\HouseholdInvitation;
use App\Models\HouseholdMembership;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Models\ImportRow;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeArticleTranslation;
use App\Models\KnowledgeSection;
use App\Models\KnowledgeSectionTranslation;
use App\Models\Merchant;
use App\Models\MerchantAlias;
use App\Models\NotificationTopic;
use App\Models\OutboundMessage;
use App\Models\PushBroadcast;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryAmountChange;
use App\Models\RecurringEntryManualCost;
use App\Models\RecurringEntryOccurrence;
use App\Models\RecurringEntryPeriod;
use App\Models\RecurringPaymentEvent;
use App\Models\ReminderDelivery;
use App\Models\SalaryEmployment;
use App\Models\SalaryOccurrenceComponent;
use App\Models\SalaryOccurrenceDetail;
use App\Models\ScheduledEntry;
use App\Models\Scope;
use App\Models\SupportTicketMessage;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Models\TransactionMatcher;
use App\Models\TransactionReview;
use App\Models\TransactionSplit;
use App\Models\TransactionTrainingSample;
use App\Models\User;
use App\Models\UserBank;
use App\Models\UserNotificationPreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Inserts a minimal raw row, filling every mandatory column that was not given.
 *
 * @param  array<string, mixed>  $values
 */
function g3InsertRow(string $model, array $values = []): Model
{
    DB::statement('PRAGMA defer_foreign_keys = ON');
    DB::statement('PRAGMA ignore_check_constraints = ON');

    $instance = new $model;

    foreach (Schema::getColumns($instance->getTable()) as $column) {
        $name = $column['name'];

        if (array_key_exists($name, $values) || $column['auto_increment'] || $column['nullable'] || $column['default'] !== null) {
            continue;
        }

        $type = strtolower($column['type_name']);

        $values[$name] = match (true) {
            $name === 'uuid' => (string) Str::uuid(),
            in_array($type, ['integer', 'numeric', 'tinyint', 'float', 'double', 'decimal'], true) => random_int(1000, 999999),
            in_array($type, ['datetime', 'date', 'timestamp'], true) => '2026-01-01 00:00:00',
            default => Str::random(3),
        };
    }

    $id = DB::table($instance->getTable())->insertGetId($values);

    return $model::query()->withoutGlobalScopes()->findOrFail($id);
}

test('model relation resolves only the linked records', function (string $model, string $relation, string $related, string $foreignKey) {
    $belongsTo = (new $model)->{$relation}() instanceof BelongsTo;

    if ($belongsTo) {
        $target = g3InsertRow($related);
        g3InsertRow($related);
        $owner = g3InsertRow($model, [$foreignKey => $target->getKey()]);
        $found = $owner->{$relation}()->withoutGlobalScopes()->get();
    } else {
        $owner = g3InsertRow($model);
        $target = g3InsertRow($related, [$foreignKey => $owner->getKey()]);
        g3InsertRow($related, [$foreignKey => $owner->getKey() + 1000]);
        $found = $owner->{$relation}()->get();
    }

    expect($found)->toHaveCount(1)
        ->and($found->first())->toBeInstanceOf($related)
        ->and($found->first()->getKey())->toBe($target->getKey());
})->with([
    [Account::class, 'creditCardCycleCharges', CreditCardCycleCharge::class, 'credit_card_account_id'],
    [Account::class, 'household', Household::class, 'household_id'],
    [Account::class, 'originalOwner', User::class, 'user_id'],
    [AccountBalanceSnapshot::class, 'account', Account::class, 'account_id'],
    [AccountBalanceSnapshot::class, 'import', Import::class, 'import_id'],
    [AccountInvitation::class, 'household', Household::class, 'household_id'],
    [AccountInvitation::class, 'acceptedBy', User::class, 'accepted_by_user_id'],
    [AccountInvitation::class, 'cancelledBy', User::class, 'cancelled_by_user_id'],
    [AccountMembership::class, 'household', Household::class, 'household_id'],
    [AccountMembership::class, 'grantedBy', User::class, 'granted_by_user_id'],
    [AccountMembership::class, 'revokedBy', User::class, 'revoked_by_user_id'],
    [AccountMembership::class, 'restoredBy', User::class, 'restored_by_user_id'],
    [AccountOpeningBalance::class, 'account', Account::class, 'account_id'],
    [AccountOpeningBalance::class, 'creator', User::class, 'created_by'],
    [AccountReconciliation::class, 'account', Account::class, 'account_id'],
    [AccountReconciliation::class, 'adjustmentTransaction', Transaction::class, 'adjustment_transaction_id'],
    [AccountReconciliation::class, 'creator', User::class, 'created_by'],
    [AccountType::class, 'accounts', Account::class, 'account_type_id'],
    [AdminInvitation::class, 'target', User::class, 'target_user_id'],
    [Bank::class, 'accounts', Account::class, 'bank_id'],
    [Bank::class, 'imports', Import::class, 'bank_id'],
    [Bank::class, 'userBanks', UserBank::class, 'bank_id'],
    [BillingPlan::class, 'subscriptions', BillingSubscription::class, 'billing_plan_id'],
    [BillingPlan::class, 'transactions', BillingTransaction::class, 'billing_plan_id'],
    [BillingSubscription::class, 'transactions', BillingTransaction::class, 'billing_subscription_id'],
    [BillingTransaction::class, 'billingSubscription', BillingSubscription::class, 'billing_subscription_id'],
    [Budget::class, 'user', User::class, 'user_id'],
    [Category::class, 'user', User::class, 'user_id'],
    [ChangelogItem::class, 'section', ChangelogSection::class, 'section_id'],
    [ChangelogItemTranslation::class, 'item', ChangelogItem::class, 'item_id'],
    [ChangelogReleaseTranslation::class, 'release', ChangelogRelease::class, 'release_id'],
    [ChangelogSection::class, 'release', ChangelogRelease::class, 'release_id'],
    [ChangelogSectionTranslation::class, 'section', ChangelogSection::class, 'section_id'],
    [CommunicationTemplate::class, 'categoryTemplateMappings', CommunicationCategoryChannelTemplate::class, 'communication_template_id'],
    [CompoundRecurringEntry::class, 'account', Account::class, 'account_id'],
    [ContextualHelpEntryTranslation::class, 'contextualHelpEntry', ContextualHelpEntry::class, 'contextual_help_entry_id'],
    [CounterpartyAllocationEntry::class, 'payment', CounterpartyPayment::class, 'payment_id'],
    [CounterpartyAllocationEntry::class, 'compensation', CounterpartyLedgerEntry::class, 'compensation_entry_id'],
    [CounterpartyAllocationEntry::class, 'reversalOf', CounterpartyAllocationEntry::class, 'reversal_of_id'],
    [CounterpartyAllocationEntry::class, 'actor', User::class, 'actor_id'],
    [CounterpartyLedgerEntry::class, 'reversalOf', CounterpartyLedgerEntry::class, 'reversal_of_id'],
    [CounterpartyLedgerEntry::class, 'transaction', Transaction::class, 'transaction_id'],
    [CounterpartyLedgerEntry::class, 'actor', User::class, 'actor_id'],
    [CounterpartyObligation::class, 'revisionOf', CounterpartyObligation::class, 'revision_of_id'],
    [Household::class, 'owner', User::class, 'owner_user_id'],
    [Household::class, 'accounts', Account::class, 'household_id'],
    [HouseholdInvitation::class, 'household', Household::class, 'household_id'],
    [HouseholdInvitation::class, 'invitedBy', User::class, 'invited_by_user_id'],
    [HouseholdInvitation::class, 'acceptedBy', User::class, 'accepted_by_user_id'],
    [HouseholdInvitation::class, 'cancelledBy', User::class, 'cancelled_by_user_id'],
    [HouseholdMembership::class, 'household', Household::class, 'household_id'],
    [HouseholdMembership::class, 'user', User::class, 'user_id'],
    [HouseholdMembership::class, 'invitedBy', User::class, 'invited_by_user_id'],
    [HouseholdMembership::class, 'revokedBy', User::class, 'revoked_by_user_id'],
    [HouseholdMembership::class, 'restoredBy', User::class, 'restored_by_user_id'],
    [Import::class, 'bank', Bank::class, 'bank_id'],
    [ImportFormat::class, 'imports', Import::class, 'import_format_id'],
    [ImportRow::class, 'transactions', Transaction::class, 'import_row_id'],
    [KnowledgeArticleTranslation::class, 'article', KnowledgeArticle::class, 'article_id'],
    [KnowledgeSectionTranslation::class, 'section', KnowledgeSection::class, 'section_id'],
    [Merchant::class, 'user', User::class, 'user_id'],
    [Merchant::class, 'defaultCategory', Category::class, 'default_category_id'],
    [Merchant::class, 'aliases', MerchantAlias::class, 'merchant_id'],
    [Merchant::class, 'recurringEntries', RecurringEntry::class, 'merchant_id'],
    [Merchant::class, 'scheduledEntries', ScheduledEntry::class, 'merchant_id'],
    [MerchantAlias::class, 'merchant', Merchant::class, 'merchant_id'],
    [NotificationTopic::class, 'userPreferences', UserNotificationPreference::class, 'notification_topic_id'],
    [NotificationTopic::class, 'communicationTemplates', CommunicationTemplate::class, 'notification_topic_id'],
    [RecurringEntryAmountChange::class, 'recurringEntry', RecurringEntry::class, 'recurring_entry_id'],
    [RecurringEntryManualCost::class, 'recurringEntry', RecurringEntry::class, 'recurring_entry_id'],
    [RecurringEntryPeriod::class, 'recurringEntry', RecurringEntry::class, 'recurring_entry_id'],
    [RecurringPaymentEvent::class, 'occurrence', RecurringEntryOccurrence::class, 'occurrence_id'],
    [ReminderDelivery::class, 'user', User::class, 'user_id'],
    [ReminderDelivery::class, 'outboundMessage', OutboundMessage::class, 'outbound_message_id'],
    [SalaryEmployment::class, 'user', User::class, 'user_id'],
    [SalaryOccurrenceComponent::class, 'detail', SalaryOccurrenceDetail::class, 'salary_occurrence_detail_id'],
    [SalaryOccurrenceDetail::class, 'employment', SalaryEmployment::class, 'salary_employment_id'],
    [ScheduledEntry::class, 'user', User::class, 'user_id'],
    [ScheduledEntry::class, 'scope', Scope::class, 'scope_id'],
    [Scope::class, 'user', User::class, 'user_id'],
    [Scope::class, 'accounts', Account::class, 'scope_id'],
    [Scope::class, 'transactions', Transaction::class, 'scope_id'],
    [Scope::class, 'recurringEntries', RecurringEntry::class, 'scope_id'],
    [Scope::class, 'scheduledEntries', ScheduledEntry::class, 'scope_id'],
    [Scope::class, 'budgets', Budget::class, 'scope_id'],
    [SupportTicketMessage::class, 'admin', User::class, 'admin_id'],
    [Transaction::class, 'user', User::class, 'user_id'],
    [Transaction::class, 'importRow', ImportRow::class, 'import_row_id'],
    [Transaction::class, 'linkedTransactions', Transaction::class, 'related_transaction_id'],
    [Transaction::class, 'splits', TransactionSplit::class, 'transaction_id'],
    [Transaction::class, 'reviews', TransactionReview::class, 'transaction_id'],
    [Transaction::class, 'matchedRule', TransactionMatcher::class, 'matched_rule_id'],
    [Transaction::class, 'matchedSample', TransactionTrainingSample::class, 'matched_sample_id'],
    [TransactionMatcher::class, 'user', User::class, 'user_id'],
    [TransactionMatcher::class, 'bank', Bank::class, 'bank_id'],
    [TransactionMatcher::class, 'account', Account::class, 'account_id'],
    [TransactionMatcher::class, 'merchant', Merchant::class, 'merchant_id'],
    [TransactionMatcher::class, 'category', Category::class, 'category_id'],
    [TransactionMatcher::class, 'scope', Scope::class, 'scope_id'],
]);

test('members of a household and users of an account resolve through memberships with pivot data', function () {
    $household = g3InsertRow(Household::class);
    $account = g3InsertRow(Account::class, ['household_id' => $household->id]);
    $user = User::factory()->create();
    User::factory()->create();

    g3InsertRow(HouseholdMembership::class, ['household_id' => $household->id, 'user_id' => $user->id, 'status' => 'active', 'role' => 'member']);
    g3InsertRow(HouseholdMembership::class, ['household_id' => $household->id, 'user_id' => User::factory()->create()->id, 'status' => 'revoked', 'role' => 'member']);
    g3InsertRow(AccountMembership::class, ['account_id' => $account->id, 'user_id' => $user->id, 'status' => 'active', 'role' => 'viewer']);

    expect($household->members()->pluck('users.id'))->toHaveCount(2)
        ->and($household->activeMemberships()->pluck('user_id')->all())->toBe([$user->id])
        ->and($account->users()->sole()->id)->toBe($user->id)
        ->and($account->users()->sole()->pivot->role)->toBe('viewer')
        ->and($household->members()->where('users.id', $user->id)->sole()->pivot->status)->toBe('active');
});

test('category compatible tracked items resolve through the pivot', function () {
    $category = g3InsertRow(Category::class);
    $item = g3InsertRow(TrackedItem::class);
    g3InsertRow(TrackedItem::class);
    DB::table('tracked_item_categories')->insert(['category_id' => $category->id, 'tracked_item_id' => $item->id]);

    expect($category->compatibleTrackedItems()->pluck('tracked_items.id')->all())->toBe([$item->id]);
});

test('reminder delivery resolves the polymorphic record it reminds about', function () {
    $entry = g3InsertRow(ScheduledEntry::class);
    $delivery = g3InsertRow(ReminderDelivery::class, [
        'remindable_type' => $entry->getMorphClass(),
        'remindable_id' => $entry->id,
    ]);

    expect($delivery->remindable->is($entry))->toBeTrue();
});

test('public identifiers are used as route keys', function (string $model) {
    expect((new $model)->getRouteKeyName())->toBe('uuid');
})->with([
    AdminInvitation::class,
    CounterpartyAllocationEntry::class,
    CounterpartyLedgerEntry::class,
    CounterpartyObligation::class,
    CounterpartyPayment::class,
    CounterpartyRelation::class,
    CreditDebtItem::class,
    CreditDebtPayment::class,
    Household::class,
    HouseholdInvitation::class,
    HouseholdMembership::class,
    OutboundMessage::class,
    PushBroadcast::class,
]);
