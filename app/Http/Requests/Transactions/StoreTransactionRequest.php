<?php

namespace App\Http\Requests\Transactions;

use App\Concerns\CanonicalTrackedItemInputs;
use App\Enums\CategoryGroupTypeEnum;
use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Services\Accounts\AccessibleAccountsQuery;
use App\Services\SharedExpenses\SharedExpenseAllocation;
use App\Services\Transactions\OperationalTransactionCategoryResolver;
use App\Services\UserYearService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StoreTransactionRequest extends FormRequest
{
    use CanonicalTrackedItemInputs;

    public const BALANCE_ADJUSTMENT_TYPE_KEY = 'balance_adjustment';

    public const MOVE_TYPE_KEY = 'move';

    private const MOVE_ELIGIBLE_TYPE_KEYS = [
        CategoryGroupTypeEnum::INCOME->value,
        CategoryGroupTypeEnum::EXPENSE->value,
        CategoryGroupTypeEnum::BILL->value,
        CategoryGroupTypeEnum::DEBT->value,
        CategoryGroupTypeEnum::SAVING->value,
    ];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userId = $this->user()->id;
        $routeYear = (int) $this->route('year');
        $routeMonth = (int) $this->route('month');
        $daysInMonth = $this->selectedCalendarDate()?->daysInMonth ?? CarbonImmutable::create($routeYear, $routeMonth, 1)->daysInMonth;

        return [
            'payment_occurrence_uuid' => ['nullable', 'uuid', Rule::exists('recurring_entry_occurrences', 'uuid')->whereIn('recurring_entry_id', RecurringEntry::query()->where('user_id', $userId)->select('id'))],
            'payment_is_partial' => ['sometimes', 'boolean'],
            'payment_type' => ['nullable', Rule::in(['advance', 'final'])],
            'final_total_amount' => ['required_if:payment_type,final', 'nullable', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'transaction_template_uuid' => ['nullable', 'uuid', Rule::exists('transaction_templates', 'uuid')->where('user_id', $this->user()->id)->where('is_active', true)],
            'transaction_day' => ['required', 'integer', 'between:1,'.$daysInMonth],
            'target_month' => ['nullable', 'integer', 'between:1,12'],
            'transaction_date' => ['nullable', 'date'],
            'selected_date' => ['nullable', 'date_format:Y-m-d', 'date'],
            'type_key' => ['required', Rule::in([
                CategoryGroupTypeEnum::INCOME->value,
                CategoryGroupTypeEnum::EXPENSE->value,
                CategoryGroupTypeEnum::BILL->value,
                CategoryGroupTypeEnum::DEBT->value,
                CategoryGroupTypeEnum::SAVING->value,
                CategoryGroupTypeEnum::TRANSFER->value,
                self::BALANCE_ADJUSTMENT_TYPE_KEY,
                self::MOVE_TYPE_KEY,
            ])],
            'kind' => ['prohibited'],
            'account_uuid' => [
                Rule::requiredIf(fn (): bool => ! $this->filled('account_id')),
                'nullable',
                'uuid',
            ],
            'account_id' => [
                'nullable',
                'integer',
            ],
            'destination_account_uuid' => ['nullable', 'uuid'],
            'destination_account_id' => [
                Rule::requiredIf(
                    fn (): bool => $this->input('type_key') === CategoryGroupTypeEnum::TRANSFER->value
                ),
                'nullable',
                'integer',
            ],
            'category_uuid' => ['nullable', 'uuid'],
            'category_id' => [
                Rule::requiredIf(
                    fn (): bool => ! in_array(
                        $this->input('type_key'),
                        [CategoryGroupTypeEnum::TRANSFER->value, self::BALANCE_ADJUSTMENT_TYPE_KEY, self::MOVE_TYPE_KEY],
                        true
                    )
                ),
                'nullable',
                'integer',
            ],
            'amount' => [
                Rule::requiredIf(fn (): bool => $this->input('type_key') !== self::BALANCE_ADJUSTMENT_TYPE_KEY),
                'nullable',
                'numeric',
                'gt:0',
                'max:999999999999.99',
            ],
            'desired_balance' => [
                Rule::requiredIf(fn (): bool => $this->input('type_key') === self::BALANCE_ADJUSTMENT_TYPE_KEY),
                'nullable',
                'numeric',
                'min:-999999999999.99',
                'max:999999999999.99',
            ],
            'tracked_item_uuid' => ['nullable', 'uuid'],
            'tracked_item_id' => [
                'nullable',
                'integer',
            ],
            'is_shared_expense' => ['sometimes', 'boolean'],
            'shared_expense_counterparty_uuid' => [
                Rule::requiredIf(fn (): bool => $this->boolean('is_shared_expense')),
                'nullable',
                'uuid',
                Rule::exists('tracked_items', 'uuid')->where(fn ($query) => $query
                    ->where('user_id', $userId)
                    ->where('is_shared_expense_counterpart', true)
                    ->where('is_active', true)
                    ->whereNull('account_id')),
            ],
            'shared_expense_counterparty_id' => ['nullable', 'integer'],
            'shared_expense_paid_by' => [Rule::requiredIf(fn (): bool => $this->boolean('is_shared_expense')), 'nullable', Rule::in(['self', 'counterparty'])],
            'shared_expense_my_share' => [Rule::requiredIf(fn (): bool => $this->boolean('is_shared_expense')), 'nullable', 'regex:/^\d+(?:[\.,]\d{1,2})?$/'],
            'shared_expense_counterparty_share' => [Rule::requiredIf(fn (): bool => $this->boolean('is_shared_expense')), 'nullable', 'regex:/^\d+(?:[\.,]\d{1,2})?$/'],
            'scope_uuid' => ['nullable', 'uuid'],
            'scope_id' => [
                'nullable',
                'integer',
            ],
            'description' => ['nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ];
    }

    public function messages(): array
    {
        return [
            'transaction_day.required' => __('ui.the_transaction_day_is_required_beb61e0c'),
            'transaction_day.integer' => __('ui.the_transaction_day_must_be_numeric_3e43a532'),
            'transaction_day.between' => __('ui.the_selected_day_is_invalid_for_the_displayed_month_4dcc5da0'),
            'selected_date.date_format' => __('ui.the_transaction_date_must_be_valid_bc141f00'),
            'selected_date.date' => __('ui.the_transaction_date_must_be_valid_bc141f00'),
            'transaction_date.date' => __('ui.the_transaction_date_must_be_valid_bc141f00'),
            'type_key.required' => __('ui.select_the_entry_type_7e538728'),
            'type_key.in' => __('ui.the_selected_type_is_invalid_1b2ad0d5'),
            'kind.prohibited' => __('ui.the_transaction_operation_type_cannot_be_set_manually_0e219e82'),
            'account_uuid.required' => __('ui.select_an_account_221fccd7'),
            'destination_account_uuid.required' => __('ui.select_the_destination_account_4cd89370'),
            'category_uuid.required' => __('ui.select_a_category_34d02c0c'),
            'amount.required' => __('ui.the_amount_is_required_1cef6403'),
            'amount.numeric' => __('ui.the_amount_must_be_numeric_ffb82ff8'),
            'amount.gt' => __('ui.the_amount_must_be_greater_than_zero_32aa8efd'),
            'desired_balance.required' => __('ui.the_desired_actual_balance_is_required_4c0c2100'),
            'desired_balance.numeric' => __('ui.the_desired_actual_balance_must_be_numeric_e89b6a7d'),
            'notes.max' => __('ui.the_notes_are_too_long_a7fbf3ce'),
            'description.max' => __('ui.the_description_is_too_long_3033d6bf'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $userId = $this->user()?->id;
        $routeYear = (int) $this->route('year');
        $routeMonth = (int) $this->route('month');
        $routeTransaction = $this->resolvedRouteTransaction();
        $isMoveRequest = $this->input('type_key') === self::MOVE_TYPE_KEY;
        $targetMonth = $this->filled('target_month')
            ? (int) $this->input('target_month')
            : $routeMonth;
        $transactionDay = null;

        $calendarDate = $this->selectedCalendarDate();
        $parsedTransactionDate = null;

        if ($calendarDate !== null) {
            $transactionDay = $calendarDate->day;
            $targetMonth = $calendarDate->month;
        } elseif ($this->filled('transaction_day')) {
            $transactionDay = (int) $this->input('transaction_day');
        } elseif ($this->filled('transaction_date')) {
            try {
                $parsedTransactionDate = CarbonImmutable::parse((string) $this->input('transaction_date'));
                $transactionDay = $parsedTransactionDate->day;

                if ($isMoveRequest && ! $this->filled('target_month')) {
                    $targetMonth = $parsedTransactionDate->month;
                }
            } catch (\Throwable) {
                $transactionDay = null;
            }
        }

        $accountUuid = $this->filled('account_uuid') ? (string) $this->input('account_uuid') : null;
        $destinationAccountUuid = $this->filled('destination_account_uuid')
            ? (string) $this->input('destination_account_uuid')
            : null;
        $categoryUuid = $this->filled('category_uuid') ? (string) $this->input('category_uuid') : null;
        $trackedItemUuid = $this->filled('tracked_item_uuid') ? (string) $this->input('tracked_item_uuid') : null;
        $scopeUuid = $this->filled('scope_uuid') ? (string) $this->input('scope_uuid') : null;
        $sharedExpenseCounterpartyUuid = $this->filled('shared_expense_counterparty_uuid') ? (string) $this->input('shared_expense_counterparty_uuid') : null;

        $this->merge([
            'transaction_day' => $transactionDay,
            'transaction_date' => $calendarDate?->toDateString() ?? ($isMoveRequest && $parsedTransactionDate instanceof CarbonImmutable
                ? $parsedTransactionDate->toDateString()
                : ($transactionDay !== null
                    ? sprintf('%04d-%02d-%02d', $routeYear, $isMoveRequest ? $targetMonth : $routeMonth, $transactionDay)
                    : null)),
            'target_month' => $targetMonth,
            'account_uuid' => $accountUuid,
            'account_id' => $this->filled('account_id')
                ? (int) $this->input('account_id')
                : ($isMoveRequest && $routeTransaction instanceof Transaction
                    ? (int) $routeTransaction->account_id
                    : ($accountUuid === null
                    ? null
                    : Account::query()->where('uuid', $accountUuid)->value('id'))),
            'destination_account_uuid' => $destinationAccountUuid,
            'destination_account_id' => $this->filled('destination_account_id')
                ? (int) $this->input('destination_account_id')
                : ($destinationAccountUuid !== null
                    ? Account::query()->where('uuid', $destinationAccountUuid)->value('id')
                    : null),
            'category_uuid' => $categoryUuid,
            'category_id' => $this->input('type_key') === CategoryGroupTypeEnum::TRANSFER->value
                || $this->input('type_key') === self::BALANCE_ADJUSTMENT_TYPE_KEY
                || $isMoveRequest
                ? null
                : ($this->filled('category_id')
                    ? (int) $this->input('category_id')
                    : ($categoryUuid !== null ? Category::query()->where('uuid', $categoryUuid)->value('id') : null)),
            'amount' => $isMoveRequest && $routeTransaction instanceof Transaction
                ? (float) $routeTransaction->amount
                : ($this->filled('amount') ? (float) $this->input('amount') : null),
            'desired_balance' => $this->filled('desired_balance')
                ? (is_numeric($this->input('desired_balance')) ? round((float) $this->input('desired_balance'), 2) : $this->input('desired_balance'))
                : null,
            'tracked_item_uuid' => $trackedItemUuid,
            'tracked_item_id' => $this->input('type_key') === CategoryGroupTypeEnum::TRANSFER->value
                || $this->input('type_key') === self::BALANCE_ADJUSTMENT_TYPE_KEY
                || $isMoveRequest
                ? null
                : ($this->filled('tracked_item_id')
                    ? (int) $this->input('tracked_item_id')
                    : ($trackedItemUuid !== null ? TrackedItem::query()->where('uuid', $trackedItemUuid)->value('id') : null)),
            'scope_uuid' => $scopeUuid,
            'is_shared_expense' => $this->boolean('is_shared_expense'),
            'shared_expense_counterparty_uuid' => $sharedExpenseCounterpartyUuid,
            'shared_expense_counterparty_id' => $this->boolean('is_shared_expense') && $sharedExpenseCounterpartyUuid !== null
                ? TrackedItem::query()
                    ->ownedBy($userId)
                    ->where('is_shared_expense_counterpart', true)
                    ->where('is_active', true)
                    ->where('uuid', $sharedExpenseCounterpartyUuid)
                    ->value('id')
                : null,
            'shared_expense_paid_by' => $this->boolean('is_shared_expense') ? $this->input('shared_expense_paid_by') : null,
            'shared_expense_my_share' => $this->boolean('is_shared_expense') ? $this->input('shared_expense_my_share') : null,
            'shared_expense_counterparty_share' => $this->boolean('is_shared_expense') ? $this->input('shared_expense_counterparty_share') : null,
            'scope_id' => $this->input('type_key') === CategoryGroupTypeEnum::TRANSFER->value
                || $this->input('type_key') === self::BALANCE_ADJUSTMENT_TYPE_KEY
                || $isMoveRequest
                ? null
                : ($this->filled('scope_id')
                    ? (int) $this->input('scope_id')
                    : ($scopeUuid !== null ? Scope::query()->where('uuid', $scopeUuid)->value('id') : null)),
            'description' => $isMoveRequest && $routeTransaction instanceof Transaction
                ? ($routeTransaction->description ?: null)
                : ($this->filled('description') ? trim((string) $this->input('description')) : null),
            'notes' => $isMoveRequest && $routeTransaction instanceof Transaction
                ? ($routeTransaction->notes ?: null)
                : ($this->filled('notes') ? trim((string) $this->input('notes')) : null),
            'type_key' => $this->filled('type_key') ? (string) $this->input('type_key') : null,
        ]);
        if ($this->isMethod('POST') && ! $routeTransaction instanceof Transaction) {
            $account = app(AccessibleAccountsQuery::class)->editable($this->user())->where('accounts.id', $this->input('account_id'))->first();
            if ($account !== null) {
                $this->canonicalizeNewReference('tracked_item_uuid', 'tracked_item_id', app(OperationalTransactionCategoryResolver::class)->trackedItemCatalogForNewOperation($account));
            }
            $this->canonicalizeNewReference('shared_expense_counterparty_uuid', 'shared_expense_counterparty_id', TrackedItem::query()->ownedBy($this->user()->id));
        }

    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $user = $this->user();
            $accessibleAccounts = app(AccessibleAccountsQuery::class);

            if ($this->boolean('is_shared_expense') && ! $validator->errors()->hasAny([
                'amount',
                'shared_expense_counterparty_uuid',
                'shared_expense_paid_by',
                'shared_expense_my_share',
                'shared_expense_counterparty_share',
            ])) {
                try {
                    $allocation = app(SharedExpenseAllocation::class)->normalize(
                        (string) $this->input('amount'),
                        $this->input('shared_expense_paid_by'),
                        $this->input('shared_expense_my_share'),
                        $this->input('shared_expense_counterparty_share'),
                    );

                    $this->merge([
                        'shared_expense_paid_by' => $allocation['paid_by'],
                        'shared_expense_my_share_cents' => $allocation['my_share_cents'],
                        'shared_expense_counterparty_share_cents' => $allocation['counterparty_share_cents'],
                    ]);
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $validator->errors()->add($field, $messages[0]);
                    }
                }
            }

            $calendarDate = $this->selectedCalendarDate();
            if ($calendarDate !== null && $calendarDate->year !== (int) $this->route('year') && ! $this->isRecurringDateCorrection()) {
                $validator->errors()->add('selected_date', __('transactions.validation.calendar_year_fixed', ['year' => (int) $this->route('year')]));

                return;
            }
            $date = (string) $this->input('transaction_date');
            $routeMonth = (int) $this->route('month');

            // Date and year validation
            if ($date && ! $validator->errors()->has('transaction_date')) {
                app(UserYearService::class)->ensureDateYearIsOpen(
                    $user,
                    $date,
                    'transaction_date'
                );
            }

            $account = null;
            if ($this->filled('account_id')) {
                $accountId = $this->integer('account_id');
                $account = $accessibleAccounts->findAccessibleAccount($user, $accountId, true);

                if (! $account instanceof Account) {
                    $validator->errors()->add(
                        $this->filled('account_uuid') ? 'account_uuid' : 'account_id',
                        $accessibleAccounts->canViewAccountId($user, $accountId)
                            ? __('transactions.validation.account_read_only')
                            : __('transactions.validation.account_unavailable')
                    );
                }
            } elseif ($this->filled('account_uuid')) {
                $validator->errors()->add('account_uuid', __('transactions.validation.account_unavailable'));
            }

            $calendarDate = $this->selectedCalendarDate();
            if ($calendarDate !== null && $calendarDate->month !== $routeMonth && $this->isMethod('PATCH')
                && $this->input('type_key') !== self::MOVE_TYPE_KEY) {
                $transaction = $this->resolvedRouteTransaction();
                if ($transaction === null || (! $this->isMoveTransactionEligible($transaction) && ! $this->isRecurringDateCorrection())
                    || in_array($this->input('type_key'), [CategoryGroupTypeEnum::TRANSFER->value, self::BALANCE_ADJUSTMENT_TYPE_KEY], true)) {
                    $validator->errors()->add('selected_date', __('transactions.validation.move_unavailable'));
                }
            }

            if ($this->input('type_key') === self::BALANCE_ADJUSTMENT_TYPE_KEY) {
                if ($this->isMethod('PATCH')) {
                    $validator->errors()->add('type_key', __('transactions.validation.balance_adjustment_update_blocked'));

                    return;
                }

                if (! $account instanceof Account) {
                    return;
                }

                return;
            }

            if ($this->input('type_key') === self::MOVE_TYPE_KEY) {
                if (! $this->isMethod('PATCH')) {
                    $validator->errors()->add('type_key', __('transactions.validation.move_update_only'));

                    return;
                }

                $routeTransaction = $this->resolvedRouteTransaction();

                if (! $routeTransaction instanceof Transaction) {
                    $validator->errors()->add('type_key', __('transactions.validation.move_unavailable'));

                    return;
                }

                if (! $this->isMoveTransactionEligible($routeTransaction)) {
                    $validator->errors()->add('type_key', __('transactions.validation.move_unavailable'));
                }

                if (
                    ! $validator->errors()->has('transaction_date')
                    && $date !== ''
                    && $routeTransaction->transaction_date?->toDateString() === $date
                ) {
                    $validator->errors()->add('transaction_date', __('transactions.validation.move_same_date'));
                }

                return;
            }

            if ($this->input('type_key') === CategoryGroupTypeEnum::TRANSFER->value) {
                if ($this->filled('destination_account_id')) {
                    $destinationAccountId = $this->integer('destination_account_id');
                    $destinationAccount = $accessibleAccounts->findAccessibleAccount($user, $destinationAccountId, true);

                    if (! $destinationAccount instanceof Account) {
                        $validator->errors()->add(
                            $this->filled('destination_account_uuid') ? 'destination_account_uuid' : 'destination_account_id',
                            $accessibleAccounts->canViewAccountId($user, $destinationAccountId)
                                ? __('transactions.validation.account_read_only')
                                : __('transactions.validation.account_unavailable')
                        );
                    }
                } elseif ($this->filled('destination_account_uuid')) {
                    $validator->errors()->add(
                        'destination_account_uuid',
                        __('transactions.validation.account_unavailable')
                    );
                }

                if (
                    $this->filled('account_id')
                    && $this->filled('destination_account_id')
                    && $this->integer('account_id') === $this->integer('destination_account_id')
                ) {
                    $validator->errors()->add(
                        'destination_account_uuid',
                        __('ui.the_destination_account_must_differ_from_the_source_account_1449e27c')
                    );
                }

                return;
            }

            if (! $account instanceof Account) {
                return;
            }
            $categoryResolver = app(OperationalTransactionCategoryResolver::class);
            $category = $categoryResolver->findCategoryForAccount(
                $account,
                $this->integer('category_id'),
            );

            if (! $category instanceof Category) {
                if ($this->filled('category_uuid')) {
                    $validator->errors()->add('category_uuid', __('transactions.validation.category_unavailable'));
                }

                return;
            }

            if ((int) $category->id !== $this->integer('category_id')) {
                $this->merge([
                    'category_id' => (int) $category->id,
                    'category_uuid' => (string) $category->uuid,
                ]);
            }

            if ($category->group_type === CategoryGroupTypeEnum::TRANSFER) {
                $validator->errors()->add(
                    'category_uuid',
                    __('transactions.validation.transfer_category_reserved')
                );
            }

            if (! $category->is_selectable) {
                $validator->errors()->add(
                    'category_uuid',
                    __('transactions.validation.select_leaf_category')
                );
            }

            if ($category->group_type->value !== $this->input('type_key')) {
                $validator->errors()->add(
                    'category_uuid',
                    __('ui.the_selected_category_does_not_belong_to_the_chosen_type_4efc985f')
                );
            }

            if ($this->filled('scope_id')) {
                $scope = $categoryResolver->findScopeForAccount(
                    $account,
                    $this->integer('scope_id'),
                );

                if (! $scope instanceof Scope) {
                    $validator->errors()->add(
                        $this->filled('scope_uuid') ? 'scope_uuid' : 'scope_id',
                        __('ui.the_selected_scope_is_unavailable_44207377')
                    );
                }
            }

            if (! $this->filled('tracked_item_id')) {
                return;
            }

            $trackedItem = $categoryResolver->findTrackedItemForAccount(
                $account,
                $this->integer('tracked_item_id'),
            );

            if (! $trackedItem instanceof TrackedItem) {
                if ($this->filled('tracked_item_uuid')) {
                    $validator->errors()->add(
                        'tracked_item_uuid',
                        __('ui.the_selected_reference_is_unavailable_05266e81')
                    );
                } elseif ($this->filled('tracked_item_id')) {
                    $validator->errors()->add(
                        'tracked_item_id',
                        __('ui.the_selected_reference_is_unavailable_05266e81')
                    );
                }

                return;
            }

            $settings = is_array($trackedItem->settings) ? $trackedItem->settings : [];
            $groupKeys = collect($settings['transaction_group_keys'] ?? [])
                ->filter(fn ($value): bool => is_string($value) && $value !== '')
                ->values()
                ->all();
            $categoryIds = $trackedItem->compatibleCategories
                ->pluck('id')
                ->map(fn ($value): int => (int) $value)
                ->values()
                ->all();

            if ($groupKeys !== [] && ! in_array((string) $this->input('type_key'), $groupKeys, true)) {
                $validator->errors()->add(
                    $this->filled('tracked_item_uuid') ? 'tracked_item_uuid' : 'tracked_item_id',
                    __('ui.the_reference_does_not_belong_to_the_selected_type_21bfa6d2')
                );
            }

            if (
                $categoryIds !== []
                && count(array_intersect(
                    $categoryIds,
                    $categoryResolver->categoryContextIdsForAccount($account, (int) $category->id)
                )) === 0
            ) {
                $validator->errors()->add(
                    $this->filled('tracked_item_uuid') ? 'tracked_item_uuid' : 'tracked_item_id',
                    __('ui.the_reference_does_not_belong_to_the_selected_category_4f5f0ed5')
                );
            }
        });
    }

    private function isRecurringDateCorrection(): bool
    {
        $transaction = $this->resolvedRouteTransaction();

        return $this->isMethod('PATCH') && $transaction?->recurring_entry_occurrence_id !== null
            && ($transaction->payment_verification_started_at !== null
                || ($transaction->kind === TransactionKindEnum::MANUAL && $transaction->recurringOccurrence?->recurringEntry?->is_amount_variable));
    }

    private function selectedCalendarDate(): ?CarbonImmutable
    {
        $date = $this->input('selected_date');
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day)->startOfDay() : null;
    }

    private function isMoveTransactionEligible(Transaction $transaction): bool
    {
        $transactionTypeKey = $transaction->category()->first()?->group_type?->value
            ?? ($transaction->direction === TransactionDirectionEnum::INCOME
                ? CategoryGroupTypeEnum::INCOME->value
                : CategoryGroupTypeEnum::EXPENSE->value);

        return ! $transaction->is_transfer
            && ! in_array($transaction->kind, [
                TransactionKindEnum::SCHEDULED,
                TransactionKindEnum::OPENING_BALANCE,
                TransactionKindEnum::BALANCE_ADJUSTMENT,
                TransactionKindEnum::REFUND,
            ], true)
            && $transaction->recurring_entry_occurrence_id === null
            && in_array($transactionTypeKey, self::MOVE_ELIGIBLE_TYPE_KEYS, true);

    }

    protected function resolvedRouteTransaction(): ?Transaction
    {
        $routeValue = $this->route('transaction');

        return $routeValue instanceof Transaction ? $routeValue : null;
    }
}
