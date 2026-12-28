<?php

namespace App\Http\Controllers;

use App\Enums\RecurringEndModeEnum;
use App\Enums\RecurringEntryRecurrenceTypeEnum;
use App\Enums\RecurringEntryStatusEnum;
use App\Enums\RecurringEntryTypeEnum;
use App\Enums\TransactionDirectionEnum;
use App\Http\Requests\Recurring\PauseRecurringEntryRequest;
use App\Http\Requests\Recurring\PreviewRecurringEntryExchangeRequest;
use App\Http\Requests\Recurring\PreviewRecurringPromotionRequest;
use App\Http\Requests\Recurring\ReactivateRecurringEntryRequest;
use App\Http\Requests\Recurring\StoreRecurringEntryRequest;
use App\Http\Requests\Recurring\UpdateInstallmentDistributionRequest;
use App\Http\Requests\Recurring\UpdateRecurringEntryRequest;
use App\Http\Requests\RecurringEntryDetailRequest;
use App\Http\Resources\RecurringEntryIndexResource;
use App\Http\Resources\RecurringEntryOccurrenceResource;
use App\Http\Resources\RecurringEntryShowResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\CompoundRecurringEntry;
use App\Models\Merchant;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\RecurringEntryPeriod;
use App\Models\SalaryEmployment;
use App\Models\Scope;
use App\Models\TrackedItem;
use App\Models\Transaction;
use App\Services\Accounts\AccessibleAccountsQuery;
use App\Services\Categories\CategoryFoundationService;
use App\Services\Dashboard\MonthlyTransactionSheetService;
use App\Services\Recurring\CompoundRecurringCostTrendService;
use App\Services\Recurring\DeleteRecurringEntryService;
use App\Services\Recurring\RecalculateInstallmentPlanAmountService;
use App\Services\Recurring\RecurringEntryDetailReadService;
use App\Services\Recurring\RecurringEntryManagementService;
use App\Services\Recurring\RecurringEntryOccurrenceGeneratorService;
use App\Services\Recurring\RecurringEntryPeriodService;
use App\Services\Recurring\RecurringEntryValidatorService;
use App\Services\Recurring\RecurringOccurrenceReadService;
use App\Services\Recurring\RecurringPlanRefundService;
use App\Services\Salary\SalaryEmploymentService;
use App\Services\TrackedItems\PendingTrackedItemService;
use App\Services\TrackedItems\SharedAccountTrackedItemCatalogService;
use App\Services\TrackedItems\TrackedItemIdentityService;
use App\Services\TrackedItems\TrackedItemResolver;
use App\Services\Transactions\OperationalTransactionCategoryResolver;
use App\Services\Transactions\TransactionExchangeSnapshotService;
use App\Services\UserYearService;
use App\Support\Banks\BankNamePresenter;
use App\Supports\CategoryHierarchy;
use App\Supports\HierarchyOptionLabel;
use App\Supports\ManagementContextResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RecurringEntryController extends Controller
{
    public function __construct(
        protected RecurringEntryManagementService $managementService,
        protected RecalculateInstallmentPlanAmountService $installmentAmountRecalculation,
        protected DeleteRecurringEntryService $deleteRecurringEntryService,
        protected ManagementContextResolver $managementContextResolver,
        protected AccessibleAccountsQuery $accessibleAccountsQuery,
        protected OperationalTransactionCategoryResolver $operationalTransactionCategoryResolver,
        protected SharedAccountTrackedItemCatalogService $sharedAccountTrackedItemCatalogService,
        protected TransactionExchangeSnapshotService $transactionExchangeSnapshotService,
        protected UserYearService $userYearService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $payload = $this->buildIndexPayload($request);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('transactions/recurring/Index', $payload);
    }

    public function show(RecurringEntryDetailRequest $request, string $recurringEntry): Response|JsonResponse|RedirectResponse
    {
        $compound = CompoundRecurringEntry::query()->where('uuid', $recurringEntry)->first();
        $requestedEntry = $compound === null ? RecurringEntry::query()->where('uuid', $recurringEntry)->firstOrFail() : null;
        if ($requestedEntry !== null) {
            $this->accessibleRecurringEntry($request, $requestedEntry);
            $compound = $requestedEntry->compoundComponent?->compoundRecurringEntry;
            if ($compound !== null && ! $request->expectsJson()) {
                return to_route('recurring-entries.show', ['recurringEntry' => $compound->uuid, ...$request->query(), 'component' => $requestedEntry->uuid]);
            }
        }
        $owners = null;
        $highlightedOccurrence = null;
        if ($compound !== null) {
            abort_unless($this->accessibleAccountsQuery->canViewAccountId($request->user(), $compound->account_id), 404);
            $compound->load(['components.recurringEntry.account', 'components.recurringEntry.category', 'components.recurringEntry.trackedItem', 'components.recurringEntry.sharedExpenseCounterparty', 'components.recurringEntry.salarySchedule']);
            $owners = new EloquentCollection($compound->components->pluck('recurringEntry')->filter()->all());
            abort_if($owners->isEmpty(), 404);
            foreach ($compound->components as $component) {
                $this->accessibleRecurringEntry($request, $component->recurringEntry);
                $component->setRelation('compoundRecurringEntry', $compound);
                $component->recurringEntry->setRelation('compoundComponent', $component);
            }
            if ($request->filled('highlight')) {
                $highlightedOccurrence = RecurringEntryOccurrence::query()->whereIn('recurring_entry_id', $owners->modelKeys())->where('uuid', $request->input('highlight'))->first();
            }
            $requestedEntry = $request->filled('component') ? $owners->firstWhere('uuid', $request->input('component')) : ($requestedEntry ?? ($highlightedOccurrence === null ? $owners->first(fn ($owner) => ! $owner->isArchivedComponent()) ?? $owners->first() : $owners->find($highlightedOccurrence->recurring_entry_id)));
            abort_if($requestedEntry === null, 404);
        }
        $entry = $this->accessibleRecurringEntry($request, $requestedEntry);
        $editableAccountIds = $this->accessibleAccountsQuery->editableIds($request->user());
        $request->attributes->set('recurring_editable_account_ids', $editableAccountIds);
        request()->attributes->set('recurring_editable_account_ids', $editableAccountIds);
        $entry->load([
            'account',
            'scope',
            'category',
            'trackedItem.websiteIdentity',
            'merchant',
            'createdByUser:id,uuid,name,email',
            'updatedByUser:id,uuid,name,email',
            'sharedExpenseCounterparty',
            'amountChanges',
            'periods',
            'salarySchedule.employment',
        ]);

        $read = app(RecurringEntryDetailReadService::class);
        if ($request->filled('occurrence_year') && $request->expectsJson()) {
            $year = $request->integer('occurrence_year');
            $chunk = $read->page($entry, $year, $request->filled('occurrence_offset') ? $request->integer('occurrence_offset') : null, $request->input('highlight'), $owners, $request->boolean('show_cancelled'));

            return response()->json([
                'year' => $year, 'offset' => $chunk['offset'], 'next_offset' => $chunk['next_offset'], 'show_cancelled' => $chunk['show_cancelled'],
                'occurrences' => RecurringEntryOccurrenceResource::collection($chunk['rows'])->resolve(),
            ]);
        }
        $years = $read->years($entry, $owners);
        $year = $request->integer('occurrence_year', today()->year);
        if ($request->filled('highlight')) {
            $target = $highlightedOccurrence ?? RecurringEntryOccurrence::query()->whereIn('recurring_entry_id', $owners?->modelKeys() ?? [$entry->id])->where('uuid', $request->input('highlight'))->first();
            $year = $target ? ($target->due_date ?? $target->expected_date)->year : $year;
        }
        $chunk = $read->page($entry, $year, null, $request->input('highlight'), $owners, $request->boolean('show_cancelled'));
        $entry->setRelation('occurrences', $chunk['rows']);
        $summary = $read->summary($entry, $owners);
        $years = array_map(fn (array $group): array => [...$group, ...($summary['overdue_by_year'][$group['year']] ?? ['overdue_count' => 0, 'overdue_amount' => 0])], $years);
        unset($summary['overdue_by_year']);
        $entry->setAttribute('detail_summary', $summary);
        $entry->setAttribute('cost_trend', $read->costTrend($entry));
        $entry->setAttribute('compound_cost_trend', $compound === null ? null : app(CompoundRecurringCostTrendService::class)->years($compound));
        if ($entry->entry_type?->value === 'recurring') {
            $entry->load('manualCosts');
        }
        $entry->setAttribute('occurrence_years', $years);
        $entry->setAttribute('occurrence_page', ['year' => $year, 'offset' => $chunk['offset'], 'next_offset' => $chunk['next_offset'], 'show_cancelled' => $chunk['show_cancelled']]);

        $payload = [
            'planRefund' => $compound === null && $entry->entry_type === RecurringEntryTypeEnum::INSTALLMENT && ($owners ?? collect([$entry]))->every(fn ($owner): bool => in_array((int) $owner->account_id, $editableAccountIds, true))
                ? app(RecurringPlanRefundService::class)->preview($request->user(), $compound?->uuid ?? $entry->uuid) : null,
            'recurringEntry' => (new RecurringEntryShowResource($entry))->resolve(),
            'formOptions' => $this->formOptionsPayload($request),
            'dateOptions' => $this->recurringDateOptions($request),
            'compound' => $compound === null ? null : [
                'uuid' => $compound->uuid,
                'name' => $compound->name,
                'url' => route('recurring-entries.show', $compound->uuid),
                'active_component' => $entry->compoundComponent->displayName(),
                'component_uuid' => $entry->compoundComponent->uuid,
                'is_archived' => $entry->isArchivedComponent(),
                'archived_components' => $compound->components->whereNotNull('archived_at')->map(fn ($component): array => [
                    'entry_uuid' => $component->recurringEntry->uuid, 'name' => $component->displayName(),
                    'url' => route('recurring-entries.show', ['recurringEntry' => $compound->uuid, 'component' => $component->recurringEntry->uuid]),
                ])->values()->all(),
                'components' => $compound->components->whereNull('archived_at')->map(fn ($component): array => [
                    'entry_uuid' => $component->recurringEntry->uuid,
                    'name' => $component->displayName(),
                    'url' => route('recurring-entries.show', ['recurringEntry' => $compound->uuid, 'component' => $component->recurringEntry->uuid]),
                ])->values()->all(),
            ],
            'transactionSheet' => Inertia::optional(fn () => app(MonthlyTransactionSheetService::class)->build($request->user(), today()->year, today()->month)),
        ];

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('transactions/recurring/Show', $payload);
    }

    public function store(StoreRecurringEntryRequest $request): RedirectResponse
    {
        $entry = app(TrackedItemIdentityService::class)->withNewReferences([
            'tracked_item_id' => $request->validated('tracked_item_id'),
            'shared_expense_counterparty_id' => $request->validated('shared_expense_counterparty_id'),
        ], fn () => $request->filled('salary')
            ? app(SalaryEmploymentService::class)->create($request->user(), $request->validated())
            : $this->managementService->store($request->user(), $request->validated()));

        if ($request->string('redirect_to')->toString() === 'index') {
            return to_route('recurring-entries.index')
                ->with('success', __('transactions.flash.recurring_created'));
        }

        return to_route('recurring-entries.show', $entry->uuid)
            ->with('success', __('transactions.flash.recurring_created'));
    }

    public function update(UpdateRecurringEntryRequest $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->editableRecurringEntry($request, $recurringEntry);

        $entry = $this->managementService->update(
            $request->user(),
            $entry,
            $request->validated()
        );

        if ($request->string('redirect_to')->toString() === 'index') {
            return to_route('recurring-entries.index')
                ->with('success', __('transactions.flash.recurring_updated'));
        }

        return to_route('recurring-entries.show', $entry->uuid)
            ->with('success', __('transactions.flash.recurring_updated'));
    }

    public function updateInstallmentDistribution(UpdateInstallmentDistributionRequest $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->editableRecurringEntry($request, $recurringEntry);
        $amounts = collect($request->validated('installments'))
            ->mapWithKeys(fn (array $installment): array => [(string) $installment['uuid'] => (float) $installment['amount']])
            ->all();

        $this->installmentAmountRecalculation->updateDistribution($entry, $request->user(), $amounts);

        return to_route('recurring-entries.show', $entry->uuid)
            ->with('success', __('ui.installment_amounts_updated_235bd39c'));
    }

    public function destroy(Request $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        abort_if($recurringEntry->compoundComponent()->exists(), 403, __('compound_recurring.protected_component'));
        $recurringEntry = $this->editableRecurringEntry($request, $recurringEntry);
        if ($recurringEntry->salarySchedule) {
            throw ValidationException::withMessages(['entry' => __('salary.use_end_employment')]);
        }
        $this->deleteRecurringEntryService->delete(
            $this->editableRecurringEntry($request, $recurringEntry)
        );

        return to_route('recurring-entries.index')
            ->with('success', __('transactions.flash.recurring_deleted'));
    }

    public function restore(Request $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        abort_if($recurringEntry->compoundComponent()->exists(), 403, __('compound_recurring.protected_component'));
        $entry = $this->editableRecurringEntry($request, $recurringEntry);
        $this->deleteRecurringEntryService->restore($entry);

        return back()->with('success', __('ui.recurring_plan_restored'));
    }

    public function previewPromotion(PreviewRecurringPromotionRequest $request, RecurringEntryValidatorService $validator, RecurringEntryOccurrenceGeneratorService $generator): JsonResponse
    {
        $data = $request->validated();
        $entry = filled($data['recurring_entry_uuid'] ?? null)
            ? RecurringEntry::query()->where('uuid', $data['recurring_entry_uuid'])->firstOrFail() : null;
        if ($entry !== null) {
            $this->accessibleRecurringEntry($request, $entry);
            abort_unless($this->accessibleAccountsQuery->canEditAccountId($request->user(), $entry->account_id) && ! $entry->isArchivedComponent(), 403);
        }
        $normalized = $validator->validate($request->user(), [...($entry?->getAttributes() ?? []), ...$data], $entry);
        $candidate = $entry ? clone $entry : new RecurringEntry;
        $candidate->fill($normalized);
        $impact = $entry ? $generator->promotionImpact($candidate, $entry) : ['changes' => [], 'confirmation' => null];
        $start = $candidate->firstBillingDate();
        $schedule = $generator->previewScheduleWithinRange($candidate, $start, $start->addYears(2), 6)
            ->map(fn (array $row): array => ['date' => $row['expected_date'], 'amount' => (float) $row['expected_amount'], 'currency' => $candidate->currency])->all();

        return response()->json([...$impact, 'promotion' => $candidate->promotion, 'schedule' => $schedule]);
    }

    public function previewExchangeSnapshot(
        PreviewRecurringEntryExchangeRequest $request,
    ): JsonResponse {
        $account = $this->accessibleAccountsQuery->editable($request->user())
            ->where('accounts.uuid', $request->validated('account_uuid'))
            ->with('user:id,base_currency_code')
            ->first();

        if (! $account instanceof Account) {
            throw ValidationException::withMessages([
                'account_uuid' => __('transactions.validation.account_unavailable'),
            ]);
        }

        try {
            $snapshot = $this->transactionExchangeSnapshotService->buildForAccount(
                $account,
                (float) $request->validated('amount'),
                (string) $request->validated('start_date'),
            );
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'start_date' => $exception->errors()['transaction_date'][0]
                    ?? __('transactions.validation.preview_date_invalid'),
            ]);
        }

        $isMultiCurrency = $snapshot['currency_code'] !== $snapshot['base_currency_code'];

        return response()->json([
            ...$snapshot,
            'amount_raw' => round((float) $request->validated('amount'), 2),
            'converted_base_amount_raw' => (float) $snapshot['converted_base_amount'],
            'is_multi_currency' => $isMultiCurrency,
            'should_preview' => $isMultiCurrency,
        ]);
    }

    public function storeTrackedItemOption(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'draft' => ['sometimes', 'boolean'],
            'website_url' => ['required_if:logo_source,website', 'nullable', 'string', 'max:2048'],
            'logo_identity_uuid' => ['sometimes', 'nullable', 'uuid'],
            'logo_brand_uuid' => ['sometimes', 'nullable', 'uuid'],
            'logo_upload_token' => ['sometimes', 'nullable', 'string', 'max:8192'],
            'logo_source' => ['sometimes', 'in:website'],
            'name' => ['required_without:tracked_item_uuid', 'nullable', 'string', 'max:150'],
            'tracked_item_uuid' => ['nullable', 'uuid'],
            'account_uuid' => ['required', 'uuid'],
            'category_uuid' => ['required', 'uuid'],
            'direction' => ['required', 'in:income,expense'],
        ]);

        $account = $this->accessibleAccountsQuery
            ->editable($request->user())
            ->where('accounts.uuid', $validated['account_uuid'])
            ->first();

        if (! $account instanceof Account) {
            throw ValidationException::withMessages([
                'account_uuid' => __('transactions.validation.account_unavailable'),
            ]);
        }

        $categoryId = Category::query()
            ->where('uuid', $validated['category_uuid'])
            ->value('id');
        $category = $categoryId === null
            ? null
            : $this->operationalTransactionCategoryResolver->findCategoryForAccount($account, (int) $categoryId);

        if (! $category instanceof Category) {
            throw ValidationException::withMessages([
                'category_uuid' => __('ui.the_selected_category_is_unavailable_for_this_account_1b68614c'),
            ]);
        }

        if ($category->direction_type?->value !== $validated['direction']) {
            throw ValidationException::withMessages([
                'direction' => __('ui.the_plan_direction_must_match_the_selected_category_ac9d9e1c'),
            ]);
        }

        if ($request->boolean('draft')) {
            return response()->json(['item' => app(PendingTrackedItemService::class)->preview($request->user(), $validated, $account, $category)]);
        }

        $trackedItem = app(TrackedItemResolver::class)->forAccount(
            actor: $request->user(),
            account: $account,
            name: $validated['name'] ?? null,
            uuid: $validated['tracked_item_uuid'] ?? null,
            category: $category,
            groupKey: $validated['direction'],
        );

        return response()->json([
            'item' => $this->trackedItemOptionPayloadForAccount($account, $trackedItem),
        ]);
    }

    public function pause(PauseRecurringEntryRequest $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->editableRecurringEntry($request, $recurringEntry);
        if ($entry->entry_type === RecurringEntryTypeEnum::RECURRING) {
            $this->managementService->skipNextOccurrences($entry, (int) $request->validated('periods'));
        } else {
            $this->managementService->pause($entry);
        }

        return to_route('recurring-entries.show', $entry->uuid)
            ->with('success', __('ui.scheduled_plan_suspended_7e6ce87a'));
    }

    public function interrupt(Request $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->editableRecurringEntry($request, $recurringEntry);
        if ($entry->entry_type !== RecurringEntryTypeEnum::RECURRING || $entry->salarySchedule !== null) {
            throw ValidationException::withMessages(['entry' => __('ui.restart_only_regular_recurring_plans')]);
        }
        $this->managementService->cancel($entry, RecurringEntryStatusEnum::PAUSED);

        return to_route('recurring-entries.show', $entry->uuid);
    }

    public function reactivate(ReactivateRecurringEntryRequest $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->editableRecurringEntry($request, $recurringEntry);
        app(RecurringEntryPeriodService::class)->reactivate($request->user(), $entry, $request->validated());

        return to_route('recurring-entries.show', $entry->uuid)->with('success', __('ui.plan_reactivated_from_selected_date'));
    }

    public function resume(Request $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->managementService->resume(
            $this->editableRecurringEntry($request, $recurringEntry)
        );

        return to_route('recurring-entries.show', $entry->uuid)
            ->with('success', __('ui.scheduled_plan_reactivated_6ada8af2'));
    }

    public function cancel(Request $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $entry = $this->managementService->cancel(
            $this->editableRecurringEntry($request, $recurringEntry)
        );

        return to_route('recurring-entries.show', $entry->uuid)
            ->with('success', __('ui.scheduled_plan_canceled_357e2cb8'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildIndexPayload(Request $request): array
    {
        $user = $request->user();
        ['year' => $year, 'month' => $month] = $this->managementContextResolver->resolveDashboard($request, $user);

        $month ??= $this->fallbackMonth($year);

        $this->managementContextResolver->persist($user, $year, $month);
        $accessibleAccountIds = $this->accessibleAccountsQuery->ids($user);
        $editableAccountIds = $this->accessibleAccountsQuery->editableIds($user);
        $editableOwnerIds = $this->accessibleAccountsQuery->editableOwnerIds($user);
        $request->attributes->set('recurring_editable_account_ids', $editableAccountIds);

        $query = RecurringEntry::query()
            ->whereDoesntHave('compoundComponent', fn ($component) => $component->whereNotNull('archived_at'))
            ->whereIn('account_id', $accessibleAccountIds)
            ->withExists(['periods as has_activity_periods' => fn ($periods) => $periods->whereIn('kind', RecurringEntryPeriod::OWN_SCHEDULE_KINDS)])
            ->with([
                'account:id,uuid,name,currency',
                'scope:id,uuid,name',
                'category:id,uuid,name',
                'trackedItem:id,uuid,name,website_identity_id',
                'trackedItem.websiteIdentity',
                'merchant:id,uuid,name',
                'salarySchedule.employment',
                'compoundComponent.compoundRecurringEntry.components.recurringEntry',
                'sharedExpenseCounterparty:id,uuid,name',
                'occurrences.convertedTransaction.refundTransaction',
                'createdByUser:id,uuid,name,email',
                'updatedByUser:id,uuid,name,email',
                'occurrences' => fn ($query) => $query
                    ->select([
                        'id',
                        'uuid',
                        'recurring_entry_id',
                        'expected_date',
                        'due_date',
                        'expected_amount',
                        'status',
                        'converted_transaction_id',
                        'matched_transaction_id',
                    ])
                    ->orderByRaw('COALESCE(due_date, expected_date)')
                    ->orderBy('sequence_number')
                    ->orderBy('id'),
            ]);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('entry_type')) {
            $query->where('entry_type', (string) $request->input('entry_type'));
        }

        if ($request->filled('direction')) {
            $query->where('direction', (string) $request->input('direction'));
        }

        if ($request->filled('account_id')) {
            $query->where('account_id', (int) $request->input('account_id'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->input('category_id'));
        }

        if ($request->filled('auto_create_transaction')) {
            $query->where('auto_create_transaction', $request->boolean('auto_create_transaction'));
        }

        if ($request->input('shared_expense') === 'shared') {
            $query->whereNotNull('shared_expense_counterparty_id');
        }

        if ($request->input('shared_expense') === 'not_shared') {
            $query->whereNull('shared_expense_counterparty_id');
        }

        $search = trim((string) $request->input('search', ''));

        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $entryTypes = match (mb_strtolower($search)) {
                'rateale', 'rateali' => ['installment'],
                'ricorrente', 'ricorrenti' => ['recurring'],
                default => [],
            };

            $query->where(function ($builder) use ($needle, $entryTypes): void {
                $builder
                    ->whereRaw(DB::raw('LOWER(title) LIKE ?'), [$needle])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(entry_type) LIKE ?', [$needle])
                    ->orWhereHas('category', fn ($categoryQuery) => $categoryQuery->whereRaw('LOWER(name) LIKE ?', [$needle]))
                    ->orWhereHas('account', fn ($accountQuery) => $accountQuery->whereRaw('LOWER(name) LIKE ?', [$needle]))
                    ->orWhereHas('merchant', fn ($merchantQuery) => $merchantQuery->whereRaw('LOWER(name) LIKE ?', [$needle]))
                    ->orWhereHas('trackedItem', fn ($trackedItemQuery) => $trackedItemQuery->whereRaw('LOWER(name) LIKE ?', [$needle]));

                if ($entryTypes !== []) {
                    $builder->orWhereIn('entry_type', $entryTypes);
                }
            });
        }

        $sort = (string) $request->input('sort', 'created_at');
        $direction = (string) $request->input('direction_sort', 'desc');
        $allowedSorts = ['created_at', 'next_occurrence_date', 'title'];

        $query->orderBy(
            in_array($sort, $allowedSorts, true) ? $sort : 'created_at',
            $direction === 'asc' ? 'asc' : 'desc'
        );

        $entries = $query->get();
        $occurrences = $entries->flatMap(function (RecurringEntry $entry) {
            return $entry->occurrences->each(fn (RecurringEntryOccurrence $occurrence) => $occurrence->setRelation('recurringEntry', $entry));
        });
        app(RecurringOccurrenceReadService::class)->prepare($occurrences);

        return [
            'activePeriod' => $this->activePeriodPayload($year, $month),
            'filters' => [
                'status' => $request->input('status'),
                'entry_type' => $request->input('entry_type'),
                'direction' => $request->input('direction'),
                'account_id' => $request->input('account_id'),
                'category_id' => $request->input('category_id'),
                'auto_create_transaction' => $request->input('auto_create_transaction'),
                'shared_expense' => $request->input('shared_expense'),
                'search' => $search !== '' ? $search : null,
                'sort' => $sort,
                'direction_sort' => $direction,
            ],
            'recurringEntries' => RecurringEntryIndexResource::collection($entries)->resolve(),
            'compoundEntries' => $entries->filter(fn (RecurringEntry $entry): bool => $entry->compoundComponent !== null)
                ->map(fn (RecurringEntry $entry) => $entry->compoundComponent->compoundRecurringEntry)->unique('id')->values()
                ->map(fn ($compound): array => [
                    'uuid' => $compound->uuid, 'name' => $compound->name, 'status' => $compound->derivedStatus(),
                    'components_count' => $compound->components->whereNull('archived_at')->count(),
                    'child_uuids' => $compound->components->whereNull('archived_at')->map(fn ($component) => $component->recurringEntry->uuid)->values()->all(),
                    'url' => route('recurring-entries.show', $compound->uuid),
                ])->all(),
            'monthlyCalendar' => $this->monthlyCalendarPayload($entries, $year, $month, $editableAccountIds),
            'formOptions' => $this->formOptionsPayload($request),
            'dateOptions' => $this->recurringDateOptions($request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function activePeriodPayload(int $year, int $month): array
    {
        $periodStart = CarbonImmutable::create($year, $month, 1)->startOfMonth();

        return [
            'year' => $year,
            'month' => $month,
            'month_label' => $periodStart
                ->locale(app()->getLocale())
                ->translatedFormat('F'),
            'period_label' => $periodStart
                ->locale(app()->getLocale())
                ->translatedFormat('F Y'),
            'starts_at' => $periodStart->toDateString(),
            'ends_at' => $periodStart->endOfMonth()->toDateString(),
        ];
    }

    /**
     * @param  EloquentCollection<int, RecurringEntry>  $entries
     * @return array<string, mixed>
     */
    protected function monthlyCalendarPayload(EloquentCollection $entries, int $year, int $month, array $editableAccountIds = []): array
    {
        $periodStart = CarbonImmutable::create($year, $month, 1)->startOfMonth();
        $periodEnd = $periodStart->endOfMonth();

        if ($entries->isEmpty()) {
            return [
                ...$this->activePeriodPayload($year, $month),
                'summary' => [
                    'entries_count' => 0,
                    'occurrences_count' => 0,
                    'pending_count' => 0,
                    'converted_count' => 0,
                    'planned_income_total' => 0.0,
                    'planned_expense_total' => 0.0,
                    'installment_paid_totals' => [],
                ],
                'days' => [],
            ];
        }

        $occurrences = RecurringEntryOccurrence::query()
            ->whereIn('recurring_entry_id', $entries->modelKeys())
            ->where(function ($query) use ($periodStart, $periodEnd): void {
                $query
                    ->whereDate('due_date', '>=', $periodStart->toDateString())->whereDate('due_date', '<=', $periodEnd->toDateString())
                    ->orWhere(function ($fallbackQuery) use ($periodStart, $periodEnd): void {
                        $fallbackQuery
                            ->whereNull('due_date')
                            ->whereDate('expected_date', '>=', $periodStart->toDateString())->whereDate('expected_date', '<=', $periodEnd->toDateString());
                    });
            })
            ->with([
                'recurringEntry:id,uuid,title,description,direction,entry_type,status,currency,auto_create_transaction,account_id,category_id,tracked_item_id,shared_expense_counterparty_id,start_date,trial_duration,trial_unit',
                'recurringEntry.account:id,uuid,name,currency',
                'recurringEntry.category:id,uuid,name',
                'recurringEntry.trackedItem:id,uuid,name,website_identity_id',
                'recurringEntry.trackedItem.websiteIdentity',
                'recurringEntry.sharedExpenseCounterparty:id,uuid,name',
                'sharedExpenseLedgerEntry.counterparty',
                'paymentAllocations.transaction.refundTransaction',
                'paymentAllocations.transaction.account',
                'paymentAllocations.transaction.trackedItem',
                'settlementTransactions.refundTransaction',
                'settlementTransactions.account',
                'settlementTransactions.trackedItem',
                'matchedTransaction.refundTransaction',
                'matchedTransaction.account',
                'matchedTransaction.trackedItem',
                'convertedTransaction:id,uuid,transaction_date,amount,currency,kind,status,account_id,tracked_item_id',
                'convertedTransaction.account',
                'convertedTransaction.trackedItem',
                'convertedTransaction.refundTransaction:id,uuid,transaction_date,amount,currency,refunded_transaction_id',
            ])
            ->orderByRaw('COALESCE(due_date, expected_date)')
            ->orderBy('sequence_number')
            ->get();
        app(RecurringOccurrenceReadService::class)->prepare($occurrences);

        $groupedDays = $occurrences
            ->groupBy(fn (RecurringEntryOccurrence $occurrence): string => $this->occurrenceDate($occurrence)->toDateString())
            ->map(function ($dayOccurrences, string $date) use ($editableAccountIds): array {
                $incomeTotal = 0.0;
                $expenseTotal = 0.0;
                $pendingCount = 0;
                $convertedCount = 0;

                $mappedOccurrences = $dayOccurrences
                    ->map(function (RecurringEntryOccurrence $occurrence) use (&$incomeTotal, &$expenseTotal, &$pendingCount, &$convertedCount, $editableAccountIds): array {
                        $entry = $occurrence->recurringEntry;
                        $amount = (float) ($occurrence->expected_amount ?? 0);
                        $direction = $entry?->direction?->value;
                        $status = $occurrence->status?->value;
                        $canEdit = $entry !== null
                            && in_array((int) $entry->account_id, $editableAccountIds, true);

                        if (! in_array($status, ['skipped', 'cancelled'], true)) {
                            if ($direction === 'income') {
                                $incomeTotal += $amount;
                            } else {
                                $expenseTotal += $amount;
                            }
                        }

                        if (in_array($status, ['pending', 'generated', 'refunded'], true) && app(RecurringOccurrenceReadService::class)->remaining($occurrence) > 0 && ! $occurrence->isRetiredRefundedHistory()) {
                            $pendingCount++;
                        }

                        if ($occurrence->converted_transaction_id !== null) {
                            $convertedCount++;
                        }

                        return [
                            ...(new RecurringEntryOccurrenceResource($occurrence))->paymentDetails(),
                            'uuid' => $occurrence->uuid,
                            'sequence_number' => $occurrence->sequence_number,
                            'status' => $status,
                            'is_settled' => ! in_array($status, ['skipped', 'cancelled'], true) && $amount > 0 && app(RecurringOccurrenceReadService::class)->remaining($occurrence) === 0,
                            'external_payment' => $occurrence->sharedExpenseLedgerEntry === null ? null : [
                                'uuid' => $occurrence->sharedExpenseLedgerEntry->uuid,
                                'payer' => $occurrence->sharedExpenseLedgerEntry->counterparty?->name,
                                'amount' => $occurrence->sharedExpenseLedgerEntry->total_cents / 100,
                                'date' => $occurrence->sharedExpenseLedgerEntry->entry_date->toDateString(),
                                'currency' => $occurrence->sharedExpenseLedgerEntry->currency,
                                'settled' => $occurrence->externalPaymentCents() >= (int) round((float) $occurrence->expected_amount * 100),
                                'show_url' => route('shared-expenses.index', ['year' => $occurrence->sharedExpenseLedgerEntry->entry_date->year, 'month' => $occurrence->sharedExpenseLedgerEntry->entry_date->month, 'entry' => $occurrence->sharedExpenseLedgerEntry->uuid]),
                            ],
                            'expected_date' => $occurrence->expected_date?->toDateString(),
                            'due_date' => $occurrence->due_date?->toDateString(),
                            'display_date' => $this->occurrenceDate($occurrence)->toDateString(),
                            'remaining_amount' => app(RecurringOccurrenceReadService::class)->remaining($occurrence) / 100,
                            'expected_amount' => $occurrence->expected_amount !== null ? (float) $occurrence->expected_amount : null,
                            'currency' => $entry?->currency,
                            'notes' => $occurrence->notes,
                            'direction' => $direction,
                            'entry_type' => $entry?->entry_type?->value,
                            'title' => $entry?->compoundComponent ? $entry->compoundComponent->compoundRecurringEntry->name.' · '.$entry->compoundComponent->displayName() : $entry?->title,
                            'description' => $entry?->description,
                            'can_convert' => $canEdit
                                && ! $occurrence->paymentAllocations()->exists()
                                && app(RecurringOccurrenceReadService::class)->remaining($occurrence) > 0
                                && ! $occurrence->isRetiredRefundedHistory()
                                && in_array($status, ['pending', 'generated', 'refunded'], true),
                            'can_skip' => $canEdit && $occurrence->converted_transaction_id === null && $occurrence->matched_transaction_id === null && in_array($status, ['pending', 'generated'], true),
                            'can_restore' => $canEdit && $occurrence->converted_transaction_id === null && $occurrence->matched_transaction_id === null && $status === 'skipped',
                            'converted_transaction' => $occurrence->convertedTransaction === null ? null : [
                                'uuid' => $occurrence->convertedTransaction->uuid,
                                'kind' => $occurrence->convertedTransaction->kind?->value,
                                'transaction_date' => $occurrence->convertedTransaction->transaction_date?->toDateString(),
                                'amount' => (float) $occurrence->convertedTransaction->amount,
                                'currency' => $occurrence->convertedTransaction->currency,
                                'show_url' => $this->transactionShowUrl($occurrence->convertedTransaction),
                                'is_refunded' => $occurrence->convertedTransaction->refundTransaction !== null,
                                'can_refund' => $canEdit
                                    && $this->canRefundFromRecurringContext($occurrence)
                                    && in_array($occurrence->convertedTransaction->kind?->value, ['manual', 'scheduled'], true)
                                    && $occurrence->convertedTransaction->refundTransaction === null,
                                'refund_transaction' => $occurrence->convertedTransaction->refundTransaction === null ? null : [
                                    'uuid' => $occurrence->convertedTransaction->refundTransaction->uuid,
                                    'transaction_date' => $occurrence->convertedTransaction->refundTransaction->transaction_date?->toDateString(),
                                    'show_url' => $this->transactionShowUrl($occurrence->convertedTransaction->refundTransaction),
                                ],
                            ],
                            'recurring_entry' => $entry === null ? null : [
                                'uuid' => $entry->uuid,
                                'title' => $entry->compoundComponent ? $entry->compoundComponent->compoundRecurringEntry->name.' · '.$entry->compoundComponent->displayName() : $entry->title,
                                'status' => $entry->status?->value,
                                'can_edit' => $canEdit,
                                'can_delete' => $canEdit && $entry->compoundComponent === null,
                                'auto_create_transaction' => (bool) $entry->auto_create_transaction,
                                'shared_expense_counterparty' => $entry->sharedExpenseCounterparty === null ? null : [
                                    'uuid' => $entry->sharedExpenseCounterparty->uuid,
                                    'name' => $entry->sharedExpenseCounterparty->name,
                                ],
                                'account' => $entry->account === null ? null : [
                                    'uuid' => $entry->account->uuid,
                                    'name' => $entry->account->name,
                                    'currency' => $entry->account->currency,
                                ],
                                'category' => $entry->category === null ? null : [
                                    'uuid' => $entry->category->uuid,
                                    'name' => $entry->category->displayName(),
                                ],
                                'tracked_item' => $entry->trackedItem === null ? null : [
                                    'uuid' => $entry->trackedItem->uuid,
                                    'name' => $entry->trackedItem->name,
                                    'logo_url' => $entry->trackedItem->logoUrl(),
                                ],
                                'show_url' => route('recurring-entries.show', ['recurringEntry' => $entry->compoundComponent?->compoundRecurringEntry?->uuid ?? $entry->uuid, 'highlight' => $occurrence->uuid]),
                            ],
                        ];
                    })
                    ->values()
                    ->all();

                return [
                    'date' => $date,
                    'anchor' => "occurrence-day-{$date}",
                    'income_total' => round($incomeTotal, 2),
                    'expense_total' => round($expenseTotal, 2),
                    'occurrences_count' => count($mappedOccurrences),
                    'pending_count' => $pendingCount,
                    'converted_count' => $convertedCount,
                    'occurrences' => $mappedOccurrences,
                ];
            })
            ->sortKeys()
            ->values();

        return [
            ...$this->activePeriodPayload($year, $month),
            'summary' => [
                'entries_count' => $entries->map(fn (RecurringEntry $entry): string => $entry->compoundComponent !== null
                    ? 'compound:'.$entry->compoundComponent->compound_recurring_entry_id
                    : 'entry:'.$entry->id)->unique()->count(),
                'installment_paid_totals' => $this->installmentPaidTotals($entries),
                'occurrences_count' => $occurrences->count(),
                'pending_count' => $occurrences->filter(
                    fn (RecurringEntryOccurrence $occurrence): bool => in_array($occurrence->status?->value, ['pending', 'generated'], true)
                )->count(),
                'converted_count' => $occurrences->whereNotNull('converted_transaction_id')->count(),
                'planned_income_total' => round($occurrences->sum(function (RecurringEntryOccurrence $occurrence): float {
                    if ($occurrence->recurringEntry?->direction?->value !== 'income') {
                        return 0.0;
                    }

                    return (float) ($occurrence->expected_amount ?? 0);
                }), 2),
                'planned_expense_total' => round($occurrences->sum(function (RecurringEntryOccurrence $occurrence): float {
                    if ($occurrence->recurringEntry?->direction?->value !== 'expense') {
                        return 0.0;
                    }

                    return (float) ($occurrence->expected_amount ?? 0);
                }), 2),
            ],
            'days' => $groupedDays->all(),
        ];
    }

    /** @return array<int, array{currency: string, amount: float}> */
    protected function installmentPaidTotals(EloquentCollection $entries): array
    {
        $ids = $entries->filter(fn (RecurringEntry $entry): bool => $entry->entry_type === RecurringEntryTypeEnum::INSTALLMENT && $entry->direction?->value === 'expense')->modelKeys();
        if ($ids === []) {
            return [];
        }
        $occurrences = RecurringEntryOccurrence::query()->whereIn('recurring_entry_id', $ids)->with([
            'convertedTransaction.refundTransaction', 'matchedTransaction.refundTransaction',
            'paymentAllocations' => fn ($query) => $query->valid()->with('transaction'),
            'sharedExpenseLedgerEntry',
        ])->get();
        $totals = [];
        $seen = [];
        foreach ($occurrences as $occurrence) {
            $ledger = $occurrence->sharedExpenseLedgerEntry;
            if ($occurrence->externalPaymentCents() > 0 && $ledger->entry_date->lte(today())) {
                $totals[$ledger->currency] = ($totals[$ledger->currency] ?? 0) + $occurrence->externalPaymentCents();
            }
            $transaction = $occurrence->convertedTransaction ?? $occurrence->matchedTransaction;
            if (! $transaction || isset($seen[$transaction->id]) || $transaction->direction?->value !== 'expense' || $transaction->status?->value !== 'confirmed' || $transaction->transaction_date->isAfter(today()) || $transaction->refundTransaction?->status?->value === 'confirmed') {
                continue;
            }
            $totals[$transaction->currency] = ($totals[$transaction->currency] ?? 0) + (int) round((float) $transaction->amount * 100);
            $seen[$transaction->id] = true;
        }
        foreach ($occurrences as $occurrence) {
            if ($occurrence->converted_transaction_id || $occurrence->matched_transaction_id) {
                continue;
            }
            foreach ($occurrence->paymentAllocations as $allocation) {
                $transaction = $allocation->transaction;
                if (! $transaction || isset($seen[$transaction->id]) || $transaction->direction?->value !== 'expense' || $transaction->transaction_date->isAfter(today())) {
                    continue;
                }
                $totals[$transaction->currency] = ($totals[$transaction->currency] ?? 0) + $allocation->amount_cents;
            }
        }
        ksort($totals);

        return collect($totals)->map(fn (int $amount, string $currency): array => ['currency' => $currency, 'amount' => $amount / 100])->values()->all();
    }

    protected function occurrenceDate(RecurringEntryOccurrence $occurrence): CarbonImmutable
    {
        return CarbonImmutable::parse(
            $occurrence->due_date?->toDateString() ?? $occurrence->expected_date?->toDateString()
        )->startOfDay();
    }

    protected function fallbackMonth(int $year): int
    {
        $now = now(config('app.timezone'));

        return $year === (int) $now->year ? (int) $now->month : 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function formOptionsPayload(Request $request): array
    {
        $user = $request->user();
        $editableAccounts = $this->accessibleAccountsQuery->getEditable($user);
        $accessibleAccounts = $this->accessibleAccountsQuery->get($user);
        $defaultAccountUuid = Account::query()
            ->defaultOwnedBy($user->id)
            ->value('uuid');

        $existingPlans = RecurringEntry::query()->whereIn('account_id', $accessibleAccounts->modelKeys())
            ->whereHas('trackedItem')->whereIn('status', ['active', 'paused', 'cancelled'])
            ->where(function (Builder $plans): void {
                $plans->where(fn (Builder $recurring) => $recurring->where('entry_type', 'recurring')->where('end_mode', 'never')->whereNull('end_date'))
                    ->orWhere(fn (Builder $installments) => $installments->where('entry_type', 'installment')
                        ->whereHas('occurrences', fn (Builder $rows) => $rows->whereIn('status', ['pending', 'generated', 'refunded'])->where('expected_amount', '>', 0)));
            })
            ->addSelect(['upcoming_due_date' => RecurringEntryOccurrence::query()
                ->selectRaw('COALESCE(due_date, expected_date)')
                ->whereColumn('recurring_entry_id', 'recurring_entries.id')
                ->whereIn('status', ['pending', 'generated', 'refunded'])
                ->whereRaw(DB::raw('COALESCE(due_date, expected_date) >= ?'), [today()->toDateString()])
                ->orderByRaw('COALESCE(due_date, expected_date)')->orderBy('sequence_number')->limit(1)])
            ->with(['trackedItem.websiteIdentity', 'account', 'periods', 'salarySchedule'])->orderBy('title')->orderBy('id')->get();
        $installmentRows = RecurringEntryOccurrence::query()
            ->whereIn('recurring_entry_id', $existingPlans->where('entry_type', RecurringEntryTypeEnum::INSTALLMENT)->modelKeys())
            ->whereIn('status', ['pending', 'generated', 'refunded'])->where('expected_amount', '>', 0)
            ->orderByRaw('COALESCE(due_date, expected_date)')->orderBy('sequence_number')->get();
        $occurrenceReader = app(RecurringOccurrenceReadService::class);
        $occurrenceReader->prepare($installmentRows);
        $openInstallments = $installmentRows->filter(fn (RecurringEntryOccurrence $row): bool => $occurrenceReader->remaining($row) > 0)->groupBy('recurring_entry_id');
        $existingPlanCandidates = $existingPlans
            ->filter(fn (RecurringEntry $entry): bool => $entry->entry_type !== RecurringEntryTypeEnum::INSTALLMENT || $openInstallments->has($entry->id))
            ->map(function (RecurringEntry $entry) use ($editableAccounts, $openInstallments, $occurrenceReader): array {
                $nextInstallment = $openInstallments->get($entry->id)?->first();

                return [
                    'uuid' => $entry->uuid, 'title' => $entry->title, 'reference_uuid' => $entry->trackedItem->uuid,
                    'reference_logo_url' => $entry->trackedItem->logoUrl(),
                    'installment_amount' => $nextInstallment ? (float) $nextInstallment->expected_amount : null,
                    'installment_remaining_amount' => $nextInstallment ? $occurrenceReader->remaining($nextInstallment) / 100 : null,
                    'reference_name' => $entry->trackedItem->name, 'account_uuid' => $entry->account->uuid, 'account_name' => $entry->account->name,
                    'status' => $entry->status->value,
                    'currency' => $entry->currency, 'amount' => $entry->expected_amount !== null ? (float) $entry->expected_amount : null,
                    'total_amount' => $entry->total_amount !== null ? (float) $entry->total_amount : null,
                    'recurrence_type' => $entry->recurrence_type->value, 'recurrence_interval' => $entry->recurrence_interval,
                    'next_due_on' => $nextInstallment ? ($nextInstallment->due_date ?? $nextInstallment->expected_date)->toDateString() : ($entry->upcoming_due_date ? CarbonImmutable::parse($entry->upcoming_due_date)->toDateString() : null),
                    'activated_on' => $entry->periods->last()?->starts_on?->toDateString() ?? $entry->start_date?->toDateString(),
                    'cancelled_on' => $entry->periods->where('ended_reason', 'cancelled')->last()?->ended_at?->toDateString(),
                    'can_reactivate' => $editableAccounts->contains('id', $entry->account_id)
                        && in_array($entry->status, [RecurringEntryStatusEnum::CANCELLED, RecurringEntryStatusEnum::PAUSED], true)
                        && $entry->entry_type === RecurringEntryTypeEnum::RECURRING && $entry->salarySchedule === null,
                    'url' => route('recurring-entries.show', ['recurringEntry' => $entry->uuid]),
                    'reactivation_url' => route('recurring-entries.show', ['recurringEntry' => $entry->uuid, 'reactivate' => 1]),
                ];
            })->values()->all();

        return [
            'existing_plan_candidates' => $existingPlanCandidates,
            'default_account_uuid' => $defaultAccountUuid,
            'accounts' => $editableAccounts
                ->map(fn (Account $account): array => [
                    'value' => $account->uuid,
                    'label' => $account->name,
                    'bank_name' => BankNamePresenter::forAccount($account),
                    'full_path' => $this->recurringAccountFullPath($account),
                    'currency' => $account->currency,
                    'account_type_code' => $account->accountType?->code,
                    'is_default' => (bool) $account->is_default,
                    'owner_user_id' => (int) $account->user_id,
                    'category_contributor_user_ids' => $this->operationalTransactionCategoryResolver->contributorUserIdsForAccount($account),
                    'scope_contributor_user_ids' => $this->operationalTransactionCategoryResolver->contributorUserIdsForAccount($account),
                    'tracked_item_contributor_user_ids' => $this->operationalTransactionCategoryResolver->contributorUserIdsForAccount($account),
                    'is_owned' => (bool) $account->getAttribute('is_owned'),
                    'is_shared' => (bool) $account->getAttribute('is_shared'),
                    'membership_role' => $account->getAttribute('membership_role'),
                    'membership_status' => $account->getAttribute('membership_status'),
                    'can_edit' => (bool) $account->getAttribute('can_edit'),
                    'uses_account_scoped_catalog' => $this->sharedAccountTrackedItemCatalogService->usesAccountScopedCatalog($account),
                ])
                ->all(),
            'filter_accounts' => $accessibleAccounts
                ->map(fn (Account $account): array => [
                    'value' => (string) $account->id,
                    'label' => $this->recurringAccountLabel($account),
                    'currency' => $account->currency,
                    'account_type_code' => $account->accountType?->code,
                    'is_owned' => (bool) $account->getAttribute('is_owned'),
                    'is_shared' => (bool) $account->getAttribute('is_shared'),
                    'membership_role' => $account->getAttribute('membership_role'),
                    'membership_status' => $account->getAttribute('membership_status'),
                    'can_edit' => (bool) $account->getAttribute('can_edit'),
                ])
                ->all(),
            'scopes' => $editableAccounts
                ->flatMap(
                    fn (Account $account) => $this->operationalTransactionCategoryResolver->scopesForAccount($account)
                )
                ->unique('id')
                ->sortBy('name')
                ->values()
                ->map(fn (Scope $scope): array => [
                    'value' => $scope->uuid,
                    'label' => $scope->name,
                    'owner_user_id' => (int) $scope->user_id,
                ])
                ->all(),
            'categories' => $editableAccounts
                ->mapWithKeys(fn (Account $account): array => [
                    $account->uuid => $this->categoryOptionsForAccount($account),
                ])
                ->all(),
            'tracked_items' => $editableAccounts
                ->mapWithKeys(fn (Account $account): array => [
                    $account->uuid => $this->trackedItemOptionsForAccount($account),
                ])
                ->all(),
            'shared_expense_counterparties' => app(TrackedItemResolver::class)->counterpartyOptions($user->id),
            'salary_employments' => SalaryEmployment::query()->where('user_id', $user->id)->with('schedules.recurringEntry.account', 'schedules.recurringEntry.trackedItem')->orderBy('name')->get()->map(function (SalaryEmployment $employment): array {
                $entry = $employment->schedules->firstWhere('kind', 'ordinary')?->recurringEntry;

                return ['uuid' => $employment->uuid, 'name' => $employment->name, 'automatic' => (bool) $entry?->auto_create_transaction, 'account_uuid' => $entry?->account?->uuid, 'reference_uuid' => $entry?->trackedItem?->uuid];
            })->all(),
            'merchants' => Merchant::query()
                ->whereIn('user_id', $editableAccounts->pluck('user_id')->unique()->all() !== [] ? $editableAccounts->pluck('user_id')->unique()->all() : [0])
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['uuid', 'name'])
                ->map(fn (Merchant $merchant): array => [
                    'value' => $merchant->uuid,
                    'label' => $merchant->name,
                ])
                ->all(),
            'directions' => collect([
                TransactionDirectionEnum::INCOME,
                TransactionDirectionEnum::EXPENSE,
            ])->map(fn (TransactionDirectionEnum $direction): array => [
                'value' => $direction->value,
                'label' => $direction->label(),
            ])->values()->all(),
            'entry_types' => [
                [
                    'value' => RecurringEntryTypeEnum::RECURRING->value,
                    'label' => __('transactions.recurring.entry_types.recurring'),
                ],
                [
                    'value' => RecurringEntryTypeEnum::INSTALLMENT->value,
                    'label' => __('transactions.recurring.entry_types.installment'),
                ],
            ],
            'statuses' => [
                [
                    'value' => RecurringEntryStatusEnum::ACTIVE->value,
                    'label' => __('transactions.recurring.plan_statuses.active'),
                ],
                [
                    'value' => RecurringEntryStatusEnum::PAUSED->value,
                    'label' => __('transactions.recurring.plan_statuses.paused'),
                ],
                [
                    'value' => RecurringEntryStatusEnum::COMPLETED->value,
                    'label' => __('transactions.recurring.plan_statuses.completed'),
                ],
                [
                    'value' => RecurringEntryStatusEnum::CANCELLED->value,
                    'label' => __('transactions.recurring.plan_statuses.cancelled'),
                ],
            ],
            'end_modes' => [
                [
                    'value' => RecurringEndModeEnum::NEVER->value,
                    'label' => __('transactions.recurring.end_modes.never'),
                ],
                [
                    'value' => RecurringEndModeEnum::AFTER_OCCURRENCES->value,
                    'label' => __('transactions.recurring.end_modes.after_occurrences'),
                ],
                [
                    'value' => RecurringEndModeEnum::UNTIL_DATE->value,
                    'label' => __('transactions.recurring.end_modes.until_date'),
                ],
            ],
            'recurrence_types' => collect([
                RecurringEntryRecurrenceTypeEnum::DAILY,
                RecurringEntryRecurrenceTypeEnum::WEEKLY,
                RecurringEntryRecurrenceTypeEnum::MONTHLY,
                RecurringEntryRecurrenceTypeEnum::QUARTERLY,
                RecurringEntryRecurrenceTypeEnum::YEARLY,
            ])->map(fn (RecurringEntryRecurrenceTypeEnum $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ])->values()->all(),
            'reminders' => [
                'max_custom_alerts' => (int) config('reminders.recurring.max_custom_alerts', 3),
                'max_days_before' => (int) config('reminders.recurring.max_days_before', 15),
            ],
        ];
    }

    protected function recurringAccountLabel(Account $account): string
    {
        $bankName = BankNamePresenter::forAccount($account);

        return collect([$bankName, $account->name])
            ->filter(fn ($value): bool => is_string($value) && $value !== '')
            ->implode(' · ');
    }

    protected function recurringAccountFullPath(Account $account): string
    {
        $bankName = BankNamePresenter::forAccount($account);

        return collect([$bankName, $account->name])
            ->filter(fn ($value): bool => is_string($value) && $value !== '')
            ->implode(' > ');
    }

    /**
     * @return array{available_years: array<int, int>, min: string|null, today: string}
     */
    protected function recurringDateOptions(Request $request): array
    {
        $availableYears = $this->userYearService->availableYears($request->user());
        $minAvailableYear = $availableYears === [] ? null : min($availableYears);
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();

        return [
            'available_years' => $availableYears,
            'min' => $minAvailableYear === null ? null : sprintf('%d-01-01', $minAvailableYear),
            'today' => $today->toDateString(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function categoryOptionsForAccount(Account $account): array
    {
        $categories = $this->operationalTransactionCategoryResolver->categoriesForAccount($account)
            ->values();
        $categoriesById = $categories->keyBy('id');
        $salarySlug = CategoryFoundationService::childSlugForKey('income_salary');

        return HierarchyOptionLabel::withDisambiguatedLabels(
            collect(CategoryHierarchy::buildFlat($categories))
                ->map(function (array $category) use ($categoriesById, $salarySlug): array {
                    $sourceCategory = $categoriesById->get($category['id']);

                    return [
                        'value' => $category['uuid'],
                        'uuid' => $category['uuid'],
                        'full_path' => $category['full_path'],
                        'slug' => $category['slug'],
                        'foundation_key' => $sourceCategory?->foundation_key,
                        'is_salary_default' => $sourceCategory?->direction_type?->value === 'income' && ($sourceCategory?->foundation_key === 'income_salary' || $sourceCategory?->slug === $salarySlug),
                        'icon' => $category['icon'] ?? null,
                        'color' => $category['color'] ?? null,
                        'direction_type' => $category['direction_type'],
                        'is_selectable' => (bool) ($category['is_selectable'] ?? false),
                        'sort_order' => isset($category['sort_order']) ? (int) $category['sort_order'] : null,
                        'owner_user_id' => $sourceCategory instanceof Category
                            ? (int) $sourceCategory->user_id
                            : null,
                        'ancestor_uuids' => collect($category['ancestor_uuids'] ?? [])
                            ->filter(fn ($value): bool => is_string($value) && $value !== '')
                            ->values()
                            ->all(),
                    ];
                })
        )
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function trackedItemOptionsForAccount(Account $account): array
    {
        return collect(
            $this->operationalTransactionCategoryResolver->trackedItemOptionsFromCollection(
                $this->operationalTransactionCategoryResolver->trackedItemsForAccount($account, RecurringEntry::query()->where('account_id', $account->id)->whereNotNull('tracked_item_id')->pluck('tracked_item_id')->all()),
                $account,
            )
        )
            ->map(fn (array $trackedItem): array => [
                ...$trackedItem,
                'account_uuid' => $account->uuid,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function trackedItemOptionPayloadForAccount(Account $account, TrackedItem $trackedItem): array
    {
        return collect($this->trackedItemOptionsForAccount($account))
            ->firstWhere('value', $trackedItem->uuid)
            ?? [
                'value' => $trackedItem->uuid,
                'uuid' => $trackedItem->uuid,
                'label' => $trackedItem->name,
                'account_uuid' => $account->uuid,
            ];
    }

    protected function transactionShowUrl(Transaction $transaction): string
    {
        return route('transactions.show', [
            'year' => $transaction->transaction_date->year,
            'month' => $transaction->transaction_date->month,
            'highlight' => $transaction->uuid,
            'source' => 'recurring',
        ]);
    }

    protected function canRefundFromRecurringContext(RecurringEntryOccurrence $occurrence): bool
    {
        $latestConvertedOccurrenceId = RecurringEntryOccurrence::query()
            ->where('recurring_entry_id', $occurrence->recurring_entry_id)
            ->whereNotNull('converted_transaction_id')
            ->orderByRaw('COALESCE(due_date, expected_date) desc')
            ->orderByDesc('sequence_number')
            ->orderByDesc('id')
            ->value('id');

        return $latestConvertedOccurrenceId === $occurrence->id;
    }

    protected function accessibleRecurringEntry(Request $request, RecurringEntry $recurringEntry, bool $requireEdit = false): RecurringEntry
    {
        abort_unless(
            $this->accessibleAccountsQuery->canViewAccountId($request->user(), (int) $recurringEntry->account_id),
            404
        );

        if ($requireEdit && $recurringEntry->isArchivedComponent()) {
            throw ValidationException::withMessages(['entry' => __('compound_recurring.read_only')]);
        }

        if (
            $requireEdit
            && ! $this->accessibleAccountsQuery->canEditAccountId($request->user(), (int) $recurringEntry->account_id)
        ) {
            throw ValidationException::withMessages([
                'entry' => __('transactions.validation.account_read_only'),
            ]);
        }

        return $recurringEntry;
    }

    protected function editableRecurringEntry(Request $request, RecurringEntry $recurringEntry): RecurringEntry
    {
        return $this->accessibleRecurringEntry($request, $recurringEntry, true);
    }
}
