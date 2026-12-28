<?php

namespace App\Concerns;

use App\Enums\CategoryGroupTypeEnum;
use App\Models\Category;
use App\Models\TrackedItem;
use App\Services\TrackedItems\TrackedItemResolver;
use App\Supports\TrackedItemHierarchy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

trait TrackedItemValidationRules
{
    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function trackedItemRules(int $userId, ?TrackedItem $trackedItem = null): array
    {
        $slugUniqueRule = Rule::unique(TrackedItem::class, 'slug')
            ->where(fn ($query) => $query
                ->where('user_id', $userId)
                ->whereNull('account_id'));

        if ($trackedItem !== null) {
            $slugUniqueRule = $slugUniqueRule->ignore($trackedItem->id);
        }

        return [
            'name' => ['required', 'string', 'max:150'],
            'slug' => [
                'required',
                'string',
                'max:160',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                $slugUniqueRule,
            ],
            'parent_uuid' => ['nullable', 'uuid'],
            'parent_id' => ['nullable', 'integer'],
            'account_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', 'max:50', 'regex:/^[\pL\pN\s\-_]+$/u'],
            'website_url' => ['nullable', 'string', 'max:2048'],
            'settings' => ['nullable', 'array'],
            'settings.transaction_group_keys' => ['nullable', 'array'],
            'settings.transaction_group_keys.*' => ['string', Rule::in(CategoryGroupTypeEnum::values())],
            'category_uuids' => ['nullable', 'array'],
            'category_uuids.*' => ['uuid'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => [
                'integer',
                Rule::exists('categories', 'id')->where(fn ($query) => $query
                    ->where('user_id', $userId)
                    ->whereNull('account_id')),
            ],
            'is_active' => ['required', 'boolean'],
            'is_shared_expense_counterpart' => ['required', 'boolean'],
        ];
    }

    protected function validateParentTrackedItem(
        int $userId,
        ?int $parentId,
        ?TrackedItem $trackedItem = null,
        ?bool $isActive = null,
    ): ?string {
        if ($parentId === null) {
            return null;
        }

        $trackedItems = TrackedItem::query()
            ->inCatalog($userId, null)
            ->get(['id', 'parent_id', 'is_active']);

        $parentTrackedItem = $trackedItems->firstWhere('id', $parentId);

        if ($parentTrackedItem === null) {
            return __('ui.the_selected_parent_item_is_invalid_75775810');
        }

        if ($trackedItem !== null && $parentId === $trackedItem->id) {
            return __('ui.a_reference_cannot_be_its_own_parent_21f58273');
        }

        if ($trackedItem !== null) {
            $descendantIds = TrackedItemHierarchy::descendantIds($trackedItems, $trackedItem->id);

            if (in_array($parentId, $descendantIds, true)) {
                return __('ui.a_descendant_cannot_be_assigned_as_a_parent_reference_fbcacdb1');
            }
        }

        if ($isActive === true && ! $parentTrackedItem->is_active) {
            return __('ui.an_active_reference_cannot_belong_to_an_inactive_parent_bf4c8267');
        }

        $subtreeHeightMap = TrackedItemHierarchy::subtreeHeightMap($trackedItems);
        $trackedItemsById = $trackedItems->keyBy('id');
        $parentDepth = 0;
        $currentParentId = $parentId;

        while ($currentParentId !== null && $trackedItemsById->has($currentParentId)) {
            $currentParentId = $trackedItemsById->get($currentParentId)?->parent_id;

            if ($currentParentId !== null) {
                $parentDepth++;
            }
        }

        $trackedItemSubtreeHeight = $trackedItem instanceof TrackedItem
            ? (int) ($subtreeHeightMap[$trackedItem->id] ?? 0)
            : 0;

        if (($parentDepth + 1 + $trackedItemSubtreeHeight) > 2) {
            return __('ui.the_reference_hierarchy_supports_at_most_three_levels_7abe04d1');
        }

        return null;
    }

    protected function validateTrackedItemNameUniqueness(
        int $userId,
        string $name,
        ?TrackedItem $trackedItem = null,
    ): ?string {
        if (app(TrackedItemResolver::class)
            ->matchingName($userId, null, $name, $trackedItem?->id)->exists()) {
            return __('ui.an_item_with_this_name_already_exists_in_this_catalog_a14e96ec');
        }

        return null;
    }

    /**
     * @param  array<int, string>  $categoryUuids
     * @return array<int, int>
     */
    protected function resolveTrackedItemCategoryIds(int $userId, array $categoryUuids): array
    {
        if ($categoryUuids === []) {
            return [];
        }

        return Category::query()
            ->ownedBy($userId)
            ->whereIn('uuid', $categoryUuids)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    protected function normalizeTrackedItemSlug(
        int $userId,
        string $name,
        ?string $slug = null,
        ?TrackedItem $trackedItem = null,
    ): string {
        $normalizedNameSlug = Str::slug($name) ?: 'elemento';
        $normalizedProvidedSlug = Str::slug((string) $slug);

        if ($normalizedProvidedSlug !== '' && $normalizedProvidedSlug !== $normalizedNameSlug) {
            return $normalizedProvidedSlug;
        }

        $candidate = $normalizedProvidedSlug !== '' ? $normalizedProvidedSlug : $normalizedNameSlug;
        $suffix = 2;

        while (
            TrackedItem::query()
                ->inCatalog($userId, null)
                ->when($trackedItem instanceof TrackedItem, fn ($query) => $query->whereKeyNot($trackedItem->id))
                ->where('slug', $candidate)
                ->exists()
        ) {
            $candidate = sprintf('%s-%d', $normalizedNameSlug, $suffix++);
        }

        return $candidate;
    }
}
