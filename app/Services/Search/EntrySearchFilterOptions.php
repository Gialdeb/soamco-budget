<?php

namespace App\Services\Search;

use App\Models\Category;
use App\Models\User;
use App\Services\Accounts\AccessibleAccountsQuery;
use App\Supports\CategoryHierarchy;
use Illuminate\Database\Eloquent\Builder;

/**
 * The accounts and categories the advanced search can be narrowed to, on the
 * web and in the mobile app.
 */
class EntrySearchFilterOptions
{
    public function __construct(protected AccessibleAccountsQuery $accessibleAccountsQuery) {}

    /**
     * @return array{account_options: array<int, array{value: string, label: string}>, category_options: array<int, array<string, mixed>>}
     */
    public function for(User $user): array
    {
        $accounts = $this->accessibleAccountsQuery->get($user);
        $accessibleAccountIds = $accounts->pluck('id')->unique()->all();
        $accessibleOwnerIds = $accounts->pluck('user_id')->unique()->all();
        $categoryOptions = [];

        if ($accessibleOwnerIds !== [] || $accessibleAccountIds !== []) {
            $categoryOptions = Category::query()
                ->where('is_active', true)
                ->where('is_selectable', true)
                ->where(function (Builder $query) use ($accessibleOwnerIds, $accessibleAccountIds): void {
                    if ($accessibleOwnerIds !== []) {
                        $query->where(function (Builder $ownedQuery) use ($accessibleOwnerIds): void {
                            $ownedQuery
                                ->whereNull('account_id')
                                ->whereIn('user_id', $accessibleOwnerIds);
                        });
                    }

                    if ($accessibleAccountIds !== []) {
                        $query->orWhereIn('account_id', $accessibleAccountIds);
                    }
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get([
                    'id',
                    'uuid',
                    'parent_id',
                    'name',
                    'icon',
                    'color',
                    'sort_order',
                    'is_selectable',
                ]);

            $categoryOptions = collect(CategoryHierarchy::buildFlat($categoryOptions))
                ->map(fn (array $category): array => [
                    'value' => (string) $category['uuid'],
                    'label' => (string) ($category['full_path'] ?? $category['name']),
                    'full_path' => (string) ($category['full_path'] ?? $category['name']),
                    'icon' => $category['icon'] ?? null,
                    'color' => $category['color'] ?? null,
                    'ancestor_uuids' => collect($category['ancestor_uuids'] ?? [])->filter()->values()->all(),
                    'is_selectable' => (bool) ($category['is_selectable'] ?? true),
                ])
                ->unique('value')
                ->values()
                ->all();
        }

        return [
            'account_options' => $accounts
                ->map(fn ($account): array => [
                    'value' => (string) $account->uuid,
                    'label' => (string) $account->name,
                ])
                ->unique('value')
                ->values()
                ->all(),
            'category_options' => $categoryOptions,
        ];
    }
}
