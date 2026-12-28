<?php

namespace App\Http\Requests\Recurring;

use App\Concerns\CanonicalTrackedItemInputs;
use App\Enums\RecurringEndModeEnum;
use App\Enums\RecurringEntryRecurrenceTypeEnum;
use App\Enums\RecurringEntryStatusEnum;
use App\Enums\RecurringEntryTypeEnum;
use App\Enums\TransactionDirectionEnum;
use App\Models\Category;
use App\Models\Merchant;
use App\Models\RecurringEntry;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Services\Accounts\AccessibleAccountsQuery;
use App\Services\Recurring\RecurringPromotionService;
use App\Services\Transactions\OperationalTransactionCategoryResolver;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreRecurringEntryRequest extends FormRequest
{
    use CanonicalTrackedItemInputs;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userId = $this->user()?->id;

        return [
            ...RecurringPromotionService::rules(),
            'salary' => ['nullable', 'array', Rule::prohibitedIf($this->input('direction') !== 'income' || $this->input('entry_type') !== 'recurring' || $this->boolean('is_shared_expense'))],
            'salary.name' => ['nullable', 'string', 'max:150'],
            'salary.employment_uuid' => ['nullable', 'uuid', Rule::exists('salary_employments', 'uuid')->where('user_id', $userId)],
            'salary.kind' => ['required_with:salary', Rule::in(['ordinary', 'additional', 'other'])],
            'salary.end_date' => ['exclude'],
            'salary.annual_gross_salary' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'salary.annual_gross_salary_currency' => ['nullable', 'string', 'size:3', 'required_with:salary.annual_gross_salary'],
            'salary.additional_schedules' => ['sometimes', 'array', 'max:24'],
            'salary.additional_schedules.*.label' => ['required', 'string', 'max:150'],
            'salary.additional_schedules.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'decimal:0,2'],
            'salary.additional_schedules.*.start_date' => ['required', 'date', 'after_or_equal:start_date'],
            'salary.additional_schedules.*.recurrence_type' => ['required', Rule::in(RecurringEntryRecurrenceTypeEnum::values())],
            'salary.additional_schedules.*.recurrence_interval' => ['sometimes', 'integer', 'min:1'],
            'salary.additional_schedules.*.recurrence_rule' => ['sometimes', 'array'],
            'salary.additional_schedules.*.account_uuid' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:150'],
            'account_id' => ['required', 'integer'],
            'account_uuid' => ['nullable', 'uuid'],
            'scope_id' => ['nullable', 'integer'],
            'scope_uuid' => ['nullable', 'uuid'],
            'category_id' => ['required', 'integer'],
            'category_uuid' => ['nullable', 'uuid'],
            'tracked_item_id' => ['nullable', 'integer'],
            'tracked_item_uuid' => ['nullable', 'uuid'],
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
            'merchant_id' => ['nullable', 'integer'],
            'merchant_uuid' => ['nullable', 'uuid'],
            'description' => ['nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'direction' => ['required', Rule::in([
                TransactionDirectionEnum::INCOME->value,
                TransactionDirectionEnum::EXPENSE->value,
            ])],
            'currency' => ['nullable', 'string', 'size:3'],
            'entry_type' => ['required', Rule::in(RecurringEntryTypeEnum::values())],
            'status' => ['nullable', Rule::in(RecurringEntryStatusEnum::values())],
            'recurrence_type' => ['required', Rule::in(RecurringEntryRecurrenceTypeEnum::values())],
            'recurrence_interval' => ['required', 'integer', 'min:1'],
            'recurrence_rule' => ['nullable', 'array'],
            'start_date' => ['required', 'date'],
            'trial_duration' => ['nullable', 'integer', 'min:1', 'max:3650', Rule::prohibitedIf($this->input('entry_type') === 'installment'), 'required_with:trial_unit'],
            'trial_unit' => ['nullable', Rule::in(['days', 'weeks', 'months']), Rule::prohibitedIf($this->input('entry_type') === 'installment'), 'required_with:trial_duration'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'end_mode' => ['nullable', Rule::in(RecurringEndModeEnum::values())],
            'occurrences_limit' => ['nullable', 'integer', 'min:1'],
            'expected_amount' => ['nullable', 'numeric', 'gt:0'],
            'is_amount_variable' => ['sometimes', 'boolean'],
            'total_amount' => ['nullable', 'numeric', 'gt:0'],
            'installments_count' => ['nullable', 'integer', 'min:1'],
            'confirm_installment_recalculation' => ['sometimes', 'boolean'],
            'auto_generate_occurrences' => ['sometimes', 'boolean'],
            'auto_create_transaction' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'reminder_days_before' => [
                'present',
                'array',
                'max:'.(int) config('reminders.recurring.max_custom_alerts', 3),
            ],
            'reminder_days_before.*' => [
                'required',
                'integer',
                'between:1,'.(int) config('reminders.recurring.max_days_before', 15),
                'distinct:strict',
            ],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return collect([
            'salary' => 'salary', 'salary.name' => 'name', 'salary.employment_uuid' => 'employment',
            'salary.kind' => 'kind', 'salary.annual_gross_salary' => 'gross', 'salary.annual_gross_salary_currency' => 'currency',
            'salary.additional_schedules' => 'additional', 'salary.additional_schedules.*.label' => 'label',
            'salary.additional_schedules.*.amount' => 'amount', 'salary.additional_schedules.*.start_date' => 'date',
            'salary.additional_schedules.*.recurrence_type' => 'cadence', 'salary.additional_schedules.*.recurrence_interval' => 'cadence',
            'salary.additional_schedules.*.recurrence_rule' => 'cadence', 'salary.additional_schedules.*.account_uuid' => 'account',
        ])->map(fn (string $label): string => __('salary.fields.'.$label))->all();
    }

    protected function prepareForValidation(): void
    {
        $user = $this->user();
        $userId = $user?->id;
        $editableAccountQuery = $user === null
            ? null
            : app(AccessibleAccountsQuery::class)->editable($user);

        $this->merge([
            'title' => $this->filled('title') ? trim((string) $this->input('title')) : null,
            'description' => $this->filled('description') ? trim((string) $this->input('description')) : null,
            'notes' => $this->filled('notes') ? trim((string) $this->input('notes')) : null,
            'direction' => $this->filled('direction') ? (string) $this->input('direction') : null,
            'currency' => $this->filled('currency') ? strtoupper(trim((string) $this->input('currency'))) : null,
            'entry_type' => $this->filled('entry_type') ? (string) $this->input('entry_type') : null,
            'status' => $this->filled('status') ? (string) $this->input('status') : RecurringEntryStatusEnum::ACTIVE->value,
            'recurrence_type' => $this->filled('recurrence_type') ? (string) $this->input('recurrence_type') : null,
            'recurrence_interval' => $this->filled('recurrence_interval') ? (int) $this->input('recurrence_interval') : 1,
            'account_id' => $this->resolveAccountId($editableAccountQuery),
            'scope_id' => $this->resolveOwnedId(
                Scope::class,
                'scope_id',
                'scope_uuid',
            ),
            'category_id' => $this->resolveOwnedId(
                Category::class,
                'category_id',
                'category_uuid',
            ),
            'tracked_item_id' => $this->resolveOwnedId(
                TrackedItem::class,
                'tracked_item_id',
                'tracked_item_uuid',
            ),
            'is_shared_expense' => $this->boolean('is_shared_expense'),
            'shared_expense_counterparty_id' => $this->resolveSharedExpenseCounterpartyId(),
            'shared_expense_paid_by' => $this->boolean('is_shared_expense') ? $this->input('shared_expense_paid_by') : null,
            'shared_expense_my_share' => $this->boolean('is_shared_expense') ? $this->input('shared_expense_my_share') : null,
            'shared_expense_counterparty_share' => $this->boolean('is_shared_expense') ? $this->input('shared_expense_counterparty_share') : null,
            'merchant_id' => $this->resolveOwnedId(
                Merchant::class,
                'merchant_id',
                'merchant_uuid',
            ),
            'occurrences_limit' => $this->filled('occurrences_limit') ? (int) $this->input('occurrences_limit') : null,
            'expected_amount' => $this->numericOrRaw('expected_amount'),
            'is_amount_variable' => $this->has('is_amount_variable') ? $this->boolean('is_amount_variable') : false,
            'confirm_installment_recalculation' => $this->has('confirm_installment_recalculation')
                ? $this->boolean('confirm_installment_recalculation')
                : false,
            'total_amount' => $this->numericOrRaw('total_amount'),
            'installments_count' => $this->filled('installments_count') ? (int) $this->input('installments_count') : null,
            'auto_generate_occurrences' => $this->has('auto_generate_occurrences') ? $this->boolean('auto_generate_occurrences') : true,
            'auto_create_transaction' => $this->has('auto_create_transaction') ? $this->boolean('auto_create_transaction') : false,
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : true,
            'reminder_days_before' => collect($this->input('reminder_days_before', []))
                ->map(fn ($days): int => (int) $days)
                ->sort()
                ->values()
                ->all(),
            'end_mode' => $this->filled('end_mode') ? (string) $this->input('end_mode') : RecurringEndModeEnum::NEVER->value,
        ]);
        if ($this->isMethod('POST') && ! $this->route('recurringEntry') instanceof RecurringEntry) {
            $account = app(AccessibleAccountsQuery::class)->editable($this->user())->where('accounts.id', $this->input('account_id'))->first();
            if ($account !== null) {
                $this->canonicalizeNewReference('tracked_item_uuid', 'tracked_item_id', app(OperationalTransactionCategoryResolver::class)->trackedItemCatalogForNewOperation($account));
            }
            $this->canonicalizeNewReference('shared_expense_counterparty_uuid', 'shared_expense_counterparty_id', TrackedItem::query()->ownedBy($this->user()->id));
        }

    }

    /**
     * Cast numeric input, leaving anything else for the validation rules to reject.
     */
    private function numericOrRaw(string $field): mixed
    {
        if (! $this->filled($field)) {
            return null;
        }

        $value = $this->input($field);

        return is_numeric($value) ? (float) $value : $value;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => __('transactions.validation.recurring_end_date_after_start_date'),
            'reminder_days_before.present' => __('transactions.validation.recurring_reminders_invalid'),
            'reminder_days_before.array' => __('transactions.validation.recurring_reminders_invalid'),
            'reminder_days_before.max' => __('transactions.validation.recurring_reminders_max'),
            'reminder_days_before.*.integer' => __('transactions.validation.recurring_reminders_invalid'),
            'reminder_days_before.*.between' => __('transactions.validation.recurring_reminders_range'),
            'reminder_days_before.*.distinct' => __('transactions.validation.recurring_reminders_distinct'),
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    protected function resolveOwnedId(
        string $modelClass,
        string $idField,
        string $uuidField,
    ): ?int {
        if ($this->filled($idField) && is_numeric($this->input($idField))) {
            return (int) $this->input($idField);
        }

        if (! $this->filled($uuidField)) {
            return null;
        }

        $uuid = (string) $this->input($uuidField);

        if (! Str::isUuid($uuid)) {
            return null;
        }

        return $modelClass::query()
            ->where('uuid', $uuid)
            ->value('id');
    }

    protected function resolveAccountId(mixed $editableAccountQuery): ?int
    {
        if ($this->filled('account_id') && is_numeric($this->input('account_id'))) {
            return (int) $this->input('account_id');
        }

        if (! $this->filled('account_uuid') || $editableAccountQuery === null) {
            return null;
        }

        return $editableAccountQuery
            ->where('accounts.uuid', (string) $this->input('account_uuid'))
            ->value('accounts.id');
    }

    protected function resolveSharedExpenseCounterpartyId(): ?int
    {
        if (! $this->boolean('is_shared_expense') || ! $this->filled('shared_expense_counterparty_uuid')) {
            return null;
        }

        return TrackedItem::query()
            ->where('uuid', (string) $this->input('shared_expense_counterparty_uuid'))
            ->where('user_id', $this->user()?->id)
            ->where('is_shared_expense_counterpart', true)
            ->where('is_active', true)
            ->value('id');
    }
}
