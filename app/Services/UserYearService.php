<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\RecurringEntry;
use App\Models\RecurringEntryOccurrence;
use App\Models\ScheduledEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserYearService
{
    public function __construct(
        protected UserYearCreationPolicy $creationPolicy,
    ) {}

    public function ensureCurrentYearExists(User $user): UserYear
    {
        return $this->ensureYearExists($user, now()->year);
    }

    public function ensureYearExists(User $user, int $year): UserYear
    {
        $userYear = UserYear::query()->firstOrCreate([
            'user_id' => $user->id,
            'year' => $year,
        ], [
            'is_closed' => false,
        ]);

        if ($user->settings?->active_year === null) {
            $this->syncActiveYear($user, $year);
        }

        return $userYear;
    }

    /**
     * @return array<int, int>
     */
    public function availableYears(User $user, ?CarbonImmutable $now = null): array
    {
        $maximumSelectableYear = $this->creationPolicy->maximumCreatableYear($user, $now);

        return collect($this->registeredYears($user))
            ->filter(fn (int $year): bool => $year <= $maximumSelectableYear)
            ->values()
            ->all();
    }

    /**
     * Returns every management-year record, including years silently created
     * for long-running recurring entries. These are intentionally not all
     * selectable as an active application period.
     *
     * @return array<int, int>
     */
    public function registeredYears(User $user): array
    {
        return $user->years()
            ->orderBy('year')
            ->pluck('year')
            ->map(fn ($year): int => (int) $year)
            ->values()
            ->all();
    }

    public function syncActiveYear(User $user, int $year): void
    {
        if ($user->settings?->active_year === $year) {
            return;
        }

        $settings = $user->settings()->firstOrNew();
        $settings->user()->associate($user);
        $settings->active_year = $year;
        $settings->save();

        $user->unsetRelation('settings');
        $user->load('settings');
    }

    public function ensureYearIsOpenForSelection(User $user, int $year): void
    {
        if (! in_array($year, $this->availableYears($user), true)) {
            throw ValidationException::withMessages(['year' => __('settings.years.not_available', ['year' => $year])]);
        }
    }

    public function ensureYearIsOpen(User $user, int $year, string $errorKey = 'year'): void
    {
        if (! $this->creationPolicy->allows($user, $year)) {
            throw ValidationException::withMessages([$errorKey => __('settings.years.not_available', ['year' => $year])]);
        }
        $userYear = UserYear::query()
            ->where('user_id', $user->id)
            ->where('year', $year)
            ->first();

        if ($userYear === null) {
            throw ValidationException::withMessages([
                $errorKey => __('settings.years.not_available', ['year' => $year]),
            ]);
        }

        if ($userYear->is_closed) {
            throw ValidationException::withMessages([
                $errorKey => __('settings.years.closed_for_editing', ['year' => $year]),
            ]);
        }
    }

    public function ensureDateYearIsOpen(User $user, string $date, string $errorKey = 'date'): void
    {
        $year = CarbonImmutable::parse($date)->year;

        $this->ensureYearIsOpen($user, $year, $errorKey);
    }

    public function ensureDateYearExistsAndIsOpen(User $user, string $date, string $errorKey = 'date'): UserYear
    {
        $year = CarbonImmutable::parse($date)->year;
        $userYear = UserYear::query()->firstOrCreate([
            'user_id' => $user->id,
            'year' => $year,
        ], [
            'is_closed' => false,
        ]);

        if ($userYear->is_closed) {
            throw ValidationException::withMessages([
                $errorKey => __('settings.years.closed_for_editing', ['year' => $year]),
            ]);
        }

        return $userYear;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buildNextYearSuggestion(User $user, int $currentYear, ?CarbonImmutable $now = null): ?array
    {
        $availableYears = $this->registeredYears($user);

        if ($availableYears === []) {
            return null;
        }

        $highestYear = max($availableYears);
        $now = $now ?? CarbonImmutable::now(config('app.timezone'));
        $currentCalendarYear = $now->year;
        $currentCalendarYearAvailable = in_array($currentCalendarYear, $availableYears, true);

        if (
            ! $currentCalendarYearAvailable
            && (
                ($now->month >= 11 && $highestYear === $currentCalendarYear - 1)
                || $highestYear < $currentCalendarYear
            )
            && $currentYear === $highestYear
        ) {
            return [
                'next_year' => $currentCalendarYear,
                'current_year' => $currentYear,
                'title' => __('settings.years.suggestions.prepare_title', ['year' => $currentCalendarYear]),
                'message' => __('settings.years.suggestions.open_current_year', ['year' => $currentCalendarYear]),
            ];
        }

        $nextYear = $highestYear + 1;

        if (
            $currentYear !== $highestYear
            || $currentYear !== $currentCalendarYear
            || ! $this->creationPolicy->allows($user, $nextYear, $now)
        ) {
            return null;
        }

        return [
            'next_year' => $nextYear,
            'current_year' => $currentYear,
            'title' => __('settings.years.suggestions.prepare_title', ['year' => $nextYear]),
            'message' => __('settings.years.suggestions.open_next_year', ['year' => $nextYear]),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function usageSummary(User $user): array
    {
        $years = $this->registeredYears($user);

        if ($years === []) {
            return [];
        }

        $usage = collect($years)
            ->mapWithKeys(fn (int $year): array => [
                $year => [
                    'counts' => [
                        'budgets' => 0,
                        'transactions' => 0,
                        'scheduled_entries' => 0,
                        'recurring_occurrences' => 0,
                        'recurring_entries' => 0,
                    ],
                ],
            ])
            ->all();

        $this->mergeYearCounts(
            $usage,
            Budget::query()
                ->select('year', DB::raw('COUNT(*) as aggregate'))
                ->where('user_id', $user->id)
                ->groupBy('year')
                ->get(),
            'budgets'
        );

        $this->mergeYearCounts(
            $usage,
            Transaction::query()
                ->selectRaw($this->datePartExpression('transaction_date').' as year')
                ->selectRaw('COUNT(*) as aggregate')
                ->where('user_id', $user->id)
                ->groupBy('year')
                ->get(),
            'transactions'
        );

        $this->mergeYearCounts(
            $usage,
            ScheduledEntry::query()
                ->selectRaw($this->datePartExpression('scheduled_date').' as year')
                ->selectRaw('COUNT(*) as aggregate')
                ->where('user_id', $user->id)
                ->groupBy('year')
                ->get(),
            'scheduled_entries'
        );

        $this->mergeYearCounts(
            $usage,
            RecurringEntryOccurrence::query()
                ->selectRaw($this->datePartExpression('expected_date').' as year')
                ->selectRaw('COUNT(*) as aggregate')
                ->whereHas('recurringEntry', function (Builder $query) use ($user): void {
                    $query->where('user_id', $user->id);
                })
                ->groupBy('year')
                ->get(),
            'recurring_occurrences'
        );

        $recurringEntries = RecurringEntry::query()
            ->where('user_id', $user->id)
            ->get([
                'start_date',
                'end_date',
            ]);

        foreach ($recurringEntries as $recurringEntry) {
            $startDate = CarbonImmutable::parse($recurringEntry->start_date)->startOfDay();
            $endDate = $recurringEntry->end_date !== null
                ? CarbonImmutable::parse($recurringEntry->end_date)->endOfDay()
                : null;

            foreach ($years as $year) {
                $yearStart = CarbonImmutable::create($year, 1, 1)->startOfYear();
                $yearEnd = CarbonImmutable::create($year, 12, 31)->endOfYear();

                if ($startDate->gt($yearEnd)) {
                    continue;
                }

                if ($endDate !== null && $endDate->lt($yearStart)) {
                    continue;
                }

                $usage[$year]['counts']['recurring_entries']++;
            }
        }

        foreach ($usage as $year => &$yearUsage) {
            $totalUsageCount = array_sum($yearUsage['counts']);

            $yearUsage['usage_count'] = $totalUsageCount;
            $yearUsage['used'] = $totalUsageCount > 0;
            $yearUsage['is_deletable'] = $totalUsageCount === 0;
        }

        return $usage;
    }

    /**
     * @return array<int, string>
     */
    public function deletionBlockingReasons(User $user, UserYear $userYear): array
    {
        $reasons = [];
        $availableYears = $this->registeredYears($user);
        $usage = $this->usageSummary($user)[$userYear->year] ?? [
            'counts' => [],
        ];

        if (count($availableYears) <= 1) {
            $reasons[] = __('settings.years.delete_reasons.keep_one');
        }

        if ($user->settings?->active_year === $userYear->year) {
            $reasons[] = __('settings.years.delete_reasons.active_current');
        }

        $counts = $usage['counts'] ?? [];

        if (($counts['budgets'] ?? 0) > 0) {
            $reasons[] = __('settings.years.delete_reasons.budgets');
        }

        if (($counts['transactions'] ?? 0) > 0) {
            $reasons[] = __('settings.years.delete_reasons.transactions');
        }

        if (($counts['scheduled_entries'] ?? 0) > 0) {
            $reasons[] = __('settings.years.delete_reasons.scheduled_entries');
        }

        if (($counts['recurring_occurrences'] ?? 0) > 0) {
            $reasons[] = __('settings.years.delete_reasons.recurring_occurrences');
        }

        if (($counts['recurring_entries'] ?? 0) > 0) {
            $reasons[] = __('settings.years.delete_reasons.recurring_entries');
        }

        return $reasons;
    }

    /**
     * @param  array<int, array<string, mixed>>  $usage
     */
    protected function mergeYearCounts(array &$usage, iterable $rows, string $key): void
    {
        foreach ($rows as $row) {
            $year = (int) $row->year;

            if (! array_key_exists($year, $usage)) {
                continue;
            }

            $usage[$year]['counts'][$key] = (int) $row->aggregate;
        }
    }

    protected function datePartExpression(string $column): string
    {
        $driver = UserYear::query()->getConnection()->getDriverName();

        return match ($driver) {
            'sqlite' => "CAST(strftime('%Y', {$column}) AS INTEGER)",
            'mysql', 'mariadb' => "YEAR({$column})",
            default => "EXTRACT(YEAR FROM {$column})::int",
        };
    }
}
