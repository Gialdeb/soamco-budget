<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { createReusableTemplate, useMediaQuery } from '@vueuse/core';
import {
    Banknote,
    BriefcaseBusiness,
    Check,
    Calendar,
    Hourglass,
    LoaderCircle,
    SlidersHorizontal,
} from 'lucide-vue-next';
import { computed, ref, watch, useId, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { store as storeCompound } from '@/actions/App/Http/Controllers/CompoundRecurringEntryController';
import {
    previewExchangeSnapshot,
    previewPromotion,
    storeTrackedItemOption,
    store,
    update,
    reactivate,
} from '@/actions/App/Http/Controllers/RecurringEntryController';
import AlertError from '@/components/AlertError.vue';
import AppDatePicker from '@/components/AppDatePicker.vue';
import InputError from '@/components/InputError.vue';
import MobileAmountInput from '@/components/MobileAmountInput.vue';
import MobileSearchableSelect from '@/components/MobileSearchableSelect.vue';
import MobileTextFieldEditor from '@/components/MobileTextFieldEditor.vue';
import CompoundRecurringPaymentFields from '@/components/recurring/CompoundRecurringPaymentFields.vue';
import ExistingRecurringPlans from '@/components/recurring/ExistingRecurringPlans.vue';
import InstallmentPlanSummary from '@/components/recurring/InstallmentPlanSummary.vue';
import RecurringPostingMode from '@/components/recurring/RecurringPostingMode.vue';
import RecurringPromotionFields from '@/components/recurring/RecurringPromotionFields.vue';
import RecurringReminderFields from '@/components/recurring/RecurringReminderFields.vue';
import SalarySetupFields from '@/components/recurring/SalarySetupFields.vue';
import ReferencePicker from '@/components/ReferencePicker.vue';
import type { ReferenceDraft } from '@/components/ReferencePicker.vue';
import SharedExpenseFields from '@/components/shared-expenses/SharedExpenseFields.vue';
import MobileQuickChoices from '@/components/transactions/MobileQuickChoices.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useMobileSheetViewport } from '@/composables/useMobileSheetViewport';
import { useForm } from '@/composables/useNotifiedForm';
import { useUiCopy } from '@/i18n/ui-copy';
import {
    canCreateCompoundRecurring,
    compoundRecurringCreationPayload,
    withFirstCompoundPayment,
} from '@/lib/compound-recurring';
import { formatCurrency, formatCurrencyLabel } from '@/lib/currency';
import { fetchWithNotifications } from '@/lib/notifications';
import { emptySalarySetup } from '@/lib/salary-presets';
import { prioritizeReferenceOptions } from '@/lib/tracked-item-options';
import { cn } from '@/lib/utils';
import type {
    Auth,
    RecurringEntryDateOptions,
    RecurringEntryFormOptions,
    RecurringEntryIndexCard,
    RecurringFormOption,
    RecurringPromotionInput,
    RecurringPromotion,
    RecurringPromotionPreview,
} from '@/types';

const ui = useUiCopy();

type PlanType = 'recurring' | 'installment';
type RepeatPreset =
    | 'daily'
    | 'weekly'
    | 'monthly'
    | 'quarterly'
    | 'yearly'
    | 'custom';
type EndMode = 'never' | 'after_occurrences' | 'until_date';
type RecurringExchangePreview = {
    amount_raw: number;
    converted_base_amount_raw: number;
    currency_code: string;
    base_currency_code: string;
    exchange_rate: string;
    exchange_rate_date: string;
    exchange_rate_source: string;
    is_multi_currency: boolean;
    should_preview: boolean;
};

const NONE_VALUE = '__none__';
const weekdayOptions = [
    'mon',
    'tue',
    'wed',
    'thu',
    'fri',
    'sat',
    'sun',
] as const;
const ordinalOptions = ['first', 'second', 'third', 'fourth', 'last'] as const;
const quickInstallmentCounts = [3, 6, 12, 24];

const props = defineProps<{
    open: boolean;
    entry?: RecurringEntryIndexCard | null;
    formOptions: RecurringEntryFormOptions;
    dateOptions?: RecurringEntryDateOptions;
    defaultStartDate: string;
    showStartMonthSelector?: boolean;
    returnToIndex?: boolean;
    reactivation?: boolean;
    /** Reactivation form applied to an active plan: new terms from a future date. */
    reschedule?: boolean;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    saved: [message: string];
}>();

const { t, locale } = useI18n();
const page = usePage();
const isMobile = useMediaQuery('(max-width: 767px)');
const { keyboardInset, handleFocusIn } = useMobileSheetViewport();
const mobileSheetStyle = computed(() =>
    isMobile.value
        ? {
              height: `calc(100dvh - ${keyboardInset.value}px)`,
              bottom: `${keyboardInset.value}px`,
          }
        : undefined,
);
const mobileFooterStyle = computed(() =>
    isMobile.value
        ? { paddingBottom: 'calc(1rem + env(safe-area-inset-bottom))' }
        : undefined,
);

const form = useForm({
    title: '',
    account_uuid: '',
    scope_uuid: NONE_VALUE,
    category_uuid: '',
    tracked_item_uuid: NONE_VALUE,
    is_shared_expense: false,
    shared_expense_counterparty_uuid: '',
    shared_expense_paid_by: 'self' as 'self' | 'counterparty',
    shared_expense_my_share: '',
    shared_expense_counterparty_share: '',
    shared_expense_custom_split: false,
    merchant_uuid: NONE_VALUE,
    description: '',
    notes: '',
    direction: 'expense',
    currency: 'EUR',
    entry_type: 'recurring',
    status: 'active',
    recurrence_type: 'monthly',
    recurrence_interval: 1,
    start_date: '',
    promotion: null as RecurringPromotionInput | null,
    trial_enabled: false,
    trial_duration: '7',
    trial_unit: 'days',
    end_date: '',
    end_mode: 'never',
    occurrences_limit: '',
    expected_amount: '',
    is_amount_variable: false,
    total_amount: '',
    installments_count: '',
    auto_generate_occurrences: true,
    auto_create_transaction: false,
    is_active: true,
    reminder_days_before: [] as number[],
});

const promotionPreview = ref<RecurringPromotionPreview | null>(null);
const promotionPreviewLoading = ref(false);
const promotionPreviewError = ref('');
const promotionDialogOpen = ref(false);
let promotionPreviewKey = '';
let promotionRequest = 0;
let promotionTimer: ReturnType<typeof setTimeout> | undefined;
onBeforeUnmount(() => {
    clearTimeout(promotionTimer);
    promotionRequest++;
});
function promotionDraft(
    value?: RecurringPromotion | null,
): RecurringPromotionInput | null {
    return value
        ? {
              amount: String(value.amount),
              normal_amount: String(value.normal_amount),
              duration: value.duration,
              payments: value.payments,
              until_date: value.until_date,
              outcome: value.outcome,
          }
        : null;
}
async function loadPromotionPreview(
    payload: Record<string, unknown>,
): Promise<RecurringPromotionPreview | null> {
    const body = {
        ...payload,
        recurring_entry_uuid: props.entry?.uuid ?? null,
    };
    const key = JSON.stringify(body);

    if (key === promotionPreviewKey && promotionPreview.value) {
        return promotionPreview.value;
    }

    const request = ++promotionRequest;
    promotionPreviewLoading.value = true;
    promotionPreviewError.value = '';

    try {
        const response = await fetchWithNotifications(previewPromotion.url(), {
            method: 'POST',
            credentials: 'same-origin',
            notification: 'preview',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': readCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });
        const data = await response.json();

        if (request !== promotionRequest) {
            return null;
        }

        if (!response.ok) {
            const errors = Object.fromEntries(
                Object.entries(data.errors ?? {}).map(([field, messages]) => [
                    field === 'tracked_item_id' ? 'tracked_item_uuid' : field,
                    Array.isArray(messages)
                        ? String(messages[0])
                        : String(messages),
                ]),
            );
            form.setError(errors);
            promotionPreviewError.value = Object.keys(errors).length
                ? ''
                : data.message || t('recurringDetail.promotion.error');

            return null;
        }

        promotionPreview.value = data;
        promotionPreviewKey = key;

        return data;
    } catch {
        if (request === promotionRequest) {
            promotionPreviewError.value = t('recurringDetail.promotion.error');
        }

        return null;
    } finally {
        if (request === promotionRequest) {
            promotionPreviewLoading.value = false;
        }
    }
}

const isSalary = ref(false);
const incomeTypeChoices = ref<HTMLElement | null>(null);

function keepIncomeTypeVisible(): void {
    incomeTypeChoices.value?.scrollIntoView({
        behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
            ? 'auto'
            : 'smooth',
        block: 'nearest',
    });
}

const salaryMode = computed(() => isSalary.value || !!props.entry?.salary_url);
const [DefineReference, ReuseReference] = createReusableTemplate();
const [DefineDescription, ReuseDescription] = createReusableTemplate();
const [DefineExtraOptions, ReuseExtraOptions] = createReusableTemplate();
const salarySetup = ref(emptySalarySetup());
const salaryFormOptions = computed(
    () =>
        props.formOptions as typeof props.formOptions & {
            salary_employments?: {
                uuid: string;
                name: string;
                automatic: boolean;
                account_uuid: string | null;
                reference_uuid: string | null;
            }[];
        },
);
watch(
    () => salarySetup.value.employment_uuid,
    (uuid) => {
        const employment = salaryFormOptions.value.salary_employments?.find(
            (row) => row.uuid === uuid,
        );

        if (employment) {
            form.auto_create_transaction = employment.automatic;

            if (employment.account_uuid) {
                form.account_uuid = employment.account_uuid;
            }

            form.tracked_item_uuid = employment.reference_uuid ?? NONE_VALUE;
        }
    },
);
function selectSalaryCategory(): void {
    const category = (
        props.formOptions.categories[form.account_uuid] ?? []
    ).find(
        (option) =>
            (option as typeof option & { is_salary_default?: boolean })
                .is_salary_default,
    );

    if (category) {
        form.category_uuid = category.value;
    }
}
watch(
    () => salarySetup.value.name,
    (value) => {
        if (isSalary.value && !form.description) {
            form.description = value;
        }
    },
);
watch(isSalary, (value) => {
    if (value) {
        form.is_amount_variable = true;
        form.is_shared_expense = false;
        form.trial_enabled = false;
        selectSalaryCategory();
    }
});
watch(
    () => form.account_uuid,
    () => {
        if (isSalary.value) {
            selectSalaryCategory();
        }
    },
);
watch(
    () => [form.direction, form.entry_type],
    () => {
        if (form.direction !== 'income' || form.entry_type !== 'recurring') {
            isSalary.value = false;
        }
    },
);
const trackedItemCatalog = ref<Record<string, RecurringFormOption[]>>({});
const creatingTrackedItem = ref(false);
const referenceDraftErrors = ref<Record<string, string>>({});
watch(
    () => [props.open, form.account_uuid, form.category_uuid, form.direction],
    () => {
        referenceDraftErrors.value = {};
    },
);
const installmentAmountDraft = ref<string | null>(null);
const installmentAmount = computed({
    get: () =>
        installmentAmountDraft.value ??
        (Number(form.installments_count) > 0 && form.total_amount !== ''
            ? (
                  Math.floor(
                      Math.round(Number(form.total_amount) * 100) /
                          Number(form.installments_count),
                  ) / 100
              ).toFixed(2)
            : ''),
    set: (value: string) => {
        installmentAmountDraft.value = value;
        updateInstallmentTotal();
    },
});
const installmentCount = computed({
    get: () => form.installments_count,
    set: (value: string | number) => {
        if (installmentAmount.value !== '') {
            installmentAmountDraft.value = installmentAmount.value;
        }

        form.installments_count = String(value);
        updateInstallmentTotal();
    },
});
function updateInstallmentTotal(): void {
    if (installmentAmountDraft.value === null) {
        return;
    }

    const amount = Number(installmentAmountDraft.value.replace(',', '.'));
    const count = Number(form.installments_count);
    form.total_amount =
        amount > 0 && Number.isInteger(count) && count > 0
            ? ((Math.round(amount * 100) * count) / 100).toFixed(2)
            : '';
}
watch(() => form.installments_count, updateInstallmentTotal);
watch(
    () => [props.open, props.entry?.uuid],
    () => {
        installmentAmountDraft.value = null;
    },
    { flush: 'sync' },
);

const recentPlans = computed(
    () => (page.props.recurringEntries ?? []) as RecurringEntryIndexCard[],
);
function quickOptions<T extends { value: string; label: string }>(
    options: T[],
    kind: 'category' | 'tracked_item',
    selected: string,
): T[] {
    const ids = [
        ...new Set(
            recentPlans.value.map((entry) => entry[kind]?.uuid).filter(Boolean),
        ),
    ];
    const usage = new Map<string, number>();

    for (const entry of recentPlans.value) {
        const uuid = entry[kind]?.uuid;

        if (uuid) {
            usage.set(
                uuid,
                (usage.get(uuid) ?? 0) +
                    Math.max(1, entry.stats.total_occurrences),
            );
        }
    }

    const sorted = [...options].sort(
        (a, b) =>
            (usage.get(b.value) ?? 0) - (usage.get(a.value) ?? 0) ||
            (ids.indexOf(a.value) < 0 ? Infinity : ids.indexOf(a.value)) -
                (ids.indexOf(b.value) < 0 ? Infinity : ids.indexOf(b.value)),
    );
    const choices = sorted.slice(0, 8);
    const current = options.find((option) => option.value === selected);

    if (current && !choices.some((option) => option.value === selected)) {
        choices.unshift(current);
    }

    return choices;
}
const quickCategories = computed(() =>
    quickOptions(
        filteredCategoryOptions.value.filter((option) => option.is_selectable),
        'category',
        form.category_uuid,
    ).map((option) => ({
        ...option,
        label: option.label.split(' > ').at(-1) ?? option.label,
    })),
);
const categoryChildren = computed(() =>
    filteredCategoryOptions.value.filter(
        (option) => option.ancestor_uuids.at(-1) === form.category_uuid,
    ),
);
const quickReferences = computed(() =>
    quickOptions(
        trackedItemOptions.value,
        'tracked_item',
        form.tracked_item_uuid,
    ).map((option) => ({
        ...option,
        logo_url:
            option.logo_url ??
            recentPlans.value.find(
                (entry) => entry.tracked_item?.uuid === option.value,
            )?.tracked_item?.logo_url ??
            (props.entry?.tracked_item?.uuid === option.value
                ? props.entry.tracked_item.logo_url
                : null),
    })),
);
const exchangePreview = ref<RecurringExchangePreview | null>(null);
const exchangePreviewError = ref<string | null>(null);
const exchangePreviewLoading = ref(false);
const mobileDescriptionEditorOpen = ref(false);
const mobileNotesEditorOpen = ref(false);
const advancedOpen = ref(false);
const installmentRecalculationDialogOpen = ref(false);
const initialInstallmentTotal = ref<number | null>(null);
const repeatPreset = ref<RepeatPreset>('monthly');
const customRecurrenceType = ref<
    'daily' | 'weekly' | 'monthly' | 'quarterly' | 'yearly'
>('monthly');
const customRecurrenceInterval = ref('1');
const weeklyWeekdays = ref<(typeof weekdayOptions)[number][]>(['mon']);
const monthlyMode = ref<'day_of_month' | 'ordinal_weekday'>('day_of_month');
const monthlyDay = ref('1');
const ordinal = ref<'first' | 'second' | 'third' | 'fourth' | 'last'>('first');
const ordinalWeekday = ref<(typeof weekdayOptions)[number]>('mon');
const yearlyMode = ref<'month_day' | 'ordinal_weekday'>('month_day');
const yearlyMonth = ref('1');
const yearlyDay = ref('1');
const formScrollContainer = ref<HTMLElement | null>(null);
const existingPlansPreview = ref<InstanceType<
    typeof ExistingRecurringPlans
> | null>(null);

const auth = computed(() => page.props.auth as Auth);
const formatLocale = computed(() =>
    String(auth.value.user?.format_locale ?? 'it-IT'),
);
const baseCurrencyCode = computed(() =>
    String(auth.value.user?.base_currency_code ?? 'EUR'),
);
const isEditing = computed(
    () => props.entry !== null && props.entry !== undefined,
);
const structuralLocked = computed(() =>
    Boolean(
        props.reactivation ||
        (props.entry?.component_edit_locked ??
            (props.entry?.stats.converted_occurrences ?? 0) > 0) ||
        props.entry?.trial_locked ||
        props.entry?.has_activity_periods,
    ),
);
const scheduleLocked = computed(
    () => structuralLocked.value && !props.reactivation,
);
const existingPlanCandidates = computed(() =>
    isEditing.value
        ? []
        : (props.formOptions.existing_plan_candidates ?? []).filter(
              (candidate) =>
                  candidate.reference_uuid === form.tracked_item_uuid,
          ),
);

const startDateLocked = computed(
    () =>
        !props.reactivation &&
        structuralLocked.value &&
        !props.entry?.stats.can_realign_refunded_schedule,
);
const installmentRecalculationPreview = computed(() => {
    if (!props.entry || selectedPlanType.value !== 'installment') {
        return null;
    }

    const installmentsCount = Number(form.installments_count);
    const totalCents = Math.round(Number(form.total_amount) * 100);

    if (
        !Number.isInteger(installmentsCount) ||
        installmentsCount <= 0 ||
        totalCents <= 0
    ) {
        return null;
    }

    const baseCents = Math.floor(totalCents / installmentsCount);
    const amounts = Array.from(
        { length: installmentsCount },
        (_, index) =>
            (index === installmentsCount - 1
                ? totalCents - baseCents * index
                : baseCents) / 100,
    );

    return {
        oldTotal:
            initialInstallmentTotal.value ??
            Number(props.entry.total_amount ?? 0),
        amounts,
        convertedOccurrences: props.entry.stats.converted_occurrences,
        pendingOccurrences: props.entry.stats.pending_occurrences,
    };
});
const formErrorMessages = computed(() =>
    Object.values(form.errors as Record<string, string | undefined>).filter(
        (message): message is string =>
            typeof message === 'string' && message.trim() !== '',
    ),
);
function revealFormErrors(): void {
    if (formError('promotion_confirmation')) {
        promotionPreviewKey = '';
        promotionPreview.value = null;
    }

    requestAnimationFrame(() => {
        formScrollContainer.value?.scrollTo({
            top: 0,
            behavior: 'smooth',
        });
    });
}

const accountOptions = computed(() =>
    props.formOptions.accounts.map((option: RecurringFormOption) => ({
        value: String(option.value),
        label: option.label,
        fullPath:
            option.full_path ??
            [option.bank_name, option.label]
                .filter(
                    (segment): segment is string =>
                        typeof segment === 'string' && segment.trim() !== '',
                )
                .join(' > '),
        badgeLabel: option.is_shared
            ? t('transactions.recurring.form.accountBadges.shared')
            : t('transactions.recurring.form.accountBadges.owner'),
        badgeClass: option.is_shared
            ? 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300'
            : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
    })),
);

function resolveAccountCategoryContributorUserIds(
    accountUuid: string,
): number[] {
    if (accountUuid === '') {
        return [];
    }

    return (
        props.formOptions.accounts.find(
            (account: RecurringFormOption) => account.value === accountUuid,
        )?.category_contributor_user_ids ?? []
    );
}

function resolveAccountScopeContributorUserIds(accountUuid: string): number[] {
    if (accountUuid === '') {
        return [];
    }

    return (
        props.formOptions.accounts.find(
            (account: RecurringFormOption) => account.value === accountUuid,
        )?.scope_contributor_user_ids ?? []
    );
}

function resolveAccountTrackedItemContributorUserIds(
    accountUuid: string,
): number[] {
    if (accountUuid === '') {
        return [];
    }

    return (
        props.formOptions.accounts.find(
            (account: RecurringFormOption) => account.value === accountUuid,
        )?.tracked_item_contributor_user_ids ?? []
    );
}

const filteredCategoryOptions = computed(() =>
    categoriesForSelectedAccount(form.account_uuid)
        .filter((category: RecurringFormOption) => {
            const contributorUserIds = resolveAccountCategoryContributorUserIds(
                form.account_uuid,
            );

            if (
                contributorUserIds.length > 0 &&
                !contributorUserIds.includes(category.owner_user_id ?? -1)
            ) {
                return false;
            }

            return (
                category.direction_type === null ||
                category.direction_type === undefined ||
                category.direction_type === form.direction
            );
        })
        .map((option: RecurringFormOption) => ({
            value: String(option.value),
            label: option.label,
            full_path: option.full_path ?? option.label,
            icon: option.icon ?? null,
            color: option.color ?? null,
            ancestor_uuids: option.ancestor_uuids ?? [],
            is_selectable: option.is_selectable ?? true,
        })),
);

function categoriesForSelectedAccount(
    accountUuid: string,
): RecurringFormOption[] {
    if (accountUuid === '') {
        return [];
    }

    return props.formOptions.categories[accountUuid] ?? [];
}

function trackedItemsForSelectedAccount(
    accountUuid: string,
): RecurringFormOption[] {
    if (accountUuid === '') {
        return [];
    }

    return trackedItemCatalog.value[accountUuid] ?? [];
}

function resolveCategoryContextUuids(categoryUuid: string): string[] {
    if (categoryUuid === '') {
        return [];
    }

    const category = categoriesForSelectedAccount(form.account_uuid).find(
        (option: RecurringFormOption) => option.value === categoryUuid,
    );

    if (!category) {
        return [categoryUuid];
    }

    return [categoryUuid, ...(category.ancestor_uuids ?? [])];
}

function trackedItemMatchesContext(
    option: RecurringFormOption,
    accountUuid: string,
    direction: string,
    categoryUuid: string,
): boolean {
    const contributorUserIds =
        resolveAccountTrackedItemContributorUserIds(accountUuid);

    if (
        contributorUserIds.length > 0 &&
        !contributorUserIds.includes(option.owner_user_id ?? -1)
    ) {
        return false;
    }

    const categoryUuids = option.category_uuids ?? [];

    if (categoryUuids.length > 0) {
        return resolveCategoryContextUuids(categoryUuid).some((uuid) =>
            categoryUuids.includes(uuid),
        );
    }

    const groupKeys = option.group_keys ?? [];

    if (groupKeys.length > 0) {
        return groupKeys.includes(direction);
    }

    return false;
}

function filterTrackedItemOptions(
    options: RecurringFormOption[],
    accountUuid: string,
    direction: string,
    categoryUuid: string,
    selectedValue: string,
): RecurringFormOption[] {
    if (direction === '' || categoryUuid === '') {
        return options.filter((option) => option.value === selectedValue);
    }

    const contributorUserIds =
        resolveAccountTrackedItemContributorUserIds(accountUuid);

    return prioritizeReferenceOptions(
        options,
        (option) =>
            trackedItemMatchesContext(
                option,
                accountUuid,
                direction,
                categoryUuid,
            ),
        (option) =>
            (isEditing.value && option.value === selectedValue) ||
            (option.is_selectable !== false &&
                (contributorUserIds.length === 0 ||
                    contributorUserIds.includes(option.owner_user_id ?? -1))),
    );
}

const trackedItemOptions = computed(() =>
    filterTrackedItemOptions(
        trackedItemsForSelectedAccount(form.account_uuid),
        form.account_uuid,
        form.direction,
        form.category_uuid,
        form.tracked_item_uuid,
    ).map((option: RecurringFormOption) => ({
        value: String(option.value),
        label: option.name ?? option.label,
        logo_url: option.logo_url,
        domain: option.domain,
        is_selectable: option.is_selectable,
        search_terms: option.search_terms,
    })),
);

const mobileReferenceSuggestions = computed(() => {
    if (!form.category_uuid) {
        return [];
    }

    const categories = resolveCategoryContextUuids(form.category_uuid);
    const values = new Set(
        trackedItemsForSelectedAccount(form.account_uuid)
            .filter((option) =>
                option.category_uuids?.some((uuid) =>
                    categories.includes(uuid),
                ),
            )
            .map((option) => option.value),
    );

    return trackedItemOptions.value.filter((option) =>
        values.has(option.value),
    );
});
const mobileReferenceRecent = computed(() => {
    if (!isMobile.value) {
        return [];
    }

    const values = new Set(
        recentPlans.value.map((entry) => entry.tracked_item?.uuid),
    );

    return quickReferences.value.filter((option) => values.has(option.value));
});
const scopeOptions = computed(() =>
    props.formOptions.scopes
        .filter((option: RecurringFormOption) => {
            const contributorUserIds = resolveAccountScopeContributorUserIds(
                form.account_uuid,
            );

            return (
                contributorUserIds.length === 0 ||
                contributorUserIds.includes(option.owner_user_id ?? -1)
            );
        })
        .map((option: RecurringFormOption) => ({
            value: String(option.value),
            label: option.label,
        })),
);

const selectedAccount = computed(
    () =>
        props.formOptions.accounts.find(
            (account: RecurringFormOption) =>
                account.value === form.account_uuid,
        ) ?? null,
);
const selectedAccountCurrency = computed(
    () =>
        selectedAccount.value?.currency ??
        auth.value.user?.base_currency_code ??
        'EUR',
);
const selectedAccountCurrencyLabel = computed(() =>
    formatCurrencyLabel(selectedAccountCurrency.value),
);
const previewAmountField = computed(() =>
    selectedPlanType.value === 'installment'
        ? form.total_amount
        : form.expected_amount,
);
const previewAmountErrorField = computed(
    () =>
        (selectedPlanType.value === 'installment'
            ? 'total_amount'
            : 'expected_amount') as 'expected_amount' | 'total_amount',
);
const fallbackRecurringDateMax = computed(() =>
    new Date().toISOString().slice(0, 10),
);
const allowedRecurringYears = computed(
    () => props.dateOptions?.available_years ?? [],
);
const recurringDateMin = computed(() => props.dateOptions?.min ?? null);
const recurringToday = computed(
    () => props.dateOptions?.today ?? fallbackRecurringDateMax.value,
);
const recurringEndDateMin = computed(() =>
    form.start_date && form.start_date > (recurringDateMin.value ?? '')
        ? form.start_date
        : (recurringDateMin.value ?? undefined),
);

function isAllowedRecurringDate(value: string): boolean {
    if (value === '') {
        return false;
    }

    const parts = value.split('-');

    if (parts.length !== 3) {
        return false;
    }

    const numericYear = Number(parts[0]);

    if (!Number.isInteger(numericYear)) {
        return false;
    }

    if (recurringDateMin.value && value < recurringDateMin.value) {
        return false;
    }

    if (value > recurringToday.value) {
        return true;
    }

    return allowedRecurringYears.value.includes(numericYear);
}

function recurringDateErrorMessage(
    value: string,
    target: 'start' | 'end',
): string {
    const numericYear = Number(value.split('-')[0]);

    if (
        Number.isInteger(numericYear) &&
        !allowedRecurringYears.value.includes(numericYear)
    ) {
        return t('transactions.recurring.form.errors.yearNotCreated', {
            year: numericYear,
        });
    }

    return t(
        target === 'start'
            ? 'transactions.recurring.form.errors.startDateUnavailable'
            : 'transactions.recurring.form.errors.endDateUnavailable',
    );
}

function resolveRecurringStartDate(value: string | null | undefined): string {
    if (typeof value === 'string' && isAllowedRecurringDate(value)) {
        return value;
    }

    return recurringToday.value;
}

function resolveInitialAccountUuid(): string {
    const defaultAccountUuid = props.formOptions.default_account_uuid;

    if (
        defaultAccountUuid &&
        props.formOptions.accounts.some(
            (account: RecurringFormOption) =>
                account.value === defaultAccountUuid,
        )
    ) {
        return defaultAccountUuid;
    }

    return props.formOptions.accounts[0]
        ? String(props.formOptions.accounts[0].value)
        : '';
}

function resetExchangePreview(): void {
    exchangePreview.value = null;
    exchangePreviewError.value = null;
}

function ensureCategoryMatchesAccountContext(): void {
    if (
        form.category_uuid !== '' &&
        !filteredCategoryOptions.value.some(
            (category: { value: string; label: string }) =>
                category.value === form.category_uuid,
        )
    ) {
        form.category_uuid = '';
    }
}

function ensureScopeMatchesAccountContext(): void {
    if (
        form.scope_uuid !== NONE_VALUE &&
        !scopeOptions.value.some(
            (scope: { value: string; label: string }) =>
                scope.value === form.scope_uuid,
        )
    ) {
        form.scope_uuid = NONE_VALUE;
    }
}

function ensureTrackedItemMatchesAccountContext(): void {
    if (
        form.tracked_item_uuid !== NONE_VALUE &&
        !trackedItemOptions.value.some(
            (trackedItem: { value: string; label: string }) =>
                trackedItem.value === form.tracked_item_uuid,
        )
    ) {
        form.tracked_item_uuid = NONE_VALUE;
    }
}

const selectedPlanType = computed(() => form.entry_type as PlanType);
const compoundEnabled = ref(false);
const compoundPaymentsId = `compound-payments-${useId()}`;
const compoundPayments = ref([
    { name: '', date: new Date().toLocaleDateString('sv-SE'), amount: '' },
    { name: '', date: new Date().toLocaleDateString('sv-SE'), amount: '' },
]);
const canCreateCompound = computed(() =>
    canCreateCompoundRecurring({
        editing: isEditing.value,
        reactivation: Boolean(props.reactivation),
        salary: salaryMode.value,
        planType: selectedPlanType.value,
        recurrenceType:
            repeatPreset.value === 'custom'
                ? customRecurrenceType.value
                : repeatPreset.value,
        interval:
            repeatPreset.value === 'custom'
                ? customRecurrenceInterval.value
                : 1,
    }),
);
const compoundMode = computed(
    () => compoundEnabled.value && canCreateCompound.value,
);
watch(canCreateCompound, (allowed) => {
    if (!allowed && compoundEnabled.value) {
        setCompoundMode(false);
    }
});
function setCompoundMode(enabled: boolean): void {
    if (enabled) {
        compoundPayments.value = withFirstCompoundPayment(
            compoundPayments.value,
            form.start_date || new Date().toLocaleDateString('sv-SE'),
            form.expected_amount,
        );
    } else if (compoundEnabled.value && compoundPayments.value[0]) {
        form.start_date = compoundPayments.value[0].date;
        form.expected_amount = compoundPayments.value[0].amount;
    }

    compoundEnabled.value = enabled;
}
watch(
    () => props.open,
    (open) => {
        if (open) {
            compoundEnabled.value = false;
            compoundPayments.value = [
                {
                    name: '',
                    date: new Date().toLocaleDateString('sv-SE'),
                    amount: '',
                },
                {
                    name: '',
                    date: new Date().toLocaleDateString('sv-SE'),
                    amount: '',
                },
            ];
        }
    },
);

const directionAccentClass = computed(() =>
    form.direction === 'income'
        ? '!border-emerald-300 focus:!border-emerald-400 focus:!shadow-[0_0_0_3px_rgba(16,185,129,0.12)] !text-emerald-900 dark:!border-emerald-500/40 dark:!text-emerald-100'
        : '!border-rose-300 focus:!border-rose-400 focus:!shadow-[0_0_0_3px_rgba(244,63,94,0.12)] !text-rose-900 dark:!border-rose-500/40 dark:!text-rose-100',
);
const installmentAmountLabel = computed(() => {
    const config = resolveRecurrenceConfig();

    return config.recurrenceType === 'monthly' &&
        config.recurrenceInterval === 1
        ? ui('Rata mensile')
        : ui('Importo per rata');
});
const primaryAmountLabel = computed(() =>
    selectedPlanType.value === 'installment'
        ? installmentAmountLabel.value
        : t('transactions.recurring.form.labels.expectedAmount'),
);
const sheetTitle = computed(() =>
    isEditing.value
        ? t('transactions.recurring.form.titleEdit')
        : t('transactions.recurring.form.titleCreate'),
);
const sheetDescription = computed(() =>
    props.reactivation
        ? ui('Stesso piano, nuove condizioni dalla data scelta.')
        : isEditing.value
          ? t('transactions.recurring.form.descriptionEdit')
          : t('transactions.recurring.form.descriptionCreate'),
);
const longWeekdayFormatter = computed(
    () =>
        new Intl.DateTimeFormat(formatLocale.value, {
            weekday: 'long',
        }),
);
const longMonthFormatter = computed(
    () =>
        new Intl.DateTimeFormat(formatLocale.value, {
            month: 'long',
        }),
);
const startMonthOptions = computed(() =>
    Array.from({ length: 12 }, (_, index) => ({
        value: String(index + 1),
        label: monthLongLabel(index + 1),
    })),
);
const selectedStartMonth = computed(() => {
    const startDate = parseLocalDate(form.start_date);

    return String((startDate?.getMonth() ?? 0) + 1);
});

function weekdayLongLabel(code: (typeof weekdayOptions)[number]): string {
    const weekdayIndex = weekdayOptions.indexOf(code);
    const baseDate = new Date(Date.UTC(2024, 0, 1 + weekdayIndex));

    return longWeekdayFormatter.value.format(baseDate);
}

function monthLongLabel(month: number): string {
    return longMonthFormatter.value.format(
        new Date(Date.UTC(2024, month - 1, 1)),
    );
}

function updateStartDateMonth(value: unknown): void {
    const targetMonth = Number(value);

    if (!Number.isInteger(targetMonth) || targetMonth < 1 || targetMonth > 12) {
        return;
    }

    const currentDate =
        parseLocalDate(form.start_date) ??
        parseLocalDate(resolveRecurringStartDate(props.defaultStartDate));

    if (currentDate === null) {
        return;
    }

    const year = currentDate.getFullYear();
    const day = clampDay(year, targetMonth - 1, currentDate.getDate());

    form.start_date = `${year}-${String(targetMonth).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function recurrenceUnitLabel(
    unit: 'daily' | 'weekly' | 'monthly' | 'quarterly' | 'yearly',
    interval: number,
): string {
    const plurality = interval === 1 ? 'singular' : 'plural';

    return t(`transactions.recurring.form.preview.units.${unit}.${plurality}`);
}

function ordinalLabel(code: string | undefined): string {
    const safeCode = isOrdinalValue(String(code)) ? String(code) : 'first';

    return t(`transactions.recurring.form.ordinals.${safeCode}`).toLowerCase();
}

function weekdayListLabel(weekdays: (typeof weekdayOptions)[number][]): string {
    const labels = weekdays.map((weekday) => weekdayLongLabel(weekday));

    return new Intl.ListFormat(formatLocale.value, {
        style: 'long',
        type: 'conjunction',
    }).format(labels);
}

function ordinalWeekdayLabel(
    ordinalCode: string | undefined,
    weekdayCode: string | undefined,
): string {
    const safeWeekday = isWeekdayValue(String(weekdayCode))
        ? (String(weekdayCode) as (typeof weekdayOptions)[number])
        : 'mon';

    return `${ordinalLabel(ordinalCode)} ${weekdayLongLabel(safeWeekday)}`;
}

const customRecurrencePreview = computed(() => {
    if (repeatPreset.value !== 'custom') {
        return null;
    }

    const interval = Math.max(1, Number(customRecurrenceInterval.value || 1));

    if (customRecurrenceType.value === 'daily') {
        return t('transactions.recurring.form.preview.daily', {
            interval,
            unit: recurrenceUnitLabel('daily', interval),
        });
    }

    if (customRecurrenceType.value === 'weekly') {
        const selectedWeekdays: (typeof weekdayOptions)[number][] =
            weeklyWeekdays.value.length > 0 ? weeklyWeekdays.value : ['mon'];
        const weekdaysLabel = t(
            `transactions.recurring.form.preview.weekdaysPrefix${
                selectedWeekdays.length > 1 ? 'Multiple' : 'Single'
            }`,
            {
                weekdays: weekdayListLabel(selectedWeekdays),
            },
        );

        return t('transactions.recurring.form.preview.weekly', {
            interval,
            unit: recurrenceUnitLabel('weekly', interval),
            weekdays: weekdaysLabel,
        });
    }

    if (
        customRecurrenceType.value === 'monthly' ||
        customRecurrenceType.value === 'quarterly'
    ) {
        const unit = recurrenceUnitLabel(customRecurrenceType.value, interval);

        if (monthlyMode.value === 'day_of_month') {
            return t('transactions.recurring.form.preview.monthlyDay', {
                interval,
                unit,
                day: Number(monthlyDay.value || 1),
            });
        }

        const ordinalWeekdaySummary = ordinalWeekdayLabel(
            ordinal.value,
            ordinalWeekday.value,
        );

        return t(
            `transactions.recurring.form.preview.monthlyOrdinal${
                interval === 1 ? '' : 'Interval'
            }`,
            {
                interval,
                unit,
                ordinalWeekday: ordinalWeekdaySummary,
            },
        );
    }

    const monthLabel = monthLongLabel(Number(yearlyMonth.value || 1));
    const unit = recurrenceUnitLabel('yearly', interval);

    if (yearlyMode.value === 'month_day') {
        return t('transactions.recurring.form.preview.yearlyDay', {
            interval,
            unit,
            month: monthLabel,
            day: Number(yearlyDay.value || 1),
        });
    }

    const ordinalWeekdaySummary = ordinalWeekdayLabel(
        ordinal.value,
        ordinalWeekday.value,
    );

    return t(
        `transactions.recurring.form.preview.yearlyOrdinal${
            interval === 1 ? '' : 'Interval'
        }`,
        {
            interval,
            unit,
            month: monthLabel,
            ordinalWeekday: ordinalWeekdaySummary,
        },
    );
});

const recurringPresetOptions = computed(() => [
    {
        value: 'daily' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.daily'),
    },
    {
        value: 'weekly' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.weekly'),
    },
    {
        value: 'monthly' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.monthly'),
    },
    {
        value: 'yearly' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.yearly'),
    },
    {
        value: 'custom' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.custom'),
    },
]);
const installmentPresetOptions = computed(() => [
    {
        value: 'monthly' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.monthly'),
    },
    {
        value: 'quarterly' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.quarterly'),
    },
    {
        value: 'yearly' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.yearly'),
    },
    {
        value: 'custom' as RepeatPreset,
        label: t('transactions.recurring.form.repeatPresets.custom'),
    },
]);
const repeatPresetOptions = computed(() =>
    selectedPlanType.value === 'installment'
        ? installmentPresetOptions.value
        : recurringPresetOptions.value,
);
const customRecurrenceTypeOptions = computed(() => [
    {
        value: 'daily',
        label: t('transactions.recurring.form.customUnits.daily'),
    },
    {
        value: 'weekly',
        label: t('transactions.recurring.form.customUnits.weekly'),
    },
    {
        value: 'monthly',
        label: t('transactions.recurring.form.customUnits.monthly'),
    },
    {
        value: 'quarterly',
        label: t('transactions.recurring.form.customUnits.quarterly'),
    },
    {
        value: 'yearly',
        label: t('transactions.recurring.form.customUnits.yearly'),
    },
]);
const recurrenceConfigurationError = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;

    return (
        errors.recurrence_type ||
        errors.recurrence_interval ||
        errors.recurrence_rule ||
        ''
    );
});
const repetitionLimitOptions = computed(() => {
    if (selectedPlanType.value !== 'recurring' || form.start_date === '') {
        return [];
    }

    const startDate = parseLocalDate(form.start_date);

    if (startDate === null) {
        return [];
    }

    const config = resolveRecurrenceConfig();

    return Array.from({ length: 11 }, (_, index) => {
        const repetitionsCount = index + 2;
        let projectedDate = startDate;

        for (let step = 1; step < repetitionsCount; step += 1) {
            projectedDate = nextOccurrenceDate(projectedDate, config);
        }

        return {
            value: String(repetitionsCount),
            label: t('transactions.recurring.form.repetitionOption', {
                count: repetitionsCount,
                date: formatLocalDateLabel(projectedDate),
            }),
        };
    });
});

watch(
    () => [props.open, props.entry] as const,
    ([open, entry]) => {
        if (!open) {
            resetExchangePreview();

            return;
        }

        form.clearErrors();
        trackedItemCatalog.value = Object.fromEntries(
            Object.entries(props.formOptions.tracked_items).map(
                ([accountUuid, options]) => [accountUuid, [...options]],
            ),
        );
        advancedOpen.value = false;
        isSalary.value = false;
        salarySetup.value = emptySalarySetup();

        if (entry) {
            initialInstallmentTotal.value =
                entry.total_amount === null ? null : Number(entry.total_amount);
            const primaryDescription =
                entry.component_name ??
                (entry.description?.trim() || entry.title);

            form.defaults({
                title: entry.title,
                account_uuid: entry.account?.uuid ?? '',
                scope_uuid: entry.scope?.uuid ?? NONE_VALUE,
                category_uuid: entry.category?.uuid ?? '',
                tracked_item_uuid: entry.tracked_item?.uuid ?? NONE_VALUE,
                is_shared_expense: entry.shared_expense_counterparty !== null,
                shared_expense_counterparty_uuid:
                    entry.shared_expense_counterparty?.uuid ?? '',
                shared_expense_paid_by: entry.shared_expense_paid_by ?? 'self',
                shared_expense_my_share: entry.shared_expense_my_share ?? '',
                shared_expense_counterparty_share:
                    entry.shared_expense_counterparty_share ?? '',
                merchant_uuid: entry.merchant?.uuid ?? NONE_VALUE,
                description: primaryDescription,
                notes: entry.notes ?? '',
                direction: entry.direction ?? 'expense',
                currency: entry.currency ?? entry.account?.currency ?? 'EUR',
                entry_type: entry.entry_type ?? 'recurring',
                status: entry.status ?? 'active',
                recurrence_type: entry.recurrence_type ?? 'monthly',
                recurrence_interval: entry.recurrence_interval ?? 1,
                start_date: resolveRecurringStartDate(
                    entry.start_date ?? props.defaultStartDate,
                ),
                promotion: promotionDraft(entry.promotion),
                trial_enabled: !!entry.trial_duration,
                trial_duration: String(entry.trial_duration ?? 7),
                trial_unit: entry.trial_unit ?? 'days',
                end_date: entry.end_date ?? '',
                end_mode: entry.end_mode ?? 'never',
                occurrences_limit: entry.occurrences_limit
                    ? String(entry.occurrences_limit)
                    : '',
                expected_amount:
                    entry.expected_amount !== null
                        ? String(entry.expected_amount)
                        : '',
                is_amount_variable: entry.is_amount_variable,
                total_amount:
                    entry.total_amount !== null
                        ? String(entry.total_amount)
                        : '',
                installments_count:
                    entry.installments_count !== null
                        ? String(entry.installments_count)
                        : '',
                auto_generate_occurrences: entry.auto_generate_occurrences,
                auto_create_transaction: entry.auto_create_transaction,
                is_active: entry.is_active,
                reminder_days_before: [...entry.reminder_days_before],
            });
            form.reset();
            hydrateRuleState(
                entry.entry_type ?? 'recurring',
                entry.recurrence_type,
                entry.recurrence_interval,
                entry.recurrence_rule ?? {},
                resolveRecurringStartDate(
                    entry.start_date ?? props.defaultStartDate,
                ),
            );

            if (props.reactivation) {
                form.start_date = '';

                // The new price is never derived from the old one.
                if (props.reschedule) {
                    form.expected_amount = '';
                }

                form.trial_enabled = false;
                form.end_mode = 'never';
                form.end_date = '';
                form.occurrences_limit = '';
            }

            void refreshExchangePreview();

            return;
        }

        form.defaults({
            title: '',
            account_uuid: resolveInitialAccountUuid(),
            scope_uuid: NONE_VALUE,
            category_uuid: '',
            tracked_item_uuid: NONE_VALUE,
            merchant_uuid: NONE_VALUE,
            description: '',
            notes: '',
            direction: 'expense',
            currency: props.formOptions.accounts[0]?.currency ?? 'EUR',
            entry_type: 'recurring',
            status: 'active',
            recurrence_type: 'monthly',
            recurrence_interval: 1,
            start_date: resolveRecurringStartDate(props.defaultStartDate),
            promotion: null,
            trial_enabled: false,
            trial_duration: '7',
            trial_unit: 'days',
            end_date: '',
            end_mode: 'never',
            occurrences_limit: '',
            expected_amount: '',
            is_amount_variable: false,
            total_amount: '',
            installments_count: '',
            auto_generate_occurrences: true,
            auto_create_transaction: false,
            is_active: true,
            reminder_days_before: [],
        });
        initialInstallmentTotal.value = null;
        form.reset();
        hydrateRuleState(
            'recurring',
            'monthly',
            1,
            {},
            resolveRecurringStartDate(props.defaultStartDate),
        );
        void refreshExchangePreview();
    },
    { immediate: true },
);

watch(
    () => form.account_uuid,
    (accountUuid) => {
        const account = props.formOptions.accounts.find(
            (option: RecurringFormOption) => option.value === accountUuid,
        );

        if (account?.currency) {
            form.currency = account.currency;
        }

        ensureCategoryMatchesAccountContext();
        ensureScopeMatchesAccountContext();
        ensureTrackedItemMatchesAccountContext();
        void refreshExchangePreview();
    },
);

watch(
    () => form.direction,
    () => {
        ensureCategoryMatchesAccountContext();
        ensureTrackedItemMatchesAccountContext();
    },
);

watch(
    () => form.category_uuid,
    () => {
        ensureTrackedItemMatchesAccountContext();
    },
);

watch(
    () => form.start_date,
    (value) => {
        if (value && !isAllowedRecurringDate(value)) {
            form.setError(
                'start_date',
                recurringDateErrorMessage(value, 'start'),
            );
            resetExchangePreview();

            return;
        }

        if (!value) {
            return;
        }

        form.clearErrors('start_date');

        if (form.end_date !== '' && form.end_date < value) {
            form.end_date = '';
            form.clearErrors('end_date');
        }

        const currentStartDate = new Date(`${value}T00:00:00`);

        if (
            repeatPreset.value === 'weekly' &&
            selectedPlanType.value === 'recurring'
        ) {
            weeklyWeekdays.value = [weekdayFromDate(currentStartDate)];
        }

        if (
            repeatPreset.value === 'monthly' ||
            repeatPreset.value === 'quarterly' ||
            (repeatPreset.value === 'custom' &&
                ['monthly', 'quarterly'].includes(customRecurrenceType.value))
        ) {
            monthlyDay.value = String(currentStartDate.getDate());
        }

        if (
            repeatPreset.value === 'yearly' ||
            (repeatPreset.value === 'custom' &&
                customRecurrenceType.value === 'yearly')
        ) {
            yearlyMonth.value = String(currentStartDate.getMonth() + 1);
            yearlyDay.value = String(currentStartDate.getDate());
        }

        void refreshExchangePreview();
    },
);

watch(
    () => form.entry_type,
    (entryType, previousType) => {
        if (entryType === previousType) {
            return;
        }

        if (entryType === 'installment') {
            form.is_amount_variable = false;

            if (form.total_amount === '' && form.expected_amount !== '') {
                form.total_amount = form.expected_amount;
            }

            if (
                form.installments_count === '' &&
                form.occurrences_limit !== ''
            ) {
                form.installments_count = form.occurrences_limit;
            }

            if (
                !['monthly', 'quarterly', 'yearly', 'custom'].includes(
                    repeatPreset.value,
                )
            ) {
                repeatPreset.value = 'monthly';
            }

            form.end_mode = 'after_occurrences';
            form.end_date = '';

            return;
        }

        if (form.expected_amount === '' && form.total_amount !== '') {
            form.expected_amount = form.total_amount;
        }

        if (repeatPreset.value === 'quarterly') {
            customRecurrenceType.value = 'quarterly';
            customRecurrenceInterval.value = '1';
            repeatPreset.value = 'custom';
        }

        void refreshExchangePreview();
    },
);

watch(
    () => form.expected_amount,
    () => {
        void refreshExchangePreview();
    },
);

watch(
    () => form.total_amount,
    () => {
        void refreshExchangePreview();
    },
);

function readCsrfToken(): string {
    return (
        document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute('content') ?? ''
    );
}

function formatPreviewDate(value: string): string {
    if (!value) {
        return '';
    }

    try {
        return formatLocalDateLabel(new Date(`${value}T00:00:00`));
    } catch {
        return value;
    }
}

async function refreshExchangePreview(): Promise<void> {
    if (
        !props.open ||
        form.account_uuid === '' ||
        form.start_date === '' ||
        !isAllowedRecurringDate(form.start_date) ||
        previewAmountField.value === ''
    ) {
        resetExchangePreview();

        return;
    }

    const parsedAmount = Number(previewAmountField.value);
    const requestedStartDate = form.start_date;

    if (!Number.isFinite(parsedAmount) || parsedAmount <= 0) {
        resetExchangePreview();

        return;
    }

    exchangePreviewLoading.value = true;
    exchangePreviewError.value = null;

    try {
        const response = await fetchWithNotifications(
            previewExchangeSnapshot.url(),
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': readCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    account_uuid: form.account_uuid,
                    start_date: form.start_date,
                    amount: parsedAmount,
                }),
            },
        );

        const payload = await response.json().catch(() => null);

        if (
            form.start_date !== requestedStartDate ||
            !isAllowedRecurringDate(form.start_date)
        ) {
            resetExchangePreview();

            return;
        }

        if (!response.ok) {
            resetExchangePreview();

            Object.entries(payload?.errors ?? {}).forEach(
                ([field, messages]) => {
                    const firstMessage = Array.isArray(messages)
                        ? messages[0]
                        : messages;

                    if (typeof firstMessage !== 'string') {
                        return;
                    }

                    if (field === 'amount') {
                        form.setError(
                            previewAmountErrorField.value,
                            firstMessage,
                        );

                        return;
                    }

                    form.setError(
                        field as
                            | 'account_uuid'
                            | 'start_date'
                            | 'expected_amount'
                            | 'total_amount',
                        firstMessage,
                    );
                },
            );

            exchangePreviewError.value =
                (payload?.errors?.start_date?.[0] as string | undefined) ??
                (payload?.errors?.amount?.[0] as string | undefined) ??
                (payload?.errors?.account_uuid?.[0] as string | undefined) ??
                null;

            return;
        }

        exchangePreview.value = {
            amount_raw: Number(payload?.amount_raw ?? parsedAmount),
            converted_base_amount_raw: Number(
                payload?.converted_base_amount_raw ?? 0,
            ),
            currency_code: String(
                payload?.currency_code ?? selectedAccountCurrency.value,
            ),
            base_currency_code: String(
                payload?.base_currency_code ?? baseCurrencyCode.value,
            ),
            exchange_rate: String(payload?.exchange_rate ?? '1.00000000'),
            exchange_rate_date: String(payload?.exchange_rate_date ?? ''),
            exchange_rate_source: String(
                payload?.exchange_rate_source ?? 'identity',
            ),
            is_multi_currency: Boolean(payload?.is_multi_currency ?? false),
            should_preview: Boolean(payload?.should_preview ?? false),
        };
        exchangePreviewError.value = null;
        form.clearErrors('start_date', previewAmountErrorField.value);
    } catch {
        resetExchangePreview();
    } finally {
        exchangePreviewLoading.value = false;
    }
}

function setPlanType(entryType: PlanType): void {
    form.entry_type = entryType;
}

function parseLocalDate(value: string): Date | null {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return null;
    }

    const [year, month, day] = value.split('-').map(Number);

    return new Date(year, month - 1, day);
}

function formatLocalDateLabel(date: Date): string {
    return new Intl.DateTimeFormat(formatLocale.value, {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(date);
}

function daysInMonth(year: number, monthIndex: number): number {
    return new Date(year, monthIndex + 1, 0).getDate();
}

function clampDay(year: number, monthIndex: number, day: number): number {
    return Math.min(day, daysInMonth(year, monthIndex));
}

function addDays(date: Date, amount: number): Date {
    const nextDate = new Date(date);

    nextDate.setDate(nextDate.getDate() + amount);

    return nextDate;
}

function nthWeekdayOfMonth(
    year: number,
    monthIndex: number,
    weekdayCode: (typeof weekdayOptions)[number],
    ordinalCode: (typeof ordinalOptions)[number],
): Date {
    const targetWeekday = weekdayOptions.indexOf(weekdayCode);
    const firstDay = new Date(year, monthIndex, 1);
    const firstWeekday = (firstDay.getDay() + 6) % 7;
    const offset = (targetWeekday - firstWeekday + 7) % 7;

    if (ordinalCode === 'last') {
        const lastDayNumber = daysInMonth(year, monthIndex);
        const lastDate = new Date(year, monthIndex, lastDayNumber);
        const lastWeekday = (lastDate.getDay() + 6) % 7;
        const lastOffset = (lastWeekday - targetWeekday + 7) % 7;

        return new Date(year, monthIndex, lastDayNumber - lastOffset);
    }

    const ordinalIndex = ordinalOptions.indexOf(ordinalCode);

    return new Date(year, monthIndex, 1 + offset + ordinalIndex * 7);
}

function addMonthsForRule(
    date: Date,
    stepMonths: number,
    rule: Record<string, unknown>,
): Date {
    const targetYear = date.getFullYear();
    const targetMonthIndex = date.getMonth() + stepMonths;
    const normalizedTarget = new Date(targetYear, targetMonthIndex, 1);
    const mode = String(rule.mode ?? 'day_of_month');

    if (mode === 'ordinal_weekday') {
        const ordinalCode = isOrdinalValue(
            String(rule.ordinal ?? ordinal.value),
        )
            ? (String(
                  rule.ordinal ?? ordinal.value,
              ) as (typeof ordinalOptions)[number])
            : 'first';
        const weekdayCode = isWeekdayValue(
            String(rule.weekday ?? ordinalWeekday.value),
        )
            ? (String(
                  rule.weekday ?? ordinalWeekday.value,
              ) as (typeof weekdayOptions)[number])
            : weekdayFromDate(date);

        return nthWeekdayOfMonth(
            normalizedTarget.getFullYear(),
            normalizedTarget.getMonth(),
            weekdayCode,
            ordinalCode,
        );
    }

    const targetDay = Number(rule.day ?? date.getDate());

    return new Date(
        normalizedTarget.getFullYear(),
        normalizedTarget.getMonth(),
        clampDay(
            normalizedTarget.getFullYear(),
            normalizedTarget.getMonth(),
            targetDay,
        ),
    );
}

function nextWeeklyDate(
    date: Date,
    interval: number,
    rule: Record<string, unknown>,
): Date {
    const weekdays = Array.isArray(rule.weekdays)
        ? rule.weekdays.filter(
              (value): value is string => typeof value === 'string',
          )
        : [weekdayFromDate(date)];
    const normalizedWeekdays = weekdays
        .filter((value): value is (typeof weekdayOptions)[number] =>
            isWeekdayValue(value),
        )
        .sort(
            (first, second) =>
                weekdayOptions.indexOf(first) - weekdayOptions.indexOf(second),
        );
    const currentWeekdayIndex = weekdayOptions.indexOf(weekdayFromDate(date));

    for (const weekday of normalizedWeekdays) {
        const targetIndex = weekdayOptions.indexOf(weekday);

        if (targetIndex > currentWeekdayIndex) {
            return addDays(date, targetIndex - currentWeekdayIndex);
        }
    }

    const firstWeekday = normalizedWeekdays[0] ?? weekdayFromDate(date);
    const firstWeekdayIndex = weekdayOptions.indexOf(firstWeekday);
    const daysToNextCycle =
        (interval - 1) * 7 + (7 - currentWeekdayIndex) + firstWeekdayIndex;

    return addDays(date, daysToNextCycle);
}

function nextYearlyDate(
    date: Date,
    interval: number,
    rule: Record<string, unknown>,
): Date {
    const targetYear = date.getFullYear() + interval;
    const mode = String(rule.mode ?? 'month_day');
    const targetMonth = Number(rule.month ?? date.getMonth() + 1);
    const targetMonthIndex = Math.max(0, Math.min(11, targetMonth - 1));

    if (mode === 'ordinal_weekday') {
        const ordinalCode = isOrdinalValue(
            String(rule.ordinal ?? ordinal.value),
        )
            ? (String(
                  rule.ordinal ?? ordinal.value,
              ) as (typeof ordinalOptions)[number])
            : 'first';
        const weekdayCode = isWeekdayValue(
            String(rule.weekday ?? ordinalWeekday.value),
        )
            ? (String(
                  rule.weekday ?? ordinalWeekday.value,
              ) as (typeof weekdayOptions)[number])
            : weekdayFromDate(date);

        return nthWeekdayOfMonth(
            targetYear,
            targetMonthIndex,
            weekdayCode,
            ordinalCode,
        );
    }

    const targetDay = Number(rule.day ?? date.getDate());

    return new Date(
        targetYear,
        targetMonthIndex,
        clampDay(targetYear, targetMonthIndex, targetDay),
    );
}

function nextOccurrenceDate(
    date: Date,
    config: ReturnType<typeof resolveRecurrenceConfig>,
): Date {
    if (config.recurrenceType === 'daily') {
        return addDays(date, config.recurrenceInterval);
    }

    if (config.recurrenceType === 'weekly') {
        return nextWeeklyDate(
            date,
            config.recurrenceInterval,
            config.recurrenceRule,
        );
    }

    if (config.recurrenceType === 'monthly') {
        return addMonthsForRule(
            date,
            config.recurrenceInterval,
            config.recurrenceRule,
        );
    }

    if (config.recurrenceType === 'quarterly') {
        return addMonthsForRule(
            date,
            config.recurrenceInterval * 3,
            config.recurrenceRule,
        );
    }

    return nextYearlyDate(
        date,
        config.recurrenceInterval,
        config.recurrenceRule,
    );
}

function setDirection(direction: 'income' | 'expense'): void {
    form.direction = direction;
}

function setRepeatPreset(preset: RepeatPreset): void {
    repeatPreset.value = preset;

    if (preset !== 'custom') {
        customRecurrenceInterval.value = '1';
    }
}

function setEndMode(endMode: EndMode): void {
    form.end_mode = endMode;

    if (endMode !== 'until_date') {
        form.end_date = '';
    }

    if (endMode !== 'after_occurrences') {
        form.occurrences_limit = '';
    }
}

function updateCustomRecurrenceType(value: string): void {
    if (isCustomRecurrenceType(value)) {
        customRecurrenceType.value = value;
    }
}

function updateMonthlyMode(value: string): void {
    monthlyMode.value =
        value === 'ordinal_weekday' ? 'ordinal_weekday' : 'day_of_month';
}

function blurCurrentTarget(event: Event): void {
    if (event.currentTarget instanceof HTMLElement) {
        event.currentTarget.blur();
    }
}

function updateOrdinal(value: string): void {
    if (isOrdinalValue(value)) {
        ordinal.value = value;
    }
}

function updateOrdinalWeekday(value: string): void {
    if (isWeekdayValue(value)) {
        ordinalWeekday.value = value;
    }
}

function updateYearlyMode(value: string): void {
    yearlyMode.value =
        value === 'ordinal_weekday' ? 'ordinal_weekday' : 'month_day';
}

function hydrateRuleState(
    entryType: string | null,
    recurrenceType: string | null,
    recurrenceInterval: number | null,
    rule: Record<string, unknown>,
    startDate: string,
): void {
    const normalizedEntryType =
        entryType === 'installment' ? 'installment' : 'recurring';
    const normalizedRecurrenceType = recurrenceType ?? 'monthly';
    const start = new Date(`${startDate}T00:00:00`);
    const weekdays = Array.isArray(rule.weekdays)
        ? rule.weekdays.map((value) => String(value)).filter(isWeekdayValue)
        : [weekdayFromDate(start)];

    weeklyWeekdays.value =
        weekdays.length > 0 ? weekdays : [weekdayFromDate(start)];
    monthlyMode.value =
        rule.mode === 'ordinal_weekday' ? 'ordinal_weekday' : 'day_of_month';
    monthlyDay.value = String(rule.day ?? start.getDate());
    ordinal.value = isOrdinalValue(String(rule.ordinal ?? 'first'))
        ? (String(rule.ordinal) as typeof ordinal.value)
        : 'first';
    ordinalWeekday.value = isWeekdayValue(
        String(rule.weekday ?? weekdayFromDate(start)),
    )
        ? (String(
              rule.weekday ?? weekdayFromDate(start),
          ) as typeof ordinalWeekday.value)
        : 'mon';
    yearlyMode.value =
        rule.mode === 'ordinal_weekday' ? 'ordinal_weekday' : 'month_day';
    yearlyMonth.value = String(rule.month ?? start.getMonth() + 1);
    yearlyDay.value = String(rule.day ?? start.getDate());
    customRecurrenceType.value = isCustomRecurrenceType(
        normalizedRecurrenceType,
    )
        ? normalizedRecurrenceType
        : 'monthly';
    customRecurrenceInterval.value = String(recurrenceInterval ?? 1);
    repeatPreset.value = inferRepeatPreset(
        normalizedEntryType,
        normalizedRecurrenceType,
        recurrenceInterval ?? 1,
        rule,
        start,
    );
}

function inferRepeatPreset(
    entryType: string,
    recurrenceType: string,
    recurrenceInterval: number,
    rule: Record<string, unknown>,
    startDate: Date,
): RepeatPreset {
    if (recurrenceInterval !== 1) {
        return 'custom';
    }

    const startWeekday = weekdayFromDate(startDate);
    const ruleMode = String(rule.mode ?? '');
    const ruleDay = Number(rule.day ?? startDate.getDate());
    const ruleMonth = Number(rule.month ?? startDate.getMonth() + 1);
    const ruleWeekdays = Array.isArray(rule.weekdays)
        ? rule.weekdays.map((value) => String(value))
        : [];

    if (entryType === 'installment') {
        if (
            recurrenceType === 'monthly' &&
            (ruleMode === '' ||
                (ruleMode === 'day_of_month' &&
                    ruleDay === startDate.getDate()))
        ) {
            return 'monthly';
        }

        if (
            recurrenceType === 'quarterly' &&
            (ruleMode === '' ||
                (ruleMode === 'day_of_month' &&
                    ruleDay === startDate.getDate()))
        ) {
            return 'quarterly';
        }

        if (
            recurrenceType === 'yearly' &&
            (ruleMode === '' ||
                (ruleMode === 'month_day' &&
                    ruleMonth === startDate.getMonth() + 1 &&
                    ruleDay === startDate.getDate()))
        ) {
            return 'yearly';
        }

        return 'custom';
    }

    if (recurrenceType === 'daily') {
        return 'daily';
    }

    if (
        recurrenceType === 'weekly' &&
        (ruleWeekdays.length === 0 ||
            (ruleWeekdays.length === 1 && ruleWeekdays[0] === startWeekday))
    ) {
        return 'weekly';
    }

    if (
        recurrenceType === 'monthly' &&
        (ruleMode === '' ||
            (ruleMode === 'day_of_month' && ruleDay === startDate.getDate()))
    ) {
        return 'monthly';
    }

    if (
        recurrenceType === 'yearly' &&
        (ruleMode === '' ||
            (ruleMode === 'month_day' &&
                ruleMonth === startDate.getMonth() + 1 &&
                ruleDay === startDate.getDate()))
    ) {
        return 'yearly';
    }

    return 'custom';
}

function isCustomRecurrenceType(
    value: string,
): value is 'daily' | 'weekly' | 'monthly' | 'quarterly' | 'yearly' {
    return ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'].includes(
        value,
    );
}

function isOrdinalValue(
    value: string,
): value is (typeof ordinalOptions)[number] {
    return ordinalOptions.includes(value as (typeof ordinalOptions)[number]);
}

function isWeekdayValue(
    value: string,
): value is (typeof weekdayOptions)[number] {
    return weekdayOptions.includes(value as (typeof weekdayOptions)[number]);
}

function weekdayFromDate(date: Date): (typeof weekdayOptions)[number] {
    return weekdayOptions[(date.getDay() + 6) % 7];
}

function toggleWeekday(code: (typeof weekdayOptions)[number]): void {
    weeklyWeekdays.value = weeklyWeekdays.value.includes(code)
        ? weeklyWeekdays.value.filter((value) => value !== code)
        : [...weeklyWeekdays.value, code];
}

function setBooleanField(
    field:
        | 'auto_generate_occurrences'
        | 'is_active'
        | 'is_amount_variable'
        | 'auto_create_transaction',
    checked: boolean | 'indeterminate',
): void {
    form[field] = checked === true;
}

function closeSheet(): void {
    promotionDialogOpen.value = false;
    promotionRequest++;
    clearTimeout(promotionTimer);
    form.clearErrors();
    emit('update:open', false);
}

function errorMessage(
    ...messages: Array<string | undefined>
): string | undefined {
    return messages.find(
        (message) => typeof message === 'string' && message.length > 0,
    );
}

function formError(...keys: string[]): string | undefined {
    const errors = form.errors as Record<string, string | undefined>;

    return errorMessage(...keys.map((key) => errors[key]));
}

function hasFieldError(...messages: Array<string | undefined>): boolean {
    return errorMessage(...messages) !== undefined;
}

function hasFormError(...keys: string[]): boolean {
    return formError(...keys) !== undefined;
}

function fieldErrorClass(hasError: boolean): string {
    return hasError
        ? 'border-rose-300 ring-1 ring-rose-200 dark:border-rose-500/50 dark:ring-rose-500/20'
        : 'border-slate-200 dark:border-slate-800';
}

function handleReferenceSelection(value: string): void {
    form.tracked_item_uuid = value;
    form.clearErrors('tracked_item_uuid');
}

async function createTrackedItemFromContext(
    draft: ReferenceDraft,
): Promise<boolean> {
    if (form.account_uuid === '') {
        form.setError(
            'tracked_item_uuid',
            t('transactions.recurring.form.errors.accountRequired'),
        );

        return false;
    }

    if (form.category_uuid === '') {
        form.setError(
            'tracked_item_uuid',
            t('transactions.recurring.form.errors.categoryRequired'),
        );

        return false;
    }

    const requestContext = [
        String(props.open),
        form.account_uuid,
        form.category_uuid,
        form.direction,
    ].join(':');
    referenceDraftErrors.value = {};
    creatingTrackedItem.value = true;

    try {
        const response = await fetchWithNotifications(
            storeTrackedItemOption.url(),
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': readCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    ...draft,
                    draft: true,
                    account_uuid: form.account_uuid,
                    category_uuid: form.category_uuid,
                    direction: form.direction,
                }),
            },
        );

        if (
            requestContext !==
            [
                String(props.open),
                form.account_uuid,
                form.category_uuid,
                form.direction,
            ].join(':')
        ) {
            return false;
        }

        if (!response.ok) {
            const payload = await response.json().catch(() => null);
            referenceDraftErrors.value = Object.fromEntries(
                Object.entries(payload?.errors ?? {}).map(
                    ([field, messages]) => [
                        field,
                        Array.isArray(messages)
                            ? String(messages[0])
                            : String(messages),
                    ],
                ),
            );
            const slugError = Array.isArray(payload?.errors?.slug)
                ? payload.errors.slug[0]
                : null;
            const firstError = payload?.errors
                ? Object.values(payload.errors)[0]
                : null;

            form.setError(
                'tracked_item_uuid',
                typeof slugError === 'string'
                    ? slugError
                    : Array.isArray(firstError)
                      ? String(firstError[0])
                      : t(
                            'transactions.recurring.form.errors.createTrackedItemFailed',
                        ),
            );

            return false;
        }

        const payload = await response.json();
        const option = payload.item as {
            source_uuid?: string | null;
            value?: string;
            label: string;
            uuid?: string;
            account_uuid?: string;
            owner_user_id?: number;
            group_keys?: string[];
            category_uuids?: string[];
            logo_url?: string | null;
        };
        const optionValue = option.value ?? option.uuid;

        if (!optionValue) {
            form.setError(
                'tracked_item_uuid',
                t('transactions.recurring.form.errors.createTrackedItemFailed'),
            );

            return false;
        }

        const accountUuid =
            option.account_uuid && option.account_uuid !== ''
                ? option.account_uuid
                : form.account_uuid;
        const currentCatalog = trackedItemsForSelectedAccount(accountUuid);

        trackedItemCatalog.value = {
            ...trackedItemCatalog.value,
            [accountUuid]: [
                ...currentCatalog.filter(
                    (trackedItem: RecurringFormOption) =>
                        trackedItem.value !== optionValue &&
                        trackedItem.value !== option.source_uuid,
                ),
                {
                    value: optionValue,
                    label: option.label,
                    uuid: option.uuid,
                    account_uuid: accountUuid,
                    owner_user_id: option.owner_user_id,
                    group_keys: option.group_keys ?? [form.direction],
                    category_uuids: option.category_uuids ?? [
                        form.category_uuid,
                    ],
                    logo_url: option.logo_url,
                },
            ].sort((first, second) =>
                first.label.localeCompare(second.label, 'it'),
            ),
        };
        form.tracked_item_uuid = optionValue;
        form.clearErrors('tracked_item_uuid');

        return true;
    } catch (error) {
        form.setError(
            'tracked_item_uuid',
            error instanceof Error
                ? error.message
                : t(
                      'transactions.recurring.form.errors.createTrackedItemFailed',
                  ),
        );

        return false;
    } finally {
        creatingTrackedItem.value = false;
    }
}

function normalizedPrimaryDescription(): string {
    return (
        form.description.trim() ||
        (salaryMode.value
            ? salarySetup.value.name.trim() ||
              `${t('salary.salary')} · ${trackedItemOptions.value.find((option) => option.value === form.tracked_item_uuid)?.label ?? t('salary.ordinary')}`
            : '')
    );
}

function normalizeMoneyField(
    field: 'expected_amount' | 'total_amount',
): number | null {
    const rawValue = form[field];

    if (rawValue === '') {
        form.clearErrors(field);

        return null;
    }

    const parsedValue = Number(rawValue);

    if (!Number.isFinite(parsedValue) || parsedValue <= 0) {
        form.setError(
            field,
            t('transactions.recurring.form.errors.amountPositive'),
        );

        return null;
    }

    form[field] = String(parsedValue);
    form.clearErrors(field);

    return parsedValue;
}

function buildRecurrenceRule(recurrenceType: string): Record<string, unknown> {
    if (recurrenceType === 'weekly') {
        return {
            weekdays:
                weeklyWeekdays.value.length > 0
                    ? weeklyWeekdays.value
                    : ['mon'],
        };
    }

    if (recurrenceType === 'monthly' || recurrenceType === 'quarterly') {
        if (monthlyMode.value === 'ordinal_weekday') {
            return {
                mode: 'ordinal_weekday',
                ordinal: ordinal.value,
                weekday: ordinalWeekday.value,
            };
        }

        return {
            mode: 'day_of_month',
            day: Number(monthlyDay.value || 1),
        };
    }

    if (recurrenceType === 'yearly') {
        if (yearlyMode.value === 'ordinal_weekday') {
            return {
                mode: 'ordinal_weekday',
                month: Number(yearlyMonth.value || 1),
                ordinal: ordinal.value,
                weekday: ordinalWeekday.value,
            };
        }

        return {
            mode: 'month_day',
            month: Number(yearlyMonth.value || 1),
            day: Number(yearlyDay.value || 1),
        };
    }

    return {};
}

function resolveRecurrenceConfig(): {
    recurrenceType: string;
    recurrenceInterval: number;
    recurrenceRule: Record<string, unknown>;
} {
    const startDate = new Date(`${form.start_date}T00:00:00`);

    if (repeatPreset.value !== 'custom') {
        if (repeatPreset.value === 'daily') {
            return {
                recurrenceType: 'daily',
                recurrenceInterval: 1,
                recurrenceRule: {},
            };
        }

        if (repeatPreset.value === 'weekly') {
            return {
                recurrenceType: 'weekly',
                recurrenceInterval: 1,
                recurrenceRule: {
                    weekdays: [weekdayFromDate(startDate)],
                },
            };
        }

        if (
            repeatPreset.value === 'monthly' ||
            repeatPreset.value === 'quarterly'
        ) {
            return {
                recurrenceType: repeatPreset.value,
                recurrenceInterval: 1,
                recurrenceRule: {
                    mode: 'day_of_month',
                    day: startDate.getDate(),
                },
            };
        }

        return {
            recurrenceType: 'yearly',
            recurrenceInterval: 1,
            recurrenceRule: {
                mode: 'month_day',
                month: startDate.getMonth() + 1,
                day: startDate.getDate(),
            },
        };
    }

    const recurrenceType = customRecurrenceType.value;

    return {
        recurrenceType,
        recurrenceInterval: Number(customRecurrenceInterval.value || 1),
        recurrenceRule: buildRecurrenceRule(recurrenceType),
    };
}

watch(
    () =>
        JSON.stringify([
            props.open,
            form.data(),
            repeatPreset.value,
            customRecurrenceType.value,
            customRecurrenceInterval.value,
            buildRecurrenceRule(form.recurrence_type),
        ]),
    () => {
        clearTimeout(promotionTimer);
        promotionRequest++;
        promotionPreviewKey = '';
        promotionPreview.value = null;
        promotionPreviewLoading.value = false;
        promotionDialogOpen.value = false;
        promotionPreviewError.value = '';

        if (
            !props.open ||
            props.reactivation ||
            selectedPlanType.value !== 'recurring' ||
            (!form.promotion && !props.entry?.promotion) ||
            !form.account_uuid ||
            !form.category_uuid ||
            !form.start_date ||
            !normalizedPrimaryDescription() ||
            !(Number(form.expected_amount) > 0)
        ) {
            return;
        }

        if (
            form.promotion &&
            (!(Number(form.promotion.amount) > 0) ||
                !(Number(form.promotion.normal_amount) > 0) ||
                (form.promotion.duration === 'payments' &&
                    !form.promotion.payments) ||
                (form.promotion.duration === 'until_date' &&
                    !form.promotion.until_date))
        ) {
            return;
        }

        promotionTimer = setTimeout(() => {
            void submit(false, null, true);
        }, 400);
    },
);

async function submit(
    confirmInstallmentRecalculation = false,
    confirmedPromotion: string | null = null,
    previewOnly = false,
): Promise<void> {
    if (previewOnly && (compoundMode.value || props.reactivation)) {
        return;
    }

    if (creatingTrackedItem.value) {
        return;
    }

    if (compoundMode.value) {
        form.clearErrors();
        form.transform((data) =>
            compoundRecurringCreationPayload(data, compoundPayments.value),
        ).post(storeCompound.url(), {
            preserveScroll: true,
            onSuccess: () => {
                emit('saved', t('transactions.recurring.feedback.created'));
                closeSheet();
            },
            onError: revealFormErrors,
        });

        return;
    }

    const primaryDescription = normalizedPrimaryDescription();

    form.clearErrors();

    if (form.account_uuid === '') {
        form.setError(
            'account_uuid',
            t('transactions.recurring.form.errors.accountRequired'),
        );
    }

    if (form.category_uuid === '') {
        form.setError(
            'category_uuid',
            t('transactions.recurring.form.errors.categoryRequired'),
        );
    }

    if (form.start_date === '') {
        form.setError(
            'start_date',
            t('transactions.recurring.form.errors.startDateRequired'),
        );
    } else if (!isAllowedRecurringDate(form.start_date)) {
        form.setError(
            'start_date',
            recurringDateErrorMessage(form.start_date, 'start'),
        );
    }

    if (primaryDescription === '') {
        form.setError(
            'description',
            t('transactions.recurring.form.errors.descriptionRequired'),
        );
    }

    if (
        selectedPlanType.value === 'installment' &&
        form.installments_count === ''
    ) {
        form.setError(
            'installments_count',
            t('transactions.recurring.form.errors.installmentsCountRequired'),
        );
    }

    if (
        selectedPlanType.value === 'recurring' &&
        form.end_mode === 'after_occurrences' &&
        form.occurrences_limit === ''
    ) {
        form.setError(
            'occurrences_limit',
            t('transactions.recurring.form.errors.repetitionsCountRequired'),
        );
    }

    if (
        selectedPlanType.value === 'recurring' &&
        form.end_mode === 'until_date' &&
        form.end_date === ''
    ) {
        form.setError(
            'end_date',
            t('transactions.recurring.form.errors.endDateRequired'),
        );
    }

    if (
        form.start_date !== '' &&
        form.end_date !== '' &&
        form.end_date < form.start_date
    ) {
        form.setError(
            'end_date',
            t('transactions.recurring.form.errors.endDateBeforeStartDate'),
        );
    }

    if (form.end_date !== '' && !isAllowedRecurringDate(form.end_date)) {
        form.setError(
            'end_date',
            recurringDateErrorMessage(form.end_date, 'end'),
        );
    }

    if (form.hasErrors) {
        revealFormErrors();

        return;
    }

    const amountField =
        selectedPlanType.value === 'installment'
            ? 'total_amount'
            : 'expected_amount';
    const normalizedAmount = normalizeMoneyField(amountField);

    if (normalizedAmount === null) {
        revealFormErrors();

        return;
    }

    const { recurrenceType, recurrenceInterval, recurrenceRule } =
        resolveRecurrenceConfig();
    const payload = {
        ...form.data(),
        salary:
            isSalary.value && !isEditing.value
                ? {
                      ...salarySetup.value,
                      name: salarySetup.value.name.trim(),
                      employment_uuid:
                          salarySetup.value.employment_uuid || null,
                      annual_gross_salary:
                          salarySetup.value.annual_gross_salary || null,
                      annual_gross_salary_currency: salarySetup.value
                          .annual_gross_salary
                          ? salarySetup.value.annual_gross_salary_currency.toUpperCase()
                          : null,
                      additional_schedules:
                          salarySetup.value.additional_schedules.map(
                              (schedule) => ({
                                  ...schedule,
                                  recurrence_rule:
                                      schedule.recurrence_type === 'yearly'
                                          ? {
                                                mode: 'month_day',
                                                month: Number(
                                                    schedule.start_date.slice(
                                                        5,
                                                        7,
                                                    ),
                                                ),
                                                day: Number(
                                                    schedule.start_date.slice(
                                                        8,
                                                        10,
                                                    ),
                                                ),
                                            }
                                          : schedule.recurrence_type ===
                                                  'monthly' ||
                                              schedule.recurrence_type ===
                                                  'quarterly'
                                            ? {
                                                  mode: 'day_of_month',
                                                  day: Number(
                                                      schedule.start_date.slice(
                                                          8,
                                                          10,
                                                      ),
                                                  ),
                                              }
                                            : {},
                              }),
                          ),
                  }
                : null,
        promotion:
            selectedPlanType.value === 'recurring' ? form.promotion : null,
        promotion_confirmation: confirmedPromotion,
        trial_duration:
            selectedPlanType.value === 'recurring' && form.trial_enabled
                ? Number(form.trial_duration)
                : null,
        trial_unit:
            selectedPlanType.value === 'recurring' && form.trial_enabled
                ? form.trial_unit
                : null,
        redirect_to: props.returnToIndex ? 'index' : null,
        title: primaryDescription.slice(0, 150),
        account_uuid: form.account_uuid,
        scope_uuid: form.scope_uuid === NONE_VALUE ? null : form.scope_uuid,
        category_uuid: form.category_uuid,
        tracked_item_uuid:
            form.tracked_item_uuid === NONE_VALUE
                ? null
                : form.tracked_item_uuid,
        shared_expense_counterparty_uuid:
            form.is_shared_expense &&
            form.shared_expense_counterparty_uuid !== ''
                ? form.shared_expense_counterparty_uuid
                : null,
        shared_expense_paid_by: form.is_shared_expense
            ? form.shared_expense_paid_by
            : null,
        shared_expense_my_share: form.is_shared_expense
            ? form.shared_expense_my_share
            : null,
        shared_expense_counterparty_share: form.is_shared_expense
            ? form.shared_expense_counterparty_share
            : null,
        merchant_uuid:
            form.merchant_uuid === NONE_VALUE ? null : form.merchant_uuid,
        description: primaryDescription,
        notes: form.notes.trim() || null,
        currency: selectedAccountCurrency.value,
        recurrence_type: recurrenceType,
        recurrence_interval: recurrenceInterval,
        recurrence_rule: recurrenceRule,
        end_date: form.end_date || null,
        end_mode:
            selectedPlanType.value === 'installment'
                ? 'after_occurrences'
                : form.end_mode,
        occurrences_limit:
            selectedPlanType.value === 'installment'
                ? form.installments_count !== ''
                    ? Number(form.installments_count)
                    : null
                : form.occurrences_limit !== ''
                  ? Number(form.occurrences_limit)
                  : null,
        expected_amount:
            selectedPlanType.value === 'recurring' ? normalizedAmount : null,
        is_amount_variable:
            selectedPlanType.value === 'recurring'
                ? isSalary.value ||
                  Boolean(props.entry?.salary_url) ||
                  form.is_amount_variable
                : false,
        total_amount:
            selectedPlanType.value === 'installment' ? normalizedAmount : null,
        installments_count:
            selectedPlanType.value === 'installment'
                ? form.installments_count !== ''
                    ? Number(form.installments_count)
                    : null
                : null,
        confirm_installment_recalculation: confirmInstallmentRecalculation,
    };

    if (
        isEditing.value &&
        structuralLocked.value &&
        installmentTotalChanged(normalizedAmount) &&
        !confirmInstallmentRecalculation
    ) {
        installmentRecalculationDialogOpen.value = true;

        return;
    }

    if (
        !props.reactivation &&
        selectedPlanType.value === 'recurring' &&
        (form.promotion || props.entry?.promotion)
    ) {
        const previewPayload = { ...payload };
        delete (previewPayload as Record<string, unknown>)
            .promotion_confirmation;
        const preview = await loadPromotionPreview(previewPayload);

        if (!preview || previewOnly) {
            return;
        }

        if (props.entry && preview.changes.length && !confirmedPromotion) {
            promotionDialogOpen.value = true;

            return;
        }
    } else if (previewOnly) {
        return;
    }

    if (props.reactivation && props.entry) {
        form.transform(() => payload).patch(reactivate.url(props.entry.uuid), {
            preserveScroll: true,
            onSuccess: () => {
                emit(
                    'saved',
                    ui(
                        props.reschedule
                            ? 'Periodicità modificata'
                            : 'Piano riattivato',
                    ),
                );
                closeSheet();
            },
            onError: revealFormErrors,
        });

        return;
    }

    if (isEditing.value && props.entry) {
        form.transform(() => payload).patch(update.url(props.entry.uuid), {
            preserveScroll: true,
            onSuccess: () => {
                emit('saved', t('transactions.recurring.feedback.updated'));
                closeSheet();
            },
            onError: revealFormErrors,
        });

        return;
    }

    form.transform(() => payload).post(store.url(), {
        preserveScroll: true,
        onSuccess: () => {
            emit('saved', t('transactions.recurring.feedback.created'));
            closeSheet();
        },
        onError: revealFormErrors,
    });
}

function installmentTotalChanged(normalizedAmount: number): boolean {
    if (initialInstallmentTotal.value === null) {
        return false;
    }

    return (
        Math.round(initialInstallmentTotal.value * 100) !==
        Math.round(normalizedAmount * 100)
    );
}
const firstTrialBillingDate = computed(() => {
    const start = parseLocalDate(form.start_date);
    const duration = Number(form.trial_duration);

    if (!start || !Number.isInteger(duration) || duration < 1) {
        return '';
    }

    const billing = new Date(start);

    if (form.trial_unit === 'months') {
        const day = billing.getDate();
        billing.setDate(1);
        billing.setMonth(billing.getMonth() + duration);
        billing.setDate(
            Math.min(
                day,
                new Date(
                    billing.getFullYear(),
                    billing.getMonth() + 1,
                    0,
                ).getDate(),
            ),
        );
    } else {
        billing.setDate(
            billing.getDate() +
                duration * (form.trial_unit === 'weeks' ? 7 : 1),
        );
    }

    return billing.toLocaleDateString(locale.value, {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
});
</script>

<template>
    <div class="contents">
        <DefineReference>
            <div class="grid gap-2">
                <Label>{{
                    salaryMode
                        ? t('salary.employer')
                        : t('transactions.recurring.form.labels.trackedItem')
                }}</Label>
                <ReferencePicker
                    :model-value="
                        form.tracked_item_uuid === NONE_VALUE
                            ? ''
                            : form.tracked_item_uuid
                    "
                    :description="
                        t('transactions.recurring.form.helper.trackedItem')
                    "
                    :options="trackedItemOptions"
                    :recent="quickReferences"
                    :mobile-category="
                        categoriesForSelectedAccount(form.account_uuid).find(
                            (option) => option.value === form.category_uuid,
                        )?.label
                    "
                    :mobile-suggestions="mobileReferenceSuggestions"
                    :mobile-recent="mobileReferenceRecent"
                    :disabled="structuralLocked"
                    :busy="creatingTrackedItem"
                    :error="formError('tracked_item_uuid', 'tracked_item_id')"
                    :draft-errors="referenceDraftErrors"
                    :context-key="
                        [
                            props.open,
                            form.account_uuid,
                            form.category_uuid,
                            form.direction,
                        ].join(':')
                    "
                    :prepare="createTrackedItemFromContext"
                    @update:model-value="
                        (value) => handleReferenceSelection(value || NONE_VALUE)
                    "
                />
                <p class="text-xs text-slate-500 dark:text-slate-400">
                    {{
                        salaryMode && structuralLocked
                            ? t('salary.currentReferenceHint')
                            : t(
                                  'transactions.recurring.form.helper.trackedItem',
                              )
                    }}
                </p>
                <InputError
                    :message="formError('tracked_item_uuid', 'tracked_item_id')"
                />
                <div
                    v-if="existingPlanCandidates.length"
                    role="status"
                    class="flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-xl border border-sky-200/70 bg-sky-50/60 px-3 py-2 text-xs dark:border-sky-800/60 dark:bg-sky-950/20"
                >
                    <p
                        class="min-w-0 break-words text-sky-900 dark:text-sky-100"
                    >
                        {{ ui('Abbiamo trovato') }}
                        {{ existingPlanCandidates.length }}
                        {{
                            existingPlanCandidates.length === 1
                                ? ui('piano associato a')
                                : ui('piani associati a')
                        }}
                        {{ existingPlanCandidates[0].reference_name }}
                    </p>
                    <Button
                        type="button"
                        variant="link"
                        class="h-auto min-h-9 shrink-0 px-0 text-xs"
                        @click="existingPlansPreview?.scrollToPreview()"
                        >{{ ui('Visualizza piani') }}</Button
                    >
                </div>
                <div
                    v-if="
                        isEditing &&
                        salaryMode &&
                        structuralLocked &&
                        props.entry?.salary_url
                    "
                    class="space-y-2 rounded-2xl bg-sky-50 p-3 text-sm dark:bg-sky-950/30"
                >
                    <p>{{ t('salary.referenceFutureHint') }}</p>
                    <Button as-child variant="outline" class="rounded-xl">
                        <Link :href="`${props.entry.salary_url}?edit=1`">{{
                            t('salary.editFutureReference')
                        }}</Link>
                    </Button>
                </div>
            </div>
        </DefineReference>
        <DefineDescription>
            <div class="grid gap-2 md:col-span-2">
                <MobileTextFieldEditor
                    v-if="isMobile"
                    v-model="form.description"
                    v-model:open="mobileDescriptionEditorOpen"
                    :label="
                        salaryMode && isEditing
                            ? t('salary.recurringName')
                            : t(
                                  'transactions.recurring.form.labels.descriptionPrimary',
                              )
                    "
                    :placeholder="
                        selectedPlanType === 'installment'
                            ? t(
                                  'transactions.recurring.form.placeholders.installmentDescription',
                              )
                            : t(
                                  'transactions.recurring.form.placeholders.recurringDescription',
                              )
                    "
                    :description="
                        salaryMode && isEditing
                            ? t('salary.recurringNameHint')
                            : t(
                                  'transactions.recurring.form.helper.descriptionPrimary',
                              )
                    "
                    :disabled="structuralLocked && !salaryMode"
                />
                <Input
                    v-else
                    id="recurring-description"
                    :disabled="reactivation"
                    v-model="form.description"
                    :placeholder="
                        selectedPlanType === 'installment'
                            ? t(
                                  'transactions.recurring.form.placeholders.installmentDescription',
                              )
                            : t(
                                  'transactions.recurring.form.placeholders.recurringDescription',
                              )
                    "
                    :class="
                        cn(
                            'h-11 rounded-2xl',
                            fieldErrorClass(
                                hasFieldError(
                                    form.errors.description,
                                    form.errors.title,
                                    (form.errors as Record<string, string>)
                                        .name,
                                ),
                            ),
                        )
                    "
                />
                <p class="text-xs text-slate-500 dark:text-slate-400">
                    {{
                        salaryMode && isEditing
                            ? t('salary.recurringNameHint')
                            : t(
                                  'transactions.recurring.form.helper.descriptionPrimary',
                              )
                    }}
                </p>
                <InputError
                    :message="
                        form.errors.description ||
                        form.errors.title ||
                        (form.errors as Record<string, string>).name
                    "
                />
            </div>
        </DefineDescription>
        <DefineExtraOptions>
            <section v-if="!compoundMode" class="grid gap-2">
                <MobileTextFieldEditor
                    v-if="isMobile"
                    v-model="form.notes"
                    v-model:open="mobileNotesEditorOpen"
                    :label="t('transactions.recurring.form.labels.notes')"
                    :placeholder="
                        t('transactions.recurring.form.placeholders.notes')
                    "
                    :disabled="structuralLocked"
                    multiline
                    :rows="8"
                />
                <textarea
                    v-else
                    id="recurring-notes"
                    v-model="form.notes"
                    rows="4"
                    :placeholder="
                        t('transactions.recurring.form.placeholders.notes')
                    "
                    class="min-h-28 rounded-2xl border border-slate-200 bg-transparent px-3 py-3 text-sm shadow-xs transition-colors outline-none placeholder:text-slate-400 focus:border-slate-400 dark:border-slate-800 dark:placeholder:text-slate-500"
                />
                <InputError :message="form.errors.notes" />
            </section>

            <RecurringReminderFields
                v-model="form.reminder_days_before"
                :options="formOptions.reminders"
                :error="
                    formError('reminder_days_before') ??
                    Object.entries(form.errors).find(([field]) =>
                        field.startsWith('reminder_days_before.'),
                    )?.[1]
                "
            />

            <Collapsible
                v-if="!compoundMode && !salaryMode && !reactivation"
                v-model:open="advancedOpen"
                class="rounded-[28px] border border-slate-200/80 bg-white/80 dark:border-slate-800 dark:bg-slate-950/30"
            >
                <CollapsibleTrigger as-child>
                    <button
                        type="button"
                        class="flex w-full items-center justify-between px-4 py-4 text-left"
                    >
                        <div>
                            <p
                                class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                            >
                                {{
                                    t(
                                        'transactions.recurring.form.sections.advanced',
                                    )
                                }}
                            </p>
                            <p
                                class="mt-1 text-sm text-slate-500 dark:text-slate-400"
                            >
                                {{
                                    t(
                                        'transactions.recurring.form.helper.advanced',
                                    )
                                }}
                            </p>
                        </div>
                        <span class="text-slate-500 dark:text-slate-400">
                            {{ advancedOpen ? '-' : '+' }}
                        </span>
                    </button>
                </CollapsibleTrigger>

                <CollapsibleContent
                    class="border-t border-slate-200/80 px-4 py-4 dark:border-slate-800"
                >
                    <div class="grid gap-5 md:grid-cols-2">
                        <div class="grid gap-4 self-end">
                            <label
                                class="flex items-start gap-3 rounded-2xl border border-slate-200/80 px-4 py-3 dark:border-slate-800"
                            >
                                <Checkbox
                                    :model-value="
                                        form.auto_generate_occurrences
                                    "
                                    @update:model-value="
                                        setBooleanField(
                                            'auto_generate_occurrences',
                                            $event,
                                        )
                                    "
                                />
                                <span class="space-y-1">
                                    <span
                                        class="block text-sm font-medium text-slate-900 dark:text-slate-100"
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.labels.autoGenerateOccurrences',
                                            )
                                        }}
                                    </span>
                                    <span
                                        class="block text-xs text-slate-500 dark:text-slate-400"
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.helper.autoGenerateOccurrences',
                                            )
                                        }}
                                    </span>
                                </span>
                            </label>

                            <label
                                class="flex items-start gap-3 rounded-2xl border border-slate-200/80 px-4 py-3 dark:border-slate-800"
                            >
                                <Checkbox
                                    :model-value="form.is_active"
                                    @update:model-value="
                                        setBooleanField('is_active', $event)
                                    "
                                />
                                <span class="space-y-1">
                                    <span
                                        class="block text-sm font-medium text-slate-900 dark:text-slate-100"
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.labels.isActive',
                                            )
                                        }}
                                    </span>
                                    <span
                                        class="block text-xs text-slate-500 dark:text-slate-400"
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.helper.isActive',
                                            )
                                        }}
                                    </span>
                                </span>
                            </label>
                        </div>
                    </div>
                </CollapsibleContent>
            </Collapsible>
        </DefineExtraOptions>
        <Sheet
            :open="open"
            :modal="!isMobile"
            @update:open="emit('update:open', $event)"
        >
            <SheetContent
                class="min-h-0 overflow-hidden"
                :style="mobileSheetStyle"
                :side="isMobile ? 'bottom' : 'right'"
                :class="
                    isMobile
                        ? 'h-[100dvh] max-h-[100dvh] w-full rounded-t-[1.75rem] border-t border-l-0 p-0'
                        : 'w-full border-l p-0 sm:max-w-3xl'
                "
                @open-auto-focus.prevent
            >
                <div class="flex h-full min-h-0 flex-col overflow-hidden">
                    <SheetHeader
                        class="shrink-0 border-b border-slate-200/80 px-6 py-6 dark:border-slate-800"
                    >
                        <SheetTitle>{{
                            reactivation
                                ? ui(
                                      reschedule
                                          ? 'Cambia periodicità'
                                          : 'Riattiva piano esistente',
                                  )
                                : sheetTitle
                        }}</SheetTitle>
                        <SheetDescription>
                            {{ sheetDescription }}
                        </SheetDescription>
                    </SheetHeader>

                    <div
                        ref="formScrollContainer"
                        class="min-h-0 min-w-0 flex-1 touch-pan-y overflow-x-hidden overflow-y-auto overscroll-y-contain px-6 py-6 [-webkit-overflow-scrolling:touch]"
                        :class="
                            isMobile
                                ? '[&_.grid]:min-w-0 [&_button]:touch-manipulation [&_button:not([role=checkbox])]:min-h-11 [&_input]:max-w-full [&_input]:min-w-0 [&_input]:text-base [&_input:not([type=checkbox])]:min-h-11 [&_textarea]:text-base'
                                : ''
                        "
                    >
                        <form
                            class="space-y-6"
                            @focusin.capture="handleFocusIn"
                            @submit.prevent="submit()"
                        >
                            <section
                                v-if="reactivation"
                                class="rounded-2xl border bg-muted/30 p-4 text-sm"
                            >
                                {{
                                    ui(
                                        reschedule
                                            ? 'Scegli decorrenza, nuovo importo e periodicità. Pagamenti e scadenze precedenti restano invariati.'
                                            : 'Scegli la data di ripartenza, il prezzo e la periodicità. Nessuna scadenza verrà creata per il periodo di interruzione.',
                                    )
                                }}
                            </section>

                            <AlertError
                                v-if="formErrorMessages.length > 0"
                                :title="
                                    t(
                                        'transactions.recurring.form.errors.alertTitle',
                                    )
                                "
                                :errors="formErrorMessages"
                            />

                            <div
                                v-if="structuralLocked && !reactivation"
                                class="rounded-[24px] border border-amber-200 bg-amber-50/80 px-4 py-4 text-sm text-amber-900 dark:border-amber-500/25 dark:bg-amber-500/10 dark:text-amber-100"
                            >
                                <p class="font-semibold">
                                    {{
                                        t(
                                            'transactions.recurring.form.locked.title',
                                        )
                                    }}
                                </p>
                                <p
                                    class="mt-1 text-sm/6 text-amber-800 dark:text-amber-200"
                                >
                                    {{
                                        t(
                                            'transactions.recurring.form.locked.description',
                                        )
                                    }}
                                </p>
                                <p
                                    v-if="selectedPlanType === 'installment'"
                                    class="mt-2 text-sm/6 text-amber-800 dark:text-amber-200"
                                >
                                    {{
                                        t(
                                            'transactions.recurring.detail.futureAmountOnly',
                                        )
                                    }}
                                </p>
                            </div>

                            <Transition
                                name="salary-fields"
                                @after-enter="keepIncomeTypeVisible"
                                @after-leave="keepIncomeTypeVisible"
                            >
                                <div v-if="!salaryMode" class="grid">
                                    <section
                                        class="min-h-0 space-y-4 overflow-hidden"
                                    >
                                        <div class="space-y-2">
                                            <p
                                                class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.sections.planType',
                                                    )
                                                }}
                                            </p>
                                            <div
                                                class="grid gap-3 md:grid-cols-2"
                                            >
                                                <button
                                                    type="button"
                                                    class="rounded-[24px] border px-4 py-4 text-left transition-all"
                                                    :class="
                                                        cn(
                                                            selectedPlanType ===
                                                                'recurring'
                                                                ? 'border-sky-300 bg-sky-50 text-sky-950 shadow-sm dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                                : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200',
                                                            structuralLocked
                                                                ? 'cursor-not-allowed opacity-60'
                                                                : '',
                                                        )
                                                    "
                                                    :disabled="structuralLocked"
                                                    @click="
                                                        setPlanType('recurring')
                                                    "
                                                >
                                                    <p
                                                        class="text-sm font-semibold"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.enums.entryType.recurring',
                                                            )
                                                        }}
                                                    </p>
                                                    <p
                                                        class="mt-1 text-sm text-slate-600 dark:text-slate-300"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.planTypes.recurring',
                                                            )
                                                        }}
                                                    </p>
                                                </button>
                                                <button
                                                    type="button"
                                                    class="rounded-[24px] border px-4 py-4 text-left transition-all"
                                                    :class="
                                                        cn(
                                                            selectedPlanType ===
                                                                'installment'
                                                                ? 'border-sky-300 bg-sky-50 text-sky-950 shadow-sm dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                                : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200',
                                                            structuralLocked
                                                                ? 'cursor-not-allowed opacity-60'
                                                                : '',
                                                        )
                                                    "
                                                    :disabled="structuralLocked"
                                                    @click="
                                                        setPlanType(
                                                            'installment',
                                                        )
                                                    "
                                                >
                                                    <p
                                                        class="text-sm font-semibold"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.enums.entryType.installment',
                                                            )
                                                        }}
                                                    </p>
                                                    <p
                                                        class="mt-1 text-sm text-slate-600 dark:text-slate-300"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.planTypes.installment',
                                                            )
                                                        }}
                                                    </p>
                                                </button>
                                            </div>
                                        </div>

                                        <div class="space-y-2">
                                            <p
                                                class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.labels.direction',
                                                    )
                                                }}
                                            </p>
                                            <div
                                                class="grid gap-3 sm:grid-cols-2"
                                            >
                                                <button
                                                    type="button"
                                                    class="rounded-[22px] border px-4 py-3 text-left transition-all"
                                                    :class="
                                                        cn(
                                                            form.direction ===
                                                                'expense'
                                                                ? 'border-rose-300 bg-rose-50 text-rose-900 dark:border-rose-500/40 dark:bg-rose-500/10 dark:text-rose-100'
                                                                : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200',
                                                            structuralLocked
                                                                ? 'cursor-not-allowed opacity-60'
                                                                : '',
                                                        )
                                                    "
                                                    :disabled="structuralLocked"
                                                    @click="
                                                        setDirection('expense')
                                                    "
                                                >
                                                    {{
                                                        t(
                                                            'transactions.recurring.enums.direction.expense',
                                                        )
                                                    }}
                                                </button>
                                                <button
                                                    type="button"
                                                    class="rounded-[22px] border px-4 py-3 text-left transition-all"
                                                    :class="
                                                        cn(
                                                            form.direction ===
                                                                'income'
                                                                ? 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-500/10 dark:text-emerald-100'
                                                                : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200',
                                                            structuralLocked
                                                                ? 'cursor-not-allowed opacity-60'
                                                                : '',
                                                        )
                                                    "
                                                    :disabled="structuralLocked"
                                                    @click="
                                                        setDirection('income')
                                                    "
                                                >
                                                    {{
                                                        t(
                                                            'transactions.recurring.enums.direction.income',
                                                        )
                                                    }}
                                                </button>
                                            </div>
                                            <InputError
                                                :message="form.errors.direction"
                                            />
                                        </div>
                                    </section>
                                </div>
                            </Transition>

                            <section
                                v-if="
                                    salaryMode ||
                                    (!isEditing &&
                                        form.direction === 'income' &&
                                        selectedPlanType === 'recurring')
                                "
                                class="space-y-4"
                            >
                                <fieldset
                                    v-if="!isEditing"
                                    class="min-w-0 space-y-2"
                                    ref="incomeTypeChoices"
                                    data-income-type-choices
                                >
                                    <legend
                                        class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                                    >
                                        {{ t('salary.incomeType') }}
                                    </legend>
                                    <div class="grid grid-cols-2 gap-3">
                                        <label
                                            v-for="option in [
                                                {
                                                    value: false,
                                                    label: 'salary.normal',
                                                    icon: Banknote,
                                                },
                                                {
                                                    value: true,
                                                    label: 'salary.salary',
                                                    icon: BriefcaseBusiness,
                                                },
                                            ]"
                                            :key="String(option.value)"
                                            class="relative min-w-0 cursor-pointer touch-manipulation"
                                        >
                                            <input
                                                v-model="isSalary"
                                                type="radio"
                                                name="recurring-income-type"
                                                :value="option.value"
                                                class="peer sr-only"
                                            />
                                            <span
                                                class="flex min-h-28 min-w-0 flex-col items-start justify-center gap-3 rounded-[24px] border border-slate-200 bg-white p-4 text-slate-700 transition-colors peer-checked:border-sky-300 peer-checked:bg-sky-50 peer-checked:text-sky-950 peer-checked:shadow-sm peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-ring hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200 dark:peer-checked:border-sky-500/40 dark:peer-checked:bg-sky-500/10 dark:peer-checked:text-sky-50"
                                            >
                                                <span
                                                    class="flex size-9 shrink-0 items-center justify-center rounded-xl"
                                                    :class="
                                                        option.value
                                                            ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
                                                            : 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300'
                                                    "
                                                >
                                                    <component
                                                        :is="option.icon"
                                                        class="size-5"
                                                        aria-hidden="true"
                                                    />
                                                </span>
                                                <span
                                                    class="text-sm font-semibold break-words"
                                                    >{{ t(option.label) }}</span
                                                >
                                            </span>
                                            <Check
                                                class="pointer-events-none absolute top-4 right-4 size-4 text-sky-700 opacity-0 peer-checked:opacity-100 dark:text-sky-300"
                                                aria-hidden="true"
                                            />
                                        </label>
                                    </div>
                                </fieldset>
                                <p
                                    v-if="isEditing && salaryMode"
                                    class="text-sm font-medium"
                                >
                                    {{ t('salary.incomeType') }}:
                                    {{ t('salary.salary') }}
                                </p>
                                <Transition name="salary-fields">
                                    <div v-if="salaryMode" class="grid">
                                        <div
                                            class="salary-reference-content min-h-0"
                                        >
                                            <ReuseReference />
                                        </div>
                                    </div>
                                </Transition>
                                <div
                                    v-if="isEditing && salaryMode"
                                    class="grid gap-2"
                                >
                                    <Label
                                        v-if="!isMobile"
                                        for="recurring-description"
                                        >{{ t('salary.recurringName') }}</Label
                                    >
                                    <ReuseDescription />
                                </div>
                            </section>
                            <section
                                class="grid gap-5 md:grid-cols-[minmax(0,1fr)_220px]"
                            >
                                <div class="grid gap-2">
                                    <Label>{{
                                        t(
                                            'transactions.recurring.form.labels.account',
                                        )
                                    }}</Label>
                                    <MobileSearchableSelect
                                        v-model="form.account_uuid"
                                        :options="accountOptions"
                                        :placeholder="
                                            t(
                                                'transactions.recurring.form.placeholders.selectAccount',
                                            )
                                        "
                                        :search-placeholder="
                                            t(
                                                'transactions.recurring.form.placeholders.searchAccount',
                                            )
                                        "
                                        :empty-label="
                                            t(
                                                'transactions.recurring.form.placeholders.noSearchResults',
                                            )
                                        "
                                        :disabled="
                                            structuralLocked ||
                                            !!props.entry?.is_compound_component
                                        "
                                        hierarchical
                                        :teleport="false"
                                        :mobile-title="
                                            t(
                                                'transactions.recurring.form.labels.account',
                                            )
                                        "
                                        :trigger-class="
                                            cn(
                                                'h-11 rounded-2xl',
                                                fieldErrorClass(
                                                    hasFormError(
                                                        'account_uuid',
                                                        'account_id',
                                                    ),
                                                ),
                                            )
                                        "
                                        content-class="z-[260]"
                                    />
                                    <InputError
                                        :message="
                                            formError(
                                                'account_uuid',
                                                'account_id',
                                            )
                                        "
                                    />
                                </div>

                                <div class="grid gap-2">
                                    <Label>{{
                                        t(
                                            'transactions.recurring.form.labels.currency',
                                        )
                                    }}</Label>
                                    <div
                                        class="flex h-11 items-center rounded-2xl border border-slate-200 bg-slate-50 px-3 text-sm font-semibold text-slate-700 dark:border-slate-800 dark:bg-slate-900/70 dark:text-slate-100"
                                    >
                                        <span>{{
                                            selectedAccountCurrencyLabel
                                        }}</span>
                                        <span
                                            class="ml-auto text-xs font-medium text-slate-500 dark:text-slate-400"
                                        >
                                            {{
                                                t(
                                                    'transactions.recurring.form.helper.accountCurrencyReadonly',
                                                )
                                            }}
                                        </span>
                                    </div>
                                </div>
                            </section>

                            <section
                                v-if="!compoundMode"
                                class="grid gap-5 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]"
                            >
                                <div
                                    class="relative grid content-start gap-2"
                                    :aria-busy="exchangePreviewLoading"
                                >
                                    <span
                                        v-if="exchangePreviewLoading"
                                        class="pointer-events-none absolute top-0 right-0 text-sky-500"
                                        role="status"
                                        :aria-label="
                                            t(
                                                'transactions.form.placeholders.balanceAdjustmentLoading',
                                            )
                                        "
                                        data-testid="amount-preview-loading"
                                    >
                                        <LoaderCircle
                                            class="size-4 animate-spin motion-reduce:animate-none"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <MobileAmountInput
                                        v-if="
                                            selectedPlanType === 'installment'
                                        "
                                        id="recurring-primary-amount"
                                        v-model="installmentAmount"
                                        :label="primaryAmountLabel"
                                        :mobile-title="primaryAmountLabel"
                                        :format-locale="formatLocale"
                                        :currency-code="selectedAccountCurrency"
                                        :disabled="
                                            structuralLocked &&
                                            selectedPlanType !== 'installment'
                                        "
                                        :placeholder="
                                            t(
                                                'transactions.recurring.form.placeholders.amount',
                                            )
                                        "
                                        :class="
                                            cn(
                                                'h-11 rounded-2xl',
                                                directionAccentClass,
                                                hasFieldError(
                                                    form.errors.total_amount,
                                                )
                                                    ? fieldErrorClass(true)
                                                    : '',
                                            )
                                        "
                                    />
                                    <MobileAmountInput
                                        v-else
                                        id="recurring-primary-amount"
                                        v-model="form.expected_amount"
                                        :label="primaryAmountLabel"
                                        :mobile-title="primaryAmountLabel"
                                        :format-locale="formatLocale"
                                        :currency-code="selectedAccountCurrency"
                                        :disabled="
                                            form.processing ||
                                            creatingTrackedItem
                                        "
                                        :placeholder="
                                            t(
                                                'transactions.recurring.form.placeholders.amount',
                                            )
                                        "
                                        :class="
                                            cn(
                                                'h-11 rounded-2xl',
                                                directionAccentClass,
                                                hasFieldError(
                                                    form.errors.expected_amount,
                                                )
                                                    ? fieldErrorClass(true)
                                                    : '',
                                            )
                                        "
                                        @blur="
                                            normalizeMoneyField(
                                                'expected_amount',
                                            )
                                        "
                                    />
                                    <InputError
                                        :message="
                                            selectedPlanType === 'installment'
                                                ? form.errors.total_amount
                                                : form.errors.expected_amount
                                        "
                                    />
                                    <div
                                        v-if="
                                            exchangePreview?.should_preview ||
                                            exchangePreviewError
                                        "
                                        class="rounded-2xl border border-slate-200/80 bg-slate-50/80 px-4 py-3 dark:border-slate-800 dark:bg-slate-900/80"
                                    >
                                        <p
                                            class="text-xs font-semibold tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                        >
                                            {{
                                                t(
                                                    'transactions.recurring.form.helper.fxPreviewTitle',
                                                )
                                            }}
                                        </p>
                                        <template
                                            v-if="
                                                exchangePreview &&
                                                exchangePreview.should_preview
                                            "
                                        >
                                            <p
                                                class="mt-2 text-sm font-semibold text-slate-900 dark:text-slate-100"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.helper.fxPreviewAmount',
                                                        {
                                                            source: formatCurrency(
                                                                exchangePreview.amount_raw,
                                                                exchangePreview.currency_code,
                                                                formatLocale,
                                                            ),
                                                            target: formatCurrency(
                                                                exchangePreview.converted_base_amount_raw,
                                                                exchangePreview.base_currency_code,
                                                                formatLocale,
                                                            ),
                                                        },
                                                    )
                                                }}
                                            </p>
                                            <p
                                                class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.helper.fxPreviewRateDate',
                                                        {
                                                            date: formatPreviewDate(
                                                                exchangePreview.exchange_rate_date,
                                                            ),
                                                        },
                                                    )
                                                }}
                                            </p>
                                            <p
                                                class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.helper.fxPreviewInformative',
                                                    )
                                                }}
                                            </p>
                                        </template>
                                        <p
                                            v-else-if="exchangePreviewError"
                                            class="mt-2 text-sm text-rose-600 dark:text-rose-400"
                                        >
                                            {{ exchangePreviewError }}
                                        </p>
                                    </div>
                                </div>

                                <div
                                    v-if="selectedPlanType === 'installment'"
                                    class="grid gap-2"
                                >
                                    <Label for="installments-count">{{
                                        t(
                                            'transactions.recurring.form.labels.installmentsCount',
                                        )
                                    }}</Label>
                                    <Input
                                        id="installments-count"
                                        v-model="installmentCount"
                                        :type="isMobile ? 'text' : 'number'"
                                        inputmode="numeric"
                                        pattern="[0-9]*"
                                        autocomplete="off"
                                        enterkeyhint="next"
                                        min="1"
                                        :disabled="structuralLocked"
                                        :class="
                                            cn(
                                                'h-11 rounded-2xl',
                                                fieldErrorClass(
                                                    hasFieldError(
                                                        form.errors
                                                            .installments_count,
                                                    ),
                                                ),
                                            )
                                        "
                                    />
                                    <div class="flex flex-wrap gap-2">
                                        <button
                                            v-for="count in quickInstallmentCounts"
                                            :key="count"
                                            type="button"
                                            class="rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors"
                                            :class="
                                                form.installments_count ===
                                                String(count)
                                                    ? 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-200'
                                                    : 'border-slate-200 bg-white text-slate-600 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-300'
                                            "
                                            :disabled="structuralLocked"
                                            @click="
                                                installmentCount = String(count)
                                            "
                                        >
                                            {{ count }}
                                            {{
                                                t(
                                                    'transactions.recurring.form.quickActions.installments',
                                                )
                                            }}
                                        </button>
                                    </div>
                                    <InputError
                                        :message="
                                            form.errors.installments_count
                                        "
                                    />
                                </div>
                            </section>

                            <InstallmentPlanSummary
                                v-if="selectedPlanType === 'installment'"
                                :amount="installmentAmount"
                                :total="form.total_amount"
                                :count="form.installments_count"
                                :amount-label="installmentAmountLabel"
                                :currency="selectedAccountCurrency"
                                :locale="formatLocale"
                                :income="form.direction === 'income'"
                            />
                            <p
                                v-if="
                                    selectedPlanType === 'installment' &&
                                    isEditing &&
                                    installmentAmountDraft === null
                                "
                                class="text-xs leading-relaxed text-slate-500 dark:text-slate-400"
                            >
                                {{
                                    ui(
                                        'Importi personalizzati esistenti mantenuti. Modificare la rata ricalcola il piano con conferma.',
                                    )
                                }}
                            </p>

                            <ExistingRecurringPlans
                                ref="existingPlansPreview"
                                v-if="existingPlanCandidates.length"
                                :candidates="existingPlanCandidates"
                                :locale="formatLocale"
                                :scroll-container="formScrollContainer"
                            />
                            <SharedExpenseFields
                                v-if="
                                    !compoundMode &&
                                    !isSalary &&
                                    !props.entry?.salary_url
                                "
                                decorated
                                v-model:enabled="form.is_shared_expense"
                                v-model:counterparty="
                                    form.shared_expense_counterparty_uuid
                                "
                                v-model:paid-by="form.shared_expense_paid_by"
                                v-model:my-share="form.shared_expense_my_share"
                                v-model:counterparty-share="
                                    form.shared_expense_counterparty_share
                                "
                                v-model:custom="
                                    form.shared_expense_custom_split
                                "
                                :counterparties="
                                    props.formOptions
                                        .shared_expense_counterparties
                                "
                                dropdown-side="bottom"
                                :dropdown-teleport="false"
                                :amount="
                                    selectedPlanType === 'installment'
                                        ? form.total_amount
                                        : form.expected_amount
                                "
                                :errors="form.errors"
                            />

                            <label
                                v-if="
                                    !compoundMode &&
                                    selectedPlanType === 'recurring' &&
                                    !isSalary &&
                                    !props.entry?.salary_url
                                "
                                class="grid min-w-0 cursor-pointer gap-3 rounded-2xl border p-4 transition-colors"
                                :class="
                                    form.is_amount_variable
                                        ? 'border-violet-300 bg-violet-50/80 dark:border-violet-500/40 dark:bg-violet-500/10'
                                        : 'border-slate-200/80 bg-white/80 dark:border-slate-800 dark:bg-slate-950/40'
                                "
                            >
                                <span class="flex min-w-0 items-center gap-3">
                                    <span
                                        class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-violet-100 text-violet-600 dark:bg-violet-500/15 dark:text-violet-300"
                                        ><SlidersHorizontal
                                            class="size-5"
                                            aria-hidden="true"
                                    /></span>
                                    <span
                                        class="min-w-0 flex-1 text-sm font-semibold text-foreground"
                                        >{{
                                            t(
                                                'transactions.recurring.form.labels.variableAmount',
                                            )
                                        }}</span
                                    >
                                    <span class="relative h-6 w-11 shrink-0">
                                        <Checkbox
                                            :model-value="
                                                form.is_amount_variable
                                            "
                                            class="relative h-6 w-11 shrink-0 rounded-full border-transparent bg-muted shadow-none"
                                            @update:model-value="
                                                setBooleanField(
                                                    'is_amount_variable',
                                                    $event,
                                                )
                                            "
                                            ><span
                                        /></Checkbox>
                                        <span
                                            aria-hidden="true"
                                            class="pointer-events-none absolute top-0.5 left-0.5 size-5 rounded-full bg-background shadow-sm transition-transform"
                                            :class="
                                                form.is_amount_variable
                                                    ? 'translate-x-5'
                                                    : ''
                                            "
                                    /></span>
                                </span>
                                <span class="min-w-0">
                                    <span
                                        class="block text-xs leading-relaxed text-muted-foreground"
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.helper.variableAmount',
                                            )
                                        }}
                                    </span>
                                    <InputError
                                        :message="
                                            form.errors.is_amount_variable
                                        "
                                    />
                                </span>
                            </label>

                            <section class="grid gap-5 md:grid-cols-2">
                                <ReuseDescription v-if="!salaryMode" />
                                <div class="grid gap-2">
                                    <Label>{{
                                        t(
                                            'transactions.recurring.form.labels.category',
                                        )
                                    }}</Label>
                                    <div
                                        v-if="isMobile && !structuralLocked"
                                        class="grid min-w-0 gap-2"
                                    >
                                        <MobileQuickChoices
                                            v-model="form.category_uuid"
                                            :options="quickCategories"
                                            appearance="category"
                                        />
                                        <MobileQuickChoices
                                            v-if="categoryChildren.length"
                                            v-model="form.category_uuid"
                                            :options="categoryChildren"
                                            appearance="category"
                                        />
                                    </div>
                                    <MobileSearchableSelect
                                        v-model="form.category_uuid"
                                        :options="filteredCategoryOptions"
                                        :placeholder="
                                            t(
                                                'transactions.recurring.form.placeholders.selectCategory',
                                            )
                                        "
                                        :search-placeholder="
                                            t(
                                                'transactions.recurring.form.placeholders.searchCategory',
                                            )
                                        "
                                        :empty-label="
                                            t(
                                                'transactions.recurring.form.placeholders.noSearchResults',
                                            )
                                        "
                                        :disabled="structuralLocked"
                                        hierarchical
                                        :teleport="false"
                                        :mobile-title="
                                            t(
                                                'transactions.recurring.form.labels.category',
                                            )
                                        "
                                        :trigger-class="
                                            cn(
                                                'h-11 rounded-2xl',
                                                fieldErrorClass(
                                                    hasFormError(
                                                        'category_uuid',
                                                        'category_id',
                                                    ),
                                                ),
                                            )
                                        "
                                        content-class="z-[260]"
                                    />
                                    <InputError
                                        :message="
                                            formError(
                                                'category_uuid',
                                                'category_id',
                                            )
                                        "
                                    />
                                </div>

                                <ReuseReference
                                    v-if="!compoundMode && !salaryMode"
                                />
                            </section>

                            <SalarySetupFields
                                v-if="isSalary && !isEditing"
                                v-model="salarySetup"
                                :start-date="form.start_date"
                                :amount="form.expected_amount"
                                :accounts="formOptions.accounts"
                                :employments="
                                    salaryFormOptions.salary_employments ?? []
                                "
                            />
                            <section
                                v-if="!compoundMode"
                                class="grid gap-5 md:grid-cols-2"
                            >
                                <div
                                    v-if="
                                        selectedPlanType === 'recurring' &&
                                        ((!isSalary &&
                                            !props.entry?.salary_url) ||
                                            !reactivation)
                                    "
                                    class="grid min-w-0 items-start gap-5 md:col-span-2 md:grid-cols-2"
                                >
                                    <section
                                        v-if="
                                            selectedPlanType === 'recurring' &&
                                            !isSalary &&
                                            !props.entry?.salary_url
                                        "
                                        class="grid min-w-0 gap-3 rounded-2xl border p-4 transition-colors"
                                        :class="
                                            form.trial_enabled
                                                ? 'border-sky-200 bg-sky-50/60 dark:border-sky-500/30 dark:bg-sky-500/10'
                                                : 'border-border bg-background'
                                        "
                                    >
                                        <label
                                            class="flex min-h-11 min-w-0 cursor-pointer items-center gap-3"
                                        >
                                            <span
                                                class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-sky-100 text-sky-600 dark:bg-sky-500/15 dark:text-sky-300"
                                                ><Hourglass
                                                    class="size-5"
                                                    aria-hidden="true"
                                            /></span>
                                            <span class="min-w-0 flex-1"
                                                ><span
                                                    class="block text-sm font-semibold"
                                                    >{{
                                                        ui('Periodo di prova')
                                                    }}</span
                                                ><span
                                                    class="block text-xs text-muted-foreground"
                                                    >{{
                                                        ui(
                                                            'Gratis prima del primo addebito',
                                                        )
                                                    }}</span
                                                ></span
                                            >
                                            <span
                                                class="relative flex h-6 w-11 shrink-0 items-center"
                                            >
                                                <input
                                                    v-model="form.trial_enabled"
                                                    type="checkbox"
                                                    :disabled="scheduleLocked"
                                                    class="peer absolute inset-0 z-10 h-full w-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
                                                />
                                                <span
                                                    aria-hidden="true"
                                                    class="h-6 w-11 rounded-full bg-muted transition-colors peer-checked:bg-primary peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2 peer-disabled:opacity-50"
                                                />
                                                <span
                                                    aria-hidden="true"
                                                    class="pointer-events-none absolute top-0.5 left-0.5 size-5 rounded-full bg-background shadow-sm transition-transform peer-checked:translate-x-5"
                                                />
                                            </span>
                                        </label>
                                        <template v-if="form.trial_enabled">
                                            <div class="grid grid-cols-2 gap-3">
                                                <div class="grid gap-1.5">
                                                    <Label
                                                        for="trial-duration"
                                                        >{{
                                                            ui('Durata')
                                                        }}</Label
                                                    ><Input
                                                        id="trial-duration"
                                                        v-model="
                                                            form.trial_duration
                                                        "
                                                        type="number"
                                                        min="1"
                                                        max="3650"
                                                        :disabled="
                                                            scheduleLocked
                                                        "
                                                        class="h-11 min-w-0 text-base"
                                                    />
                                                </div>
                                                <div class="grid gap-1.5">
                                                    <Label>{{
                                                        ui('Unità')
                                                    }}</Label
                                                    ><Select
                                                        v-model="
                                                            form.trial_unit
                                                        "
                                                        :disabled="
                                                            scheduleLocked
                                                        "
                                                        ><SelectTrigger
                                                            class="h-11"
                                                            ><SelectValue /></SelectTrigger
                                                        ><SelectContent
                                                            ><SelectItem
                                                                value="days"
                                                                >{{
                                                                    ui('Giorni')
                                                                }}</SelectItem
                                                            ><SelectItem
                                                                value="weeks"
                                                                >{{
                                                                    ui(
                                                                        'Settimane',
                                                                    )
                                                                }}</SelectItem
                                                            ><SelectItem
                                                                value="months"
                                                                >{{
                                                                    ui('Mesi')
                                                                }}</SelectItem
                                                            ></SelectContent
                                                        ></Select
                                                    >
                                                </div>
                                            </div>
                                            <p
                                                class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-sky-100/80 px-3 py-2.5 text-sm font-semibold text-sky-800 dark:bg-sky-500/15 dark:text-sky-200"
                                            >
                                                <Calendar
                                                    class="size-4 shrink-0"
                                                    aria-hidden="true"
                                                />
                                                {{ ui('Primo addebito:') }}
                                                {{
                                                    firstTrialBillingDate || '—'
                                                }}
                                            </p>
                                            <p
                                                class="text-xs text-muted-foreground"
                                            >
                                                {{
                                                    ui(
                                                        'Durante la prova non vengono registrati movimenti economici. Gli avvisi configurati restano attivi prima del primo addebito.',
                                                    )
                                                }}
                                            </p>
                                            <InputError
                                                :message="
                                                    form.errors
                                                        .trial_duration ||
                                                    form.errors.trial_unit
                                                "
                                            />
                                        </template>
                                    </section>

                                    <div
                                        class="grid min-w-0 gap-3"
                                        v-if="
                                            selectedPlanType === 'recurring' &&
                                            !reactivation &&
                                            !compoundMode
                                        "
                                    >
                                        <RecurringPromotionFields
                                            v-model="form.promotion"
                                            :currency="form.currency"
                                            :direction="form.direction"
                                            :normal-amount="
                                                form.expected_amount
                                            "
                                        />
                                        <p
                                            v-if="promotionPreviewLoading"
                                            class="text-xs text-muted-foreground"
                                            role="status"
                                        >
                                            {{
                                                t(
                                                    'recurringDetail.promotion.loading',
                                                )
                                            }}
                                        </p>
                                        <InputError
                                            :message="
                                                promotionPreviewError ||
                                                formError(
                                                    'promotion',
                                                    'promotion.amount',
                                                    'promotion.normal_amount',
                                                    'promotion.duration',
                                                    'promotion.payments',
                                                    'promotion.until_date',
                                                    'promotion.outcome',
                                                    'promotion_confirmation',
                                                )
                                            "
                                        />
                                        <div
                                            v-if="
                                                promotionPreview?.promotion &&
                                                promotionPreview.schedule.length
                                            "
                                            class="min-w-0 rounded-xl border p-3 text-sm"
                                            data-promotion-schedule
                                        >
                                            <p class="mb-2 font-medium">
                                                {{
                                                    t(
                                                        'recurringDetail.promotion.planned',
                                                    )
                                                }}
                                            </p>
                                            <ul class="space-y-1">
                                                <li
                                                    v-for="row in promotionPreview.schedule"
                                                    :key="row.date"
                                                    class="flex flex-wrap justify-between gap-2"
                                                >
                                                    <span>{{
                                                        new Date(
                                                            row.date +
                                                                'T12:00:00',
                                                        ).toLocaleDateString(
                                                            locale,
                                                        )
                                                    }}</span
                                                    ><span
                                                        class="font-medium tabular-nums"
                                                        >{{
                                                            formatCurrency(
                                                                row.amount,
                                                                row.currency,
                                                            )
                                                        }}</span
                                                    >
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>

                                <div class="grid min-w-0 content-start gap-2">
                                    <Label for="recurring-start-date">{{
                                        reactivation
                                            ? ui(
                                                  reschedule
                                                      ? 'Data di decorrenza'
                                                      : 'Data di ripartenza',
                                              )
                                            : t(
                                                  'transactions.recurring.form.labels.startDate',
                                              )
                                    }}</Label>
                                    <div
                                        :class="
                                            cn(
                                                'flex items-center gap-2 rounded-2xl border bg-white px-3 dark:bg-slate-950/70',
                                                fieldErrorClass(
                                                    hasFieldError(
                                                        form.errors.start_date,
                                                    ),
                                                ),
                                            )
                                        "
                                    >
                                        <AppDatePicker
                                            id="recurring-start-date"
                                            :placeholder="
                                                reactivation
                                                    ? ui(
                                                          reschedule
                                                              ? 'Data di decorrenza'
                                                              : 'Scegli la data di ripartenza',
                                                      )
                                                    : undefined
                                            "
                                            v-model="form.start_date"
                                            :min="recurringDateMin || undefined"
                                            :disabled="startDateLocked"
                                            class="h-11 border-0 px-0 shadow-none focus-visible:ring-0 dark:border-0"
                                        />
                                    </div>
                                    <InputError
                                        :message="form.errors.start_date"
                                    />
                                    <p
                                        v-if="
                                            entry?.stats
                                                .can_realign_refunded_schedule
                                        "
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.locked.refundedSchedule',
                                            )
                                        }}
                                    </p>
                                </div>

                                <div
                                    v-if="showStartMonthSelector && !isEditing"
                                    class="grid min-w-0 content-start gap-2"
                                >
                                    <Label for="recurring-start-month">{{
                                        t(
                                            'transactions.recurring.form.labels.month',
                                        )
                                    }}</Label>
                                    <Select
                                        :model-value="selectedStartMonth"
                                        :disabled="scheduleLocked"
                                        @update:model-value="
                                            updateStartDateMonth
                                        "
                                    >
                                        <SelectTrigger
                                            id="recurring-start-month"
                                            class="h-11 rounded-2xl border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-950/70"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem
                                                v-for="option in startMonthOptions"
                                                :key="option.value"
                                                :value="option.value"
                                            >
                                                {{ option.label }}
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <p
                                        class="text-xs text-slate-500 dark:text-slate-400"
                                    >
                                        {{
                                            t(
                                                'transactions.recurring.form.helper.startMonth',
                                            )
                                        }}
                                    </p>
                                </div>

                                <RecurringPostingMode
                                    v-model="form.auto_create_transaction"
                                    :class="salaryMode ? 'md:col-span-2' : ''"
                                />
                            </section>

                            <section
                                class="space-y-4 rounded-[28px] border border-slate-200/80 bg-slate-50/70 p-4 dark:border-slate-800 dark:bg-slate-950/40"
                            >
                                <div class="space-y-1">
                                    <p
                                        class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                                    >
                                        {{
                                            selectedPlanType === 'installment'
                                                ? t(
                                                      'transactions.recurring.form.sections.installmentCadence',
                                                  )
                                                : t(
                                                      'transactions.recurring.form.sections.repeat',
                                                  )
                                        }}
                                    </p>
                                    <p
                                        v-if="!salaryMode"
                                        class="text-sm text-slate-600 dark:text-slate-300"
                                    >
                                        {{
                                            selectedPlanType === 'installment'
                                                ? t(
                                                      'transactions.recurring.form.helper.installmentCadence',
                                                  )
                                                : t(
                                                      'transactions.recurring.form.helper.repeat',
                                                  )
                                        }}
                                    </p>
                                </div>

                                <div
                                    class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5"
                                >
                                    <button
                                        v-for="option in repeatPresetOptions"
                                        :key="option.value"
                                        type="button"
                                        class="rounded-[20px] border px-4 py-3 text-left transition-all"
                                        :class="
                                            repeatPreset === option.value
                                                ? 'border-sky-300 bg-white text-sky-950 shadow-sm dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200'
                                        "
                                        :disabled="scheduleLocked"
                                        @click="setRepeatPreset(option.value)"
                                    >
                                        {{ option.label }}
                                    </button>
                                </div>

                                <div v-if="canCreateCompound" class="space-y-3">
                                    <button
                                        type="button"
                                        role="switch"
                                        :aria-checked="compoundMode"
                                        :aria-controls="compoundPaymentsId"
                                        :aria-labelledby="`${compoundPaymentsId}-label`"
                                        :aria-describedby="`${compoundPaymentsId}-hint`"
                                        :disabled="form.processing"
                                        class="flex w-full items-center gap-3 rounded-2xl border p-3 text-left transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:opacity-50 motion-reduce:transition-none"
                                        :class="
                                            compoundMode
                                                ? 'border-violet-300 bg-violet-50/80 dark:border-violet-500/50 dark:bg-violet-500/10'
                                                : 'border-border bg-background hover:bg-muted/50'
                                        "
                                        @click="setCompoundMode(!compoundMode)"
                                    >
                                        <span
                                            class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-violet-100 text-violet-700 dark:bg-violet-500/15 dark:text-violet-300"
                                            aria-hidden="true"
                                            ><Calendar class="size-4"
                                        /></span>
                                        <span class="min-w-0 flex-1 space-y-1">
                                            <span
                                                :id="`${compoundPaymentsId}-label`"
                                                class="block text-sm font-semibold"
                                                >{{
                                                    t(
                                                        'recurringDetail.compound.multipleAnnual',
                                                    )
                                                }}</span
                                            >
                                            <span
                                                :id="`${compoundPaymentsId}-hint`"
                                                class="block text-xs leading-relaxed text-muted-foreground"
                                                >{{
                                                    t(
                                                        'recurringDetail.compound.modeHint',
                                                    )
                                                }}</span
                                            >
                                        </span>
                                        <span
                                            aria-hidden="true"
                                            class="flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors motion-reduce:transition-none"
                                            :class="
                                                compoundMode
                                                    ? 'bg-violet-600'
                                                    : 'bg-muted-foreground/30'
                                            "
                                            ><span
                                                class="size-5 rounded-full bg-white shadow-sm transition-transform duration-200 motion-reduce:transition-none"
                                                :class="
                                                    compoundMode
                                                        ? 'translate-x-5'
                                                        : 'translate-x-0'
                                                "
                                        /></span>
                                    </button>
                                    <Transition name="compound-fields">
                                        <div
                                            v-if="compoundMode"
                                            :id="compoundPaymentsId"
                                            class="grid"
                                        >
                                            <div
                                                class="compound-fields-content min-h-0 space-y-3"
                                            >
                                                <CompoundRecurringPaymentFields
                                                    v-model="compoundPayments"
                                                    :currency="
                                                        selectedAccountCurrency
                                                    "
                                                    :min-date="
                                                        recurringDateMin ||
                                                        undefined
                                                    "
                                                    :errors="form.errors"
                                                />
                                                <p
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    {{
                                                        t(
                                                            'recurringDetail.compound.description',
                                                        )
                                                    }}
                                                </p>
                                            </div>
                                        </div>
                                    </Transition>
                                </div>

                                <div
                                    v-if="
                                        !compoundMode &&
                                        repeatPreset === 'custom'
                                    "
                                    class="grid gap-5 rounded-[24px] border border-slate-200/80 bg-white p-4 md:grid-cols-2 dark:border-slate-800 dark:bg-slate-950/50"
                                >
                                    <div class="grid gap-2">
                                        <Label>{{
                                            t(
                                                'transactions.recurring.form.labels.recurrenceInterval',
                                            )
                                        }}</Label>
                                        <Input
                                            v-model="customRecurrenceInterval"
                                            type="number"
                                            min="1"
                                            :disabled="scheduleLocked"
                                            class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                        />
                                    </div>

                                    <div class="grid gap-2">
                                        <Label>{{
                                            t(
                                                'transactions.recurring.form.labels.customUnit',
                                            )
                                        }}</Label>
                                        <Select
                                            :model-value="customRecurrenceType"
                                            :disabled="scheduleLocked"
                                            @update:model-value="
                                                updateCustomRecurrenceType(
                                                    String($event),
                                                )
                                            "
                                        >
                                            <SelectTrigger
                                                class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem
                                                    v-for="option in customRecurrenceTypeOptions"
                                                    :key="option.value"
                                                    :value="option.value"
                                                >
                                                    {{ option.label }}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div
                                        class="rounded-[20px] border border-sky-200/80 bg-sky-50/80 p-4 md:col-span-2 dark:border-sky-500/20 dark:bg-sky-500/10"
                                    >
                                        <p
                                            class="text-sm font-semibold text-slate-950 dark:text-slate-50"
                                        >
                                            {{
                                                t(
                                                    'transactions.recurring.form.preview.title',
                                                )
                                            }}
                                        </p>
                                        <p
                                            class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                        >
                                            {{
                                                t(
                                                    'transactions.recurring.form.helper.customPreview',
                                                )
                                            }}
                                        </p>
                                        <p
                                            class="mt-3 text-sm leading-6 text-slate-700 dark:text-slate-200"
                                        >
                                            {{ customRecurrencePreview }}
                                        </p>
                                    </div>

                                    <div
                                        v-if="customRecurrenceType === 'weekly'"
                                        class="grid gap-3 md:col-span-2"
                                    >
                                        <Label>{{
                                            t(
                                                'transactions.recurring.form.labels.weekdays',
                                            )
                                        }}</Label>
                                        <div class="flex flex-wrap gap-2">
                                            <button
                                                v-for="weekday in weekdayOptions"
                                                :key="weekday"
                                                type="button"
                                                class="rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors"
                                                :class="
                                                    weeklyWeekdays.includes(
                                                        weekday,
                                                    )
                                                        ? 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-200'
                                                        : 'border-slate-200 bg-white text-slate-600 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-300'
                                                "
                                                :disabled="scheduleLocked"
                                                @click="toggleWeekday(weekday)"
                                            >
                                                {{
                                                    t(
                                                        `transactions.recurring.form.weekdays.${weekday}`,
                                                    )
                                                }}
                                            </button>
                                        </div>
                                        <p
                                            class="text-xs text-slate-500 dark:text-slate-400"
                                        >
                                            {{
                                                t(
                                                    'transactions.recurring.form.helper.weeklyWeekdays',
                                                )
                                            }}
                                        </p>
                                    </div>

                                    <template
                                        v-if="
                                            ['monthly', 'quarterly'].includes(
                                                customRecurrenceType,
                                            )
                                        "
                                    >
                                        <div class="grid gap-3 md:col-span-2">
                                            <div class="space-y-1">
                                                <Label>{{
                                                    t(
                                                        'transactions.recurring.form.labels.monthlyMode',
                                                    )
                                                }}</Label>
                                                <p
                                                    class="text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    {{
                                                        monthlyMode ===
                                                        'day_of_month'
                                                            ? t(
                                                                  'transactions.recurring.form.helper.monthlyFixedDay',
                                                              )
                                                            : t(
                                                                  'transactions.recurring.form.helper.monthlyOrdinalWeekday',
                                                              )
                                                    }}
                                                </p>
                                            </div>

                                            <div
                                                class="grid gap-3 md:grid-cols-2"
                                            >
                                                <button
                                                    type="button"
                                                    class="rounded-[20px] border px-4 py-3 text-left transition-all"
                                                    :class="
                                                        monthlyMode ===
                                                        'day_of_month'
                                                            ? 'border-sky-300 bg-sky-50 text-sky-950 shadow-sm dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                            : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200'
                                                    "
                                                    :disabled="scheduleLocked"
                                                    @click="
                                                        blurCurrentTarget(
                                                            $event,
                                                        );
                                                        updateMonthlyMode(
                                                            'day_of_month',
                                                        );
                                                    "
                                                >
                                                    <p
                                                        class="text-sm font-semibold"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.monthlyModes.day_of_month',
                                                            )
                                                        }}
                                                    </p>
                                                    <p
                                                        class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.helper.monthlyFixedDay',
                                                            )
                                                        }}
                                                    </p>
                                                </button>

                                                <button
                                                    type="button"
                                                    class="rounded-[20px] border px-4 py-3 text-left transition-all"
                                                    :class="
                                                        monthlyMode ===
                                                        'ordinal_weekday'
                                                            ? 'border-sky-300 bg-sky-50 text-sky-950 shadow-sm dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                            : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200'
                                                    "
                                                    :disabled="scheduleLocked"
                                                    @click="
                                                        blurCurrentTarget(
                                                            $event,
                                                        );
                                                        updateMonthlyMode(
                                                            'ordinal_weekday',
                                                        );
                                                    "
                                                >
                                                    <p
                                                        class="text-sm font-semibold"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.monthlyModes.ordinal_weekday',
                                                            )
                                                        }}
                                                    </p>
                                                    <p
                                                        class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.helper.monthlyOrdinalWeekday',
                                                            )
                                                        }}
                                                    </p>
                                                </button>
                                            </div>
                                        </div>

                                        <div
                                            v-if="
                                                monthlyMode === 'day_of_month'
                                            "
                                            class="grid gap-2"
                                        >
                                            <Label>{{
                                                t(
                                                    'transactions.recurring.form.labels.dayOfMonth',
                                                )
                                            }}</Label>
                                            <Input
                                                v-model="monthlyDay"
                                                type="number"
                                                min="1"
                                                max="31"
                                                :disabled="scheduleLocked"
                                                class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                            />
                                            <p
                                                class="text-xs text-slate-500 dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.helper.monthlyFixedDay',
                                                    )
                                                }}
                                            </p>
                                        </div>

                                        <template v-else>
                                            <div class="grid gap-2">
                                                <Label>{{
                                                    t(
                                                        'transactions.recurring.form.labels.ordinal',
                                                    )
                                                }}</Label>
                                                <Select
                                                    :model-value="ordinal"
                                                    :disabled="scheduleLocked"
                                                    @update:model-value="
                                                        updateOrdinal(
                                                            String($event),
                                                        )
                                                    "
                                                >
                                                    <SelectTrigger
                                                        class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem
                                                            v-for="option in ordinalOptions"
                                                            :key="option"
                                                            :value="option"
                                                        >
                                                            {{
                                                                t(
                                                                    `transactions.recurring.form.ordinals.${option}`,
                                                                )
                                                            }}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <p
                                                    class="text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.recurring.form.helper.monthlyOrdinalWeekday',
                                                        )
                                                    }}
                                                </p>
                                            </div>
                                            <div class="grid gap-2">
                                                <Label>{{
                                                    t(
                                                        'transactions.recurring.form.labels.weekday',
                                                    )
                                                }}</Label>
                                                <Select
                                                    :model-value="
                                                        ordinalWeekday
                                                    "
                                                    :disabled="scheduleLocked"
                                                    @update:model-value="
                                                        updateOrdinalWeekday(
                                                            String($event),
                                                        )
                                                    "
                                                >
                                                    <SelectTrigger
                                                        class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem
                                                            v-for="weekday in weekdayOptions"
                                                            :key="weekday"
                                                            :value="weekday"
                                                        >
                                                            {{
                                                                t(
                                                                    `transactions.recurring.form.weekdays.${weekday}`,
                                                                )
                                                            }}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </template>
                                    </template>

                                    <template
                                        v-if="customRecurrenceType === 'yearly'"
                                    >
                                        <div class="grid gap-2">
                                            <Label>{{
                                                t(
                                                    'transactions.recurring.form.labels.yearlyMode',
                                                )
                                            }}</Label>
                                            <Select
                                                :model-value="yearlyMode"
                                                :disabled="scheduleLocked"
                                                @update:model-value="
                                                    updateYearlyMode(
                                                        String($event),
                                                    )
                                                "
                                            >
                                                <SelectTrigger
                                                    class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem
                                                        value="month_day"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.yearlyModes.month_day',
                                                            )
                                                        }}
                                                    </SelectItem>
                                                    <SelectItem
                                                        value="ordinal_weekday"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.recurring.form.yearlyModes.ordinal_weekday',
                                                            )
                                                        }}
                                                    </SelectItem>
                                                </SelectContent>
                                            </Select>
                                            <p
                                                class="text-xs text-slate-500 dark:text-slate-400"
                                            >
                                                {{
                                                    yearlyMode === 'month_day'
                                                        ? t(
                                                              'transactions.recurring.form.helper.yearlyMonthDay',
                                                          )
                                                        : t(
                                                              'transactions.recurring.form.helper.yearlyOrdinalWeekday',
                                                          )
                                                }}
                                            </p>
                                        </div>

                                        <div class="grid gap-2">
                                            <Label>{{
                                                t(
                                                    'transactions.recurring.form.labels.month',
                                                )
                                            }}</Label>
                                            <Input
                                                v-model="yearlyMonth"
                                                type="number"
                                                min="1"
                                                max="12"
                                                :disabled="scheduleLocked"
                                                class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                            />
                                        </div>

                                        <div
                                            v-if="yearlyMode === 'month_day'"
                                            class="grid gap-2"
                                        >
                                            <Label>{{
                                                t(
                                                    'transactions.recurring.form.labels.dayOfMonth',
                                                )
                                            }}</Label>
                                            <Input
                                                v-model="yearlyDay"
                                                type="number"
                                                min="1"
                                                max="31"
                                                :disabled="scheduleLocked"
                                                class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                            />
                                            <p
                                                class="text-xs text-slate-500 dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.helper.yearlyMonthDay',
                                                    )
                                                }}
                                            </p>
                                        </div>

                                        <template v-else>
                                            <div class="grid gap-2">
                                                <Label>{{
                                                    t(
                                                        'transactions.recurring.form.labels.ordinal',
                                                    )
                                                }}</Label>
                                                <Select
                                                    :model-value="ordinal"
                                                    :disabled="scheduleLocked"
                                                    @update:model-value="
                                                        updateOrdinal(
                                                            String($event),
                                                        )
                                                    "
                                                >
                                                    <SelectTrigger
                                                        class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem
                                                            v-for="option in ordinalOptions"
                                                            :key="option"
                                                            :value="option"
                                                        >
                                                            {{
                                                                t(
                                                                    `transactions.recurring.form.ordinals.${option}`,
                                                                )
                                                            }}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <p
                                                    class="text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.recurring.form.helper.yearlyOrdinalWeekday',
                                                        )
                                                    }}
                                                </p>
                                            </div>
                                            <div class="grid gap-2">
                                                <Label>{{
                                                    t(
                                                        'transactions.recurring.form.labels.weekday',
                                                    )
                                                }}</Label>
                                                <Select
                                                    :model-value="
                                                        ordinalWeekday
                                                    "
                                                    :disabled="scheduleLocked"
                                                    @update:model-value="
                                                        updateOrdinalWeekday(
                                                            String($event),
                                                        )
                                                    "
                                                >
                                                    <SelectTrigger
                                                        class="h-11 rounded-2xl border-slate-200 dark:border-slate-800"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem
                                                            v-for="weekday in weekdayOptions"
                                                            :key="weekday"
                                                            :value="weekday"
                                                        >
                                                            {{
                                                                t(
                                                                    `transactions.recurring.form.weekdays.${weekday}`,
                                                                )
                                                            }}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </template>
                                    </template>
                                </div>

                                <template
                                    v-if="
                                        !compoundMode &&
                                        selectedPlanType === 'recurring' &&
                                        !salaryMode
                                    "
                                >
                                    <div
                                        class="space-y-3 border-t border-slate-200/80 pt-4 dark:border-slate-800"
                                    >
                                        <p
                                            class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                                        >
                                            {{
                                                t(
                                                    'transactions.recurring.form.labels.endMode',
                                                )
                                            }}
                                        </p>
                                        <div class="grid gap-3 md:grid-cols-3">
                                            <button
                                                type="button"
                                                class="rounded-[20px] border px-4 py-3 text-left transition-all"
                                                :class="
                                                    form.end_mode === 'never'
                                                        ? 'border-sky-300 bg-white text-sky-950 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                        : 'border-slate-200 bg-white text-slate-700 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200'
                                                "
                                                :disabled="scheduleLocked"
                                                @click="setEndMode('never')"
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.endModes.never',
                                                    )
                                                }}
                                            </button>
                                            <button
                                                type="button"
                                                class="rounded-[20px] border px-4 py-3 text-left transition-all"
                                                :class="
                                                    form.end_mode ===
                                                    'after_occurrences'
                                                        ? 'border-sky-300 bg-white text-sky-950 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                        : 'border-slate-200 bg-white text-slate-700 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200'
                                                "
                                                :disabled="scheduleLocked"
                                                @click="
                                                    setEndMode(
                                                        'after_occurrences',
                                                    )
                                                "
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.endModes.after_occurrences',
                                                    )
                                                }}
                                            </button>
                                            <button
                                                type="button"
                                                class="rounded-[20px] border px-4 py-3 text-left transition-all"
                                                :class="
                                                    form.end_mode ===
                                                    'until_date'
                                                        ? 'border-sky-300 bg-white text-sky-950 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-50'
                                                        : 'border-slate-200 bg-white text-slate-700 dark:border-slate-800 dark:bg-slate-950/60 dark:text-slate-200'
                                                "
                                                :disabled="scheduleLocked"
                                                @click="
                                                    setEndMode('until_date')
                                                "
                                            >
                                                {{
                                                    t(
                                                        'transactions.recurring.form.endModes.until_date',
                                                    )
                                                }}
                                            </button>
                                        </div>
                                    </div>

                                    <div
                                        v-if="
                                            form.end_mode ===
                                            'after_occurrences'
                                        "
                                        class="grid gap-2 md:max-w-sm"
                                    >
                                        <Label for="occurrences-limit">{{
                                            t(
                                                'transactions.recurring.form.labels.repetitionsCount',
                                            )
                                        }}</Label>
                                        <Select
                                            :model-value="
                                                form.occurrences_limit
                                            "
                                            :disabled="scheduleLocked"
                                            @update:model-value="
                                                form.occurrences_limit =
                                                    String($event)
                                            "
                                        >
                                            <SelectTrigger
                                                :class="
                                                    cn(
                                                        'h-11 rounded-2xl',
                                                        fieldErrorClass(
                                                            hasFieldError(
                                                                form.errors
                                                                    .occurrences_limit,
                                                            ),
                                                        ),
                                                    )
                                                "
                                                id="occurrences-limit"
                                            >
                                                <SelectValue
                                                    :placeholder="
                                                        t(
                                                            'transactions.recurring.form.placeholders.selectRepetitionsCount',
                                                        )
                                                    "
                                                />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem
                                                    v-for="option in repetitionLimitOptions"
                                                    :key="option.value"
                                                    :value="option.value"
                                                >
                                                    {{ option.label }}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                        <InputError
                                            :message="
                                                form.errors.occurrences_limit
                                            "
                                        />
                                    </div>

                                    <div
                                        v-if="form.end_mode === 'until_date'"
                                        class="grid gap-2 md:max-w-sm"
                                    >
                                        <Label for="recurring-end-date">{{
                                            t(
                                                'transactions.recurring.form.labels.endDate',
                                            )
                                        }}</Label>
                                        <div
                                            :class="
                                                cn(
                                                    'flex items-center gap-2 rounded-2xl border bg-white px-3 dark:bg-slate-950/70',
                                                    fieldErrorClass(
                                                        hasFieldError(
                                                            form.errors
                                                                .end_date,
                                                        ),
                                                    ),
                                                )
                                            "
                                        >
                                            <AppDatePicker
                                                id="recurring-end-date"
                                                v-model="form.end_date"
                                                :min="recurringEndDateMin"
                                                :disabled="scheduleLocked"
                                                class="h-11 border-0 px-0 shadow-none focus-visible:ring-0 dark:border-0"
                                            />
                                        </div>
                                        <InputError
                                            :message="form.errors.end_date"
                                        />
                                    </div>
                                </template>

                                <div
                                    v-else-if="
                                        selectedPlanType === 'installment'
                                    "
                                    class="rounded-[22px] border border-emerald-200/80 bg-emerald-50/70 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-500/25 dark:bg-emerald-500/10 dark:text-emerald-100"
                                >
                                    {{
                                        t(
                                            'transactions.recurring.form.helper.installmentEnd',
                                        )
                                    }}
                                </div>

                                <InputError
                                    v-if="!compoundMode"
                                    :message="recurrenceConfigurationError"
                                />
                            </section>

                            <details
                                v-if="salaryMode"
                                class="space-y-4 rounded-2xl border border-border p-4"
                            >
                                <summary
                                    class="cursor-pointer text-sm font-medium"
                                >
                                    {{ t('salary.otherOptions') }}
                                </summary>
                                <ReuseDescription v-if="!isEditing" />
                                <ReuseExtraOptions />
                            </details>
                            <ReuseExtraOptions v-else />
                        </form>
                    </div>

                    <div
                        :style="mobileFooterStyle"
                        class="shrink-0 border-t border-slate-200/80 px-6 py-4 dark:border-slate-800"
                    >
                        <div
                            class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                        >
                            <Button
                                type="button"
                                variant="outline"
                                class="rounded-2xl"
                                @click="closeSheet"
                            >
                                {{ t('app.common.cancel') }}
                            </Button>
                            <Button
                                type="button"
                                class="rounded-2xl"
                                :disabled="
                                    form.processing ||
                                    creatingTrackedItem ||
                                    promotionPreviewLoading
                                "
                                @click="submit()"
                            >
                                {{
                                    reactivation
                                        ? ui(
                                              reschedule
                                                  ? 'Cambia periodicità'
                                                  : 'Riattiva piano esistente',
                                          )
                                        : isEditing
                                          ? t(
                                                'transactions.recurring.form.actions.save',
                                            )
                                          : t(
                                                'transactions.recurring.form.actions.create',
                                            )
                                }}
                            </Button>
                        </div>
                    </div>
                </div>
            </SheetContent>
            <Dialog v-model:open="promotionDialogOpen">
                <DialogContent
                    class="flex max-h-[90dvh] flex-col overflow-hidden rounded-2xl sm:max-w-xl"
                >
                    <DialogHeader
                        ><DialogTitle>{{
                            t('recurringDetail.promotion.previewTitle')
                        }}</DialogTitle
                        ><DialogDescription>{{
                            t('recurringDetail.promotion.previewHint')
                        }}</DialogDescription></DialogHeader
                    >
                    <div class="min-h-0 overflow-auto">
                        <table
                            class="w-full text-left text-sm"
                            data-promotion-impact
                        >
                            <thead>
                                <tr>
                                    <th class="p-2">
                                        {{
                                            t('recurringDetail.promotion.date')
                                        }}
                                    </th>
                                    <th class="p-2">
                                        {{
                                            t(
                                                'recurringDetail.promotion.before',
                                            )
                                        }}
                                    </th>
                                    <th class="p-2">
                                        {{
                                            t('recurringDetail.promotion.after')
                                        }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in promotionPreview?.changes ??
                                    []"
                                    :key="row.uuid"
                                    class="border-t"
                                >
                                    <td class="p-2">
                                        {{
                                            new Date(
                                                row.date + 'T12:00:00',
                                            ).toLocaleDateString(locale)
                                        }}
                                    </td>
                                    <td class="p-2 tabular-nums">
                                        {{
                                            formatCurrency(
                                                row.previous_amount,
                                                row.currency,
                                            )
                                        }}
                                    </td>
                                    <td class="p-2 font-semibold tabular-nums">
                                        {{
                                            formatCurrency(
                                                row.amount,
                                                row.currency,
                                            )
                                        }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DialogFooter class="shrink-0 gap-2"
                        ><Button
                            type="button"
                            variant="outline"
                            @click="promotionDialogOpen = false"
                            >{{ t('recurringDetail.promotion.cancel') }}</Button
                        ><Button
                            type="button"
                            :disabled="
                                !promotionPreview?.confirmation ||
                                promotionPreviewLoading ||
                                form.processing
                            "
                            @click="
                                promotionDialogOpen = false;
                                submit(
                                    false,
                                    promotionPreview?.confirmation ?? null,
                                );
                            "
                            >{{
                                t('recurringDetail.promotion.confirm')
                            }}</Button
                        ></DialogFooter
                    >
                </DialogContent>
            </Dialog>
            <Dialog v-model:open="installmentRecalculationDialogOpen">
                <DialogContent class="sm:max-w-lg">
                    <DialogHeader class="space-y-3 text-left">
                        <DialogTitle>{{
                            ui('Ricalcola e aggiorna il piano rateale')
                        }}</DialogTitle>
                        <DialogDescription class="leading-6">
                            {{ ui('Stai modificando l’importo totale da') }}
                            <strong>{{
                                formatCurrency(
                                    installmentRecalculationPreview?.oldTotal ??
                                        0,
                                    selectedAccountCurrency,
                                )
                            }}</strong>
                            {{ ui('a') }}
                            <strong>{{
                                formatCurrency(
                                    Number(form.total_amount || 0),
                                    selectedAccountCurrency,
                                )
                            }}</strong
                            >.
                        </DialogDescription>
                    </DialogHeader>
                    <div
                        v-if="installmentRecalculationPreview"
                        class="space-y-3 rounded-2xl border border-amber-200 bg-amber-50/70 p-4 text-sm text-amber-950 dark:border-amber-500/25 dark:bg-amber-500/10 dark:text-amber-50"
                    >
                        <p>
                            {{
                                t(
                                    'transactions.recurring.detail.futureInstallmentAmount',
                                    {
                                        amount: formatCurrency(
                                            installmentRecalculationPreview
                                                .amounts[0],
                                            selectedAccountCurrency,
                                        ),
                                    },
                                )
                            }}
                        </p>
                        <p>
                            {{
                                t(
                                    'transactions.recurring.detail.futureAmountOnly',
                                )
                            }}
                        </p>
                        <p class="text-amber-800 dark:text-amber-200">
                            {{
                                ui(
                                    'Date, conti, categorie, riferimenti e altre personalizzazioni delle singole rate non saranno modificati.',
                                )
                            }}
                        </p>
                    </div>
                    <DialogFooter class="gap-2">
                        <Button
                            variant="outline"
                            @click="installmentRecalculationDialogOpen = false"
                            >{{ ui('Annulla') }}</Button
                        >
                        <Button
                            @click="
                                installmentRecalculationDialogOpen = false;
                                submit(true);
                            "
                            >{{ ui('Ricalcola e aggiorna') }}</Button
                        >
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Sheet>
    </div>
</template>

<style scoped>
/*noinspection CssUnusedSymbol*/
.salary-fields-enter-active,
.salary-fields-leave-active {
    grid-template-rows: 1fr;
    transition:
        grid-template-rows 450ms ease-in-out,
        opacity 450ms ease-in-out,
        margin 450ms ease-in-out;
}
/*noinspection CssUnusedSymbol*/
.salary-fields-enter-from,
.salary-fields-leave-to {
    grid-template-rows: 0fr;
    opacity: 0;
    margin-block: 0;
}
/*noinspection CssUnusedSymbol*/
.salary-fields-enter-active > .salary-reference-content,
.salary-fields-leave-active > .salary-reference-content {
    overflow: hidden;
}
/*noinspection CssUnusedSymbol*/
.salary-fields-leave-active {
    pointer-events: none;
}
/*noinspection CssUnusedSymbol*/
.compound-fields-enter-active,
.compound-fields-leave-active {
    grid-template-rows: 1fr;
    transition:
        grid-template-rows 280ms ease,
        opacity 280ms ease;
}
/*noinspection CssUnusedSymbol*/
.compound-fields-enter-from,
.compound-fields-leave-to {
    grid-template-rows: 0fr;
    opacity: 0;
}
/*noinspection CssUnusedSymbol*/
.compound-fields-enter-active > .compound-fields-content,
.compound-fields-leave-active > .compound-fields-content {
    overflow: hidden;
}
/*noinspection CssUnusedSymbol*/
.compound-fields-leave-active {
    pointer-events: none;
}

@media (prefers-reduced-motion: reduce) {
    /*noinspection CssUnusedSymbol*/
    .compound-fields-enter-active,
    .compound-fields-leave-active {
        transition: none;
    }
    /*noinspection CssUnusedSymbol*/
    .salary-fields-enter-active,
    .salary-fields-leave-active {
        transition: none;
    }
}
</style>
