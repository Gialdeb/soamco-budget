<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useElementSize } from '@vueuse/core';
import {
    TriangleAlert,
    Bookmark,
    ArrowDown,
    ArrowUp,
    Calendar,
    HandCoins,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    UsersRound,
    Check,
    ChevronUp,
    Filter,
    Lock,
    Plus,
    Receipt,
    RotateCcw,
    TrendingDown,
    TrendingUp,
    Scale,
    Wallet,
    X,
} from 'lucide-vue-next';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import {
    confirm as confirmAutomaticPayment,
    problem as paymentProblem,
} from '@/actions/App/Http/Controllers/AutomaticPaymentVerificationController';
import { restore as restoreRecurringPlan } from '@/actions/App/Http/Controllers/RecurringEntryController';
import {
    undoRefund as undoTransactionRefund,
    previewExchangeSnapshot,
    storeTrackedItemOption,
} from '@/actions/App/Http/Controllers/TransactionsController';
import AppDatePicker from '@/components/AppDatePicker.vue';
import MobileAmountInput from '@/components/MobileAmountInput.vue';
import MobileSearchableSelect from '@/components/MobileSearchableSelect.vue';
import RecurringCalendarGrid from '@/components/recurring/RecurringCalendarGrid.vue';
import type { RecurringCalendarCell } from '@/components/recurring/RecurringCalendarGrid.vue';
import ReferencePicker from '@/components/ReferencePicker.vue';
import type { ReferenceDraft } from '@/components/ReferencePicker.vue';
import SensitiveValue from '@/components/SensitiveValue.vue';
import SharedExpenseFields from '@/components/shared-expenses/SharedExpenseFields.vue';
import TrackedItemIdentity from '@/components/tracked-items/TrackedItemIdentity.vue';
import SearchableSelect from '@/components/transactions/SearchableSelect.vue';
import SharedLedgerMovements from '@/components/transactions/SharedLedgerMovements.vue';
import TransactionCategoryQuickCreate from '@/components/transactions/TransactionCategoryQuickCreate.vue';
import TransactionClassificationBadges from '@/components/transactions/TransactionClassificationBadges.vue';
import TransactionDatePicker from '@/components/transactions/TransactionDatePicker.vue';
import TransactionFormSheet from '@/components/transactions/TransactionFormSheet.vue';
import TransactionRowActions from '@/components/transactions/TransactionRowActions.vue';
import TransactionVisibilityToggle from '@/components/transactions/TransactionVisibilityToggle.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useForm } from '@/composables/useNotifiedForm';
import { usePrivacyMode } from '@/composables/usePrivacyMode';
import { useTransactionFilters } from '@/composables/useTransactionFilters';
import { useTransactionFocus } from '@/composables/useTransactionFocus';
import { useUiCopy } from '@/i18n/ui-copy';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency, formatCurrencyLabel } from '@/lib/currency';
import { fetchWithNotifications } from '@/lib/notifications';
import { filterOpeningBalanceTransactions } from '@/lib/opening-balance-visibility.js';
import { transactionCalendarDate } from '@/lib/transaction-calendar.js';
import {
    calendarCategoryOrder,
    transactionDayCounts,
} from '@/lib/transaction-calendar.js';
import {
    transactionHeading,
    recurringPlanHeading,
} from '@/lib/transaction-presentation.js';
import {
    matchesTransactionDisplay,
    matchesSharedLedgerDisplay,
    rowCategory,
    transactionTones,
} from '@/lib/transaction-presentation.js';
import { cn } from '@/lib/utils';
import { show as transactionsRoute } from '@/routes/transactions';
import type {
    BreadcrumbItem,
    MonthlyTransactionSheetData,
    MonthlyTransactionSheetOverviewItem,
    MonthlyTransactionSheetPageProps,
    MonthlyTransactionSheetSummaryCard,
    MonthlyTransactionSheetTrackedItemOption,
    MonthlyTransactionSheetTransaction,
} from '@/types';
import type { TransactionTemplatePrefill } from '@/types/transaction-templates';

const ui = useUiCopy();

type SummaryMetricCard = {
    key: string;
    label: string;
    value: number | null;
    tone: string;
    icon: typeof TrendingUp;
    helper: string;
};

type OverviewGroupView = MonthlyTransactionSheetOverviewItem & {
    isHighlighted: boolean;
    isDimmed: boolean;
};

type ReferenceOption = {
    value: string;
    label: string;
};

type PendingMutation =
    | { type: 'create' }
    | { type: 'update'; transactionUuid: string }
    | { type: 'delete'; transactionUuid: string };

type RowFeedbackState = {
    transactionUuid: string;
    type: 'create' | 'highlight' | 'update';
};

type TransactionExchangePreview = {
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

const heroStorageKey = 'transactions-sheet-hero-collapsed';

const props = defineProps<
    MonthlyTransactionSheetPageProps & {
        transaction_template?: TransactionTemplatePrefill | null;
    }
>();
const activeTemplate = ref<TransactionTemplatePrefill | null>(null);
watch(
    () => props.transaction_template,
    (template) => {
        if (!template) {
            return;
        }

        activeTemplate.value = template;
        editingTransaction.value = null;
        formOpen.value = true;
        consumeCreateTransactionQuery();
    },
);
const { locale, t } = useI18n();
const { isPrivacyModeEnabled } = usePrivacyMode();
const page = usePage();
const showShared = ref(true);
const inlineDateInput = ref<{ focus: () => void } | null>(null);
const mobilePeriodAccountSelectorElement = ref<HTMLElement | null>(null);
const isMobilePeriodAccountSelectorOutOfView = ref(false);
let mobilePeriodAccountSelectorObserver: IntersectionObserver | null = null;
const transferTypeKey = 'transfer';
const balanceAdjustmentTypeKey = 'balance_adjustment';
const refundTypeKey = 'refund';
const moveTypeKey = 'move';
const moveEligibleTypeKeys = ['income', 'expense', 'bill', 'debt', 'saving'];
const moveBlockedKinds = [
    'scheduled',
    'opening_balance',
    'balance_adjustment',
    'refund',
];
const moveAvailableYears = computed(() =>
    sheet.value.filters.available_years.map((option) => option.value),
);
const moveDateMin = computed(() => {
    const firstYear = moveAvailableYears.value[0];

    return firstYear ? `${firstYear}-01-01` : undefined;
});
const moveDateMax = computed(() => {
    const lastYear = moveAvailableYears.value.at(-1);

    return lastYear ? `${lastYear}-12-31` : undefined;
});

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: t('transactions.index.title'),
        href: transactionsRoute({ year: props.year, month: props.month }),
    },
];

const sheet = ref<MonthlyTransactionSheetData>(props.monthlySheet);
const selectedMacrogroup = ref('all');
const selectedCategory = ref('all');
const selectedAccount = ref('all');
const transactionSearch = ref('');
const dateSortDirection = ref<'asc' | 'desc'>('desc');
const showDeleted = ref(false);
const showOpeningBalances = ref(true);
const showTransfers = ref(true);
const selectedDay = ref('');
const selectedAdvancedBy = ref('all');
watch([selectedDay, () => props.year, () => props.month], () => {
    const period = `${props.year}-${String(props.month).padStart(2, '0')}-`;

    if (selectedDay.value && !selectedDay.value.startsWith(period)) {
        selectedDay.value = '';
    }
});
const monthlySummaryOpen = ref(true);
const monthlySummaryElement = ref<HTMLElement | null>(null);
const { height: monthlySummaryHeight } = useElementSize(monthlySummaryElement);
const monthlySummaryStorageKey = 'soamco:transactions:monthly-summary-open:v1';
const ledgerResults = ref<HTMLElement | null>(null);
const sharedResults = ref<HTMLElement | null>(null);
let calendarSelectionVersion = 0;
let ledgerVisitPending = false;
const stopLedgerStart = router.on('start', () => {
    ledgerVisitPending = true;
    calendarSelectionVersion++;
});
const stopLedgerFinish = router.on('finish', () => {
    ledgerVisitPending = false;
});
onBeforeUnmount(() => {
    calendarSelectionVersion++;
    stopLedgerStart();
    stopLedgerFinish();
});
onMounted(() => {
    try {
        monthlySummaryOpen.value =
            window.localStorage.getItem(monthlySummaryStorageKey) !== 'false';
    } catch {
        /* Storage is optional. */
    }
});
function toggleMonthlySummary(): void {
    monthlySummaryOpen.value = !monthlySummaryOpen.value;

    try {
        window.localStorage.setItem(
            monthlySummaryStorageKey,
            String(monthlySummaryOpen.value),
        );
    } catch {
        /* Storage is optional. */
    }
}
async function selectCalendarDay(day: string): Promise<void> {
    const version = ++calendarSelectionVersion;
    selectedDay.value = selectedDay.value === day ? '' : day;
    await nextTick();
    await new Promise<void>((resolve) =>
        requestAnimationFrame(() => resolve()),
    );

    if (
        version !== calendarSelectionVersion ||
        ledgerVisitPending ||
        selectedDay.value !== day
    ) {
        return;
    }

    const target =
        displayedTransactions.value.length > 0
            ? ledgerResults.value
            : showShared.value && filteredSharedLedgerMovements.value.length > 0
              ? sharedResults.value
              : null;
    target?.scrollIntoView({
        behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
            ? 'instant'
            : 'smooth',
        block: 'start',
    });
}

const auditTransaction = ref<MonthlyTransactionSheetTransaction | null>(null);
const sharedManagement = ref(false);
const inlineSharedOpen = ref(false);
const editSharedOpen = ref(false);
function openSharedManagement(
    transaction: MonthlyTransactionSheetTransaction,
): void {
    if (!canEdit.value || !transaction.can_edit) {
        return;
    }

    openEdit(transaction);
    sharedManagement.value = true;
}
const transactionCalendarOpen = ref(false);
const transactionCalendarStorageKey = 'soamco:transactions:calendar-open:v1';
onMounted(() => {
    try {
        transactionCalendarOpen.value =
            window.localStorage.getItem(transactionCalendarStorageKey) ===
            'true';
    } catch {
        transactionCalendarOpen.value = false;
    }
});
function rememberCalendarState(event: Event): void {
    const open = (event.currentTarget as HTMLDetailsElement).open;
    transactionCalendarOpen.value = open;

    try {
        window.localStorage.setItem(
            transactionCalendarStorageKey,
            String(open),
        );
    } catch {
        // The disclosure remains usable when browser storage is unavailable.
    }
}

const showIncome = ref(true);
const showExpenses = ref(true);
const showRefunded = ref(false);
const showRecurring = ref(true);
const {
    rememberFilters,
    customized: hasActiveFilters,
    restoreDefaults,
    filterQuery,
} = useTransactionFilters({
    transfer: showTransfers,
    day: selectedDay,
    income: showIncome,
    expense: showExpenses,
    opening: showOpeningBalances,
    refunded: showRefunded,
    shared: showShared,
    deleted: showDeleted,
    recurring: showRecurring,
    macrogroup: selectedMacrogroup,
    category: selectedCategory,
    account: selectedAccount,
    search: transactionSearch,
});
const isHeroCollapsed = ref(false);
const formOpen = ref(false);
const editingTransaction = ref<MonthlyTransactionSheetTransaction | null>(null);
const editingInlineUuid = ref<string | null>(null);
const refundingTransaction = ref<MonthlyTransactionSheetTransaction | null>(
    null,
);
const deletingTransaction = ref<MonthlyTransactionSheetTransaction | null>(
    null,
);
const forceDeletingTransaction = ref<MonthlyTransactionSheetTransaction | null>(
    null,
);
const creatingInlineTrackedItem = ref(false);
const creatingEditTrackedItem = ref(false);
const pendingMutation = ref<PendingMutation | null>(null);
const rowFeedback = ref<RowFeedbackState | null>(null);
const removingTransactionUuid = ref<string | null>(null);
const sharedReviewReturn = ref<string | null>(null);
function returnFromSharedReview(): void {
    if (sharedReviewReturn.value) {
        router.visit(sharedReviewReturn.value, { replace: true });
    }
}
const { focusMissing } = useTransactionFocus({
    transactions: () => props.monthlySheet.transactions,
    reveal: () => {
        resetFilters();
        transactionSearch.value = '';
        showDeleted.value = false;
    },
    highlight: (uuid) => triggerRowFeedback(uuid, 'highlight'),
    edit: (uuid) => {
        const transaction = props.monthlySheet.transactions.find(
            (item) => item.uuid === uuid,
        );
        const returnUrl = new URL(
            page.url,
            window.location.origin,
        ).searchParams.get('return_to');

        if (returnUrl && /^\/shared-expenses(?:\?|$)/.test(returnUrl)) {
            sharedReviewReturn.value = returnUrl;
        }

        if (transaction) {
            openEdit(transaction);
        }
    },
});
let rowFeedbackTimeout: ReturnType<typeof setTimeout> | null = null;

const inlineForm = useForm({
    transaction_date: '',
    transaction_day: '',
    type_key: '',
    category_uuid: '',
    destination_account_uuid: '',
    amount: '',
    desired_balance: '',
    description: '',
    account_uuid: '',
    scope_uuid: '',
    tracked_item_uuid: '',
    is_shared_expense: false,
    shared_expense_counterparty_uuid: '',
    shared_expense_paid_by: 'self' as 'self' | 'counterparty',
    shared_expense_my_share: '',
    shared_expense_counterparty_share: '',
    shared_expense_custom_split: false,
});

const editForm = useForm({
    transaction_day: '',
    target_month: '',
    transaction_date: '',
    type_key: '',
    category_uuid: '',
    destination_account_uuid: '',
    amount: '',
    description: '',
    account_uuid: '',
    scope_uuid: '',
    tracked_item_uuid: '',
    is_shared_expense: false,
    shared_expense_counterparty_uuid: '',
    shared_expense_paid_by: 'self' as 'self' | 'counterparty',
    shared_expense_my_share: '',
    shared_expense_counterparty_share: '',
    shared_expense_custom_split: false,
});
const refundForm = useForm({
    transaction_date: '',
});
const inlineBalanceAdjustmentPreview = ref<{
    theoretical_balance_raw: number;
    desired_balance_raw: number;
    adjustment_amount_raw: number;
    direction: string;
} | null>(null);
const inlineBalanceAdjustmentCurrentBalanceRaw = ref<number | null>(null);
const inlineBalanceAdjustmentCurrentBalanceLoading = ref(false);
const inlineBalanceAdjustmentLoading = ref(false);
const inlineExchangePreview = ref<TransactionExchangePreview | null>(null);
const inlineExchangePreviewLoading = ref(false);
const inlineExchangePreviewError = ref<string | null>(null);
const editExchangePreview = ref<TransactionExchangePreview | null>(null);
const editExchangePreviewLoading = ref(false);
const editExchangePreviewError = ref<string | null>(null);

watch(
    () => props.monthlySheet,
    (value, previousValue) => {
        sheet.value = value;
        editingInlineUuid.value = null;
        resetInlineEntry();

        if (!previousValue || pendingMutation.value === null) {
            return;
        }

        if (pendingMutation.value.type === 'create') {
            const previousIds = new Set(
                previousValue.transactions.map(
                    (transaction) => transaction.uuid,
                ),
            );
            const createdTransaction = value.transactions.find(
                (transaction) => !previousIds.has(transaction.uuid),
            );

            if (createdTransaction) {
                triggerRowFeedback(createdTransaction.uuid, 'create');
            }
        }

        if (pendingMutation.value.type === 'update') {
            const transactionUuid = pendingMutation.value.transactionUuid;
            const updatedTransaction = value.transactions.find(
                (transaction) => transaction.uuid === transactionUuid,
            );

            if (updatedTransaction) {
                triggerRowFeedback(updatedTransaction.uuid, 'update');
            }
        }

        if (pendingMutation.value.type === 'delete') {
            removingTransactionUuid.value = null;
        }

        pendingMutation.value = null;
    },
);

const currency = computed(() => sheet.value.settings.base_currency || 'EUR');
const moneyFormatLocale = computed(() =>
    String(page.props.auth.user?.format_locale ?? 'it-IT'),
);
const dateFormatPreference = computed(() =>
    String(page.props.auth.user?.date_format ?? 'D MMM YYYY'),
);
const visibleInlineDayError = computed(
    () =>
        (inlineForm.errors as Record<string, string>).selected_date ||
        inlineForm.errors.transaction_day,
);
const visibleEditDayError = computed(
    () =>
        (editForm.errors as Record<string, string>).selected_date ||
        editForm.errors.transaction_date ||
        editForm.errors.transaction_day,
);
const yearValue = computed(() => String(sheet.value.filters.year));
const monthValue = computed(() => String(sheet.value.filters.month));
const canEdit = computed(() => sheet.value.editor.can_edit);
const periodLabel = computed(
    () =>
        `${getMonthLabel(sheet.value.period.month)} ${sheet.value.period.year}`,
);

function resolveFormCurrency(accountUuid: string): string {
    return (
        sheet.value.editor.accounts.find(
            (account) => account.value === accountUuid,
        )?.currency ?? String(page.props.auth.user?.base_currency_code ?? 'EUR')
    );
}

function resolveFormCurrencyLabel(accountUuid: string): string {
    return formatCurrencyLabel(resolveFormCurrency(accountUuid));
}
const macrogroupFilterOptions = computed(() => {
    const seenValues = new Set<string>();

    return [
        { value: 'all', label: t('transactions.index.labels.allGroups') },
        ...sheet.value.filters.group_options,
    ].filter((option) => {
        if (seenValues.has(option.value)) {
            return false;
        }

        seenValues.add(option.value);

        return true;
    });
});
const headerMacrogroupLabel = computed(() => {
    if (selectedMacrogroup.value === 'all') {
        return t('transactions.index.labels.macrogroup');
    }

    return (
        macrogroupFilterOptions.value.find(
            (option) => option.value === selectedMacrogroup.value,
        )?.label ?? t('transactions.index.labels.macrogroup')
    );
});
const categoryFilterOptions = computed(() => [
    { value: 'all', label: t('transactions.index.labels.allCategories') },
    ...sheet.value.filters.category_options,
]);
function accountOwnershipBadgeLabel(
    account:
        | (typeof sheet.value.editor.accounts)[number]
        | (typeof sheet.value.filters.account_options)[number],
): string {
    return account.is_shared === true
        ? t('dashboard.filters.sharedBadge')
        : t('dashboard.filters.ownedBadge');
}

function accountOwnershipBadgeClass(
    account:
        | (typeof sheet.value.editor.accounts)[number]
        | (typeof sheet.value.filters.account_options)[number],
): string {
    return account.is_shared === true
        ? 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300'
        : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300';
}

function accountGroupLabel(
    account:
        | (typeof sheet.value.editor.accounts)[number]
        | (typeof sheet.value.filters.account_options)[number],
): string {
    return account.account_type_code === 'credit_card'
        ? t('dashboard.filters.creditCardsGroup')
        : t('dashboard.filters.paymentAccountsGroup');
}

function mapAccountSelectOption(
    account:
        | (typeof sheet.value.editor.accounts)[number]
        | (typeof sheet.value.filters.account_options)[number],
): {
    value: string;
    label: string;
    groupLabel?: string;
    badgeLabel?: string;
    badgeClass?: string;
} {
    return {
        value: account.value,
        label: account.label,
        groupLabel: accountGroupLabel(account),
        badgeLabel: accountOwnershipBadgeLabel(account),
        badgeClass: accountOwnershipBadgeClass(account),
    };
}

function sortAccountOptionsByGroup<
    T extends { account_type_code?: string | null },
>(accounts: T[]): T[] {
    return [...accounts].sort((left, right) => {
        const leftRank = left.account_type_code === 'credit_card' ? 1 : 0;
        const rightRank = right.account_type_code === 'credit_card' ? 1 : 0;

        if (leftRank !== rightRank) {
            return leftRank - rightRank;
        }

        return 0;
    });
}

const accountFilterOptions = computed(() => [
    { value: 'all', label: t('transactions.index.labels.allAccounts') },
    ...sortAccountOptionsByGroup(sheet.value.filters.account_options).map(
        (account) => mapAccountSelectOption(account),
    ),
]);
const selectedAccountFilterLabel = computed(
    () =>
        accountFilterOptions.value.find(
            (option) => option.value === selectedAccount.value,
        )?.label ?? t('transactions.index.labels.allAccounts'),
);
const trackedItemOptions = computed(() => sheet.value.editor.tracked_items);
const inlineCreateTypeOptions = computed(() =>
    [...sheet.value.editor.type_options].sort(
        (first, second) =>
            Number(second.value === 'expense') -
            Number(first.value === 'expense'),
    ),
);
const editingInlineTransaction = computed(
    () =>
        sheet.value.transactions.find(
            (transaction) => transaction.uuid === editingInlineUuid.value,
        ) ?? null,
);

function categoryOptionForTransaction(
    transaction: MonthlyTransactionSheetTransaction,
) {
    if (
        transaction.category_uuid === null ||
        transaction.category_uuid === ''
    ) {
        return null;
    }

    const categoryUuid = String(transaction.category_uuid);
    const accountCategories =
        transaction.account_uuid !== null
            ? (sheet.value.editor.categories[
                  String(transaction.account_uuid)
              ] ?? [])
            : [];

    return (
        accountCategories.find((category) => category.value === categoryUuid) ??
        Object.values(sheet.value.editor.categories)
            .flat()
            .find((category) => category.value === categoryUuid) ??
        null
    );
}

function transactionCategoryLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    if (transaction.is_transfer || transaction.is_opening_balance) {
        return transaction.category_label;
    }

    return (
        categoryOptionForTransaction(transaction)?.label ??
        transaction.category_label
    );
}

function transactionCategoryPath(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    if (transaction.is_transfer) {
        return t('dashboard.sections.transfer');
    }

    if (transaction.is_opening_balance) {
        return transaction.category_path;
    }

    const option = categoryOptionForTransaction(transaction);

    return option?.full_path ?? option?.label ?? transaction.category_path;
}

const inlineEditTypeOptions = computed(() => {
    const options = inlineCreateTypeOptions.value.filter(
        (option) => option.create_only !== true,
    );

    if (editingInlineTransaction.value?.can_refund) {
        options.push({
            value: refundTypeKey,
            label: t('transactions.form.actions.refund'),
        });
    }

    if (!canMoveTransaction(editingInlineTransaction.value)) {
        return options;
    }

    return [
        ...options,
        {
            value: moveTypeKey,
            label: t('transactions.form.actions.move'),
        },
    ];
});
const isInlineTransfer = computed(
    () => inlineForm.type_key === transferTypeKey,
);
const isInlineBalanceAdjustment = computed(
    () => inlineForm.type_key === balanceAdjustmentTypeKey,
);
const isEditTransfer = computed(() => editForm.type_key === transferTypeKey);
const isEditMove = computed(() => editForm.type_key === moveTypeKey);
const inlineDestinationAccounts = computed(() =>
    sheet.value.editor.accounts.filter(
        (account) => account.value !== inlineForm.account_uuid,
    ),
);
const inlineAccountOptions = computed(() =>
    sortAccountOptionsByGroup(sheet.value.editor.accounts).map((account) =>
        mapAccountSelectOption(account),
    ),
);
const inlineDestinationAccountOptions = computed(() =>
    sortAccountOptionsByGroup(inlineDestinationAccounts.value).map((account) =>
        mapAccountSelectOption(account),
    ),
);
const editDestinationAccounts = computed(() =>
    sheet.value.editor.accounts.filter(
        (account) => account.value !== editForm.account_uuid,
    ),
);
const editAccountOptions = computed(() =>
    sortAccountOptionsByGroup(sheet.value.editor.accounts).map((account) =>
        mapAccountSelectOption(account),
    ),
);
const editDestinationAccountOptions = computed(() =>
    sortAccountOptionsByGroup(editDestinationAccounts.value).map((account) =>
        mapAccountSelectOption(account),
    ),
);
const flash = computed(
    () => (page.props.flash ?? {}) as { success?: string | null },
);
const flashSuccess = computed(() => flash.value.success ?? null);
const refundTransactionError = computed(
    () =>
        (refundForm.errors as { transaction?: string | undefined })
            .transaction ?? null,
);

function canMoveTransaction(
    transaction: MonthlyTransactionSheetTransaction | null | undefined,
): boolean {
    if (!transaction) {
        return false;
    }

    return (
        moveEligibleTypeKeys.includes(transaction.type_key) &&
        !moveBlockedKinds.includes(transaction.kind ?? '') &&
        !transaction.is_transfer &&
        !transaction.is_recurring_transaction &&
        !transaction.is_opening_balance &&
        !transaction.is_deleted
    );
}

function lockedMoveValue(value: string | null | undefined): string {
    return value && value !== ''
        ? value
        : t('transactions.sheet.grid.noSelection');
}

function resolveAccountCategoryContributorUserIds(
    accountUuid: string,
): number[] {
    if (accountUuid === '') {
        return [];
    }

    return (
        sheet.value.editor.accounts.find(
            (account) => account.value === accountUuid,
        )?.category_contributor_user_ids ?? []
    );
}

function resolveAccountScopeContributorUserIds(accountUuid: string): number[] {
    if (accountUuid === '') {
        return [];
    }

    return (
        sheet.value.editor.accounts.find(
            (account) => account.value === accountUuid,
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
        sheet.value.editor.accounts.find(
            (account) => account.value === accountUuid,
        )?.tracked_item_contributor_user_ids ?? []
    );
}

function filterEditorCategoriesByAccount(
    accountUuid: string,
    typeKey: string,
): NonNullable<(typeof sheet.value.editor.categories)[string]> {
    const contributorUserIds =
        resolveAccountCategoryContributorUserIds(accountUuid);

    const categories =
        accountUuid === ''
            ? []
            : (sheet.value.editor.categories[accountUuid] ?? []);

    return categories.filter((category) => {
        if (
            contributorUserIds.length > 0 &&
            !contributorUserIds.includes(category.owner_user_id ?? -1)
        ) {
            return false;
        }

        if (typeKey === '') {
            return true;
        }

        return category.type_key === typeKey;
    });
}

function filterEditorScopesByAccount(
    accountUuid: string,
): typeof sheet.value.editor.scopes {
    const contributorUserIds =
        resolveAccountScopeContributorUserIds(accountUuid);

    return sheet.value.editor.scopes.filter(
        (scope) =>
            contributorUserIds.length === 0 ||
            contributorUserIds.includes(scope.owner_user_id ?? -1),
    );
}

function transactionHasAuditDetails(
    transaction: MonthlyTransactionSheetTransaction,
): boolean {
    const createdByUuid = transaction.created_by?.uuid ?? null;
    const updatedByUuid = transaction.updated_by?.uuid ?? null;

    return createdByUuid !== null || updatedByUuid !== createdByUuid;
}

function shouldShowTransactionAuditIcon(
    transaction: MonthlyTransactionSheetTransaction,
): boolean {
    const authenticatedUserUuid = page.props.auth.user?.uuid ?? null;
    const createdBy = transaction.created_by ?? null;

    if (
        !isSharedAccountTransaction(transaction) ||
        !transactionHasAuditDetails(transaction) ||
        createdBy === null
    ) {
        return false;
    }

    return createdBy.uuid !== authenticatedUserUuid;
}

function isSharedAccountTransaction(
    transaction: MonthlyTransactionSheetTransaction,
): boolean {
    if (transaction.account_uuid === null) {
        return false;
    }

    const accountOption =
        sheet.value.editor.accounts.find(
            (account) => account.uuid === transaction.account_uuid,
        ) ??
        sheet.value.filters.account_options.find(
            (account) => account.uuid === transaction.account_uuid,
        ) ??
        null;

    return accountOption?.is_shared === true;
}

function transactionAuditCreatedLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string | null {
    const createdBy = transaction.created_by ?? null;

    if (createdBy === null) {
        return null;
    }

    return t('transactions.sheet.grid.createdBy', {
        name: createdBy.name,
        email: createdBy.email,
    });
}

function transactionAuditUpdatedLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string | null {
    const createdBy = transaction.created_by ?? null;
    const updatedBy = transaction.updated_by ?? null;

    if (updatedBy === null || updatedBy.uuid === createdBy?.uuid) {
        return null;
    }

    return t('transactions.sheet.grid.updatedBy', {
        name: updatedBy.name,
        email: updatedBy.email,
    });
}

function isBalanceAdjustmentTransaction(
    transaction: MonthlyTransactionSheetTransaction,
): boolean {
    return transaction.kind === 'balance_adjustment';
}

function balanceAdjustmentEffectLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return transaction.amount_raw >= 0
        ? t('transactions.sheet.grid.balanceAdjustmentIncrease')
        : t('transactions.sheet.grid.balanceAdjustmentDecrease');
}

function balanceAdjustmentBadgeTone(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return transaction.amount_raw >= 0
        ? 'border border-emerald-200 bg-emerald-100 text-emerald-800 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200'
        : 'border border-amber-200 bg-amber-100 text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-200';
}

function balanceAdjustmentEffectTone(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return transaction.amount_raw >= 0
        ? 'text-emerald-700 dark:text-emerald-300'
        : 'text-amber-700 dark:text-amber-300';
}

function transactionAmountCurrency(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return transaction.currency_code ?? currency.value;
}

function transactionHasExchangeDetails(
    transaction: MonthlyTransactionSheetTransaction,
): boolean {
    return (
        transaction.is_multi_currency &&
        transaction.converted_base_amount_raw !== null &&
        transaction.base_currency_code !== null &&
        transaction.exchange_rate !== null &&
        transaction.exchange_rate_date !== null
    );
}

function transactionConvertedAmountLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string | null {
    if (!transactionHasExchangeDetails(transaction)) {
        return null;
    }

    return t('transactions.sheet.grid.convertedAmount', {
        amount: formatCurrency(
            transaction.converted_base_amount_raw ?? 0,
            transaction.base_currency_code,
            moneyFormatLocale.value,
        ),
    });
}

function transactionExchangeRateContextLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string | null {
    if (!transactionHasExchangeDetails(transaction)) {
        return null;
    }

    return t('transactions.sheet.grid.exchangeRateContext', {
        rate: transaction.exchange_rate,
        date: formatDateLong(transaction.exchange_rate_date),
    });
}

const currentCalendarYear = new Date().getFullYear();
const currentCalendarMonth = new Date().getMonth() + 1;

const isCurrentPeriod = computed(
    () =>
        sheet.value.period.year === currentCalendarYear &&
        sheet.value.period.month === currentCalendarMonth,
);

const periodNotice = computed(() => {
    if (isCurrentPeriod.value) {
        return null;
    }

    return t('transactions.index.periodNotice', {
        selectedPeriod: periodLabel.value,
        currentPeriod: `${getMonthLabel(currentCalendarMonth)} ${currentCalendarYear}`,
    });
});

const normalizedTransactionSearch = computed(() =>
    transactionSearch.value.trim().toLocaleLowerCase(locale.value),
);

const filteredTransactions = computed(() =>
    filterOpeningBalanceTransactions(
        sheet.value.transactions,
        showOpeningBalances.value,
    ).filter(
        (transaction: MonthlyTransactionSheetTransaction) =>
            matchesFilters(transaction) &&
            matchesTransactionSearch(transaction),
    ),
);

const filteredDeletedTransactions = computed(() =>
    sheet.value.deleted_transactions.filter(
        (transaction: MonthlyTransactionSheetTransaction) =>
            matchesFilters(transaction) &&
            matchesTransactionSearch(transaction),
    ),
);

function movementHeading(
    transaction: MonthlyTransactionSheetTransaction | null,
) {
    return transactionHeading(transaction, ui('Movimento senza descrizione'));
}

const deletedRecurringPlanTotal = computed(
    () => sheet.value.deleted_recurring_plans?.length ?? 0,
);
const deletedPlanSearch = ref('');
const deletedPlanPage = ref(1);
const deletedPlanPageSize = 10;
const deletedRecurringPlans = computed(() => {
    const search = deletedPlanSearch.value
        .trim()
        .toLocaleLowerCase(locale.value);

    return (sheet.value.deleted_recurring_plans ?? []).filter(
        (plan) =>
            (selectedAccount.value === 'all' ||
                plan.account_uuid === selectedAccount.value) &&
            (!search ||
                `${plan.reference ?? ''} ${plan.title}`
                    .toLocaleLowerCase(locale.value)
                    .includes(search)),
    );
});
const deletedPlanPageCount = computed(() =>
    Math.max(
        1,
        Math.ceil(deletedRecurringPlans.value.length / deletedPlanPageSize),
    ),
);
const paginatedDeletedPlans = computed(() =>
    deletedRecurringPlans.value.slice(
        (deletedPlanPage.value - 1) * deletedPlanPageSize,
        deletedPlanPage.value * deletedPlanPageSize,
    ),
);
watch([deletedPlanSearch, selectedAccount], () => {
    deletedPlanPage.value = 1;
});
watch(deletedPlanPageCount, (count) => {
    deletedPlanPage.value = Math.min(deletedPlanPage.value, count);
});
const restoringPlan = ref<string | null>(null);
function restorePlan(uuid: string): void {
    if (restoringPlan.value) {
        return;
    }

    restoringPlan.value = uuid;
    router.patch(
        restoreRecurringPlan.url(uuid),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                restoringPlan.value = null;
            },
        },
    );
}

const sharedLedgerCounterparties = computed(() => {
    const options = new Map<string, { value: string; label: string }>();
    const period = `${props.year}-${String(props.month).padStart(2, '0')}`;

    for (const movement of sheet.value.shared_ledger_movements ?? []) {
        if (
            matchesSharedLedgerDisplay(movement, {
                shared: true,
                refunded: false,
                period,
                advancedBy: 'all',
                category: 'all',
                macrogroup: 'all',
                account: 'all',
            }) &&
            movement.shared_expense_counterparty_uuid &&
            movement.shared_expense_counterparty_label
        ) {
            options.set(movement.shared_expense_counterparty_uuid, {
                value: movement.shared_expense_counterparty_uuid,
                label: movement.shared_expense_counterparty_label,
            });
        }
    }

    return [...options.values()].sort((a, b) =>
        a.label.localeCompare(b.label, locale.value),
    );
});
watch(sharedLedgerCounterparties, (options) => {
    if (
        selectedAdvancedBy.value !== 'all' &&
        !options.some((option) => option.value === selectedAdvancedBy.value)
    ) {
        selectedAdvancedBy.value = 'all';
    }
});
function matchesSharedLedgerFilters(
    movement: MonthlyTransactionSheetTransaction,
    ignoreDay = false,
): boolean {
    return (
        matchesSharedLedgerDisplay(movement, {
            shared: showShared.value,
            refunded: showRefunded.value,
            day: ignoreDay ? '' : selectedDay.value,
            period: `${props.year}-${String(props.month).padStart(2, '0')}`,
            advancedBy: selectedAdvancedBy.value,
            category: selectedCategory.value,
            macrogroup: selectedMacrogroup.value,
            account: selectedAccount.value,
        }) && matchesTransactionSearch(movement)
    );
}
const filteredSharedLedgerMovements = computed(() =>
    (sheet.value.shared_ledger_movements ?? [])
        .filter((movement) => matchesSharedLedgerFilters(movement))
        .sort(compareTransactionsForDisplay),
);

const calendarCounts = computed(() =>
    transactionDayCounts(
        [
            ...sheet.value.transactions,
            ...(showDeleted.value ? sheet.value.deleted_transactions : []),
        ].filter(
            (transaction) =>
                matchesFilters(transaction, true) &&
                matchesTransactionSearch(transaction),
        ),
        (sheet.value.shared_ledger_movements ?? []).filter((movement) =>
            matchesSharedLedgerFilters(movement, true),
        ),
    ),
);
const calendarLabels = computed(() => ({
    income: t('transactions.sheet.filters.showIncome'),
    expense: t('transactions.sheet.filters.showExpenses'),
    shared: t('transactions.sheet.filters.showShared'),
    advanced: t('transactions.sharedLedger.badge'),
    recurring: t('transactions.sheet.filters.recurring'),
    refunded: t('transactions.sheet.filters.showRefunded'),
    transfer: ui('Trasferimenti'),
    opening: t('transactions.sheet.filters.showOpeningBalances'),
    deleted: t('transactions.sheet.filters.showDeleted'),
}));
const calendarWeekdays = computed(() =>
    Array.from({ length: 7 }, (_, index) =>
        new Date(Date.UTC(2026, 0, 5 + index)).toLocaleDateString(
            locale.value,
            { weekday: 'short', timeZone: 'UTC' },
        ),
    ),
);
function calendarDayHeading(date: string): string {
    return new Date(`${date}T12:00:00`).toLocaleDateString(locale.value, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
}
const transactionCalendarWeeks = computed<RecurringCalendarCell[][]>(() => {
    const start = new Date(Date.UTC(props.year, props.month - 1, 1));
    start.setUTCDate(start.getUTCDate() - ((start.getUTCDay() + 6) % 7));
    const today = new Date();
    const todayIso = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    const cells = Array.from({ length: 42 }, (_, index) => {
        const date = new Date(start);
        date.setUTCDate(start.getUTCDate() + index);
        const iso = date.toISOString().slice(0, 10);
        const count = calendarCounts.value[iso]?.total ?? 0;

        return {
            date: iso,
            dayNumber: date.getUTCDate(),
            isCurrentMonth: date.getUTCMonth() === props.month - 1,
            isToday: iso === todayIso,
            summary: count
                ? {
                      date: iso,
                      anchor: iso,
                      income_total: 0,
                      expense_total: 0,
                      occurrences_count: count,
                      pending_count: 0,
                      converted_count: 0,
                      occurrences: [],
                  }
                : null,
        };
    });

    return Array.from({ length: 6 }, (_, index) =>
        cells.slice(index * 7, index * 7 + 7),
    );
});
function calendarBadges(date: string) {
    return calendarCategoryOrder
        .filter(
            (category) =>
                (calendarCounts.value[date]?.counts[category] ?? 0) > 0,
        )
        .map((category) => ({
            category,
            count: calendarCounts.value[date].counts[category],
        }));
}

const displayedTransactions = computed(() =>
    [
        ...filteredTransactions.value,
        ...(showDeleted.value ? filteredDeletedTransactions.value : []),
    ]
        .slice()
        .sort(compareTransactionsForDisplay),
);

onMounted(() => {
    isHeroCollapsed.value =
        window.localStorage.getItem(heroStorageKey) === 'true';

    if (
        mobilePeriodAccountSelectorElement.value &&
        'IntersectionObserver' in window
    ) {
        mobilePeriodAccountSelectorObserver = new IntersectionObserver(
            ([entry]) => {
                isMobilePeriodAccountSelectorOutOfView.value =
                    !entry.isIntersecting;
            },
            { threshold: 0.15 },
        );
        mobilePeriodAccountSelectorObserver.observe(
            mobilePeriodAccountSelectorElement.value,
        );
    }
});

function scrollToMobilePeriodAccountSelector(): void {
    mobilePeriodAccountSelectorElement.value?.scrollIntoView({
        behavior: 'smooth',
        block: 'center',
    });
}

onBeforeUnmount(() => mobilePeriodAccountSelectorObserver?.disconnect());

watch(isHeroCollapsed, (value) => {
    window.localStorage.setItem(heroStorageKey, value ? 'true' : 'false');
});

const filteredSummary = computed(() => {
    const totals = filteredTransactions.value.reduce(
        (
            summary: { income: number; expenses: number },
            transaction: MonthlyTransactionSheetTransaction,
        ) => {
            if (transaction.is_opening_balance || transaction.is_transfer) {
                return summary;
            }

            const amount = Math.abs(transaction.amount_raw);

            if (transaction.kind === 'refund') {
                if (transaction.amount_raw > 0) {
                    summary.expenses -= amount;
                } else if (transaction.amount_raw < 0) {
                    summary.income -= amount;
                }

                return summary;
            }

            if (transaction.amount_raw > 0) {
                summary.income += amount;
            } else if (transaction.amount_raw < 0) {
                summary.expenses += amount;
            }

            return summary;
        },
        { income: 0, expenses: 0 },
    );

    return {
        income: totals.income,
        expenses: totals.expenses,
        net: totals.income - totals.expenses,
        count: displayedTransactions.value.length,
    };
});

const filteredLastBalance = computed(() => {
    const periodEndingBalances = sheet.value.meta.period_ending_balances ?? [];

    if (selectedAccount.value !== 'all') {
        return (
            periodEndingBalances.find(
                (balance) => balance.account_uuid === selectedAccount.value,
            )?.balance_raw ?? null
        );
    }

    if (periodEndingBalances.length === 0) {
        return null;
    }

    return periodEndingBalances.reduce(
        (sum, balance) => sum + balance.balance_raw,
        0,
    );
});

const filteredLastMovementDate = computed(() => {
    const periodEndingBalances = sheet.value.meta.period_ending_balances ?? [];

    if (selectedAccount.value !== 'all') {
        return (
            periodEndingBalances.find(
                (balance) => balance.account_uuid === selectedAccount.value,
            )?.last_recorded_at ?? null
        );
    }

    return (
        periodEndingBalances
            .map((balance) => balance.last_recorded_at)
            .filter((value): value is string => value !== null)
            .sort()
            .at(-1) ?? null
    );
});

const totalVisibleRows = computed(
    () =>
        sheet.value.meta.transactions_count +
        (showDeleted.value ? sheet.value.meta.deleted_transactions_count : 0),
);

const summaryCards = computed<SummaryMetricCard[]>(() => {
    const summaryByKey = Object.fromEntries(
        sheet.value.summary_cards.map((card) => [card.key, card]),
    ) as Record<string, MonthlyTransactionSheetSummaryCard | undefined>;
    const scopedIncome = hasActiveFilters.value
        ? filteredSummary.value.income
        : sheet.value.totals.actual_income_raw;
    const scopedExpense = hasActiveFilters.value
        ? filteredSummary.value.expenses
        : sheet.value.totals.actual_expense_raw;
    const scopedNet = hasActiveFilters.value
        ? filteredSummary.value.net
        : sheet.value.totals.net_actual_raw;
    const scopedBalance =
        selectedAccount.value !== 'all'
            ? filteredLastBalance.value
            : sheet.value.meta.last_balance_raw;
    const scopedLastMovementDate =
        selectedAccount.value !== 'all'
            ? filteredLastMovementDate.value
            : sheet.value.meta.last_recorded_at;

    return [
        {
            key: 'income',
            label: t('transactions.sheet.summary.income'),
            value: scopedIncome,
            tone: 'text-emerald-700 dark:text-emerald-300',
            icon: TrendingUp,
            helper: buildBudgetHelper(summaryByKey.income),
        },
        {
            key: 'expense',
            label: t('transactions.sheet.summary.expenses'),
            value: scopedExpense,
            tone: 'text-rose-700 dark:text-rose-300',
            icon: TrendingDown,
            helper: buildBudgetHelper(summaryByKey.expense),
        },
        {
            key: 'net',
            label: t('transactions.sheet.summary.net'),
            value: scopedNet,
            tone: getAmountTone(scopedNet),
            icon: Wallet,
            helper:
                !hasActiveFilters.value && sheet.value.meta.has_budget_data
                    ? isPrivacyModeEnabled.value
                        ? t('app.privacyMode.hiddenAmounts')
                        : t('transactions.sheet.summary.deviation', {
                              amount: formatCurrency(
                                  sheet.value.totals.net_actual_raw -
                                      sheet.value.totals.net_budgeted_raw,
                                  currency.value,
                              ),
                          })
                    : t('transactions.sheet.summary.actualBalance'),
        },
        {
            key: 'count',
            label: t('transactions.sheet.summary.records'),
            value: sheet.value.meta.transactions_count,
            tone: 'text-slate-900 dark:text-slate-100',
            icon: Receipt,
            helper: t('transactions.sheet.summary.visibleRows', {
                count: filteredSummary.value.count,
            }),
        },
        {
            key: 'balance',
            label: t('transactions.sheet.summary.endingBalance'),
            value: scopedBalance,
            tone: getAmountTone(scopedBalance ?? 0),
            icon: Calendar,
            helper: scopedLastMovementDate
                ? t('transactions.sheet.summary.lastMovement', {
                      date: formatDateLong(scopedLastMovementDate),
                  })
                : t('transactions.sheet.summary.unavailableBalance'),
        },
    ];
});

const inlineDayRange = computed(() =>
    buildMonthDayRange(
        props.year,
        Number(inlineForm.transaction_date.slice(5, 7)) || props.month,
    ),
);
const editDayRange = computed(() =>
    buildMonthDayRange(
        sheet.value.period.year,
        isEditMove.value
            ? Number(editForm.target_month || sheet.value.period.month)
            : Number(editForm.transaction_date.slice(5, 7)) || props.month,
    ),
);

const inlineCategories = computed(() =>
    filterEditorCategoriesByAccount(
        inlineForm.account_uuid,
        inlineForm.type_key,
    ),
);

const editCategories = computed(() =>
    filterEditorCategoriesByAccount(editForm.account_uuid, editForm.type_key),
);

const inlineScopes = computed(() =>
    filterEditorScopesByAccount(inlineForm.account_uuid),
);

const editScopes = computed(() =>
    filterEditorScopesByAccount(editForm.account_uuid),
);

const inlineTrackedItems = computed(() =>
    filterTrackedItemOptions(
        trackedItemOptions.value,
        inlineForm.account_uuid,
        inlineForm.type_key,
        inlineForm.category_uuid,
        inlineForm.tracked_item_uuid,
    ),
);

const editTrackedItems = computed(() =>
    filterTrackedItemOptions(
        trackedItemOptions.value,
        editForm.account_uuid,
        editForm.type_key,
        editForm.category_uuid,
        editForm.tracked_item_uuid,
    ),
);

const inlineReferenceOptions = computed<ReferenceOption[]>(() => [
    ...inlineScopes.value.map((scope) => ({
        value: `scope:${scope.uuid ?? scope.value}`,
        label: scope.label,
    })),
    ...inlineTrackedItems.value.map((trackedItem) => ({
        value: `tracked_item:${trackedItem.uuid ?? trackedItem.value}`,
        label: trackedItem.label,
        logo_url: trackedItem.logo_url,
        domain: trackedItem.domain,
        search_terms: trackedItem.search_terms,
        is_selectable: trackedItem.is_selectable,
    })),
]);

const editReferenceOptions = computed<ReferenceOption[]>(() => [
    ...editScopes.value.map((scope) => ({
        value: `scope:${scope.uuid ?? scope.value}`,
        label: scope.label,
    })),
    ...editTrackedItems.value.map((trackedItem) => ({
        value: `tracked_item:${trackedItem.uuid ?? trackedItem.value}`,
        label: trackedItem.label,
        logo_url: trackedItem.logo_url,
        domain: trackedItem.domain,
        search_terms: trackedItem.search_terms,
        is_selectable: trackedItem.is_selectable,
    })),
]);

const inlineReferenceSuggestions = computed(() => {
    const categories = resolveCategoryContextUuids(inlineForm.category_uuid);
    const values = new Set(
        inlineTrackedItems.value
            .filter((item) =>
                item.category_uuids?.some((uuid) => categories.includes(uuid)),
            )
            .map((item) => `tracked_item:${item.uuid ?? item.value}`),
    );

    return inlineReferenceOptions.value.filter((option) =>
        values.has(option.value),
    );
});
const editReferenceSuggestions = computed(() => {
    const categories = resolveCategoryContextUuids(editForm.category_uuid);
    const values = new Set(
        editTrackedItems.value
            .filter((item) =>
                item.category_uuids?.some((uuid) => categories.includes(uuid)),
            )
            .map((item) => `tracked_item:${item.uuid ?? item.value}`),
    );

    return editReferenceOptions.value.filter((option) =>
        values.has(option.value),
    );
});
const inlineReferenceValue = computed({
    get(): string {
        if (inlineForm.scope_uuid !== '') {
            return `scope:${inlineForm.scope_uuid}`;
        }

        if (inlineForm.tracked_item_uuid !== '') {
            return `tracked_item:${inlineForm.tracked_item_uuid}`;
        }

        return '';
    },
    set(value: string): void {
        if (value === '') {
            inlineForm.scope_uuid = '';
            inlineForm.tracked_item_uuid = '';
            inlineForm.clearErrors('scope_uuid', 'tracked_item_uuid');

            return;
        }

        if (value.startsWith('scope:')) {
            inlineForm.scope_uuid = value.slice('scope:'.length);
            inlineForm.tracked_item_uuid = '';
            inlineForm.clearErrors('scope_uuid', 'tracked_item_uuid');

            return;
        }

        if (value.startsWith('tracked_item:')) {
            inlineForm.scope_uuid = '';
            inlineForm.tracked_item_uuid = value.slice('tracked_item:'.length);
            inlineForm.clearErrors('scope_uuid', 'tracked_item_uuid');
        }
    },
});

const editReferenceValue = computed({
    get(): string {
        if (editForm.scope_uuid !== '') {
            return `scope:${editForm.scope_uuid}`;
        }

        if (editForm.tracked_item_uuid !== '') {
            return `tracked_item:${editForm.tracked_item_uuid}`;
        }

        return '';
    },
    set(value: string): void {
        if (value === '') {
            editForm.scope_uuid = '';
            editForm.tracked_item_uuid = '';
            editForm.clearErrors('scope_uuid', 'tracked_item_uuid');

            return;
        }

        if (value.startsWith('scope:')) {
            editForm.scope_uuid = value.slice('scope:'.length);
            editForm.tracked_item_uuid = '';
            editForm.clearErrors('scope_uuid', 'tracked_item_uuid');

            return;
        }

        if (value.startsWith('tracked_item:')) {
            editForm.scope_uuid = '';
            editForm.tracked_item_uuid = value.slice('tracked_item:'.length);
            editForm.clearErrors('scope_uuid', 'tracked_item_uuid');
        }
    },
});

const activeEditorForm = computed(() =>
    editingInlineUuid.value !== null ? editForm : inlineForm,
);

const selectedInlineCategoryOverview = computed(
    () =>
        sheet.value.editor.category_overview_items.find(
            (item) => item.uuid === activeEditorForm.value.category_uuid,
        ) ?? null,
);

const selectedInlineGroupKey = computed(
    () =>
        selectedInlineCategoryOverview.value?.group_key ??
        (activeEditorForm.value.type_key !== ''
            ? activeEditorForm.value.type_key
            : null),
);

const overviewGroups = computed<OverviewGroupView[]>(() =>
    sheet.value.overview.groups.map((group) => ({
        ...group,
        isHighlighted: selectedInlineGroupKey.value === group.key,
        isDimmed:
            selectedInlineGroupKey.value !== null &&
            selectedInlineGroupKey.value !== group.key,
    })),
);

const categoryFocus = computed(() => {
    if (selectedInlineCategoryOverview.value) {
        return {
            title: selectedInlineCategoryOverview.value.label,
            subtitle:
                editingInlineUuid.value !== null
                    ? t('transactions.sheet.overview.editingCategory')
                    : t('transactions.sheet.overview.newRowCategory'),
            item: selectedInlineCategoryOverview.value,
        };
    }

    return null;
});

const inlineErrorsList = computed(() =>
    Object.values(inlineForm.errors).filter(
        (message): message is string =>
            typeof message === 'string' && message !== '',
    ),
);

const editErrorsList = computed(() =>
    Object.values(editForm.errors).filter(
        (message): message is string =>
            typeof message === 'string' && message !== '',
    ),
);

function buildBudgetHelper(card?: MonthlyTransactionSheetSummaryCard): string {
    if (!card || card.budgeted_raw === 0) {
        return t('transactions.sheet.summary.actualValue');
    }

    if (isPrivacyModeEnabled.value) {
        return t('app.privacyMode.hiddenAmounts');
    }

    return `${t('transactions.monthly.section.budget')} ${formatCurrency(card.budgeted_raw, currency.value)} · ${t('transactions.monthly.section.difference')} ${formatCurrency(card.variance_raw, currency.value)}`;
}

function getMonthLabel(month: number): string {
    try {
        return new Intl.DateTimeFormat(locale.value, { month: 'long' }).format(
            new Date(2026, month - 1, 1),
        );
    } catch {
        return t('transactions.monthly.unknownMonth');
    }
}

function buildMonthDayRange(
    year: number,
    month: number,
): {
    min: number;
    max: number;
} {
    return {
        min: 1,
        max: new Date(year, month, 0).getDate(),
    };
}

function formatDateShort(date: string | null): string {
    if (!date) {
        return t('transactions.sheet.grid.noDateFallback');
    }

    return new Intl.DateTimeFormat(locale.value, {
        day: '2-digit',
        month: 'short',
    }).format(new Date(date));
}

function formatDateLong(date: string | null): string {
    if (!date) {
        return t('transactions.sheet.grid.noDateFallback');
    }

    return new Intl.DateTimeFormat(locale.value, {
        day: '2-digit',
        month: 'long',
        year: 'numeric',
    }).format(new Date(date));
}

function formatDateNumeric(date: string | null): string {
    if (!date) {
        return t('transactions.sheet.grid.noDateFallback');
    }

    const parsedDate = new Date(`${date}T00:00:00`);
    const day = String(parsedDate.getDate());
    const paddedDay = day.padStart(2, '0');
    const month = String(parsedDate.getMonth() + 1);
    const paddedMonth = month.padStart(2, '0');
    const year = String(parsedDate.getFullYear());
    const shortMonth = new Intl.DateTimeFormat(moneyFormatLocale.value, {
        month: 'short',
    }).format(parsedDate);

    return dateFormatPreference.value
        .replace('YYYY', year)
        .replace('MMM', shortMonth)
        .replace('DD', paddedDay)
        .replace('MM', paddedMonth)
        .replace('D', day);
}

function extractDayFromDate(date: string | null): string {
    if (!date) {
        return '1';
    }

    return String(new Date(date).getDate());
}

function parseIsoDateParts(
    date: string | null,
): { year: number; month: number; day: number } | null {
    if (!date) {
        return null;
    }

    const [year, month, day] = date.split('-').map((value) => Number(value));

    if (
        !Number.isInteger(year) ||
        !Number.isInteger(month) ||
        !Number.isInteger(day)
    ) {
        return null;
    }

    return { year, month, day };
}

function isMoveDateYearAllowed(date: string): boolean {
    const dateParts = parseIsoDateParts(date);

    if (!dateParts) {
        return false;
    }

    return moveAvailableYears.value.includes(dateParts.year);
}

function readCsrfToken(): string {
    return (
        document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute('content') ?? ''
    );
}

function resetInlineExchangePreview(): void {
    inlineExchangePreview.value = null;
    inlineExchangePreviewError.value = null;
}

function resetEditExchangePreview(): void {
    editExchangePreview.value = null;
    editExchangePreviewError.value = null;
}

async function refreshExchangePreviewForForm(
    form: {
        account_uuid: string;
        transaction_day: string;
        transaction_date?: string;
        amount: string;
    },
    previewTarget: typeof inlineExchangePreview | typeof editExchangePreview,
    errorTarget:
        | typeof inlineExchangePreviewError
        | typeof editExchangePreviewError,
    loadingTarget:
        | typeof inlineExchangePreviewLoading
        | typeof editExchangePreviewLoading,
    options: {
        isTransfer: boolean;
        isMove: boolean;
    },
    setValidationError: (
        field:
            | 'account_uuid'
            | 'transaction_day'
            | 'transaction_date'
            | 'amount',
        message: string,
    ) => void,
    clearDateValidationError: () => void,
): Promise<void> {
    if (
        options.isTransfer ||
        options.isMove ||
        form.account_uuid === '' ||
        form.transaction_day === '' ||
        form.amount === ''
    ) {
        previewTarget.value = null;
        errorTarget.value = null;

        return;
    }

    const parsedAmount = Number(form.amount);

    if (!Number.isFinite(parsedAmount) || parsedAmount <= 0) {
        previewTarget.value = null;
        errorTarget.value = null;

        return;
    }

    loadingTarget.value = true;
    errorTarget.value = null;

    try {
        const response = await fetchWithNotifications(
            previewExchangeSnapshot.url({
                year: props.year,
                month:
                    Number(form.transaction_date?.slice(5, 7)) || props.month,
            }),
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
                    transaction_day: Number(
                        form.transaction_date?.slice(8, 10) ??
                            form.transaction_day,
                    ),
                    amount: parsedAmount,
                }),
            },
        );

        const payload = await response.json().catch(() => null);

        if (!response.ok) {
            previewTarget.value = null;

            Object.entries(payload?.errors ?? {}).forEach(
                ([field, messages]) => {
                    const firstMessage = Array.isArray(messages)
                        ? messages[0]
                        : messages;

                    if (typeof firstMessage === 'string') {
                        setValidationError(
                            field as
                                | 'account_uuid'
                                | 'transaction_day'
                                | 'transaction_date'
                                | 'amount',
                            firstMessage,
                        );
                    }
                },
            );

            errorTarget.value =
                (payload?.errors?.transaction_date?.[0] as
                    | string
                    | undefined) ??
                (payload?.errors?.transaction_day?.[0] as string | undefined) ??
                (payload?.errors?.amount?.[0] as string | undefined) ??
                (payload?.errors?.account_uuid?.[0] as string | undefined) ??
                null;

            return;
        }

        previewTarget.value = {
            amount_raw: Number(payload?.amount_raw ?? parsedAmount),
            converted_base_amount_raw: Number(
                payload?.converted_base_amount_raw ?? 0,
            ),
            currency_code: String(
                payload?.currency_code ??
                    resolveFormCurrency(form.account_uuid),
            ),
            base_currency_code: String(
                payload?.base_currency_code ?? currency.value,
            ),
            exchange_rate: String(payload?.exchange_rate ?? '1.00000000'),
            exchange_rate_date: String(payload?.exchange_rate_date ?? ''),
            exchange_rate_source: String(
                payload?.exchange_rate_source ?? 'identity',
            ),
            is_multi_currency: Boolean(payload?.is_multi_currency ?? false),
            should_preview: Boolean(payload?.should_preview ?? false),
        };
        errorTarget.value = null;
        clearDateValidationError();
    } catch {
        previewTarget.value = null;
        errorTarget.value = null;
    } finally {
        loadingTarget.value = false;
    }
}

function filterTrackedItemOptions(
    options: MonthlyTransactionSheetTrackedItemOption[],
    accountUuid: string,
    typeKey: string,
    categoryUuid: string,
    selectedValue: string,
): MonthlyTransactionSheetTrackedItemOption[] {
    if (typeKey === '' || typeKey === transferTypeKey) {
        return options.filter((option) => option.value === selectedValue);
    }

    const selectedOption =
        options.find((option) => option.value === selectedValue) ?? null;
    const matchingOptions = options.filter((option) =>
        trackedItemMatchesContext(option, accountUuid, typeKey, categoryUuid),
    );

    if (
        selectedOption &&
        !matchingOptions.some((option) => option.value === selectedOption.value)
    ) {
        return [selectedOption, ...matchingOptions];
    }

    return matchingOptions;
}

function trackedItemMatchesContext(
    option: MonthlyTransactionSheetTrackedItemOption,
    accountUuid: string,
    typeKey: string,
    categoryUuid: string,
): boolean {
    if (typeKey === '' || typeKey === transferTypeKey) {
        return false;
    }

    const groupKeys = option.group_keys ?? [];
    const categoryUuids = option.category_uuids ?? [];
    const categoryContextUuids = resolveCategoryContextUuids(categoryUuid);
    const contributorUserIds =
        resolveAccountTrackedItemContributorUserIds(accountUuid);

    if (
        contributorUserIds.length > 0 &&
        !contributorUserIds.includes(option.owner_user_id ?? -1)
    ) {
        return false;
    }

    if (categoryUuids.length > 0) {
        return categoryContextUuids.some((uuid) =>
            categoryUuids.includes(uuid),
        );
    }

    if (groupKeys.length > 0) {
        return groupKeys.includes(typeKey);
    }

    return false;
}

function resolveCategoryContextUuids(categoryUuid: string): string[] {
    if (categoryUuid === '') {
        return [];
    }

    const accountUuid =
        editingInlineUuid.value === null
            ? inlineForm.account_uuid
            : editForm.account_uuid;
    const category = (
        accountUuid === ''
            ? []
            : (sheet.value.editor.categories[accountUuid] ?? [])
    ).find((option) => option.value === categoryUuid);

    if (!category) {
        return [categoryUuid];
    }

    return [categoryUuid, ...category.ancestor_uuids];
}

function ensureCategoryMatchesAccountContext(
    accountUuid: string,
    form: typeof inlineForm | typeof editForm,
): void {
    const mutableForm = form as {
        category_uuid: string;
        clearErrors: (...fields: string[]) => void;
    };

    if (mutableForm.category_uuid === '') {
        return;
    }

    const categories = filterEditorCategoriesByAccount(
        accountUuid,
        form.type_key,
    );

    if (
        categories.some(
            (category) => category.value === mutableForm.category_uuid,
        )
    ) {
        return;
    }

    mutableForm.category_uuid = '';
    mutableForm.clearErrors('category_uuid');
}

function ensureScopeMatchesAccountContext(
    accountUuid: string,
    form: typeof inlineForm | typeof editForm,
): void {
    const mutableForm = form as {
        scope_uuid: string;
        clearErrors: (...fields: string[]) => void;
    };

    if (mutableForm.scope_uuid === '') {
        return;
    }

    const scopes = filterEditorScopesByAccount(accountUuid);

    if (scopes.some((scope) => scope.value === mutableForm.scope_uuid)) {
        return;
    }

    mutableForm.scope_uuid = '';
    mutableForm.clearErrors('scope_uuid');
}

function pushTrackedItemOption(
    option: MonthlyTransactionSheetTrackedItemOption,
): void {
    const alreadyExists = sheet.value.editor.tracked_items.some(
        (item) => item.value === option.value,
    );

    if (alreadyExists) {
        return;
    }

    sheet.value.editor.tracked_items = [
        ...sheet.value.editor.tracked_items.filter(
            (item) => item.value !== option.source_uuid,
        ),
        option,
    ].sort((first, second) => first.label.localeCompare(second.label, 'it'));
}

async function createTrackedItemFromContext(
    draft: ReferenceDraft,
    accountUuid: string,
    typeKey: string,
    categoryUuid: string,
): Promise<MonthlyTransactionSheetTrackedItemOption> {
    const response = await fetchWithNotifications(
        storeTrackedItemOption.url(),
        {
            notification: 'Riferimento creato correttamente.',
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
                account_uuid: accountUuid,
                category_uuid: categoryUuid,
                type_key: typeKey,
            }),
        },
    );

    if (!response.ok) {
        const payload = await response.json().catch(() => null);
        const slugError = Array.isArray(payload?.errors?.slug)
            ? payload.errors.slug[0]
            : null;
        const firstError = payload?.errors
            ? Object.values(payload.errors)[0]
            : null;

        throw new Error(
            typeof slugError === 'string'
                ? slugError
                : Array.isArray(firstError)
                  ? firstError[0]
                  : t('transactions.form.errors.createTrackedItemFailed'),
        );
    }

    const payload = await response.json();

    return payload.item as MonthlyTransactionSheetTrackedItemOption;
}

async function handleCreateInlineTrackedItem(
    draft: ReferenceDraft,
): Promise<boolean> {
    if (inlineForm.type_key === '' || inlineForm.type_key === transferTypeKey) {
        inlineForm.setError(
            'tracked_item_uuid',
            t('transactions.form.errors.invalidTypeForTrackedItem'),
        );

        return false;
    }

    creatingInlineTrackedItem.value = true;

    const context = [
        inlineForm.account_uuid,
        inlineForm.type_key,
        inlineForm.category_uuid,
    ].join(':');

    try {
        const option = await createTrackedItemFromContext(
            draft,
            inlineForm.account_uuid,
            inlineForm.type_key,
            inlineForm.category_uuid,
        );

        if (
            context !==
            [
                inlineForm.account_uuid,
                inlineForm.type_key,
                inlineForm.category_uuid,
            ].join(':')
        ) {
            return false;
        }

        pushTrackedItemOption(option);
        inlineReferenceValue.value = `tracked_item:${option.value}`;

        return true;
    } catch (error) {
        inlineForm.setError(
            'tracked_item_uuid',
            error instanceof Error
                ? error.message
                : t('transactions.form.errors.createTrackedItemFailed'),
        );

        return false;
    } finally {
        creatingInlineTrackedItem.value = false;
    }
}

async function handleCreateEditTrackedItem(
    draft: ReferenceDraft,
): Promise<boolean> {
    if (editForm.type_key === '' || editForm.type_key === transferTypeKey) {
        editForm.setError(
            'tracked_item_uuid',
            t('transactions.form.errors.invalidTypeForTrackedItem'),
        );

        return false;
    }

    creatingEditTrackedItem.value = true;

    const context = [
        editForm.account_uuid,
        editForm.type_key,
        editForm.category_uuid,
    ].join(':');

    try {
        const option = await createTrackedItemFromContext(
            draft,
            editForm.account_uuid,
            editForm.type_key,
            editForm.category_uuid,
        );

        if (
            context !==
            [
                editForm.account_uuid,
                editForm.type_key,
                editForm.category_uuid,
            ].join(':')
        ) {
            return false;
        }

        pushTrackedItemOption(option);
        editReferenceValue.value = `tracked_item:${option.value}`;

        return true;
    } catch (error) {
        editForm.setError(
            'tracked_item_uuid',
            error instanceof Error
                ? error.message
                : t('transactions.form.errors.createTrackedItemFailed'),
        );

        return false;
    } finally {
        creatingEditTrackedItem.value = false;
    }
}

function normalizeInlineAmount(): number | null {
    const parsedAmount = Number(inlineForm.amount);

    if (!Number.isFinite(parsedAmount) || parsedAmount <= 0) {
        inlineForm.setError(
            'amount',
            t('transactions.form.errors.amountMustBePositive'),
        );

        return null;
    }

    inlineForm.amount = String(parsedAmount);
    inlineForm.clearErrors('amount');

    return parsedAmount;
}

function normalizeInlineDesiredBalance(): number | null {
    const parsedBalance = Number(inlineForm.desired_balance);

    if (!Number.isFinite(parsedBalance)) {
        inlineForm.setError(
            'desired_balance',
            t('transactions.form.errors.desiredBalanceRequired'),
        );

        return null;
    }

    inlineForm.desired_balance = String(parsedBalance);
    inlineForm.clearErrors('desired_balance');

    return parsedBalance;
}

async function refreshInlineBalanceAdjustmentPreview(): Promise<void> {
    if (
        !isInlineBalanceAdjustment.value ||
        inlineForm.account_uuid === '' ||
        inlineForm.transaction_date === '' ||
        inlineForm.desired_balance === ''
    ) {
        inlineBalanceAdjustmentPreview.value = null;

        return;
    }

    const desiredBalance = Number(inlineForm.desired_balance);

    if (!Number.isFinite(desiredBalance)) {
        inlineBalanceAdjustmentPreview.value = null;

        return;
    }

    inlineBalanceAdjustmentLoading.value = true;

    try {
        const response = await fetchWithNotifications(
            `/transactions/${props.year}/${Number(inlineForm.transaction_date.slice(5, 7)) || props.month}/balance-adjustment-preview`,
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
                    account_uuid: inlineForm.account_uuid,
                    transaction_day: Number(
                        inlineForm.transaction_date.slice(8, 10),
                    ),
                    desired_balance: desiredBalance,
                }),
            },
        );

        const payload = await response.json().catch(() => null);

        if (!response.ok) {
            inlineBalanceAdjustmentPreview.value = null;
            inlineForm.clearErrors(
                'account_uuid',
                'transaction_day',
                'desired_balance',
            );

            Object.entries(payload?.errors ?? {}).forEach(
                ([field, messages]) => {
                    const firstMessage = Array.isArray(messages)
                        ? messages[0]
                        : messages;

                    if (typeof firstMessage === 'string') {
                        inlineForm.setError(
                            field as
                                | 'account_uuid'
                                | 'transaction_day'
                                | 'desired_balance',
                            firstMessage,
                        );
                    }
                },
            );

            return;
        }

        inlineBalanceAdjustmentPreview.value = {
            theoretical_balance_raw: Number(
                payload?.theoretical_balance_raw ?? 0,
            ),
            desired_balance_raw: Number(
                payload?.desired_balance_raw ?? desiredBalance,
            ),
            adjustment_amount_raw: Number(payload?.adjustment_amount_raw ?? 0),
            direction: String(payload?.direction ?? 'expense'),
        };
        inlineForm.clearErrors(
            'account_uuid',
            'transaction_day',
            'desired_balance',
        );
    } finally {
        inlineBalanceAdjustmentLoading.value = false;
    }
}

async function refreshInlineBalanceAdjustmentCurrentBalance(): Promise<void> {
    if (
        !isInlineBalanceAdjustment.value ||
        inlineForm.account_uuid === '' ||
        inlineForm.transaction_date === ''
    ) {
        inlineBalanceAdjustmentCurrentBalanceRaw.value = null;

        return;
    }

    inlineBalanceAdjustmentCurrentBalanceLoading.value = true;

    try {
        const response = await fetchWithNotifications(
            `/transactions/${props.year}/${Number(inlineForm.transaction_date.slice(5, 7)) || props.month}/balance-adjustment-preview`,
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
                    account_uuid: inlineForm.account_uuid,
                    transaction_day: Number(
                        inlineForm.transaction_date.slice(8, 10),
                    ),
                    desired_balance: 0,
                }),
            },
        );

        const payload = await response.json().catch(() => null);

        if (!response.ok) {
            inlineBalanceAdjustmentCurrentBalanceRaw.value = null;

            return;
        }

        inlineBalanceAdjustmentCurrentBalanceRaw.value = Number(
            payload?.theoretical_balance_raw ?? 0,
        );
    } finally {
        inlineBalanceAdjustmentCurrentBalanceLoading.value = false;
    }
}

async function refreshInlineExchangePreview(): Promise<void> {
    await refreshExchangePreviewForForm(
        inlineForm,
        inlineExchangePreview,
        inlineExchangePreviewError,
        inlineExchangePreviewLoading,
        {
            isTransfer: isInlineTransfer.value,
            isMove: false,
        },
        (field, message) => {
            if (field !== 'transaction_date') {
                inlineForm.setError(field, message);
            }
        },
        () => inlineForm.clearErrors('transaction_day'),
    );
}

function normalizeEditAmount(): number | null {
    const parsedAmount = Number(editForm.amount);

    if (!Number.isFinite(parsedAmount) || parsedAmount <= 0) {
        editForm.setError(
            'amount',
            t('transactions.form.errors.amountMustBePositive'),
        );

        return null;
    }

    editForm.amount = String(parsedAmount);
    editForm.clearErrors('amount');

    return parsedAmount;
}

async function refreshEditExchangePreview(): Promise<void> {
    await refreshExchangePreviewForForm(
        editForm,
        editExchangePreview,
        editExchangePreviewError,
        editExchangePreviewLoading,
        {
            isTransfer: isEditTransfer.value,
            isMove: isEditMove.value,
        },
        (field, message) => editForm.setError(field, message),
        () => editForm.clearErrors('transaction_date'),
    );
}

function formatPercent(value: number): string {
    return `${new Intl.NumberFormat(locale.value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 1,
    }).format(value)}%`;
}

function progressWidth(value: number): string {
    return `${Math.min(value, 100)}%`;
}

function getAmountTone(value: number): string {
    if (Math.abs(value) < 0.01) {
        return 'text-slate-700 dark:text-slate-200';
    }

    return value >= 0
        ? 'text-emerald-700 dark:text-emerald-300'
        : 'text-rose-700 dark:text-rose-300';
}

function groupBadgeTone(groupKey: string | null | undefined): string {
    return (
        {
            income: 'bg-emerald-500/12 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
            expense:
                'bg-slate-200/80 text-slate-700 dark:bg-slate-800 dark:text-slate-200',
            bill: 'bg-cyan-500/12 text-cyan-700 dark:bg-cyan-500/15 dark:text-cyan-300',
            debt: 'bg-rose-500/12 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
            saving: 'bg-violet-500/12 text-violet-700 dark:bg-violet-500/15 dark:text-violet-300',
            tax: 'bg-amber-500/12 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
            investment:
                'bg-indigo-500/12 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300',
            transfer:
                'bg-sky-500/12 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
        }[groupKey ?? ''] ??
        'bg-slate-200/80 text-slate-700 dark:bg-slate-800 dark:text-slate-200'
    );
}

function groupPanelTone(groupKey: string | null | undefined): string {
    return (
        {
            income: 'border-emerald-200/80 bg-emerald-50/70 dark:border-emerald-500/25 dark:bg-emerald-500/8',
            expense:
                'border-slate-200/80 bg-slate-50/80 dark:border-white/10 dark:bg-slate-900/70',
            bill: 'border-cyan-200/80 bg-cyan-50/70 dark:border-cyan-500/25 dark:bg-cyan-500/8',
            debt: 'border-rose-200/80 bg-rose-50/70 dark:border-rose-500/25 dark:bg-rose-500/8',
            saving: 'border-violet-200/80 bg-violet-50/70 dark:border-violet-500/25 dark:bg-violet-500/8',
            tax: 'border-amber-200/80 bg-amber-50/70 dark:border-amber-500/25 dark:bg-amber-500/8',
            investment:
                'border-indigo-200/80 bg-indigo-50/70 dark:border-indigo-500/25 dark:bg-indigo-500/8',
            transfer:
                'border-sky-200/80 bg-sky-50/70 dark:border-sky-500/25 dark:bg-sky-500/8',
        }[groupKey ?? ''] ??
        'border-slate-200/80 bg-slate-50/80 dark:border-white/10 dark:bg-slate-900/70'
    );
}

function groupProgressTone(groupKey: string | null | undefined): string {
    return (
        {
            income: 'bg-emerald-500',
            expense: 'bg-slate-700 dark:bg-slate-300',
            bill: 'bg-cyan-500',
            debt: 'bg-rose-500',
            saving: 'bg-violet-500',
            tax: 'bg-amber-500',
            investment: 'bg-indigo-500',
            transfer: 'bg-sky-500',
        }[groupKey ?? ''] ?? 'bg-slate-700 dark:bg-slate-300'
    );
}

function groupGlowTone(groupKey: string | null | undefined): string {
    return (
        {
            income: 'bg-[radial-gradient(circle_at_top_right,rgba(16,185,129,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(16,185,129,0.14),transparent_52%)]',
            expense:
                'bg-[radial-gradient(circle_at_top_right,rgba(100,116,139,0.14),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(148,163,184,0.10),transparent_52%)]',
            bill: 'bg-[radial-gradient(circle_at_top_right,rgba(6,182,212,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(6,182,212,0.14),transparent_52%)]',
            debt: 'bg-[radial-gradient(circle_at_top_right,rgba(244,63,94,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(244,63,94,0.14),transparent_52%)]',
            saving: 'bg-[radial-gradient(circle_at_top_right,rgba(139,92,246,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(139,92,246,0.14),transparent_52%)]',
            tax: 'bg-[radial-gradient(circle_at_top_right,rgba(245,158,11,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(245,158,11,0.14),transparent_52%)]',
            investment:
                'bg-[radial-gradient(circle_at_top_right,rgba(99,102,241,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(99,102,241,0.14),transparent_52%)]',
            transfer:
                'bg-[radial-gradient(circle_at_top_right,rgba(14,165,233,0.16),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(14,165,233,0.14),transparent_52%)]',
        }[groupKey ?? ''] ??
        'bg-[radial-gradient(circle_at_top_right,rgba(148,163,184,0.12),transparent_52%)] dark:bg-[radial-gradient(circle_at_top_right,rgba(148,163,184,0.08),transparent_52%)]'
    );
}

function fieldClass(errors: Record<string, string>, field: string): string {
    return cn(
        'h-10 rounded-xl bg-white dark:bg-slate-950/60',
        errors[field]
            ? 'border-rose-300 ring-1 ring-rose-200 dark:border-rose-500/40 dark:ring-rose-500/20'
            : 'border-sky-200 dark:border-sky-500/20',
    );
}

function inlineFieldClass(field: string): string {
    return fieldClass(inlineForm.errors, field);
}

function editFieldClass(field: string): string {
    return fieldClass(editForm.errors, field);
}

function resolveDefaultInlineDay(): string {
    if (
        sheet.value.period.year === currentCalendarYear &&
        sheet.value.period.month === currentCalendarMonth
    ) {
        return String(new Date().getDate());
    }

    return '1';
}

function validateInlineDay(): boolean {
    if (!transactionCalendarDate(inlineForm.transaction_date, props.year)) {
        inlineForm.setError(
            'transaction_day',
            t('transactions.form.calendar.fixedYear', { year: props.year }),
        );

        return false;
    }

    const day = Number(inlineForm.transaction_date.slice(8, 10));

    if (
        !Number.isInteger(day) ||
        day < inlineDayRange.value.min ||
        day > inlineDayRange.value.max
    ) {
        inlineForm.setError(
            'transaction_day',
            t('transactions.form.errors.dayRange', {
                min: inlineDayRange.value.min,
                max: inlineDayRange.value.max,
            }),
        );

        return false;
    }

    inlineForm.clearErrors('transaction_day');

    return true;
}

function validateInlineTransfer(): boolean {
    if (!isInlineTransfer.value) {
        inlineForm.clearErrors('destination_account_uuid');

        return true;
    }

    if (inlineForm.destination_account_uuid === '') {
        inlineForm.setError(
            'destination_account_uuid',
            t('transactions.form.errors.destinationAccountRequired'),
        );

        return false;
    }

    if (inlineForm.destination_account_uuid === inlineForm.account_uuid) {
        inlineForm.setError(
            'destination_account_uuid',
            t('transactions.form.errors.destinationAccountDifferent'),
        );

        return false;
    }

    inlineForm.clearErrors('destination_account_uuid');

    return true;
}

function validateEditDay(): boolean {
    if (isEditMove.value) {
        if (editForm.transaction_date === '') {
            editForm.setError(
                'transaction_date',
                t('transactions.form.labels.moveDate'),
            );

            return false;
        }

        if (!isMoveDateYearAllowed(editForm.transaction_date)) {
            editForm.setError(
                'transaction_date',
                t('transactions.form.errors.moveYearUnavailable'),
            );

            return false;
        }

        editForm.clearErrors('transaction_date');

        return true;
    }

    if (!transactionCalendarDate(editForm.transaction_date, props.year)) {
        editForm.setError(
            'transaction_date',
            t('transactions.form.calendar.fixedYear', { year: props.year }),
        );

        return false;
    }

    const day = Number(editForm.transaction_date.slice(8, 10));

    if (
        !Number.isInteger(day) ||
        day < editDayRange.value.min ||
        day > editDayRange.value.max
    ) {
        editForm.setError(
            'transaction_day',
            t('transactions.form.errors.dayRange', {
                min: editDayRange.value.min,
                max: editDayRange.value.max,
            }),
        );

        return false;
    }

    editForm.clearErrors('transaction_day');

    return true;
}

function validateEditTransfer(): boolean {
    if (!isEditTransfer.value) {
        editForm.clearErrors('destination_account_uuid');

        return true;
    }

    if (editForm.destination_account_uuid === '') {
        editForm.setError(
            'destination_account_uuid',
            t('transactions.form.errors.destinationAccountRequired'),
        );

        return false;
    }

    if (editForm.destination_account_uuid === editForm.account_uuid) {
        editForm.setError(
            'destination_account_uuid',
            t('transactions.form.errors.destinationAccountDifferent'),
        );

        return false;
    }

    editForm.clearErrors('destination_account_uuid');

    return true;
}

function resetInlineEntry(): void {
    const defaults = {
        transaction_date: `${props.year}-${String(props.month).padStart(2, '0')}-${String(resolveDefaultInlineDay()).padStart(2, '0')}`,
        transaction_day: resolveDefaultInlineDay(),
        type_key: '',
        category_uuid: '',
        destination_account_uuid: '',
        amount: '',
        desired_balance: '',
        description: '',
        account_uuid: resolveDefaultEditorAccountUuid(),
        scope_uuid: '',
        tracked_item_uuid: '',
        is_shared_expense: false,
        shared_expense_counterparty_uuid: '',
        shared_expense_paid_by: 'self' as 'self' | 'counterparty',
        shared_expense_my_share: '',
        shared_expense_counterparty_share: '',
        shared_expense_custom_split: false,
    };

    inlineForm.defaults(defaults);
    inlineForm.reset();
    inlineForm.clearErrors();
    resetInlineExchangePreview();
}

function resolveDefaultEditorAccountUuid(): string {
    const defaultAccountUuid = sheet.value.editor.default_account_uuid;

    if (
        defaultAccountUuid &&
        sheet.value.editor.accounts.some(
            (account) => account.value === defaultAccountUuid,
        )
    ) {
        return defaultAccountUuid;
    }

    return sheet.value.editor.accounts[0]?.value ?? '';
}

function focusInlineRow(): void {
    nextTick(() => {
        inlineDateInput.value?.focus();
    });
}

function triggerRowFeedback(
    transactionUuid: string,
    type: 'create' | 'highlight' | 'update',
): void {
    if (rowFeedbackTimeout) {
        clearTimeout(rowFeedbackTimeout);
        rowFeedbackTimeout = null;
    }

    rowFeedback.value = {
        transactionUuid,
        type,
    };

    rowFeedbackTimeout = setTimeout(() => {
        if (rowFeedback.value?.transactionUuid === transactionUuid) {
            rowFeedback.value = null;
        }

        rowFeedbackTimeout = null;
    }, 2200);
}

function transactionFeedbackClass(transactionUuid: string): string {
    if (removingTransactionUuid.value === transactionUuid) {
        return 'bg-rose-50/80 opacity-0 transition-all duration-500 dark:bg-rose-500/8';
    }

    if (rowFeedback.value?.transactionUuid !== transactionUuid) {
        return '';
    }

    if (rowFeedback.value.type === 'highlight') {
        return 'bg-amber-50/85 ring-1 ring-amber-200 transition-colors duration-700 motion-reduce:transition-none dark:bg-amber-500/10 dark:ring-amber-500/25';
    }

    return rowFeedback.value.type === 'create'
        ? 'bg-emerald-50/85 ring-1 ring-emerald-200 transition-all duration-700 dark:bg-emerald-500/10 dark:ring-emerald-500/25'
        : 'bg-sky-50/85 ring-1 ring-sky-200 transition-all duration-700 dark:bg-sky-500/10 dark:ring-sky-500/25';
}

function compareTransactionsForDisplay(
    left: MonthlyTransactionSheetTransaction,
    right: MonthlyTransactionSheetTransaction,
): number {
    const dateComparison = String(left.date ?? '').localeCompare(
        String(right.date ?? ''),
    );

    if (dateComparison !== 0) {
        return dateSortDirection.value === 'asc'
            ? dateComparison
            : -dateComparison;
    }

    const weight = (
        transaction: MonthlyTransactionSheetTransaction,
    ): number => {
        if (transaction.is_opening_balance) {
            return 0;
        }

        if (transaction.is_projected_recurring) {
            return 2;
        }

        return 1;
    };

    const weightComparison = weight(left) - weight(right);

    if (weightComparison !== 0) {
        return weightComparison;
    }

    return left.uuid.localeCompare(right.uuid);
}

function recurringTransactionHelper(
    transaction: MonthlyTransactionSheetTransaction,
): string | null {
    if (transaction.is_credit_debt_transaction) {
        return t('transactions.sheet.grid.fromCreditDebt');
    }

    if (transaction.is_recurring_transaction) {
        return t('transactions.sheet.grid.fromRecurring');
    }

    return null;
}

function sourceTransactionLinkLabel(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return transaction.recurring_entry_show_url
        ? t('transactions.sheet.grid.recurringLink')
        : t('transactions.sheet.grid.creditDebtLink');
}

function creditCardCycleHelper(
    transaction: MonthlyTransactionSheetTransaction,
): string | null {
    if (!transaction.credit_card_payment_due_date) {
        return null;
    }

    return t(
        transaction.kind === 'refund'
            ? 'transactions.sheet.grid.creditCardRefundCycleHint'
            : 'transactions.sheet.grid.creditCardChargeCycleHint',
        {
            date: formatDateLong(transaction.credit_card_payment_due_date),
        },
    );
}

function transactionRowToneClass(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return transactionTones[rowCategory(transaction)].row;
}

function transactionAccentClass(
    transaction: MonthlyTransactionSheetTransaction,
): string {
    return `border-l-4 ${transactionTones[rowCategory(transaction)].accent}`;
}

function handleYearSelection(value: unknown): void {
    const year = Number(value);

    if (!Number.isInteger(year)) {
        return;
    }

    router.get(
        transactionsRoute.url(
            {
                year,
                month: sheet.value.filters.month,
            },
            { query: filterQuery() },
        ),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        },
    );
}

function handleMonthSelection(value: unknown): void {
    const month = Number(value);

    if (!Number.isInteger(month) || month < 1 || month > 12) {
        return;
    }

    router.get(
        transactionsRoute.url(
            {
                year: sheet.value.filters.year,
                month,
            },
            { query: filterQuery() },
        ),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        },
    );
}

function resetFilters(): void {
    selectedDay.value = '';
    showShared.value = true;
    showDeleted.value = false;
    showIncome.value = true;
    showExpenses.value = true;
    showRefunded.value = false;
    showRecurring.value = true;
    showOpeningBalances.value = true;
    transactionSearch.value = '';
    selectedMacrogroup.value = 'all';
    selectedCategory.value = 'all';
    selectedAccount.value = 'all';
}

function toggleDateSort(): void {
    dateSortDirection.value =
        dateSortDirection.value === 'asc' ? 'desc' : 'asc';
}

function openCreate(): void {
    activeTemplate.value = null;

    if (!canEdit.value) {
        return;
    }

    if (
        typeof window !== 'undefined' &&
        window.matchMedia('(min-width: 1280px)').matches
    ) {
        editingInlineUuid.value = null;
        resetInlineEntry();
        focusInlineRow();

        return;
    }

    sharedManagement.value = false;
    editingTransaction.value = null;
    formOpen.value = true;
}

function handleMobilePrimaryAction(event: Event): void {
    const customEvent = event as CustomEvent<{ kind?: string }>;

    if (customEvent.detail?.kind !== 'transaction') {
        return;
    }

    customEvent.preventDefault();
    openCreate();
}

function consumeCreateTransactionQuery(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    const url = new URL(window.location.href);

    if (url.searchParams.get('create') !== '1') {
        return false;
    }

    url.searchParams.delete('create');
    url.searchParams.delete('template');
    window.history.replaceState(window.history.state, '', url);

    return true;
}

function openEdit(transaction: MonthlyTransactionSheetTransaction): void {
    activeTemplate.value = null;

    if (!canEdit.value || !transaction.can_edit) {
        return;
    }

    sharedManagement.value = false;
    editingTransaction.value = transaction;
    formOpen.value = true;
}

function startInlineEdit(
    transaction: MonthlyTransactionSheetTransaction,
): void {
    if (!canEdit.value || !transaction.can_edit) {
        return;
    }

    editingInlineUuid.value = transaction.uuid;
    const transactionDateParts = parseIsoDateParts(transaction.date);
    editForm.defaults({
        transaction_day: extractDayFromDate(transaction.date),
        target_month: transactionDateParts
            ? String(transactionDateParts.month)
            : String(sheet.value.period.month),
        transaction_date: transaction.date ?? '',
        type_key: transaction.type_key ?? '',
        category_uuid: transaction.is_transfer
            ? ''
            : transaction.category_uuid
              ? String(transaction.category_uuid)
              : '',
        destination_account_uuid: transaction.related_account_uuid
            ? String(transaction.related_account_uuid)
            : '',
        amount:
            transaction.amount_value_raw !== null
                ? String(transaction.amount_value_raw)
                : '',
        description: transaction.description ?? '',
        account_uuid: transaction.account_uuid
            ? String(transaction.account_uuid)
            : '',
        scope_uuid: transaction.scope_uuid
            ? String(transaction.scope_uuid)
            : '',
        tracked_item_uuid: transaction.is_transfer
            ? ''
            : transaction.tracked_item_uuid
              ? String(transaction.tracked_item_uuid)
              : '',
        is_shared_expense:
            transaction.shared_expense_counterparty_uuid !== null &&
            transaction.shared_expense_counterparty_uuid !== undefined,
        shared_expense_counterparty_uuid:
            transaction.shared_expense_counterparty_uuid ?? '',
        shared_expense_paid_by: transaction.shared_expense_paid_by ?? 'self',
        shared_expense_my_share: transaction.shared_expense_my_share ?? '',
        shared_expense_counterparty_share:
            transaction.shared_expense_counterparty_share ?? '',
        shared_expense_custom_split: false,
    });
    editForm.reset();
    editForm.clearErrors();
    resetEditExchangePreview();
}

function cancelInlineEdit(): void {
    editingInlineUuid.value = null;
    editForm.reset();
    editForm.clearErrors();
    resetEditExchangePreview();
}

function requestDelete(transaction: MonthlyTransactionSheetTransaction): void {
    if (!canEdit.value || !transaction.can_delete) {
        return;
    }

    deletingTransaction.value = transaction;
}

// Submitting the dialog is the confirmation the backend asks for.
const paymentProblemForm = useForm<Record<string, boolean>>({
    confirm_rectification: true,
});
const paymentProblemTransaction =
    ref<MonthlyTransactionSheetTransaction | null>(null);
function reportPaymentProblem(
    transaction: MonthlyTransactionSheetTransaction,
): void {
    if (
        !transaction.can_report_payment_problem ||
        paymentProblemForm.processing
    ) {
        return;
    }

    paymentProblemForm.clearErrors();
    paymentProblemTransaction.value = transaction;
}
function closePaymentProblem(): void {
    if (paymentProblemForm.processing) {
        return;
    }

    paymentProblemTransaction.value = null;
    paymentProblemForm.clearErrors();
}
const paymentConfirmationForm = useForm<Record<string, string>>({});
const paymentConfirmationTransaction =
    ref<MonthlyTransactionSheetTransaction | null>(null);
const undoRefundForm = useForm<Record<string, string>>({});
const undoRefundTransaction = ref<MonthlyTransactionSheetTransaction | null>(
    null,
);

function verifyAutomaticPayment(
    transaction: MonthlyTransactionSheetTransaction,
): void {
    if (
        !canEdit.value ||
        !transaction.can_confirm_payment ||
        paymentConfirmationForm.processing
    ) {
        return;
    }

    paymentConfirmationForm.clearErrors();
    paymentConfirmationTransaction.value = transaction;
}
function closePaymentConfirmation(): void {
    if (!paymentConfirmationForm.processing) {
        paymentConfirmationTransaction.value = null;
    }
}
function confirmPaymentRegistration(): void {
    if (
        !paymentConfirmationTransaction.value ||
        paymentConfirmationForm.processing
    ) {
        return;
    }

    paymentConfirmationForm.post(
        confirmAutomaticPayment.url(paymentConfirmationTransaction.value.uuid),
        {
            preserveScroll: true,
            onSuccess: () => {
                paymentConfirmationTransaction.value = null;
            },
        },
    );
}
function confirmUndoRefund(): void {
    if (!undoRefundTransaction.value || undoRefundForm.processing) {
        return;
    }

    undoRefundForm.delete(
        undoTransactionRefund.url({
            year: props.year,
            month: props.month,
            transaction: undoRefundTransaction.value.uuid,
        }),
        {
            preserveScroll: true,
            onSuccess: () => {
                undoRefundTransaction.value = null;
            },
        },
    );
}
function handleRowAction(
    action: string,
    transaction: MonthlyTransactionSheetTransaction,
): void {
    switch (action) {
        case 'edit':
            openEdit(transaction);
            break;
        case 'restore':
            restoreTransaction(transaction.uuid);
            break;
        case 'forceDelete':
            requestForceDelete(transaction);
            break;
        case 'undoRefund':
            undoRefund(transaction);
            break;
        case 'confirmPayment':
            verifyAutomaticPayment(transaction);
            break;
        case 'paymentProblem':
            reportPaymentProblem(transaction);
            break;
        case 'refund':
            requestRefund(transaction);
            break;
        case 'delete':
            requestDelete(transaction);
            break;
        case 'audit':
            auditTransaction.value = transaction;
            break;
        case 'shared':
            openSharedManagement(transaction);
            break;
    }
}

function confirmPaymentProblem(): void {
    if (!paymentProblemTransaction.value || paymentProblemForm.processing) {
        return;
    }

    paymentProblemForm.post(
        paymentProblem.url(paymentProblemTransaction.value.uuid),
        {
            preserveScroll: true,
            onSuccess: () => {
                paymentProblemTransaction.value = null;
            },
        },
    );
}

function requestRefund(transaction: MonthlyTransactionSheetTransaction): void {
    if (!canEdit.value || !transaction.can_refund) {
        return;
    }

    refundForm.defaults({
        transaction_date: transaction.date ?? '',
    });
    refundForm.reset();
    refundForm.clearErrors();
    refundingTransaction.value = transaction;
}

function undoRefund(transaction: MonthlyTransactionSheetTransaction): void {
    if (
        !canEdit.value ||
        !transaction.can_undo_refund ||
        undoRefundForm.processing
    ) {
        return;
    }

    undoRefundForm.clearErrors();
    undoRefundTransaction.value = transaction;
}

function handleInlineEditTypeChange(
    transaction: MonthlyTransactionSheetTransaction,
    value: string,
): void {
    if (value === refundTypeKey) {
        cancelInlineEdit();
        requestRefund(transaction);

        return;
    }

    editForm.type_key = value;
}

function confirmRefund(): void {
    if (!refundingTransaction.value) {
        return;
    }

    refundForm
        .transform(() => ({
            transaction_date: refundForm.transaction_date || null,
        }))
        .post(
            `/transactions/${props.year}/${props.month}/${refundingTransaction.value.uuid}/refund`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    refundingTransaction.value = null;
                    refundForm.reset();
                    refundForm.clearErrors();
                },
            },
        );
}

function confirmDelete(): void {
    if (!deletingTransaction.value) {
        return;
    }

    const transactionUuid = deletingTransaction.value.uuid;
    removingTransactionUuid.value = transactionUuid;
    pendingMutation.value = {
        type: 'delete',
        transactionUuid,
    };
    deletingTransaction.value = null;

    window.setTimeout(() => {
        router.delete(
            `/transactions/${props.year}/${props.month}/${transactionUuid}`,
            {
                preserveScroll: true,
                onError: () => {
                    removingTransactionUuid.value = null;
                    pendingMutation.value = null;
                },
            },
        );
    }, 220);
}

watch(
    () => inlineForm.transaction_date,
    (value) => {
        inlineForm.transaction_day = value
            ? String(Number(value.slice(8, 10)))
            : '';
    },
);
watch(
    () => editForm.transaction_date,
    (value) => {
        if (!isEditMove.value) {
            editForm.transaction_day = value
                ? String(Number(value.slice(8, 10)))
                : '';
        }
    },
);

function submitInlineTransaction(): void {
    if (!canEdit.value) {
        return;
    }

    if (!validateInlineDay() || !validateInlineTransfer()) {
        return;
    }

    const normalizedAmount = isInlineBalanceAdjustment.value
        ? null
        : normalizeInlineAmount();
    const normalizedDesiredBalance = isInlineBalanceAdjustment.value
        ? normalizeInlineDesiredBalance()
        : null;

    if (
        (!isInlineBalanceAdjustment.value && normalizedAmount === null) ||
        (isInlineBalanceAdjustment.value && normalizedDesiredBalance === null)
    ) {
        return;
    }

    const payload = {
        selected_date: inlineForm.transaction_date,
        transaction_day: Number(inlineForm.transaction_date.slice(8, 10)),
        type_key: inlineForm.type_key,
        category_uuid: inlineForm.category_uuid || null,
        destination_account_uuid: inlineForm.destination_account_uuid || null,
        amount: normalizedAmount,
        desired_balance: normalizedDesiredBalance,
        description: inlineForm.description.trim() || null,
        account_uuid: inlineForm.account_uuid,
        scope_uuid: inlineForm.scope_uuid || null,
        tracked_item_uuid: inlineForm.tracked_item_uuid || null,
        is_shared_expense: inlineForm.is_shared_expense,
        shared_expense_counterparty_uuid: inlineForm.is_shared_expense
            ? inlineForm.shared_expense_counterparty_uuid || null
            : null,
        shared_expense_paid_by: inlineForm.is_shared_expense
            ? inlineForm.shared_expense_paid_by
            : null,
        shared_expense_my_share: inlineForm.is_shared_expense
            ? inlineForm.shared_expense_my_share
            : null,
        shared_expense_counterparty_share: inlineForm.is_shared_expense
            ? inlineForm.shared_expense_counterparty_share
            : null,
    };

    const preservedDay = inlineForm.transaction_day;
    const preservedAccount = inlineForm.account_uuid;

    inlineForm
        .transform(() => payload)
        .post(`/transactions/${props.year}/${props.month}`, {
            preserveScroll: true,
            onSuccess: () => {
                pendingMutation.value = { type: 'create' };
                inlineForm.defaults({
                    transaction_date: inlineForm.transaction_date,
                    transaction_day: preservedDay || resolveDefaultInlineDay(),
                    type_key: '',
                    category_uuid: '',
                    destination_account_uuid: '',
                    amount: '',
                    desired_balance: '',
                    description: '',
                    account_uuid:
                        preservedAccount || resolveDefaultEditorAccountUuid(),
                    scope_uuid: '',
                    tracked_item_uuid: '',
                    is_shared_expense: false,
                    shared_expense_counterparty_uuid: '',
                    shared_expense_paid_by: 'self' as 'self' | 'counterparty',
                    shared_expense_my_share: '',
                    shared_expense_counterparty_share: '',
                    shared_expense_custom_split: false,
                });
                inlineForm.reset();
                inlineForm.clearErrors();
                resetInlineExchangePreview();
                focusInlineRow();
            },
        });
}

function submitInlineEdit(transactionUuid: string): void {
    if (!canEdit.value || !validateEditDay() || !validateEditTransfer()) {
        return;
    }

    const transaction = sheet.value.transactions.find(
        (item) => item.uuid === transactionUuid,
    );

    if (!transaction) {
        return;
    }

    if (isEditMove.value) {
        editForm
            .transform(() => ({
                transaction_date: editForm.transaction_date,
                type_key: moveTypeKey,
            }))
            .patch(
                `/transactions/${props.year}/${props.month}/${transaction.uuid}`,
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        pendingMutation.value = {
                            type: 'update',
                            transactionUuid,
                        };
                        cancelInlineEdit();
                    },
                },
            );

        return;
    }

    const normalizedAmount = normalizeEditAmount();

    if (normalizedAmount === null) {
        return;
    }

    const payload = {
        selected_date: editForm.transaction_date,
        transaction_day: Number(editForm.transaction_date.slice(8, 10)),
        type_key: editForm.type_key,
        category_uuid: editForm.category_uuid || null,
        destination_account_uuid: editForm.destination_account_uuid || null,
        amount: normalizedAmount,
        description: editForm.description.trim() || null,
        account_uuid: editForm.account_uuid,
        scope_uuid: editForm.scope_uuid || null,
        tracked_item_uuid: editForm.tracked_item_uuid || null,
        is_shared_expense: editForm.is_shared_expense,
        shared_expense_counterparty_uuid: editForm.is_shared_expense
            ? editForm.shared_expense_counterparty_uuid || null
            : null,
        shared_expense_paid_by: editForm.is_shared_expense
            ? editForm.shared_expense_paid_by
            : null,
        shared_expense_my_share: editForm.is_shared_expense
            ? editForm.shared_expense_my_share
            : null,
        shared_expense_counterparty_share: editForm.is_shared_expense
            ? editForm.shared_expense_counterparty_share
            : null,
    };

    editForm
        .transform(() => payload)
        .patch(
            `/transactions/${props.year}/${props.month}/${transaction.uuid}`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    pendingMutation.value = {
                        type: 'update',
                        transactionUuid,
                    };
                    cancelInlineEdit();
                },
            },
        );
}

function matchesFilters(
    transaction: MonthlyTransactionSheetTransaction,
    ignoreDay = false,
): boolean {
    if (
        selectedMacrogroup.value !== 'all' &&
        transaction.type_key !== selectedMacrogroup.value
    ) {
        return false;
    }

    if (
        selectedCategory.value !== 'all' &&
        String(transaction.category_uuid) !== selectedCategory.value
    ) {
        return false;
    }

    if (
        !matchesTransactionDisplay(transaction, {
            transfer: showTransfers.value,
            day: ignoreDay ? '' : selectedDay.value,
            income: showIncome.value,
            expense: showExpenses.value,
            opening: showOpeningBalances.value,
            refunded: showRefunded.value,
            recurring: showRecurring.value,
            shared: showShared.value,
        })
    ) {
        return false;
    }

    return !(
        selectedAccount.value !== 'all' &&
        String(transaction.account_uuid) !== selectedAccount.value
    );
}

function matchesTransactionSearch(
    transaction: MonthlyTransactionSheetTransaction,
): boolean {
    const search = normalizedTransactionSearch.value;

    if (search === '') {
        return true;
    }

    return [
        transaction.description,
        transaction.detail,
        transaction.notes,
        transaction.category_label,
        transaction.category_path,
        transaction.account_label,
        transaction.related_account_label,
        transaction.scope_label,
        transaction.tracked_item_label,
        transaction.type,
        transaction.kind_label,
        transaction.direction_label,
        transaction.shared_expense_counterparty_label,
    ].some((value) =>
        String(value ?? '')
            .toLocaleLowerCase(locale.value)
            .includes(search),
    );
}

function restoreTransaction(transactionUuid: string): void {
    router.patch(
        `/transactions/${props.year}/${props.month}/${transactionUuid}/restore`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                showDeleted.value = false;
                pendingMutation.value = null;
                triggerRowFeedback(transactionUuid, 'update');
            },
        },
    );
}

function requestForceDelete(
    transaction: MonthlyTransactionSheetTransaction,
): void {
    if (!canEdit.value || !transaction.can_force_delete) {
        return;
    }

    forceDeletingTransaction.value = transaction;
}

function confirmForceDelete(): void {
    if (!forceDeletingTransaction.value) {
        return;
    }

    const transactionUuid = forceDeletingTransaction.value.uuid;
    forceDeletingTransaction.value = null;

    router.delete(
        `/transactions/${props.year}/${props.month}/${transactionUuid}/force`,
        {
            preserveScroll: true,
            onSuccess: () => {
                showDeleted.value = true;
                pendingMutation.value = null;
            },
        },
    );
}

watch(
    () => inlineForm.type_key,
    (typeKey) => {
        if (typeKey === transferTypeKey) {
            inlineForm.category_uuid = '';
            inlineForm.scope_uuid = '';
            inlineForm.tracked_item_uuid = '';
            inlineForm.clearErrors(
                'category_uuid',
                'scope_uuid',
                'tracked_item_uuid',
            );
        } else if (typeKey === balanceAdjustmentTypeKey) {
            inlineForm.category_uuid = '';
            inlineForm.destination_account_uuid = '';
            inlineForm.scope_uuid = '';
            inlineForm.tracked_item_uuid = '';
            inlineForm.amount = '';
            inlineForm.clearErrors(
                'category_uuid',
                'destination_account_uuid',
                'scope_uuid',
                'tracked_item_uuid',
                'amount',
            );
        } else {
            inlineForm.destination_account_uuid = '';
            inlineForm.clearErrors('destination_account_uuid');
        }

        if (
            inlineForm.category_uuid !== '' &&
            !inlineCategories.value.some(
                (category) => category.value === inlineForm.category_uuid,
            )
        ) {
            inlineForm.category_uuid = '';
        }

        inlineForm.clearErrors('category_uuid');
    },
);

onMounted(() => {
    if (consumeCreateTransactionQuery()) {
        if (props.transaction_template && canEdit.value) {
            activeTemplate.value = props.transaction_template;
            editingTransaction.value = null;
            formOpen.value = true;
        } else {
            openCreate();
        }
    }

    window.addEventListener(
        'app:mobile-primary-action',
        handleMobilePrimaryAction as EventListener,
    );
});

onBeforeUnmount(() => {
    window.removeEventListener(
        'app:mobile-primary-action',
        handleMobilePrimaryAction as EventListener,
    );
});

watch(
    () =>
        [
            inlineForm.type_key,
            inlineForm.account_uuid,
            inlineForm.transaction_date,
        ] as const,
    () => {
        void refreshInlineBalanceAdjustmentCurrentBalance();
        void refreshInlineBalanceAdjustmentPreview();
    },
);

watch(
    () =>
        [
            inlineForm.type_key,
            inlineForm.account_uuid,
            inlineForm.transaction_date,
            inlineForm.amount,
        ] as const,
    () => {
        void refreshInlineExchangePreview();
    },
);

watch(
    () =>
        [
            inlineForm.type_key,
            inlineForm.account_uuid,
            inlineForm.transaction_date,
            inlineForm.desired_balance,
        ] as const,
    ([, , , desiredBalance], [, , , previousDesiredBalance]) => {
        if (desiredBalance === previousDesiredBalance) {
            return;
        }

        void refreshInlineBalanceAdjustmentPreview();
    },
);

watch(
    () => [inlineForm.type_key, inlineForm.category_uuid] as const,
    ([typeKey, categoryId], [, previousCategoryId]) => {
        if (inlineForm.tracked_item_uuid === '') {
            return;
        }

        if (
            previousCategoryId === undefined ||
            trackedItemMatchesContext(
                trackedItemOptions.value.find(
                    (option) => option.value === inlineForm.tracked_item_uuid,
                ) ?? { value: '', label: '' },
                inlineForm.account_uuid,
                typeKey,
                categoryId,
            )
        ) {
            return;
        }

        inlineForm.tracked_item_uuid = '';
        inlineForm.clearErrors('tracked_item_uuid');
    },
);

watch(
    () => editForm.type_key,
    (typeKey) => {
        if (typeKey === transferTypeKey) {
            editForm.category_uuid = '';
            editForm.scope_uuid = '';
            editForm.tracked_item_uuid = '';
            editForm.clearErrors(
                'category_uuid',
                'scope_uuid',
                'tracked_item_uuid',
            );
        } else if (typeKey === moveTypeKey) {
            editForm.clearErrors(
                'category_uuid',
                'scope_uuid',
                'tracked_item_uuid',
                'amount',
                'description',
                'account_uuid',
                'destination_account_uuid',
            );
        } else {
            editForm.destination_account_uuid = '';
            editForm.clearErrors('destination_account_uuid');
        }

        if (
            editForm.category_uuid !== '' &&
            !editCategories.value.some(
                (category) => category.value === editForm.category_uuid,
            )
        ) {
            editForm.category_uuid = '';
        }

        editForm.clearErrors('category_uuid');
    },
);

watch(
    () => [editForm.type_key, editForm.category_uuid] as const,
    ([typeKey, categoryId], [, previousCategoryId]) => {
        if (editForm.tracked_item_uuid === '') {
            return;
        }

        if (
            previousCategoryId === undefined ||
            trackedItemMatchesContext(
                trackedItemOptions.value.find(
                    (option) => option.value === editForm.tracked_item_uuid,
                ) ?? { value: '', label: '' },
                editForm.account_uuid,
                typeKey,
                categoryId,
            )
        ) {
            return;
        }

        editForm.tracked_item_uuid = '';
        editForm.clearErrors('tracked_item_uuid');
    },
);

watch(
    () => editForm.transaction_date,
    (value) => {
        if (!isEditMove.value || value === '') {
            return;
        }

        const dateParts = parseIsoDateParts(value);

        if (!dateParts) {
            return;
        }

        editForm.transaction_day = String(dateParts.day);
        editForm.target_month = String(dateParts.month);
        editForm.clearErrors('transaction_date');
    },
);

watch(
    () =>
        [
            editForm.type_key,
            editForm.account_uuid,
            editForm.transaction_date,
            editForm.amount,
            editForm.transaction_date,
        ] as const,
    () => {
        void refreshEditExchangePreview();
    },
);

watch(
    () => inlineForm.account_uuid,
    () => {
        if (inlineForm.destination_account_uuid === inlineForm.account_uuid) {
            inlineForm.destination_account_uuid = '';
        }

        ensureCategoryMatchesAccountContext(
            inlineForm.account_uuid,
            inlineForm,
        );
        ensureScopeMatchesAccountContext(inlineForm.account_uuid, inlineForm);

        if (
            inlineForm.tracked_item_uuid !== '' &&
            !inlineTrackedItems.value.some(
                (option) => option.value === inlineForm.tracked_item_uuid,
            )
        ) {
            inlineForm.tracked_item_uuid = '';
            inlineForm.clearErrors('tracked_item_uuid');
        }
    },
);

watch(
    () => editForm.account_uuid,
    () => {
        if (editForm.destination_account_uuid === editForm.account_uuid) {
            editForm.destination_account_uuid = '';
        }

        ensureCategoryMatchesAccountContext(editForm.account_uuid, editForm);
        ensureScopeMatchesAccountContext(editForm.account_uuid, editForm);

        if (
            editForm.tracked_item_uuid !== '' &&
            !editTrackedItems.value.some(
                (option) => option.value === editForm.tracked_item_uuid,
            )
        ) {
            editForm.tracked_item_uuid = '';
            editForm.clearErrors('tracked_item_uuid');
        }
    },
);

resetInlineEntry();
</script>

<template>
    <Head
        :title="
            t('transactions.sheet.metaTitle', {
                month: getMonthLabel(sheet.period.month),
                year: sheet.period.year,
            })
        "
    />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="min-w-0 space-y-6 px-4 py-5 sm:px-6 lg:px-8">
            <Alert
                v-if="paymentProblemForm.errors.payment"
                variant="destructive"
            >
                <AlertTitle>{{ ui('Problema pagamento') }}</AlertTitle>
                <AlertDescription>{{
                    paymentProblemForm.errors.payment
                }}</AlertDescription>
            </Alert>
            <section
                data-onboarding="transactions.period"
                class="overflow-hidden rounded-[28px] border border-white/70 bg-[radial-gradient(circle_at_top_left,_rgba(14,165,233,0.14),_transparent_34%),radial-gradient(circle_at_top_right,_rgba(16,185,129,0.10),_transparent_28%),linear-gradient(135deg,rgba(255,255,255,0.97),rgba(248,250,252,0.94))] shadow-sm dark:border-white/10 dark:bg-[radial-gradient(circle_at_top_left,_rgba(14,165,233,0.16),_transparent_34%),radial-gradient(circle_at_top_right,_rgba(16,185,129,0.12),_transparent_28%),linear-gradient(135deg,rgba(2,6,23,0.95),rgba(15,23,42,0.9))]"
            >
                <div class="space-y-4 p-5 md:hidden">
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <Badge
                                class="rounded-full bg-sky-500/12 px-3 py-1 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300"
                            >
                                <Receipt class="mr-1 size-3.5" />
                                {{ t('transactions.sheet.badge') }}
                            </Badge>
                            <Badge
                                v-if="sheet.meta.has_budget_data"
                                class="rounded-full bg-emerald-500/12 px-3 py-1 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300"
                            >
                                <Calendar class="mr-1 size-3.5" />
                                {{ t('transactions.sheet.budgetLinked') }}
                            </Badge>
                        </div>

                        <div class="space-y-1">
                            <h1
                                class="text-2xl font-semibold tracking-tight text-slate-950 dark:text-white"
                            >
                                {{
                                    t('transactions.sheet.heading', {
                                        month: getMonthLabel(
                                            sheet.period.month,
                                        ),
                                        year: sheet.period.year,
                                    })
                                }}
                            </h1>
                            <p
                                v-if="!isHeroCollapsed"
                                class="text-sm leading-6 text-slate-600 dark:text-slate-300"
                            >
                                {{ t('transactions.sheet.description') }}
                            </p>
                        </div>

                        <Button
                            variant="outline"
                            class="h-11 w-full rounded-2xl px-4"
                            :aria-expanded="!isHeroCollapsed"
                            @click="isHeroCollapsed = !isHeroCollapsed"
                        >
                            <ChevronUp
                                v-if="!isHeroCollapsed"
                                class="mr-2 size-4"
                            />
                            <ChevronDown v-else class="mr-2 size-4" />
                            {{
                                isHeroCollapsed
                                    ? t(
                                          'transactions.sheet.actions.expandOverview',
                                      )
                                    : t(
                                          'transactions.sheet.actions.collapseOverview',
                                      )
                            }}
                        </Button>
                    </div>

                    <div
                        ref="mobilePeriodAccountSelectorElement"
                        class="flex items-center justify-between gap-2"
                    >
                        <div class="max-w-[calc(50%-0.25rem)] min-w-0 shrink-0">
                            <Select
                                :model-value="monthValue"
                                @update:model-value="handleMonthSelection"
                            >
                                <SelectTrigger
                                    class="h-10 w-auto max-w-full rounded-full border-white/70 bg-white/90 px-3 text-xs font-semibold shadow-md backdrop-blur dark:border-white/10 dark:bg-slate-950/70"
                                >
                                    <Calendar
                                        class="mr-2 size-3.5 shrink-0 text-sky-700 dark:text-sky-300"
                                    />
                                    <span class="truncate capitalize">
                                        {{ periodLabel }}
                                    </span>
                                </SelectTrigger>
                                <SelectContent class="z-[170]">
                                    <SelectItem
                                        v-for="month in 12"
                                        :key="month"
                                        :value="String(month)"
                                    >
                                        {{ getMonthLabel(month) }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div class="max-w-[calc(50%-0.25rem)] min-w-0">
                            <MobileSearchableSelect
                                v-model="selectedAccount"
                                :options="accountFilterOptions"
                                :placeholder="
                                    t('transactions.index.labels.allAccounts')
                                "
                                :search-placeholder="
                                    t(
                                        'transactions.sheet.filters.searchAccount',
                                    )
                                "
                                clearable
                                clear-value="all"
                                :mobile-title="
                                    t('transactions.sheet.filters.account')
                                "
                                trigger-class="min-h-10 rounded-full border-white/70 bg-white/90 px-3 pr-10 text-xs font-semibold shadow-md backdrop-blur dark:border-white/10 dark:bg-slate-950/70"
                            />
                        </div>
                    </div>

                    <div
                        v-if="!isHeroCollapsed"
                        class="grid gap-3 sm:grid-cols-2"
                    >
                        <div class="space-y-2">
                            <p
                                class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                            >
                                {{ t('transactions.sheet.filters.year') }}
                            </p>
                            <Select
                                :model-value="yearValue"
                                @update:model-value="handleYearSelection"
                            >
                                <SelectTrigger
                                    class="h-11 rounded-2xl border-white/70 bg-white/90 dark:border-white/10 dark:bg-slate-950/70"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent class="z-[170]">
                                    <SelectItem
                                        v-for="option in sheet.filters
                                            .available_years"
                                        :key="option.value"
                                        :value="String(option.value)"
                                    >
                                        {{ option.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div class="space-y-2 sm:col-span-2">
                            <p
                                class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                            >
                                {{
                                    t(
                                        'transactions.sheet.filters.globalMacrogroup',
                                    )
                                }}
                            </p>
                            <Select
                                :model-value="selectedMacrogroup"
                                @update:model-value="
                                    selectedMacrogroup = String($event)
                                "
                            >
                                <SelectTrigger
                                    class="h-11 rounded-2xl border-white/70 bg-white/90 dark:border-white/10 dark:bg-slate-950/70"
                                >
                                    <span
                                        class="truncate text-sm text-slate-900 dark:text-slate-100"
                                    >
                                        {{ headerMacrogroupLabel }}
                                    </span>
                                </SelectTrigger>
                                <SelectContent class="z-[170]">
                                    <SelectItem
                                        v-for="option in macrogroupFilterOptions"
                                        :key="option.value"
                                        :value="String(option.value)"
                                    >
                                        {{ option.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                </div>

                <div
                    class="hidden gap-6 p-5 md:grid lg:grid-cols-[minmax(0,1fr)_auto] lg:p-7"
                >
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <Badge
                                class="rounded-full bg-sky-500/12 px-3 py-1 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300"
                            >
                                <Receipt class="mr-1 size-3.5" />
                                {{ t('transactions.sheet.badge') }}
                            </Badge>
                            <Badge
                                v-if="sheet.meta.has_budget_data"
                                class="rounded-full bg-emerald-500/12 px-3 py-1 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300"
                            >
                                <Calendar class="mr-1 size-3.5" />
                                {{ t('transactions.sheet.budgetLinked') }}
                            </Badge>
                        </div>

                        <div class="space-y-2">
                            <h1
                                class="text-3xl font-semibold tracking-tight text-slate-950 dark:text-white"
                            >
                                {{
                                    t('transactions.sheet.heading', {
                                        month: getMonthLabel(
                                            sheet.period.month,
                                        ),
                                        year: sheet.period.year,
                                    })
                                }}
                            </h1>
                            <p
                                class="max-w-3xl text-sm leading-6 text-slate-600 dark:text-slate-300"
                            >
                                {{ t('transactions.sheet.description') }}
                            </p>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2 lg:min-w-[520px]">
                        <div class="space-y-2">
                            <p
                                class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                            >
                                {{ t('transactions.sheet.filters.year') }}
                            </p>
                            <Select
                                :model-value="yearValue"
                                @update:model-value="handleYearSelection"
                            >
                                <SelectTrigger
                                    class="h-11 rounded-2xl border-white/70 bg-white/90 dark:border-white/10 dark:bg-slate-950/70"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent class="z-[170]">
                                    <SelectItem
                                        v-for="option in sheet.filters
                                            .available_years"
                                        :key="option.value"
                                        :value="String(option.value)"
                                    >
                                        {{ option.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div class="space-y-2">
                            <p
                                class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                            >
                                {{ t('transactions.sheet.filters.month') }}
                            </p>
                            <Select
                                :model-value="monthValue"
                                @update:model-value="handleMonthSelection"
                            >
                                <SelectTrigger
                                    class="h-11 rounded-2xl border-white/70 bg-white/90 dark:border-white/10 dark:bg-slate-950/70"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent class="z-[170]">
                                    <SelectItem
                                        v-for="month in 12"
                                        :key="month"
                                        :value="String(month)"
                                    >
                                        {{ getMonthLabel(month) }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div class="space-y-2">
                            <p
                                class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                            >
                                {{
                                    t(
                                        'transactions.sheet.filters.globalMacrogroup',
                                    )
                                }}
                            </p>
                            <Select
                                :model-value="selectedMacrogroup"
                                @update:model-value="
                                    selectedMacrogroup = String($event)
                                "
                            >
                                <SelectTrigger
                                    class="h-11 rounded-2xl border-white/70 bg-white/90 dark:border-white/10 dark:bg-slate-950/70"
                                >
                                    <span
                                        class="truncate text-sm text-slate-900 dark:text-slate-100"
                                    >
                                        {{ headerMacrogroupLabel }}
                                    </span>
                                </SelectTrigger>
                                <SelectContent class="z-[170]">
                                    <SelectItem
                                        v-for="option in macrogroupFilterOptions"
                                        :key="option.value"
                                        :value="String(option.value)"
                                    >
                                        {{ option.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <Button
                            type="button"
                            variant="outline"
                            class="hidden h-11 rounded-2xl border-white/70 bg-white/90 md:inline-flex dark:border-white/10 dark:bg-slate-950/70"
                            :disabled="!canEdit"
                            data-onboarding="transactions.create"
                            @click="openCreate"
                        >
                            <Lock v-if="!canEdit" class="mr-2 size-4" />
                            <Plus v-else class="mr-2 size-4" />
                            {{
                                canEdit
                                    ? t('transactions.sheet.actions.new')
                                    : t('transactions.sheet.actions.closedYear')
                            }}
                        </Button>
                    </div>
                </div>
            </section>

            <div
                v-if="isMobilePeriodAccountSelectorOutOfView"
                class="pointer-events-none fixed inset-x-3 top-3 z-30 flex items-start justify-between gap-2 md:hidden"
            >
                <div
                    class="flex max-w-[calc(55%-0.25rem)] min-w-0 flex-col items-start gap-1.5"
                >
                    <button
                        type="button"
                        class="pointer-events-auto inline-flex w-full min-w-0 items-center gap-2 rounded-full border bg-background/95 px-3 py-2 text-xs font-semibold text-foreground shadow-md backdrop-blur transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                        :aria-label="periodLabel"
                        @click="scrollToMobilePeriodAccountSelector"
                    >
                        <Calendar class="size-3.5 shrink-0 text-primary" />
                        <span class="truncate capitalize">{{
                            periodLabel
                        }}</span>
                    </button>
                    <button
                        v-if="selectedDay"
                        type="button"
                        class="pointer-events-auto inline-flex min-h-8 max-w-full items-center gap-1.5 rounded-lg border border-sky-200 bg-sky-50/95 px-2.5 py-1 text-xs font-semibold text-sky-800 shadow-sm backdrop-blur dark:border-sky-500/30 dark:bg-sky-950/95 dark:text-sky-200"
                        :aria-label="ui('Rimuovi filtro giorno')"
                        @click="selectedDay = ''"
                    >
                        <span class="truncate">{{
                            new Date(
                                `${selectedDay}T12:00:00`,
                            ).toLocaleDateString(locale, {
                                day: 'numeric',
                                month: 'long',
                            })
                        }}</span
                        ><X class="size-3.5 shrink-0" aria-hidden="true" />
                    </button>
                </div>
                <button
                    type="button"
                    class="pointer-events-auto inline-flex max-w-[calc(50%-0.25rem)] min-w-0 items-center gap-2 rounded-full border bg-background/95 px-3 py-2 text-xs font-semibold text-foreground shadow-md backdrop-blur transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                    :aria-label="selectedAccountFilterLabel"
                    @click="scrollToMobilePeriodAccountSelector"
                >
                    <i class="size-2 shrink-0 rounded-full bg-primary" />
                    <span class="truncate">{{
                        selectedAccountFilterLabel
                    }}</span>
                </button>
            </div>

            <Alert
                v-if="periodNotice"
                class="border-sky-200 bg-sky-50 text-sky-950 dark:border-sky-500/30 dark:bg-sky-500/10 dark:text-sky-100"
            >
                <Calendar class="size-4" />
                <AlertTitle>{{
                    t('transactions.sheet.alerts.periodNotCurrent')
                }}</AlertTitle>
                <AlertDescription>
                    {{ periodNotice }}
                </AlertDescription>
            </Alert>

            <Alert
                v-if="focusMissing"
                data-transaction-focus-missing
                role="alert"
            >
                <TriangleAlert class="size-4" />
                <AlertDescription>{{
                    t('transactions.sheet.alerts.focusMissing')
                }}</AlertDescription>
            </Alert>

            <Alert
                v-if="flashSuccess"
                class="border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100"
            >
                <Receipt class="size-4" />
                <AlertTitle>{{
                    t('transactions.sheet.alerts.operationCompleted')
                }}</AlertTitle>
                <AlertDescription>
                    {{ flashSuccess }}
                </AlertDescription>
            </Alert>

            <Alert
                v-if="sheet.meta.year_is_closed"
                class="border-amber-200 bg-amber-50 text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100"
            >
                <Lock class="size-4" />
                <AlertTitle>{{
                    t('transactions.sheet.alerts.closedYear')
                }}</AlertTitle>
                <AlertDescription>
                    {{ sheet.meta.closed_year_message }}
                </AlertDescription>
            </Alert>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <Card
                    v-for="card in summaryCards"
                    :data-onboarding="
                        card.key === 'net' ? 'transactions.summary' : undefined
                    "
                    :key="card.key"
                    class="overflow-hidden border-white/70 bg-white/90 shadow-sm dark:border-white/10 dark:bg-slate-950/70"
                >
                    <CardContent class="space-y-4 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="space-y-1">
                                <p
                                    class="text-xs font-semibold tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                >
                                    {{ card.label }}
                                </p>
                                <p
                                    class="text-2xl font-semibold tracking-tight"
                                    :class="card.tone"
                                >
                                    <template v-if="card.key === 'count'">
                                        {{ card.value ?? 0 }}
                                    </template>
                                    <template v-else>
                                        <SensitiveValue
                                            variant="veil"
                                            :value="
                                                formatCurrency(
                                                    card.value ?? 0,
                                                    currency,
                                                )
                                            "
                                        />
                                    </template>
                                </p>
                            </div>
                            <div
                                class="rounded-2xl bg-slate-100 p-2.5 text-slate-600 dark:bg-slate-900 dark:text-slate-300"
                            >
                                <component :is="card.icon" class="size-4" />
                            </div>
                        </div>
                        <p
                            class="text-xs leading-5 text-slate-500 dark:text-slate-400"
                        >
                            {{ card.helper }}
                        </p>
                    </CardContent>
                </Card>
            </div>

            <Card
                class="overflow-hidden border-white/70 bg-white/90 shadow-sm dark:border-white/10 dark:bg-slate-950/70"
            >
                <CardContent class="p-4 sm:p-5">
                    <details open class="group">
                        <summary
                            class="flex min-h-10 cursor-pointer items-center justify-between gap-3 text-sm font-semibold text-foreground"
                        >
                            <span>{{
                                t('transactions.sheet.filters.typeMacrogroup')
                            }}</span
                            ><span
                                class="text-xs font-normal text-muted-foreground"
                                >{{ headerMacrogroupLabel }}
                                <span aria-hidden="true">⌄</span></span
                            >
                        </summary>
                        <div class="mt-3 grid gap-3 xl:grid-cols-3">
                            <div class="space-y-2">
                                <p
                                    class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                                >
                                    {{
                                        t(
                                            'transactions.sheet.filters.typeMacrogroup',
                                        )
                                    }}
                                </p>
                                <Select
                                    :model-value="selectedMacrogroup"
                                    @update:model-value="
                                        selectedMacrogroup = String($event)
                                    "
                                >
                                    <SelectTrigger
                                        class="h-11 rounded-2xl border-slate-200 dark:border-white/10"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent class="z-[170]">
                                        <SelectItem
                                            v-for="option in macrogroupFilterOptions"
                                            :key="option.value"
                                            :value="String(option.value)"
                                        >
                                            {{ option.label }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>

                            <div class="space-y-2">
                                <p
                                    class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                                >
                                    {{
                                        t('transactions.sheet.filters.category')
                                    }}
                                </p>
                                <SearchableSelect
                                    v-model="selectedCategory"
                                    :options="categoryFilterOptions"
                                    :placeholder="
                                        t(
                                            'transactions.index.labels.allCategories',
                                        )
                                    "
                                    :search-placeholder="
                                        t(
                                            'transactions.sheet.filters.searchCategory',
                                        )
                                    "
                                    clearable
                                    clear-value="all"
                                    trigger-class="h-11 rounded-2xl border-slate-200 dark:border-white/10"
                                />
                            </div>

                            <div class="hidden space-y-2 md:block">
                                <p
                                    class="text-xs font-semibold tracking-[0.18em] text-slate-500 uppercase dark:text-slate-400"
                                >
                                    {{
                                        t('transactions.sheet.filters.account')
                                    }}
                                </p>
                                <SearchableSelect
                                    v-model="selectedAccount"
                                    :options="accountFilterOptions"
                                    :placeholder="
                                        t(
                                            'transactions.index.labels.allAccounts',
                                        )
                                    "
                                    :search-placeholder="
                                        t(
                                            'transactions.sheet.filters.searchAccount',
                                        )
                                    "
                                    clearable
                                    clear-value="all"
                                    trigger-class="h-11 rounded-2xl border-slate-200 dark:border-white/10"
                                />
                            </div>
                        </div>
                    </details>
                </CardContent>
            </Card>

            <div
                class="transaction-workspace grid min-w-0 gap-6"
                :class="monthlySummaryOpen ? 'summary-open' : 'summary-closed'"
            >
                <Card
                    class="min-w-0 overflow-hidden border-white/70 bg-white/90 shadow-sm dark:border-white/10 dark:bg-slate-950/70"
                >
                    <CardHeader
                        data-onboarding="transactions.register"
                        class="border-b border-slate-200/70 bg-slate-50/70 px-4 py-4 sm:px-5 dark:border-white/10 dark:bg-slate-900/60"
                    >
                        <div class="flex flex-col gap-3">
                            <div class="space-y-1">
                                <CardTitle
                                    class="text-lg text-slate-950 dark:text-white"
                                >
                                    {{ t('transactions.sheet.grid.title') }}
                                </CardTitle>
                                <p
                                    class="text-sm text-slate-600 dark:text-slate-300"
                                >
                                    {{
                                        t(
                                            'transactions.sheet.grid.visibleRowsSummary',
                                            {
                                                visible: filteredSummary.count,
                                                total: totalVisibleRows,
                                            },
                                        )
                                    }}
                                </p>
                                <p
                                    v-if="canEdit"
                                    class="text-xs text-slate-500 dark:text-slate-400"
                                >
                                    {{
                                        t('transactions.sheet.grid.desktopHint')
                                    }}
                                </p>
                            </div>
                            <div
                                class="flex flex-wrap gap-2"
                                role="group"
                                :aria-label="
                                    t(
                                        'transactions.sheet.filters.displayOptions',
                                    )
                                "
                            >
                                <TransactionVisibilityToggle
                                    v-model="showIncome"
                                    category="income"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.showIncome',
                                        )
                                    "
                                />
                                <TransactionVisibilityToggle
                                    v-model="showExpenses"
                                    category="expense"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.showExpenses',
                                        )
                                    "
                                />
                                <TransactionVisibilityToggle
                                    v-model="showShared"
                                    category="shared"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.showShared',
                                        )
                                    "
                                />
                                <TransactionVisibilityToggle
                                    v-model="showRecurring"
                                    category="recurring"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.recurring',
                                        )
                                    "
                                />
                                <TransactionVisibilityToggle
                                    v-model="showRefunded"
                                    category="refunded"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.showRefunded',
                                        )
                                    "
                                />
                                <TransactionVisibilityToggle
                                    v-model="showTransfers"
                                    category="transfer"
                                    :label="ui('Trasferimenti')"
                                />
                                <TransactionVisibilityToggle
                                    v-model="showOpeningBalances"
                                    category="opening"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.showOpeningBalances',
                                        )
                                    "
                                />
                                <TransactionVisibilityToggle
                                    v-model="showDeleted"
                                    category="deleted"
                                    :label="
                                        t(
                                            'transactions.sheet.filters.showDeleted',
                                        )
                                    "
                                />
                                <Badge
                                    variant="outline"
                                    class="rounded-full border-slate-200 bg-white/80 px-3 py-1 text-slate-600 dark:border-white/10 dark:bg-slate-950/60 dark:text-slate-300"
                                >
                                    <Filter class="mr-1 size-3.5" />
                                    {{
                                        hasActiveFilters
                                            ? t(
                                                  'transactions.sheet.grid.activeFilters',
                                              )
                                            : t(
                                                  'transactions.sheet.grid.fullView',
                                              )
                                    }}
                                </Badge>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="h-auto gap-1.5 rounded-full px-2.5 py-1 text-xs text-muted-foreground"
                                    :aria-pressed="rememberFilters"
                                    @click="rememberFilters = !rememberFilters"
                                >
                                    <Bookmark
                                        class="size-3.5"
                                        :class="
                                            rememberFilters
                                                ? 'fill-current text-primary'
                                                : ''
                                        "
                                        aria-hidden="true"
                                    />
                                    {{
                                        t(
                                            rememberFilters
                                                ? 'transactions.sheet.filters.saved'
                                                : 'transactions.sheet.filters.remember',
                                        )
                                    }}
                                </Button>
                                <Button
                                    v-if="hasActiveFilters || rememberFilters"
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="h-auto rounded-full px-2.5 py-1 text-xs text-muted-foreground"
                                    @click="restoreDefaults"
                                    >{{
                                        t(
                                            'transactions.sheet.filters.restoreDefaults',
                                        )
                                    }}</Button
                                >
                                <Badge
                                    variant="outline"
                                    class="rounded-full border-slate-200 bg-white/80 px-3 py-1 text-slate-600 dark:border-white/10 dark:bg-slate-950/60 dark:text-slate-300"
                                >
                                    {{ periodLabel }}
                                </Badge>
                            </div>
                        </div>
                    </CardHeader>

                    <CardContent class="p-0">
                        <details
                            class="group/calendar border-b border-border px-4 py-3 sm:px-5"
                            :open="transactionCalendarOpen"
                            @toggle="rememberCalendarState"
                        >
                            <summary
                                class="flex min-h-11 cursor-pointer list-none flex-wrap items-center justify-between gap-2 rounded-xl border border-border bg-muted/40 px-3 py-2 text-sm font-medium transition-colors hover:bg-muted/70 focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden"
                            >
                                <span class="inline-flex items-center gap-2"
                                    ><Calendar
                                        class="size-4 text-sky-700 dark:text-sky-300"
                                    />{{ ui('Filtra per giorno') }}</span
                                >
                                <span
                                    class="inline-flex items-center gap-2 text-xs font-semibold text-primary"
                                >
                                    <span class="group-open/calendar:hidden">{{
                                        ui('Apri calendario')
                                    }}</span>
                                    <span
                                        class="hidden group-open/calendar:inline"
                                        >{{ ui('Chiudi calendario') }}</span
                                    >
                                    <ChevronDown
                                        class="size-4 transition-transform group-open/calendar:rotate-180"
                                        aria-hidden="true"
                                    />
                                </span>
                            </summary>
                            <div
                                class="mt-2 flex items-center justify-between gap-2"
                            >
                                <span class="text-sm font-semibold">{{
                                    periodLabel
                                }}</span>
                            </div>
                            <RecurringCalendarGrid
                                compact-counters
                                :calendar-weeks="transactionCalendarWeeks"
                                :weekday-labels="calendarWeekdays"
                                :selected-date="selectedDay || null"
                                :format-money="
                                    (value) => formatCurrency(value, currency)
                                "
                                :format-day-heading="calendarDayHeading"
                                :filtered-occurrences-count="
                                    (day) => day.occurrences_count
                                "
                                @select="selectCalendarDay"
                            >
                                <template #day-content="{ cell, mobile }">
                                    <div
                                        v-if="cell.isCurrentMonth"
                                        class="mt-2 flex gap-1"
                                        :class="
                                            mobile ? 'flex-col' : 'flex-wrap'
                                        "
                                    >
                                        <span
                                            v-for="badge in calendarBadges(
                                                cell.date,
                                            )"
                                            :key="badge.category"
                                            class="inline-flex min-w-0 items-center rounded-md border font-semibold tabular-nums"
                                            :class="[
                                                transactionTones[badge.category]
                                                    .badge,
                                                mobile
                                                    ? 'justify-center gap-1 px-0.5 py-1 text-[11px] leading-none'
                                                    : 'gap-1 px-1 py-0.5 text-[10px]',
                                            ]"
                                            :title="
                                                calendarLabels[badge.category]
                                            "
                                            :aria-label="`${calendarLabels[badge.category]}: ${badge.count}`"
                                        >
                                            <HandCoins
                                                v-if="
                                                    badge.category ===
                                                    'advanced'
                                                "
                                                class="size-3 shrink-0"
                                                aria-hidden="true"
                                            />
                                            <span
                                                v-if="!mobile"
                                                class="truncate"
                                                >{{
                                                    calendarLabels[
                                                        badge.category
                                                    ]
                                                }}</span
                                            ><span
                                                v-else-if="
                                                    badge.category !==
                                                    'advanced'
                                                "
                                                aria-hidden="true"
                                                class="size-1 rounded-full bg-current"
                                            ></span
                                            >{{ badge.count }}
                                        </span>
                                    </div>
                                </template>
                            </RecurringCalendarGrid>
                        </details>

                        <div
                            class="flex flex-col gap-3 border-b border-slate-200/70 px-4 py-3 sm:flex-row sm:items-center dark:border-white/10"
                        >
                            <Button
                                v-if="selectedDay"
                                type="button"
                                variant="outline"
                                class="min-h-11 shrink-0 justify-between gap-2 rounded-xl border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-500/30 dark:bg-sky-500/10 dark:text-sky-200"
                                :aria-label="ui('Rimuovi filtro giorno')"
                                @click="selectedDay = ''"
                                ><span
                                    >{{
                                        new Date(
                                            `${selectedDay}T12:00:00`,
                                        ).toLocaleDateString(locale, {
                                            day: 'numeric',
                                            month: 'long',
                                        })
                                    }}
                                    · {{ ui('Tutti i giorni') }}</span
                                ><X class="size-4" aria-hidden="true"
                            /></Button>
                            <div class="relative min-w-0 flex-1">
                                <Input
                                    v-model="transactionSearch"
                                    type="search"
                                    :placeholder="
                                        t(
                                            'transactions.sheet.filters.searchPlaceholder',
                                        )
                                    "
                                    :aria-label="
                                        t('transactions.sheet.filters.search')
                                    "
                                    class="h-10 w-full rounded-xl pr-10 pl-9"
                                />
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                class="h-10 shrink-0 rounded-xl xl:hidden"
                                :aria-label="
                                    t('transactions.sheet.grid.sortByDate', {
                                        direction:
                                            dateSortDirection === 'asc'
                                                ? t(
                                                      'transactions.sheet.grid.sortAscending',
                                                  )
                                                : t(
                                                      'transactions.sheet.grid.sortDescending',
                                                  ),
                                    })
                                "
                                @click="toggleDateSort"
                            >
                                <ArrowUp
                                    v-if="dateSortDirection === 'asc'"
                                    class="mr-2 size-4"
                                />
                                <ArrowDown v-else class="mr-2 size-4" />
                                {{ t('transactions.sheet.grid.columns.date') }}
                            </Button>
                        </div>
                        <div
                            ref="ledgerResults"
                            class="ledger-results scroll-mt-24"
                        >
                            <div class="ledger-table hidden xl:block">
                                <table
                                    class="w-full table-fixed border-collapse text-xs"
                                >
                                    <colgroup>
                                        <col style="width: 8%" />
                                        <col style="width: 14%" />
                                        <col style="width: 14%" />
                                        <col style="width: 13%" />
                                        <col style="width: 15%" />
                                        <col style="width: 16%" />
                                        <col style="width: 10%" />
                                        <col style="width: 10%" />
                                    </colgroup>
                                    <thead
                                        class="sticky top-0 z-10 bg-slate-50/95 backdrop-blur dark:bg-slate-900/95"
                                    >
                                        <tr
                                            class="border-b border-slate-200 dark:border-white/10"
                                        >
                                            <th class="px-2 py-2 text-left">
                                                <button
                                                    type="button"
                                                    class="inline-flex min-h-10 items-center gap-1 rounded-lg text-xs font-semibold tracking-wide text-slate-500 uppercase hover:text-slate-900 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:text-slate-400 dark:hover:text-white"
                                                    :aria-label="
                                                        t(
                                                            'transactions.sheet.grid.sortByDate',
                                                            {
                                                                direction:
                                                                    dateSortDirection ===
                                                                    'asc'
                                                                        ? t(
                                                                              'transactions.sheet.grid.sortAscending',
                                                                          )
                                                                        : t(
                                                                              'transactions.sheet.grid.sortDescending',
                                                                          ),
                                                            },
                                                        )
                                                    "
                                                    @click="toggleDateSort"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.grid.columns.date',
                                                        )
                                                    }}
                                                    <ArrowUp
                                                        v-if="
                                                            dateSortDirection ===
                                                            'asc'
                                                        "
                                                        class="size-3.5"
                                                    />
                                                    <ArrowDown
                                                        v-else
                                                        class="size-3.5"
                                                    />
                                                </button>
                                            </th>
                                            <th
                                                class="px-2 py-2 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.typeMacrogroup',
                                                    )
                                                }}
                                            </th>
                                            <th
                                                class="px-2 py-2 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.accountResource',
                                                    )
                                                }}
                                            </th>
                                            <th
                                                class="px-2 py-2 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.category',
                                                    )
                                                }}
                                            </th>
                                            <th
                                                class="px-2 py-2 text-right text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.amount',
                                                    )
                                                }}
                                            </th>
                                            <th
                                                class="px-2 py-2 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.detail',
                                                    )
                                                }}
                                            </th>
                                            <th
                                                data-onboarding="transactions.references"
                                                class="px-2 py-2 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.trackedItem',
                                                    )
                                                }}
                                            </th>
                                            <th
                                                class="px-2 py-2 text-right text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.columns.actions',
                                                    )
                                                }}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template
                                            v-for="transaction in displayedTransactions"
                                            :key="transaction.uuid"
                                        >
                                            <tr
                                                v-if="
                                                    editingInlineUuid ===
                                                    transaction.uuid
                                                "
                                                class="border-b border-sky-200/80 bg-sky-50/70 align-top dark:border-sky-500/20 dark:bg-sky-500/5"
                                            >
                                                <td class="px-3 py-3">
                                                    <div class="space-y-1.5">
                                                        <AppDatePicker
                                                            v-if="isEditMove"
                                                            ref="inlineDateInput"
                                                            v-model="
                                                                editForm.transaction_date
                                                            "
                                                            :min="moveDateMin"
                                                            :max="moveDateMax"
                                                            :class="
                                                                editFieldClass(
                                                                    'transaction_date',
                                                                )
                                                            "
                                                            @keydown.enter.prevent="
                                                                submitInlineEdit(
                                                                    transaction.uuid,
                                                                )
                                                            "
                                                        />
                                                        <TransactionDatePicker
                                                            v-else
                                                            v-model="
                                                                editForm.transaction_date
                                                            "
                                                            class="w-28"
                                                            :fixed-month="month"
                                                            hide-context
                                                            hide-label
                                                            :year="year"
                                                            :month="month"
                                                        />
                                                        <p
                                                            v-if="isEditMove"
                                                            class="text-center text-[10px] font-medium tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                                        >
                                                            {{
                                                                isEditMove
                                                                    ? t(
                                                                          'transactions.form.labels.moveDate',
                                                                      )
                                                                    : t(
                                                                          'transactions.form.calendar.date',
                                                                      )
                                                            }}
                                                        </p>
                                                        <p
                                                            v-if="
                                                                visibleEditDayError
                                                            "
                                                            class="text-center text-[11px] text-rose-600 dark:text-rose-400"
                                                        >
                                                            {{
                                                                visibleEditDayError
                                                            }}
                                                        </p>
                                                    </div>
                                                </td>
                                                <td class="px-3 py-3">
                                                    <Select
                                                        :model-value="
                                                            editForm.type_key
                                                        "
                                                        @update:model-value="
                                                            handleInlineEditTypeChange(
                                                                transaction,
                                                                String($event),
                                                            )
                                                        "
                                                    >
                                                        <SelectTrigger
                                                            :class="
                                                                editFieldClass(
                                                                    'type_key',
                                                                )
                                                            "
                                                        >
                                                            <SelectValue
                                                                :placeholder="
                                                                    t(
                                                                        'transactions.sheet.filters.type',
                                                                    )
                                                                "
                                                            />
                                                        </SelectTrigger>
                                                        <SelectContent
                                                            class="z-[170]"
                                                        >
                                                            <SelectItem
                                                                v-for="option in inlineEditTypeOptions"
                                                                :key="
                                                                    option.value
                                                                "
                                                                :value="
                                                                    option.value
                                                                "
                                                            >
                                                                {{
                                                                    option.label
                                                                }}
                                                            </SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                </td>
                                                <td class="px-3 py-3">
                                                    <SearchableSelect
                                                        v-model="
                                                            editForm.account_uuid
                                                        "
                                                        :options="
                                                            editAccountOptions
                                                        "
                                                        :placeholder="
                                                            isEditTransfer
                                                                ? t(
                                                                      'transactions.sheet.filters.sourceAccount',
                                                                  )
                                                                : t(
                                                                      'transactions.sheet.filters.account',
                                                                  )
                                                        "
                                                        :search-placeholder="
                                                            isEditTransfer
                                                                ? t(
                                                                      'transactions.form.placeholders.searchSourceAccount',
                                                                  )
                                                                : t(
                                                                      'transactions.form.placeholders.searchAccount',
                                                                  )
                                                        "
                                                        clearable
                                                        :disabled="isEditMove"
                                                        :trigger-class="
                                                            editFieldClass(
                                                                'account_uuid',
                                                            )
                                                        "
                                                    />
                                                    <p
                                                        v-if="
                                                            editForm.account_uuid !==
                                                            ''
                                                        "
                                                        class="mt-2 text-xs text-slate-500 dark:text-slate-400"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.form.helper.accountCurrency',
                                                                {
                                                                    currency:
                                                                        resolveFormCurrencyLabel(
                                                                            editForm.account_uuid,
                                                                        ),
                                                                },
                                                            )
                                                        }}
                                                    </p>
                                                </td>
                                                <td class="px-3 py-3">
                                                    <div
                                                        v-if="isEditMove"
                                                        class="flex h-10 items-center rounded-xl border border-dashed border-sky-200 px-3 text-xs font-medium text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                    >
                                                        {{
                                                            lockedMoveValue(
                                                                transactionCategoryLabel(
                                                                    transaction,
                                                                ),
                                                            )
                                                        }}
                                                    </div>
                                                    <TransactionCategoryQuickCreate
                                                        v-else-if="
                                                            !isEditTransfer
                                                        "
                                                        v-model="
                                                            editForm.category_uuid
                                                        "
                                                        :account-uuid="
                                                            editForm.account_uuid
                                                        "
                                                        :type-key="
                                                            editForm.type_key
                                                        "
                                                        :categories="
                                                            sheet.editor
                                                                .categories
                                                        "
                                                        :accounts="
                                                            sheet.editor
                                                                .accounts
                                                        "
                                                        :type-options="
                                                            sheet.editor
                                                                .type_options
                                                        "
                                                        v-slot="{
                                                            openQuickCreate,
                                                        }"
                                                    >
                                                        <div
                                                            class="flex items-center gap-1"
                                                        >
                                                            <SearchableSelect
                                                                v-model="
                                                                    editForm.category_uuid
                                                                "
                                                                class="min-w-0 flex-1"
                                                                :options="
                                                                    editCategories
                                                                "
                                                                :placeholder="
                                                                    t(
                                                                        'transactions.sheet.filters.category',
                                                                    )
                                                                "
                                                                :search-placeholder="
                                                                    t(
                                                                        'transactions.sheet.filters.searchCategory',
                                                                    )
                                                                "
                                                                :disabled="
                                                                    editForm.type_key ===
                                                                    ''
                                                                "
                                                                clearable
                                                                hierarchical
                                                                :trigger-class="
                                                                    editFieldClass(
                                                                        'category_uuid',
                                                                    )
                                                                "
                                                            />
                                                            <TooltipProvider
                                                                :delay-duration="
                                                                    0
                                                                "
                                                            >
                                                                <Tooltip>
                                                                    <TooltipTrigger
                                                                        as-child
                                                                    >
                                                                        <Button
                                                                            type="button"
                                                                            variant="outline"
                                                                            size="icon"
                                                                            class="size-10 shrink-0 rounded-xl"
                                                                            :aria-label="
                                                                                t(
                                                                                    'transactions.form.quickCategory.trigger',
                                                                                )
                                                                            "
                                                                            :disabled="
                                                                                editForm.account_uuid ===
                                                                                    '' ||
                                                                                editForm.type_key ===
                                                                                    ''
                                                                            "
                                                                            @click="
                                                                                openQuickCreate
                                                                            "
                                                                        >
                                                                            <Plus
                                                                                class="size-4"
                                                                            />
                                                                        </Button>
                                                                    </TooltipTrigger>
                                                                    <TooltipContent
                                                                        side="top"
                                                                        align="center"
                                                                        :collision-boundary="[]"
                                                                        :update-position-strategy="'always'"
                                                                        :avoid-collisions="
                                                                            true
                                                                        "
                                                                        :hide-when-detached="
                                                                            true
                                                                        "
                                                                        :position-strategy="'fixed'"
                                                                        :arrow-padding="
                                                                            8
                                                                        "
                                                                        :sticky="'partial'"
                                                                        :collision-padding="
                                                                            8
                                                                        "
                                                                        :align-offset="
                                                                            4
                                                                        "
                                                                    >
                                                                        {{
                                                                            t(
                                                                                'transactions.form.quickCategory.trigger',
                                                                            )
                                                                        }}
                                                                    </TooltipContent>
                                                                </Tooltip>
                                                            </TooltipProvider>
                                                        </div>
                                                    </TransactionCategoryQuickCreate>
                                                    <SearchableSelect
                                                        v-else
                                                        v-model="
                                                            editForm.destination_account_uuid
                                                        "
                                                        :options="
                                                            editDestinationAccountOptions
                                                        "
                                                        :placeholder="
                                                            t(
                                                                'transactions.sheet.filters.destinationAccount',
                                                            )
                                                        "
                                                        :search-placeholder="
                                                            t(
                                                                'transactions.sheet.filters.searchDestinationAccount',
                                                            )
                                                        "
                                                        clearable
                                                        :trigger-class="
                                                            editFieldClass(
                                                                'destination_account_uuid',
                                                            )
                                                        "
                                                    />
                                                </td>
                                                <td class="px-3 py-3">
                                                    <div class="space-y-2">
                                                        <MobileAmountInput
                                                            v-model="
                                                                editForm.amount
                                                            "
                                                            :disabled="
                                                                isEditMove
                                                            "
                                                            :format-locale="
                                                                moneyFormatLocale
                                                            "
                                                            :currency-code="
                                                                resolveFormCurrency(
                                                                    editForm.account_uuid,
                                                                )
                                                            "
                                                            placeholder="0,00"
                                                            :class="
                                                                cn(
                                                                    editFieldClass(
                                                                        'amount',
                                                                    ),
                                                                    'min-w-0 px-2 text-right font-mono text-sm font-semibold tracking-tight',
                                                                )
                                                            "
                                                            @blur="
                                                                normalizeEditAmount
                                                            "
                                                            @keydown.enter.prevent="
                                                                submitInlineEdit(
                                                                    transaction.uuid,
                                                                )
                                                            "
                                                        />
                                                        <div
                                                            v-if="
                                                                !isEditTransfer &&
                                                                !isEditMove &&
                                                                (editExchangePreviewLoading ||
                                                                    editExchangePreview?.should_preview ||
                                                                    editExchangePreviewError)
                                                            "
                                                            class="rounded-xl border border-slate-200/80 bg-slate-50/80 px-3 py-2 text-left dark:border-slate-800 dark:bg-slate-900/80"
                                                        >
                                                            <p
                                                                class="text-[10px] font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.form.helper.fxPreviewTitle',
                                                                    )
                                                                }}
                                                            </p>
                                                            <p
                                                                v-if="
                                                                    editExchangePreviewLoading
                                                                "
                                                                class="mt-1 text-xs text-slate-600 dark:text-slate-300"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.form.placeholders.balanceAdjustmentLoading',
                                                                    )
                                                                }}
                                                            </p>
                                                            <template
                                                                v-else-if="
                                                                    editExchangePreview &&
                                                                    editExchangePreview.should_preview
                                                                "
                                                            >
                                                                <p
                                                                    class="mt-1 text-xs font-semibold text-slate-900 dark:text-slate-100"
                                                                >
                                                                    {{
                                                                        t(
                                                                            'transactions.form.helper.fxPreviewAmount',
                                                                            {
                                                                                source: formatCurrency(
                                                                                    editExchangePreview.amount_raw,
                                                                                    editExchangePreview.currency_code,
                                                                                    moneyFormatLocale,
                                                                                ),
                                                                                target: formatCurrency(
                                                                                    editExchangePreview.converted_base_amount_raw,
                                                                                    editExchangePreview.base_currency_code,
                                                                                    moneyFormatLocale,
                                                                                ),
                                                                            },
                                                                        )
                                                                    }}
                                                                </p>
                                                                <p
                                                                    class="mt-1 text-[11px] text-slate-500 dark:text-slate-400"
                                                                >
                                                                    {{
                                                                        t(
                                                                            'transactions.form.helper.fxPreviewRateDate',
                                                                            {
                                                                                date: formatDateLong(
                                                                                    editExchangePreview.exchange_rate_date,
                                                                                ),
                                                                            },
                                                                        )
                                                                    }}
                                                                </p>
                                                            </template>
                                                            <p
                                                                v-else-if="
                                                                    editExchangePreviewError
                                                                "
                                                                class="mt-1 text-xs text-rose-600 dark:text-rose-400"
                                                            >
                                                                {{
                                                                    editExchangePreviewError
                                                                }}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="px-3 py-3">
                                                    <Input
                                                        v-model="
                                                            editForm.description
                                                        "
                                                        :disabled="isEditMove"
                                                        :placeholder="
                                                            t(
                                                                'transactions.form.labels.detail',
                                                            )
                                                        "
                                                        class="h-10 rounded-xl border-sky-200 bg-white dark:border-sky-500/20 dark:bg-slate-950/60"
                                                        @keydown.enter.prevent="
                                                            submitInlineEdit(
                                                                transaction.uuid,
                                                            )
                                                        "
                                                    />
                                                </td>
                                                <td class="px-3 py-3">
                                                    <div
                                                        v-if="isEditMove"
                                                        class="flex h-10 items-center rounded-xl border border-dashed border-sky-200 px-3 text-xs font-medium text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                    >
                                                        {{
                                                            lockedMoveValue(
                                                                transaction.tracked_item_label ??
                                                                    transaction.scope_label,
                                                            )
                                                        }}
                                                    </div>
                                                    <ReferencePicker
                                                        v-else-if="
                                                            !isEditTransfer
                                                        "
                                                        v-model="
                                                            editReferenceValue
                                                        "
                                                        :options="
                                                            editReferenceOptions
                                                        "
                                                        :mobile-suggestions="
                                                            editReferenceSuggestions
                                                        "
                                                        :mobile-category="
                                                            editCategories.find(
                                                                (category) =>
                                                                    category.value ===
                                                                    editForm.category_uuid,
                                                            )?.label
                                                        "
                                                        :disabled="
                                                            editForm.type_key ===
                                                            ''
                                                        "
                                                        :busy="
                                                            creatingEditTrackedItem
                                                        "
                                                        :context-key="
                                                            [
                                                                editingInlineUuid,
                                                                editForm.account_uuid,
                                                                editForm.type_key,
                                                                editForm.category_uuid,
                                                            ].join(':')
                                                        "
                                                        :prepare="
                                                            handleCreateEditTrackedItem
                                                        "
                                                        :error="
                                                            editForm.errors
                                                                .tracked_item_uuid ||
                                                            editForm.errors
                                                                .scope_uuid
                                                        "
                                                        desktop-teleport
                                                        :desktop-trigger-class="
                                                            editFieldClass(
                                                                'tracked_item_uuid',
                                                            )
                                                        "
                                                    />
                                                    <div
                                                        v-else
                                                        class="flex h-10 items-center rounded-xl border border-dashed border-sky-200 px-3 text-xs font-medium text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.sheet.grid.transferBetweenAccounts',
                                                            )
                                                        }}
                                                    </div>
                                                    <Dialog
                                                        v-if="
                                                            !isEditMove &&
                                                            !isEditTransfer
                                                        "
                                                        v-model:open="
                                                            editSharedOpen
                                                        "
                                                        ><Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            class="mt-2 max-w-full text-violet-600 dark:text-violet-300"
                                                            :title="
                                                                t(
                                                                    'transactions.sheet.actions.manageShared',
                                                                )
                                                            "
                                                            @click="
                                                                editSharedOpen = true
                                                            "
                                                            ><UsersRound
                                                                class="size-4 shrink-0" /><span
                                                                class="truncate"
                                                                >{{
                                                                    t(
                                                                        'transactions.sheet.classification.shared',
                                                                    )
                                                                }}</span
                                                            ><Check
                                                                v-if="
                                                                    editForm.is_shared_expense
                                                                "
                                                                class="size-3 shrink-0" /></Button
                                                        ><DialogContent
                                                            class="max-h-[85dvh] overflow-y-auto sm:max-w-xl"
                                                            ><DialogHeader
                                                                ><DialogTitle>{{
                                                                    t(
                                                                        'transactions.sheet.actions.manageShared',
                                                                    )
                                                                }}</DialogTitle
                                                                ><DialogDescription
                                                                    >{{
                                                                        t(
                                                                            'transactions.sharedLedger.helper',
                                                                        )
                                                                    }}</DialogDescription
                                                                ></DialogHeader
                                                            ><SharedExpenseFields
                                                                :dropdown-teleport="
                                                                    false
                                                                "
                                                                v-model:enabled="
                                                                    editForm.is_shared_expense
                                                                "
                                                                v-model:counterparty="
                                                                    editForm.shared_expense_counterparty_uuid
                                                                "
                                                                v-model:paid-by="
                                                                    editForm.shared_expense_paid_by
                                                                "
                                                                v-model:my-share="
                                                                    editForm.shared_expense_my_share
                                                                "
                                                                v-model:counterparty-share="
                                                                    editForm.shared_expense_counterparty_share
                                                                "
                                                                v-model:custom="
                                                                    editForm.shared_expense_custom_split
                                                                "
                                                                class="mt-2"
                                                                :counterparties="
                                                                    sheet.editor
                                                                        .shared_expense_counterparties
                                                                "
                                                                dropdown-side="top"
                                                                :amount="
                                                                    editForm.amount
                                                                "
                                                                :errors="
                                                                    editForm.errors
                                                                "
                                                            /><DialogFooter
                                                                ><Button
                                                                    type="button"
                                                                    @click="
                                                                        editSharedOpen = false
                                                                    "
                                                                    >{{
                                                                        ui(
                                                                            'Close',
                                                                        )
                                                                    }}</Button
                                                                ></DialogFooter
                                                            ></DialogContent
                                                        ></Dialog
                                                    >
                                                </td>
                                                <td class="px-3 py-3">
                                                    <div
                                                        class="flex justify-end gap-2"
                                                    >
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            class="rounded-xl"
                                                            :disabled="
                                                                editForm.processing
                                                            "
                                                            @click="
                                                                submitInlineEdit(
                                                                    transaction.uuid,
                                                                )
                                                            "
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.sheet.actions.save',
                                                                )
                                                            }}
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            class="rounded-xl"
                                                            :disabled="
                                                                editForm.processing
                                                            "
                                                            @click="
                                                                cancelInlineEdit
                                                            "
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.sheet.actions.cancel',
                                                                )
                                                            }}
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>

                                            <tr
                                                v-else
                                                tabindex="-1"
                                                :data-transaction-row="
                                                    transaction.uuid
                                                "
                                                :class="
                                                    cn(
                                                        'border-b border-slate-200/70 transition-colors hover:bg-slate-50/80 dark:border-white/8 dark:hover:bg-slate-900/60',
                                                        transactionRowToneClass(
                                                            transaction,
                                                        ),
                                                        transactionAccentClass(
                                                            transaction,
                                                        ),
                                                        canEdit &&
                                                            transaction.can_edit
                                                            ? 'cursor-pointer'
                                                            : '',
                                                        transactionFeedbackClass(
                                                            transaction.uuid,
                                                        ),
                                                    )
                                                "
                                                @dblclick="
                                                    startInlineEdit(transaction)
                                                "
                                            >
                                                <td class="px-2 py-2 align-top">
                                                    <div class="space-y-0.5">
                                                        <p
                                                            class="font-medium text-slate-900 dark:text-slate-100"
                                                            :title="
                                                                formatDateNumeric(
                                                                    transaction.date,
                                                                )
                                                            "
                                                        >
                                                            {{
                                                                formatDateShort(
                                                                    transaction.date,
                                                                )
                                                            }}
                                                        </p>

                                                        <p
                                                            v-if="
                                                                creditCardCycleHelper(
                                                                    transaction,
                                                                )
                                                            "
                                                            class="text-xs text-sky-700 dark:text-sky-300"
                                                        >
                                                            {{
                                                                creditCardCycleHelper(
                                                                    transaction,
                                                                )
                                                            }}
                                                        </p>
                                                    </div>
                                                </td>
                                                <td class="px-2 py-2 align-top">
                                                    <div
                                                        class="flex flex-wrap gap-2"
                                                    >
                                                        <TransactionClassificationBadges
                                                            compact
                                                            :transaction="
                                                                transaction
                                                            "
                                                        />

                                                        <TooltipProvider
                                                            v-if="
                                                                isBalanceAdjustmentTransaction(
                                                                    transaction,
                                                                )
                                                            "
                                                            :delay-duration="0"
                                                        >
                                                            <Tooltip>
                                                                <TooltipTrigger
                                                                    as-child
                                                                >
                                                                    <Badge
                                                                        :class="
                                                                            cn(
                                                                                'cursor-help rounded-full px-2.5 py-1 text-[11px]',
                                                                                balanceAdjustmentBadgeTone(
                                                                                    transaction,
                                                                                ),
                                                                            )
                                                                        "
                                                                    >
                                                                        <Scale
                                                                            class="mr-1 h-3.5 w-3.5"
                                                                        />
                                                                        {{
                                                                            t(
                                                                                'transactions.sheet.grid.balanceAdjustmentBadge',
                                                                            )
                                                                        }}
                                                                    </Badge>
                                                                </TooltipTrigger>
                                                                <TooltipContent
                                                                    side="top"
                                                                    align="start"
                                                                    :collision-boundary="[]"
                                                                    :update-position-strategy="'always'"
                                                                    :avoid-collisions="
                                                                        true
                                                                    "
                                                                    :hide-when-detached="
                                                                        true
                                                                    "
                                                                    :position-strategy="'fixed'"
                                                                    :arrow-padding="
                                                                        8
                                                                    "
                                                                    :sticky="'partial'"
                                                                    :collision-padding="
                                                                        8
                                                                    "
                                                                    :align-offset="
                                                                        4
                                                                    "
                                                                    class="max-w-xs space-y-1"
                                                                >
                                                                    <p
                                                                        class="font-medium"
                                                                    >
                                                                        {{
                                                                            t(
                                                                                'transactions.sheet.grid.balanceAdjustmentTooltipTitle',
                                                                            )
                                                                        }}
                                                                    </p>
                                                                    <p>
                                                                        {{
                                                                            t(
                                                                                'transactions.sheet.grid.balanceAdjustmentTooltipBody',
                                                                            )
                                                                        }}
                                                                    </p>
                                                                </TooltipContent>
                                                            </Tooltip>
                                                        </TooltipProvider>
                                                        <Badge
                                                            v-if="
                                                                isBalanceAdjustmentTransaction(
                                                                    transaction,
                                                                )
                                                            "
                                                            :class="
                                                                cn(
                                                                    'rounded-full px-2.5 py-1 text-[11px]',
                                                                    balanceAdjustmentEffectTone(
                                                                        transaction,
                                                                    ),
                                                                )
                                                            "
                                                        >
                                                            {{
                                                                balanceAdjustmentEffectLabel(
                                                                    transaction,
                                                                )
                                                            }}
                                                        </Badge>
                                                    </div>
                                                </td>
                                                <td class="px-2 py-2 align-top">
                                                    <div
                                                        class="min-w-0 space-y-0.5"
                                                    >
                                                        <p
                                                            class="truncate font-medium text-slate-900 dark:text-slate-100"
                                                        >
                                                            {{
                                                                transaction.account_label
                                                            }}
                                                        </p>
                                                        <p
                                                            v-if="
                                                                transaction.is_transfer
                                                            "
                                                            class="text-xs break-words text-slate-500 dark:text-slate-400"
                                                        >
                                                            {{
                                                                transaction.is_transfer
                                                                    ? transaction.direction ===
                                                                      'income'
                                                                        ? t(
                                                                              'transactions.sheet.grid.transferPath',
                                                                              {
                                                                                  from:
                                                                                      transaction.related_account_label ??
                                                                                      t(
                                                                                          'transactions.sheet.filters.sourceAccount',
                                                                                      ),
                                                                                  to: transaction.account_label,
                                                                              },
                                                                          )
                                                                        : t(
                                                                              'transactions.sheet.grid.transferPath',
                                                                              {
                                                                                  from: transaction.account_label,
                                                                                  to:
                                                                                      transaction.related_account_label ??
                                                                                      t(
                                                                                          'transactions.sheet.filters.destinationAccount',
                                                                                      ),
                                                                              },
                                                                          )
                                                                    : '—'
                                                            }}
                                                        </p>
                                                    </div>
                                                </td>
                                                <td class="px-2 py-2 align-top">
                                                    <div class="space-y-0.5">
                                                        <p
                                                            class="font-medium text-slate-900 dark:text-slate-100"
                                                        >
                                                            {{
                                                                transaction.category_label
                                                            }}
                                                        </p>
                                                        <p
                                                            class="truncate text-xs text-slate-500 dark:text-slate-400"
                                                        >
                                                            {{
                                                                transactionCategoryPath(
                                                                    transaction,
                                                                )
                                                            }}
                                                        </p>
                                                    </div>
                                                </td>
                                                <td
                                                    class="px-2 py-2 text-right align-top"
                                                >
                                                    <span
                                                        class="font-mono font-semibold"
                                                        :class="
                                                            getAmountTone(
                                                                transaction.amount_raw,
                                                            )
                                                        "
                                                    >
                                                        <SensitiveValue
                                                            :value="
                                                                formatCurrency(
                                                                    transaction.amount_raw,
                                                                    transactionAmountCurrency(
                                                                        transaction,
                                                                    ),
                                                                    moneyFormatLocale,
                                                                )
                                                            "
                                                        />
                                                    </span>
                                                    <p
                                                        v-if="
                                                            transactionConvertedAmountLabel(
                                                                transaction,
                                                            )
                                                        "
                                                        class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                                    >
                                                        <SensitiveValue
                                                            :value="
                                                                transactionConvertedAmountLabel(
                                                                    transaction,
                                                                )
                                                            "
                                                        />
                                                    </p>
                                                    <p
                                                        v-if="
                                                            transactionExchangeRateContextLabel(
                                                                transaction,
                                                            )
                                                        "
                                                        class="mt-1 text-[11px] text-slate-400 dark:text-slate-500"
                                                    >
                                                        {{
                                                            transactionExchangeRateContextLabel(
                                                                transaction,
                                                            )
                                                        }}
                                                    </p>
                                                    <p
                                                        v-if="
                                                            isBalanceAdjustmentTransaction(
                                                                transaction,
                                                            )
                                                        "
                                                        class="mt-1 text-xs font-medium"
                                                        :class="
                                                            balanceAdjustmentEffectTone(
                                                                transaction,
                                                            )
                                                        "
                                                    >
                                                        {{
                                                            balanceAdjustmentEffectLabel(
                                                                transaction,
                                                            )
                                                        }}
                                                    </p>
                                                </td>
                                                <td class="px-2 py-2 align-top">
                                                    <div class="space-y-0.5">
                                                        <p
                                                            class="line-clamp-2 text-sm font-medium text-slate-800 dark:text-slate-200"
                                                            :title="
                                                                movementHeading(
                                                                    transaction,
                                                                ).title
                                                            "
                                                        >
                                                            {{
                                                                movementHeading(
                                                                    transaction,
                                                                ).title
                                                            }}
                                                        </p>
                                                        <p
                                                            v-if="
                                                                movementHeading(
                                                                    transaction,
                                                                ).subtitle
                                                            "
                                                            class="truncate text-xs text-slate-500 dark:text-slate-400"
                                                        >
                                                            {{
                                                                movementHeading(
                                                                    transaction,
                                                                ).subtitle
                                                            }}
                                                        </p>
                                                        <div
                                                            v-if="
                                                                recurringTransactionHelper(
                                                                    transaction,
                                                                ) ||
                                                                transaction.recurring_entry_show_url ||
                                                                transaction.credit_debt_item_show_url
                                                            "
                                                            class="flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400"
                                                        >
                                                            <span
                                                                v-if="
                                                                    recurringTransactionHelper(
                                                                        transaction,
                                                                    ) &&
                                                                    !transaction.recurring_entry_show_url &&
                                                                    !transaction.credit_debt_item_show_url
                                                                "
                                                            >
                                                                {{
                                                                    recurringTransactionHelper(
                                                                        transaction,
                                                                    )
                                                                }}
                                                            </span>
                                                            <Link
                                                                v-if="
                                                                    transaction.recurring_entry_show_url ||
                                                                    transaction.credit_debt_item_show_url
                                                                "
                                                                :href="
                                                                    transaction.recurring_entry_show_url ??
                                                                    transaction.credit_debt_item_show_url
                                                                "
                                                                class="font-medium text-sky-700 underline-offset-4 hover:underline dark:text-sky-300"
                                                            >
                                                                {{
                                                                    sourceTransactionLinkLabel(
                                                                        transaction,
                                                                    )
                                                                }}
                                                            </Link>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td
                                                    class="px-2 py-2 align-top text-sm text-slate-700 dark:text-slate-300"
                                                >
                                                    <template
                                                        v-if="
                                                            !transaction.is_transfer &&
                                                            transaction.tracked_item_label
                                                        "
                                                    >
                                                        <TrackedItemIdentity
                                                            :name="
                                                                transaction.tracked_item_label
                                                            "
                                                            :logo-url="
                                                                transaction.tracked_item_logo_url
                                                            "
                                                            :show-name="false"
                                                            compact
                                                        />
                                                    </template>
                                                    <template v-else>
                                                        {{
                                                            transaction.is_transfer
                                                                ? (transaction.related_account_label ??
                                                                  '—')
                                                                : (transaction.scope_label ??
                                                                  '—')
                                                        }}
                                                    </template>
                                                </td>
                                                <td
                                                    class="px-0 py-2 text-center align-top"
                                                >
                                                    <TransactionRowActions
                                                        :transaction="
                                                            transaction
                                                        "
                                                        :can-edit="canEdit"
                                                        :processing="
                                                            paymentConfirmationForm.processing ||
                                                            paymentProblemForm.processing ||
                                                            undoRefundForm.processing
                                                        "
                                                        :show-audit="
                                                            shouldShowTransactionAuditIcon(
                                                                transaction,
                                                            )
                                                        "
                                                        @action="
                                                            handleRowAction(
                                                                $event,
                                                                transaction,
                                                            )
                                                        "
                                                    />
                                                </td>
                                            </tr>

                                            <tr
                                                v-if="
                                                    editingInlineUuid ===
                                                        transaction.uuid &&
                                                    editErrorsList.length > 0
                                                "
                                                class="border-b border-slate-200/70 bg-rose-50/80 dark:border-white/10 dark:bg-rose-500/8"
                                            >
                                                <td
                                                    colspan="8"
                                                    class="px-2 py-2"
                                                >
                                                    <div
                                                        class="flex flex-wrap gap-2 text-xs text-rose-700 dark:text-rose-300"
                                                    >
                                                        <span
                                                            v-for="message in editErrorsList"
                                                            :key="message"
                                                            class="rounded-full bg-rose-100 px-2.5 py-1 dark:bg-rose-500/10"
                                                        >
                                                            {{ message }}
                                                        </span>
                                                    </div>
                                                </td>
                                            </tr>
                                        </template>

                                        <tr
                                            v-if="canEdit"
                                            class="border-t-2 border-sky-200 bg-sky-50/70 align-top dark:border-sky-500/20 dark:bg-sky-500/5"
                                        >
                                            <td class="px-3 py-3">
                                                <div class="space-y-1.5">
                                                    <TransactionDatePicker
                                                        ref="inlineDateInput"
                                                        v-model="
                                                            inlineForm.transaction_date
                                                        "
                                                        class="w-28"
                                                        :fixed-month="month"
                                                        hide-context
                                                        hide-label
                                                        :year="year"
                                                        :month="month"
                                                    />
                                                    <p
                                                        v-if="
                                                            visibleInlineDayError
                                                        "
                                                        class="text-center text-[11px] text-rose-600 dark:text-rose-400"
                                                    >
                                                        {{
                                                            visibleInlineDayError
                                                        }}
                                                    </p>
                                                </div>
                                            </td>
                                            <td class="px-3 py-3">
                                                <Select
                                                    :model-value="
                                                        inlineForm.type_key
                                                    "
                                                    @update:model-value="
                                                        inlineForm.type_key =
                                                            String($event)
                                                    "
                                                >
                                                    <SelectTrigger
                                                        :class="
                                                            inlineFieldClass(
                                                                'type_key',
                                                            )
                                                        "
                                                    >
                                                        <SelectValue
                                                            :placeholder="
                                                                t(
                                                                    'transactions.sheet.filters.type',
                                                                )
                                                            "
                                                        />
                                                    </SelectTrigger>
                                                    <SelectContent
                                                        class="z-[170]"
                                                    >
                                                        <SelectItem
                                                            v-for="option in inlineCreateTypeOptions"
                                                            :key="option.value"
                                                            :value="
                                                                option.value
                                                            "
                                                        >
                                                            {{ option.label }}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </td>
                                            <td class="px-3 py-3">
                                                <div class="space-y-2">
                                                    <SearchableSelect
                                                        v-model="
                                                            inlineForm.account_uuid
                                                        "
                                                        :options="
                                                            inlineAccountOptions
                                                        "
                                                        :placeholder="
                                                            isInlineTransfer
                                                                ? t(
                                                                      'transactions.sheet.filters.sourceAccount',
                                                                  )
                                                                : t(
                                                                      'transactions.sheet.filters.account',
                                                                  )
                                                        "
                                                        :search-placeholder="
                                                            isInlineTransfer
                                                                ? t(
                                                                      'transactions.form.placeholders.searchSourceAccount',
                                                                  )
                                                                : t(
                                                                      'transactions.form.placeholders.searchAccount',
                                                                  )
                                                        "
                                                        clearable
                                                        :trigger-class="
                                                            inlineFieldClass(
                                                                'account_uuid',
                                                            )
                                                        "
                                                    />
                                                    <p
                                                        v-if="
                                                            inlineForm.account_uuid !==
                                                            ''
                                                        "
                                                        class="text-xs text-slate-500 dark:text-slate-400"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.form.helper.accountCurrency',
                                                                {
                                                                    currency:
                                                                        resolveFormCurrencyLabel(
                                                                            inlineForm.account_uuid,
                                                                        ),
                                                                },
                                                            )
                                                        }}
                                                    </p>
                                                    <div
                                                        v-if="
                                                            isInlineBalanceAdjustment
                                                        "
                                                        class="space-y-1"
                                                    >
                                                        <div
                                                            class="flex h-10 items-center justify-end rounded-xl border border-dashed border-sky-200 px-3 text-sm font-semibold text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                        >
                                                            {{
                                                                inlineBalanceAdjustmentCurrentBalanceLoading
                                                                    ? t(
                                                                          'transactions.form.placeholders.balanceAdjustmentLoading',
                                                                      )
                                                                    : inlineBalanceAdjustmentCurrentBalanceRaw !==
                                                                        null
                                                                      ? formatCurrency(
                                                                            inlineBalanceAdjustmentCurrentBalanceRaw,
                                                                            resolveFormCurrency(
                                                                                inlineForm.account_uuid,
                                                                            ),
                                                                        )
                                                                      : t(
                                                                            'transactions.form.placeholders.balanceAdjustmentPending',
                                                                        )
                                                            }}
                                                        </div>
                                                        <p
                                                            class="text-center text-[10px] font-medium tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.sheet.grid.balanceAdjustmentCurrentBalanceLabel',
                                                                )
                                                            }}
                                                        </p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-3 py-3">
                                                <div
                                                    v-if="
                                                        isInlineBalanceAdjustment
                                                    "
                                                    class="flex h-10 items-center rounded-xl border border-dashed border-sky-200 px-3 text-xs font-medium text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.grid.balanceAdjustmentBadge',
                                                        )
                                                    }}
                                                </div>
                                                <TransactionCategoryQuickCreate
                                                    v-else-if="
                                                        !isInlineTransfer
                                                    "
                                                    v-model="
                                                        inlineForm.category_uuid
                                                    "
                                                    :account-uuid="
                                                        inlineForm.account_uuid
                                                    "
                                                    :type-key="
                                                        inlineForm.type_key
                                                    "
                                                    :categories="
                                                        sheet.editor.categories
                                                    "
                                                    :accounts="
                                                        sheet.editor.accounts
                                                    "
                                                    :type-options="
                                                        sheet.editor
                                                            .type_options
                                                    "
                                                    v-slot="{ openQuickCreate }"
                                                >
                                                    <div
                                                        class="flex items-center gap-1"
                                                    >
                                                        <SearchableSelect
                                                            v-model="
                                                                inlineForm.category_uuid
                                                            "
                                                            class="min-w-0 flex-1"
                                                            :options="
                                                                inlineCategories
                                                            "
                                                            :placeholder="
                                                                t(
                                                                    'transactions.sheet.filters.category',
                                                                )
                                                            "
                                                            :search-placeholder="
                                                                t(
                                                                    'transactions.sheet.filters.searchCategory',
                                                                )
                                                            "
                                                            :disabled="
                                                                inlineForm.type_key ===
                                                                ''
                                                            "
                                                            clearable
                                                            hierarchical
                                                            :trigger-class="
                                                                inlineFieldClass(
                                                                    'category_uuid',
                                                                )
                                                            "
                                                        />
                                                        <TooltipProvider
                                                            :delay-duration="0"
                                                        >
                                                            <Tooltip>
                                                                <TooltipTrigger
                                                                    as-child
                                                                >
                                                                    <Button
                                                                        type="button"
                                                                        variant="outline"
                                                                        size="icon"
                                                                        class="size-10 shrink-0 rounded-xl"
                                                                        :aria-label="
                                                                            t(
                                                                                'transactions.form.quickCategory.trigger',
                                                                            )
                                                                        "
                                                                        :disabled="
                                                                            inlineForm.account_uuid ===
                                                                                '' ||
                                                                            inlineForm.type_key ===
                                                                                ''
                                                                        "
                                                                        @click="
                                                                            openQuickCreate
                                                                        "
                                                                    >
                                                                        <Plus
                                                                            class="size-4"
                                                                        />
                                                                    </Button>
                                                                </TooltipTrigger>
                                                                <TooltipContent
                                                                    side="top"
                                                                    align="center"
                                                                    :collision-boundary="[]"
                                                                    :update-position-strategy="'always'"
                                                                    :avoid-collisions="
                                                                        true
                                                                    "
                                                                    :hide-when-detached="
                                                                        true
                                                                    "
                                                                    :position-strategy="'fixed'"
                                                                    :arrow-padding="
                                                                        8
                                                                    "
                                                                    :sticky="'partial'"
                                                                    :collision-padding="
                                                                        8
                                                                    "
                                                                    :align-offset="
                                                                        4
                                                                    "
                                                                >
                                                                    {{
                                                                        t(
                                                                            'transactions.form.quickCategory.trigger',
                                                                        )
                                                                    }}
                                                                </TooltipContent>
                                                            </Tooltip>
                                                        </TooltipProvider>
                                                    </div>
                                                </TransactionCategoryQuickCreate>
                                                <SearchableSelect
                                                    v-else
                                                    v-model="
                                                        inlineForm.destination_account_uuid
                                                    "
                                                    :options="
                                                        inlineDestinationAccountOptions
                                                    "
                                                    :placeholder="
                                                        t(
                                                            'transactions.sheet.filters.destinationAccount',
                                                        )
                                                    "
                                                    :search-placeholder="
                                                        t(
                                                            'transactions.sheet.filters.searchDestinationAccount',
                                                        )
                                                    "
                                                    clearable
                                                    :trigger-class="
                                                        inlineFieldClass(
                                                            'destination_account_uuid',
                                                        )
                                                    "
                                                />
                                            </td>
                                            <td class="px-3 py-3">
                                                <div class="space-y-2">
                                                    <MobileAmountInput
                                                        v-if="
                                                            !isInlineBalanceAdjustment
                                                        "
                                                        v-model="
                                                            inlineForm.amount
                                                        "
                                                        :format-locale="
                                                            moneyFormatLocale
                                                        "
                                                        :currency-code="
                                                            resolveFormCurrency(
                                                                inlineForm.account_uuid,
                                                            )
                                                        "
                                                        placeholder="0,00"
                                                        :class="
                                                            cn(
                                                                inlineFieldClass(
                                                                    'amount',
                                                                ),
                                                                'min-w-0 px-2 text-right font-mono text-sm font-semibold tracking-tight',
                                                            )
                                                        "
                                                        @blur="
                                                            normalizeInlineAmount
                                                        "
                                                        @keydown.enter.prevent="
                                                            submitInlineTransaction
                                                        "
                                                    />
                                                    <template v-else>
                                                        <MobileAmountInput
                                                            v-model="
                                                                inlineForm.desired_balance
                                                            "
                                                            :format-locale="
                                                                moneyFormatLocale
                                                            "
                                                            :currency-code="
                                                                resolveFormCurrency(
                                                                    inlineForm.account_uuid,
                                                                )
                                                            "
                                                            placeholder="0,00"
                                                            :class="
                                                                cn(
                                                                    inlineFieldClass(
                                                                        'desired_balance',
                                                                    ),
                                                                    'min-w-0 px-2 text-right font-mono text-sm font-semibold tracking-tight',
                                                                )
                                                            "
                                                            @blur="
                                                                normalizeInlineDesiredBalance
                                                            "
                                                            @keydown.enter.prevent="
                                                                submitInlineTransaction
                                                            "
                                                        />
                                                        <p
                                                            class="text-center text-[10px] font-medium tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.sheet.grid.balanceAdjustmentCurrentAmountLabel',
                                                                )
                                                            }}
                                                        </p>
                                                    </template>
                                                    <div
                                                        v-if="
                                                            !isInlineBalanceAdjustment &&
                                                            !isInlineTransfer &&
                                                            (inlineExchangePreviewLoading ||
                                                                inlineExchangePreview?.should_preview ||
                                                                inlineExchangePreviewError)
                                                        "
                                                        class="rounded-xl border border-slate-200/80 bg-slate-50/80 px-3 py-2 text-left dark:border-slate-800 dark:bg-slate-900/80"
                                                    >
                                                        <p
                                                            class="text-[10px] font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400"
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.form.helper.fxPreviewTitle',
                                                                )
                                                            }}
                                                        </p>
                                                        <p
                                                            v-if="
                                                                inlineExchangePreviewLoading
                                                            "
                                                            class="mt-1 text-xs text-slate-600 dark:text-slate-300"
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.form.placeholders.balanceAdjustmentLoading',
                                                                )
                                                            }}
                                                        </p>
                                                        <template
                                                            v-else-if="
                                                                inlineExchangePreview &&
                                                                inlineExchangePreview.should_preview
                                                            "
                                                        >
                                                            <p
                                                                class="mt-1 text-xs font-semibold text-slate-900 dark:text-slate-100"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.form.helper.fxPreviewAmount',
                                                                        {
                                                                            source: formatCurrency(
                                                                                inlineExchangePreview.amount_raw,
                                                                                inlineExchangePreview.currency_code,
                                                                                moneyFormatLocale,
                                                                            ),
                                                                            target: formatCurrency(
                                                                                inlineExchangePreview.converted_base_amount_raw,
                                                                                inlineExchangePreview.base_currency_code,
                                                                                moneyFormatLocale,
                                                                            ),
                                                                        },
                                                                    )
                                                                }}
                                                            </p>
                                                            <p
                                                                class="mt-1 text-[11px] text-slate-500 dark:text-slate-400"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.form.helper.fxPreviewRateDate',
                                                                        {
                                                                            date: formatDateLong(
                                                                                inlineExchangePreview.exchange_rate_date,
                                                                            ),
                                                                        },
                                                                    )
                                                                }}
                                                            </p>
                                                        </template>
                                                        <p
                                                            v-else-if="
                                                                inlineExchangePreviewError
                                                            "
                                                            class="mt-1 text-xs text-rose-600 dark:text-rose-400"
                                                        >
                                                            {{
                                                                inlineExchangePreviewError
                                                            }}
                                                        </p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-3 py-3">
                                                <Input
                                                    v-model="
                                                        inlineForm.description
                                                    "
                                                    :placeholder="
                                                        t(
                                                            'transactions.form.labels.detail',
                                                        )
                                                    "
                                                    class="h-10 rounded-xl border-sky-200 bg-white dark:border-sky-500/20 dark:bg-slate-950/60"
                                                    @keydown.enter.prevent="
                                                        submitInlineTransaction
                                                    "
                                                />
                                            </td>
                                            <td class="px-3 py-3">
                                                <div
                                                    v-if="
                                                        isInlineBalanceAdjustment
                                                    "
                                                    class="flex h-10 items-center rounded-xl border border-dashed border-sky-200 px-3 text-xs font-medium text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.grid.balanceAdjustmentBadge',
                                                        )
                                                    }}
                                                </div>
                                                <ReferencePicker
                                                    v-else-if="
                                                        !isInlineTransfer
                                                    "
                                                    v-model="
                                                        inlineReferenceValue
                                                    "
                                                    :options="
                                                        inlineReferenceOptions
                                                    "
                                                    :mobile-suggestions="
                                                        inlineReferenceSuggestions
                                                    "
                                                    :mobile-category="
                                                        inlineCategories.find(
                                                            (category) =>
                                                                category.value ===
                                                                inlineForm.category_uuid,
                                                        )?.label
                                                    "
                                                    :disabled="
                                                        inlineForm.type_key ===
                                                        ''
                                                    "
                                                    :busy="
                                                        creatingInlineTrackedItem
                                                    "
                                                    :context-key="
                                                        [
                                                            inlineForm.account_uuid,
                                                            inlineForm.type_key,
                                                            inlineForm.category_uuid,
                                                        ].join(':')
                                                    "
                                                    :prepare="
                                                        handleCreateInlineTrackedItem
                                                    "
                                                    :error="
                                                        inlineForm.errors
                                                            .tracked_item_uuid ||
                                                        inlineForm.errors
                                                            .scope_uuid
                                                    "
                                                    desktop-teleport
                                                    :desktop-trigger-class="
                                                        inlineFieldClass(
                                                            'tracked_item_uuid',
                                                        )
                                                    "
                                                />
                                                <div
                                                    v-else
                                                    class="flex h-10 items-center rounded-xl border border-dashed border-sky-200 px-3 text-xs font-medium text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.grid.transferBetweenAccounts',
                                                        )
                                                    }}
                                                </div>
                                                <Dialog
                                                    v-if="
                                                        !isInlineBalanceAdjustment &&
                                                        !isInlineTransfer
                                                    "
                                                    v-model:open="
                                                        inlineSharedOpen
                                                    "
                                                    ><Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        class="mt-2 max-w-full text-violet-600 dark:text-violet-300"
                                                        :title="
                                                            t(
                                                                'transactions.sheet.actions.manageShared',
                                                            )
                                                        "
                                                        @click="
                                                            inlineSharedOpen = true
                                                        "
                                                        ><UsersRound
                                                            class="size-4 shrink-0" /><span
                                                            class="truncate"
                                                            >{{
                                                                t(
                                                                    'transactions.sheet.classification.shared',
                                                                )
                                                            }}</span
                                                        ><Check
                                                            v-if="
                                                                inlineForm.is_shared_expense
                                                            "
                                                            class="size-3 shrink-0" /></Button
                                                    ><DialogContent
                                                        class="max-h-[85dvh] overflow-y-auto sm:max-w-xl"
                                                        ><DialogHeader
                                                            ><DialogTitle>{{
                                                                t(
                                                                    'transactions.sheet.actions.manageShared',
                                                                )
                                                            }}</DialogTitle
                                                            ><DialogDescription
                                                                >{{
                                                                    t(
                                                                        'transactions.sharedLedger.helper',
                                                                    )
                                                                }}</DialogDescription
                                                            ></DialogHeader
                                                        ><SharedExpenseFields
                                                            :dropdown-teleport="
                                                                false
                                                            "
                                                            v-model:enabled="
                                                                inlineForm.is_shared_expense
                                                            "
                                                            v-model:counterparty="
                                                                inlineForm.shared_expense_counterparty_uuid
                                                            "
                                                            v-model:paid-by="
                                                                inlineForm.shared_expense_paid_by
                                                            "
                                                            v-model:my-share="
                                                                inlineForm.shared_expense_my_share
                                                            "
                                                            v-model:counterparty-share="
                                                                inlineForm.shared_expense_counterparty_share
                                                            "
                                                            v-model:custom="
                                                                inlineForm.shared_expense_custom_split
                                                            "
                                                            class="mt-2"
                                                            :counterparties="
                                                                sheet.editor
                                                                    .shared_expense_counterparties
                                                            "
                                                            dropdown-side="top"
                                                            :amount="
                                                                inlineForm.amount
                                                            "
                                                            :errors="
                                                                inlineForm.errors
                                                            "
                                                        /><DialogFooter
                                                            ><Button
                                                                type="button"
                                                                @click="
                                                                    inlineSharedOpen = false
                                                                "
                                                                >{{
                                                                    ui('Close')
                                                                }}</Button
                                                            ></DialogFooter
                                                        ></DialogContent
                                                    ></Dialog
                                                >
                                            </td>
                                            <td class="px-3 py-3">
                                                <div
                                                    class="flex justify-end gap-2"
                                                >
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        class="rounded-xl"
                                                        :disabled="
                                                            inlineForm.processing
                                                        "
                                                        @click="
                                                            submitInlineTransaction
                                                        "
                                                    >
                                                        <Plus
                                                            class="mr-2 size-4"
                                                        />
                                                        {{
                                                            t(
                                                                'transactions.sheet.actions.save',
                                                            )
                                                        }}
                                                    </Button>
                                                    <TooltipProvider>
                                                        <Tooltip>
                                                            <TooltipTrigger
                                                                as-child
                                                            >
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="outline"
                                                                    class="rounded-xl"
                                                                    :aria-label="
                                                                        t(
                                                                            'transactions.sheet.actions.reset',
                                                                        )
                                                                    "
                                                                    :disabled="
                                                                        inlineForm.processing
                                                                    "
                                                                    @click="
                                                                        resetInlineEntry
                                                                    "
                                                                >
                                                                    <RotateCcw
                                                                        class="size-4"
                                                                    />
                                                                </Button>
                                                            </TooltipTrigger>
                                                            <TooltipContent
                                                                side="top"
                                                                align="center"
                                                                position-strategy="fixed"
                                                                update-position-strategy="optimized"
                                                                sticky="partial"
                                                                :avoid-collisions="
                                                                    true
                                                                "
                                                                :hide-when-detached="
                                                                    false
                                                                "
                                                                :collision-boundary="[]"
                                                                :collision-padding="
                                                                    8
                                                                "
                                                                :arrow-padding="
                                                                    0
                                                                "
                                                                :align-offset="
                                                                    0
                                                                "
                                                                class="max-w-64 text-sm"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.sheet.actionTooltips.resetInline',
                                                                    )
                                                                }}
                                                            </TooltipContent>
                                                        </Tooltip>
                                                    </TooltipProvider>
                                                </div>
                                            </td>
                                        </tr>

                                        <tr
                                            v-if="
                                                canEdit &&
                                                inlineErrorsList.length > 0
                                            "
                                            class="border-b border-slate-200/70 bg-rose-50/80 dark:border-white/10 dark:bg-rose-500/8"
                                        >
                                            <td colspan="8" class="px-2 py-2">
                                                <div
                                                    class="flex flex-wrap gap-2 text-xs text-rose-700 dark:text-rose-300"
                                                >
                                                    <span
                                                        v-for="message in inlineErrorsList"
                                                        :key="message"
                                                        class="rounded-full bg-rose-100 px-2.5 py-1 dark:bg-rose-500/10"
                                                    >
                                                        {{ message }}
                                                    </span>
                                                </div>
                                            </td>
                                        </tr>

                                        <tr
                                            v-if="!canEdit"
                                            class="border-t border-slate-200/70 bg-slate-50/80 dark:border-white/10 dark:bg-slate-900/60"
                                        >
                                            <td
                                                colspan="8"
                                                class="px-4 py-4 text-sm text-slate-600 dark:text-slate-300"
                                            >
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.readOnlyClosedYear',
                                                    )
                                                }}
                                            </td>
                                        </tr>

                                        <tr
                                            v-if="
                                                displayedTransactions.length ===
                                                0
                                            "
                                        >
                                            <td
                                                colspan="8"
                                                class="px-4 py-12 text-center text-sm text-slate-500 dark:text-slate-400"
                                            >
                                                {{
                                                    transactionSearch.trim() !==
                                                    ''
                                                        ? t(
                                                              'transactions.sheet.grid.searchEmptyState',
                                                          )
                                                        : t(
                                                              'transactions.sheet.grid.emptyState',
                                                          )
                                                }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div class="space-y-2 p-3 xl:hidden">
                                <Card
                                    v-if="canEdit"
                                    class="hidden border-sky-200/80 bg-sky-50/70 shadow-none md:block dark:border-sky-500/20 dark:bg-sky-500/5"
                                >
                                    <CardContent class="space-y-2 p-3">
                                        <p
                                            class="text-sm font-medium text-slate-950 dark:text-white"
                                        >
                                            {{
                                                t(
                                                    'transactions.sheet.grid.mobileCreateTitle',
                                                )
                                            }}
                                        </p>
                                        <Button
                                            type="button"
                                            class="w-full rounded-2xl"
                                            data-onboarding="transactions.create"
                                            @click="openCreate"
                                        >
                                            <Plus class="mr-2 size-4" />
                                            {{
                                                t(
                                                    'transactions.sheet.actions.openCreate',
                                                )
                                            }}
                                        </Button>
                                    </CardContent>
                                </Card>

                                <Card
                                    v-for="transaction in displayedTransactions"
                                    :key="transaction.uuid"
                                    tabindex="-1"
                                    :data-transaction-row="transaction.uuid"
                                    :class="
                                        cn(
                                            'gap-0 border-slate-200/80 bg-white/95 py-0 shadow-none transition-colors motion-reduce:transition-none dark:border-white/10 dark:bg-slate-950/80',
                                            transactionRowToneClass(
                                                transaction,
                                            ),
                                            transactionAccentClass(transaction),
                                            transactionFeedbackClass(
                                                transaction.uuid,
                                            ),
                                        )
                                    "
                                >
                                    <CardContent class="space-y-2 p-3">
                                        <div
                                            class="flex items-start justify-between gap-3"
                                        >
                                            <div class="space-y-1">
                                                <div
                                                    class="flex flex-wrap gap-2"
                                                >
                                                    <TransactionClassificationBadges
                                                        compact
                                                        :transaction="
                                                            transaction
                                                        "
                                                    />

                                                    <TooltipProvider
                                                        v-if="
                                                            isBalanceAdjustmentTransaction(
                                                                transaction,
                                                            )
                                                        "
                                                        :delay-duration="0"
                                                    >
                                                        <Tooltip>
                                                            <TooltipTrigger
                                                                as-child
                                                            >
                                                                <Badge
                                                                    :class="
                                                                        cn(
                                                                            'cursor-help rounded-full px-2.5 py-1 text-[11px]',
                                                                            balanceAdjustmentBadgeTone(
                                                                                transaction,
                                                                            ),
                                                                        )
                                                                    "
                                                                >
                                                                    <Scale
                                                                        class="mr-1 h-3.5 w-3.5"
                                                                    />
                                                                    {{
                                                                        t(
                                                                            'transactions.sheet.grid.balanceAdjustmentBadge',
                                                                        )
                                                                    }}
                                                                </Badge>
                                                            </TooltipTrigger>
                                                            <TooltipContent
                                                                side="top"
                                                                align="start"
                                                                :collision-boundary="[]"
                                                                :update-position-strategy="'always'"
                                                                :avoid-collisions="
                                                                    true
                                                                "
                                                                :hide-when-detached="
                                                                    true
                                                                "
                                                                :position-strategy="'fixed'"
                                                                :arrow-padding="
                                                                    8
                                                                "
                                                                :sticky="'partial'"
                                                                :collision-padding="
                                                                    8
                                                                "
                                                                :align-offset="
                                                                    4
                                                                "
                                                                class="max-w-xs space-y-1"
                                                            >
                                                                <p
                                                                    class="font-medium"
                                                                >
                                                                    {{
                                                                        t(
                                                                            'transactions.sheet.grid.balanceAdjustmentTooltipTitle',
                                                                        )
                                                                    }}
                                                                </p>
                                                                <p>
                                                                    {{
                                                                        t(
                                                                            'transactions.sheet.grid.balanceAdjustmentTooltipBody',
                                                                        )
                                                                    }}
                                                                </p>
                                                            </TooltipContent>
                                                        </Tooltip>
                                                    </TooltipProvider>
                                                    <Badge
                                                        v-if="
                                                            isBalanceAdjustmentTransaction(
                                                                transaction,
                                                            )
                                                        "
                                                        :class="
                                                            cn(
                                                                'rounded-full px-2.5 py-1 text-[11px]',
                                                                balanceAdjustmentEffectTone(
                                                                    transaction,
                                                                ),
                                                            )
                                                        "
                                                    >
                                                        {{
                                                            balanceAdjustmentEffectLabel(
                                                                transaction,
                                                            )
                                                        }}
                                                    </Badge>
                                                </div>
                                                <p
                                                    class="font-medium text-slate-950 dark:text-slate-100"
                                                    :title="
                                                        movementHeading(
                                                            transaction,
                                                        ).title
                                                    "
                                                >
                                                    {{
                                                        movementHeading(
                                                            transaction,
                                                        ).title
                                                    }}
                                                </p>
                                                <p
                                                    class="text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    {{
                                                        transactionCategoryLabel(
                                                            transaction,
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    v-if="
                                                        movementHeading(
                                                            transaction,
                                                        ).subtitle
                                                    "
                                                    class="truncate text-sm text-slate-600 dark:text-slate-300"
                                                    :title="
                                                        movementHeading(
                                                            transaction,
                                                        ).subtitle ?? undefined
                                                    "
                                                >
                                                    {{
                                                        movementHeading(
                                                            transaction,
                                                        ).subtitle
                                                    }}
                                                </p>
                                                <div
                                                    v-if="
                                                        recurringTransactionHelper(
                                                            transaction,
                                                        ) ||
                                                        transaction.recurring_entry_show_url ||
                                                        transaction.credit_debt_item_show_url
                                                    "
                                                    class="flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    <span
                                                        v-if="
                                                            recurringTransactionHelper(
                                                                transaction,
                                                            )
                                                        "
                                                    >
                                                        {{
                                                            recurringTransactionHelper(
                                                                transaction,
                                                            )
                                                        }}
                                                    </span>
                                                    <Link
                                                        v-if="
                                                            transaction.recurring_entry_show_url ||
                                                            transaction.credit_debt_item_show_url
                                                        "
                                                        :href="
                                                            transaction.recurring_entry_show_url ??
                                                            transaction.credit_debt_item_show_url
                                                        "
                                                        class="font-medium text-sky-700 underline-offset-4 hover:underline dark:text-sky-300"
                                                    >
                                                        {{
                                                            sourceTransactionLinkLabel(
                                                                transaction,
                                                            )
                                                        }}
                                                    </Link>
                                                </div>
                                            </div>
                                            <div class="text-right">
                                                <p
                                                    class="font-mono font-semibold"
                                                    :class="
                                                        getAmountTone(
                                                            transaction.amount_raw,
                                                        )
                                                    "
                                                >
                                                    <SensitiveValue
                                                        :value="
                                                            formatCurrency(
                                                                transaction.amount_raw,
                                                                transactionAmountCurrency(
                                                                    transaction,
                                                                ),
                                                                moneyFormatLocale,
                                                            )
                                                        "
                                                    />
                                                </p>
                                                <p
                                                    v-if="
                                                        transactionConvertedAmountLabel(
                                                            transaction,
                                                        )
                                                    "
                                                    class="text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    <SensitiveValue
                                                        :value="
                                                            transactionConvertedAmountLabel(
                                                                transaction,
                                                            )
                                                        "
                                                    />
                                                </p>
                                                <p
                                                    v-if="
                                                        transactionExchangeRateContextLabel(
                                                            transaction,
                                                        )
                                                    "
                                                    class="text-[11px] text-slate-400 dark:text-slate-500"
                                                >
                                                    {{
                                                        transactionExchangeRateContextLabel(
                                                            transaction,
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    v-if="
                                                        isBalanceAdjustmentTransaction(
                                                            transaction,
                                                        )
                                                    "
                                                    class="text-xs font-medium"
                                                    :class="
                                                        balanceAdjustmentEffectTone(
                                                            transaction,
                                                        )
                                                    "
                                                >
                                                    {{
                                                        balanceAdjustmentEffectLabel(
                                                            transaction,
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    class="text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    {{
                                                        formatDateLong(
                                                            transaction.date,
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    v-if="
                                                        creditCardCycleHelper(
                                                            transaction,
                                                        )
                                                    "
                                                    class="text-xs text-sky-700 dark:text-sky-300"
                                                >
                                                    {{
                                                        creditCardCycleHelper(
                                                            transaction,
                                                        )
                                                    }}
                                                </p>
                                            </div>
                                        </div>

                                        <div
                                            class="grid gap-2 text-xs text-slate-500 sm:grid-cols-2 dark:text-slate-400"
                                        >
                                            <div>
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.accountLabel',
                                                    )
                                                }}
                                                <span
                                                    class="break-words text-slate-700 dark:text-slate-200"
                                                    >{{
                                                        transaction.account_label
                                                    }}</span
                                                >
                                            </div>
                                            <div
                                                data-onboarding="transactions.references"
                                            >
                                                {{
                                                    transaction.is_transfer
                                                        ? t(
                                                              'transactions.sheet.grid.linkedAccountLabel',
                                                          )
                                                        : transaction.is_opening_balance
                                                          ? t(
                                                                'transactions.sheet.grid.openingReadOnly',
                                                            )
                                                          : t(
                                                                'transactions.sheet.grid.trackedItemLabel',
                                                            )
                                                }}
                                                <span
                                                    class="break-words text-slate-700 dark:text-slate-200"
                                                >
                                                    <TrackedItemIdentity
                                                        v-if="
                                                            !transaction.is_transfer &&
                                                            !transaction.is_opening_balance &&
                                                            transaction.tracked_item_label
                                                        "
                                                        :name="
                                                            transaction.tracked_item_label
                                                        "
                                                        :logo-url="
                                                            transaction.tracked_item_logo_url
                                                        "
                                                        compact
                                                    />
                                                    <template v-else>
                                                        {{
                                                            transaction.is_transfer
                                                                ? (transaction.related_account_label ??
                                                                  '—')
                                                                : '—'
                                                        }}
                                                    </template>
                                                </span>
                                            </div>
                                            <div>
                                                {{
                                                    t(
                                                        'transactions.sheet.grid.balanceLabel',
                                                    )
                                                }}
                                                <span
                                                    class="text-slate-700 dark:text-slate-200"
                                                >
                                                    <SensitiveValue
                                                        :value="
                                                            transaction.balance_after_raw ===
                                                            null
                                                                ? '—'
                                                                : formatCurrency(
                                                                      transaction.balance_after_raw,
                                                                      currency,
                                                                  )
                                                        "
                                                    />
                                                </span>
                                            </div>
                                        </div>

                                        <div class="flex justify-end">
                                            <TransactionRowActions
                                                :transaction="transaction"
                                                :can-edit="canEdit"
                                                :processing="
                                                    paymentConfirmationForm.processing ||
                                                    paymentProblemForm.processing ||
                                                    undoRefundForm.processing
                                                "
                                                :show-audit="
                                                    shouldShowTransactionAuditIcon(
                                                        transaction,
                                                    )
                                                "
                                                @action="
                                                    handleRowAction(
                                                        $event,
                                                        transaction,
                                                    )
                                                "
                                            />
                                        </div>
                                    </CardContent>
                                </Card>

                                <div
                                    v-if="displayedTransactions.length === 0"
                                    class="py-12 text-center text-sm text-slate-500 dark:text-slate-400"
                                >
                                    {{
                                        transactionSearch.trim() !== ''
                                            ? t(
                                                  'transactions.sheet.grid.searchEmptyState',
                                              )
                                            : t(
                                                  'transactions.sheet.grid.emptyState',
                                              )
                                    }}
                                </div>
                            </div>
                        </div>
                        <div ref="sharedResults" class="scroll-mt-24">
                            <SharedLedgerMovements
                                v-if="
                                    showShared &&
                                    sharedLedgerCounterparties.length > 0
                                "
                                v-model:counterparty="selectedAdvancedBy"
                                :movements="filteredSharedLedgerMovements"
                                :counterparties="sharedLedgerCounterparties"
                                :currency="currency"
                                :can-edit="canEdit"
                                @edit="openEdit"
                            />
                        </div>
                        <section
                            v-if="showDeleted"
                            class="m-4 rounded-xl border border-border bg-muted/20 p-4 sm:m-5"
                            data-testid="trash-recurring-plans"
                        >
                            <details class="group/trash-plans">
                                <summary
                                    class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 rounded-lg focus-visible:outline-2 focus-visible:outline-ring [&::-webkit-details-marker]:hidden"
                                >
                                    <span
                                        class="flex min-w-0 items-center gap-2 text-sm font-semibold"
                                        >{{ ui('Piani nel cestino')
                                        }}<Badge
                                            variant="secondary"
                                            :aria-label="
                                                ui('Totale piani nel cestino')
                                            "
                                            >{{
                                                deletedRecurringPlanTotal
                                            }}</Badge
                                        ></span
                                    >
                                    <ChevronDown
                                        class="size-4 shrink-0 transition-transform group-open/trash-plans:rotate-180 motion-reduce:transition-none"
                                        aria-hidden="true"
                                    />
                                </summary>
                                <div class="mt-3 space-y-3">
                                    <label
                                        for="deleted-plan-search"
                                        class="sr-only"
                                        >{{
                                            ui('Cerca piani nel cestino')
                                        }}</label
                                    >
                                    <Input
                                        id="deleted-plan-search"
                                        v-model="deletedPlanSearch"
                                        type="search"
                                        :placeholder="
                                            ui('Cerca piani nel cestino')
                                        "
                                        class="w-full sm:max-w-sm"
                                    />
                                    <p
                                        class="text-xs text-muted-foreground"
                                        role="status"
                                        aria-live="polite"
                                    >
                                        {{ ui('Risultati') }}:
                                        {{ deletedRecurringPlans.length }}
                                    </p>
                                    <div class="space-y-2">
                                        <div
                                            v-for="plan in paginatedDeletedPlans"
                                            :key="plan.uuid"
                                            class="flex min-w-0 flex-wrap items-center justify-between gap-3 rounded-xl border bg-muted/25 p-3"
                                        >
                                            <div class="min-w-0">
                                                <p
                                                    class="text-sm font-medium break-words"
                                                >
                                                    {{
                                                        recurringPlanHeading(
                                                            plan,
                                                            ui(
                                                                'Piano ricorrente',
                                                            ),
                                                        ).title
                                                    }}
                                                </p>
                                                <p
                                                    v-if="plan.reference"
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    {{ plan.reference }}
                                                </p>
                                                <p
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    {{ ui('Piano ricorrente') }}
                                                    ·
                                                    {{
                                                        formatDateShort(
                                                            plan.deleted_at,
                                                        )
                                                    }}
                                                </p>
                                            </div>
                                            <Button
                                                v-if="plan.can_restore"
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                :disabled="
                                                    restoringPlan !== null
                                                "
                                                @click="restorePlan(plan.uuid)"
                                            >
                                                <RotateCcw class="size-4" />{{
                                                    ui('Ripristina piano')
                                                }}
                                            </Button>
                                        </div>

                                        <p
                                            v-if="!deletedRecurringPlans.length"
                                            class="py-3 text-sm text-muted-foreground"
                                        >
                                            {{ ui('Nessun piano trovato') }}
                                        </p>
                                    </div>
                                    <nav
                                        v-if="deletedPlanPageCount > 1"
                                        :aria-label="ui('Paginazione piani')"
                                        class="flex flex-wrap items-center justify-center gap-3"
                                    >
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            :disabled="deletedPlanPage === 1"
                                            :aria-label="
                                                ui('Pagina precedente')
                                            "
                                            @click="deletedPlanPage--"
                                            ><ChevronLeft class="size-4" />{{
                                                ui('Pagina precedente')
                                            }}</Button
                                        >
                                        <span
                                            class="text-xs tabular-nums"
                                            aria-live="polite"
                                            >{{ deletedPlanPage }} /
                                            {{ deletedPlanPageCount }}</span
                                        >
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                deletedPlanPage ===
                                                deletedPlanPageCount
                                            "
                                            :aria-label="
                                                ui('Pagina successiva')
                                            "
                                            @click="deletedPlanPage++"
                                            >{{ ui('Pagina successiva')
                                            }}<ChevronRight class="size-4"
                                        /></Button>
                                    </nav>
                                </div>
                            </details>
                        </section>
                    </CardContent>
                </Card>

                <div
                    class="summary-rail relative min-w-0"
                    :style="{ '--summary-height': `${monthlySummaryHeight}px` }"
                >
                    <div class="summary-toggle-track hidden xl:block">
                        <TooltipProvider :delay-duration="150"
                            ><Tooltip
                                ><TooltipTrigger as-child>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="icon"
                                        class="summary-toggle"
                                        :aria-label="
                                            monthlySummaryOpen
                                                ? t(
                                                      'transactions.sheet.overview.collapse',
                                                  )
                                                : t(
                                                      'transactions.sheet.overview.expand',
                                                  )
                                        "
                                        :title="
                                            monthlySummaryOpen
                                                ? t(
                                                      'transactions.sheet.overview.collapse',
                                                  )
                                                : t(
                                                      'transactions.sheet.overview.expand',
                                                  )
                                        "
                                        :aria-expanded="monthlySummaryOpen"
                                        aria-controls="monthly-summary"
                                        @click="toggleMonthlySummary"
                                        ><ChevronRight
                                            v-if="monthlySummaryOpen"
                                            class="size-4" /><ChevronLeft
                                            v-else
                                            class="size-4"
                                    /></Button> </TooltipTrigger
                                ><TooltipContent
                                    position-strategy="fixed"
                                    side="left"
                                    >{{
                                        monthlySummaryOpen
                                            ? t(
                                                  'transactions.sheet.overview.collapse',
                                              )
                                            : t(
                                                  'transactions.sheet.overview.expand',
                                              )
                                    }}</TooltipContent
                                ></Tooltip
                            ></TooltipProvider
                        >
                    </div>
                    <div
                        id="monthly-summary"
                        ref="monthlySummaryElement"
                        class="summary-content space-y-4"
                    >
                        <Card
                            class="overflow-hidden border-white/70 bg-white/90 shadow-sm dark:border-white/10 dark:bg-slate-950/70"
                        >
                            <CardHeader
                                class="border-b border-slate-200/70 bg-slate-50/70 px-5 py-4 dark:border-white/10 dark:bg-slate-900/60"
                            >
                                <div class="space-y-1">
                                    <CardTitle
                                        class="text-base text-slate-950 dark:text-white"
                                    >
                                        {{
                                            t(
                                                'transactions.sheet.overview.title',
                                            )
                                        }}
                                    </CardTitle>
                                    <p
                                        class="text-sm text-slate-600 dark:text-slate-300"
                                    >
                                        {{
                                            t(
                                                'transactions.sheet.overview.description',
                                            )
                                        }}
                                    </p>
                                </div>
                            </CardHeader>
                            <CardContent class="space-y-4 p-5">
                                <div
                                    v-if="categoryFocus"
                                    :class="
                                        cn(
                                            'relative overflow-hidden rounded-[24px] border p-4',
                                            groupPanelTone(
                                                categoryFocus.item.group_key,
                                            ),
                                        )
                                    "
                                >
                                    <div
                                        :class="
                                            cn(
                                                'pointer-events-none absolute inset-0',
                                                groupGlowTone(
                                                    categoryFocus.item
                                                        .group_key,
                                                ),
                                            )
                                        "
                                    />
                                    <div class="relative z-10">
                                        <p
                                            :class="
                                                cn(
                                                    'inline-flex w-fit rounded-full px-2.5 py-1 text-xs font-semibold tracking-[0.16em] uppercase',
                                                    groupBadgeTone(
                                                        categoryFocus.item
                                                            .group_key,
                                                    ),
                                                )
                                            "
                                        >
                                            {{ categoryFocus.subtitle }}
                                        </p>
                                        <p
                                            class="mt-2 text-lg font-semibold text-slate-950 dark:text-white"
                                        >
                                            {{ categoryFocus.title }}
                                        </p>
                                        <div
                                            class="mt-4 grid gap-3 sm:grid-cols-2"
                                        >
                                            <div>
                                                <p
                                                    class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.overview.current',
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    class="mt-1 text-base font-semibold text-slate-950 dark:text-white"
                                                >
                                                    <SensitiveValue
                                                        variant="veil"
                                                        :value="
                                                            formatCurrency(
                                                                categoryFocus
                                                                    .item
                                                                    .actual_raw,
                                                                currency,
                                                            )
                                                        "
                                                    />
                                                </p>
                                            </div>
                                            <div>
                                                <p
                                                    class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.overview.planned',
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    class="mt-1 text-base font-semibold text-slate-950 dark:text-white"
                                                >
                                                    <SensitiveValue
                                                        variant="veil"
                                                        :value="
                                                            formatCurrency(
                                                                categoryFocus
                                                                    .item
                                                                    .budget_raw,
                                                                currency,
                                                            )
                                                        "
                                                    />
                                                </p>
                                            </div>
                                            <div>
                                                <p
                                                    class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.overview.remaining',
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    class="mt-1 text-base font-semibold text-emerald-700 dark:text-emerald-300"
                                                >
                                                    <SensitiveValue
                                                        variant="veil"
                                                        :value="
                                                            formatCurrency(
                                                                categoryFocus
                                                                    .item
                                                                    .remaining_raw,
                                                                currency,
                                                            )
                                                        "
                                                    />
                                                </p>
                                            </div>
                                            <div>
                                                <p
                                                    class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                >
                                                    {{
                                                        t(
                                                            'transactions.sheet.overview.excess',
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    class="mt-1 text-base font-semibold text-rose-700 dark:text-rose-300"
                                                >
                                                    <SensitiveValue
                                                        variant="veil"
                                                        :value="
                                                            formatCurrency(
                                                                categoryFocus
                                                                    .item
                                                                    .excess_raw,
                                                                currency,
                                                            )
                                                        "
                                                    />
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div
                                    v-else
                                    class="rounded-[24px] bg-slate-50/80 p-4 text-sm text-slate-600 dark:bg-slate-900/60 dark:text-slate-300"
                                >
                                    <template v-if="selectedInlineGroupKey">
                                        {{
                                            t(
                                                'transactions.sheet.overview.highlightedGroup',
                                            )
                                        }}
                                    </template>
                                    <template v-else>
                                        {{
                                            t(
                                                'transactions.sheet.overview.defaultDescription',
                                            )
                                        }}
                                    </template>
                                </div>

                                <div class="space-y-3">
                                    <div
                                        v-for="group in overviewGroups"
                                        :key="group.key"
                                        :class="
                                            cn(
                                                'relative overflow-hidden rounded-[22px] border p-4 transition-all',
                                                group.isHighlighted
                                                    ? `${groupPanelTone(group.key)} shadow-sm`
                                                    : 'border-slate-200 bg-white/70 dark:border-white/10 dark:bg-slate-950/40',
                                                group.isDimmed
                                                    ? 'opacity-55'
                                                    : '',
                                            )
                                        "
                                    >
                                        <div
                                            v-if="group.isHighlighted"
                                            :class="
                                                cn(
                                                    'pointer-events-none absolute inset-0',
                                                    groupGlowTone(group.key),
                                                )
                                            "
                                        />
                                        <div class="relative z-10">
                                            <div
                                                class="flex items-start justify-between gap-3"
                                            >
                                                <div>
                                                    <p
                                                        class="text-sm font-semibold text-slate-950 dark:text-white"
                                                    >
                                                        {{ group.label }}
                                                    </p>
                                                    <p
                                                        class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.sheet.overview.records',
                                                                {
                                                                    count: group.count,
                                                                },
                                                            )
                                                        }}
                                                    </p>
                                                </div>
                                                <div class="text-right">
                                                    <p
                                                        class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                    >
                                                        {{
                                                            t(
                                                                'transactions.sheet.overview.progress',
                                                            )
                                                        }}
                                                    </p>
                                                    <p
                                                        class="mt-1 text-sm font-semibold text-slate-950 dark:text-white"
                                                    >
                                                        {{
                                                            formatPercent(
                                                                group.progress_percentage,
                                                            )
                                                        }}
                                                    </p>
                                                </div>
                                            </div>

                                            <div class="mt-4 space-y-3">
                                                <div
                                                    class="grid grid-cols-2 gap-3 text-sm"
                                                >
                                                    <div>
                                                        <p
                                                            class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.sheet.overview.current',
                                                                )
                                                            }}
                                                        </p>
                                                        <p
                                                            class="mt-1 font-semibold text-slate-950 dark:text-white"
                                                        >
                                                            <SensitiveValue
                                                                :value="
                                                                    formatCurrency(
                                                                        group.actual_raw,
                                                                        currency,
                                                                    )
                                                                "
                                                            />
                                                        </p>
                                                    </div>
                                                    <div>
                                                        <p
                                                            class="text-xs tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                        >
                                                            {{
                                                                t(
                                                                    'transactions.sheet.overview.planned',
                                                                )
                                                            }}
                                                        </p>
                                                        <p
                                                            class="mt-1 font-semibold text-slate-950 dark:text-white"
                                                        >
                                                            <SensitiveValue
                                                                :value="
                                                                    formatCurrency(
                                                                        group.budget_raw,
                                                                        currency,
                                                                    )
                                                                "
                                                            />
                                                        </p>
                                                    </div>
                                                </div>

                                                <div class="space-y-2">
                                                    <div
                                                        class="h-2 rounded-full bg-slate-200 dark:bg-slate-800"
                                                    >
                                                        <div
                                                            :class="
                                                                cn(
                                                                    'h-2 rounded-full transition-all',
                                                                    groupProgressTone(
                                                                        group.key,
                                                                    ),
                                                                )
                                                            "
                                                            :style="{
                                                                width: progressWidth(
                                                                    group.progress_percentage,
                                                                ),
                                                            }"
                                                        />
                                                    </div>
                                                    <div
                                                        class="grid grid-cols-2 gap-3 text-xs"
                                                    >
                                                        <div>
                                                            <p
                                                                class="tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.sheet.overview.remaining',
                                                                    )
                                                                }}
                                                            </p>
                                                            <p
                                                                class="mt-1 font-semibold text-emerald-700 dark:text-emerald-300"
                                                            >
                                                                <SensitiveValue
                                                                    :value="
                                                                        formatCurrency(
                                                                            group.remaining_raw,
                                                                            currency,
                                                                        )
                                                                    "
                                                                />
                                                            </p>
                                                        </div>
                                                        <div class="text-right">
                                                            <p
                                                                class="tracking-[0.16em] text-slate-500 uppercase dark:text-slate-400"
                                                            >
                                                                {{
                                                                    t(
                                                                        'transactions.sheet.overview.excess',
                                                                    )
                                                                }}
                                                            </p>
                                                            <p
                                                                class="mt-1 font-semibold text-rose-700 dark:text-rose-300"
                                                            >
                                                                <SensitiveValue
                                                                    :value="
                                                                        formatCurrency(
                                                                            group.excess_raw,
                                                                            currency,
                                                                        )
                                                                    "
                                                                />
                                                            </p>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>

            <Dialog
                :open="auditTransaction !== null"
                @update:open="
                    (open) => {
                        if (!open) auditTransaction = null;
                    }
                "
                ><DialogContent
                    ><DialogHeader
                        ><DialogTitle>{{
                            t('transactions.sheet.actions.auditInfo')
                        }}</DialogTitle
                        ><DialogDescription v-if="auditTransaction"
                            >{{ transactionAuditCreatedLabel(auditTransaction)
                            }}<br />{{
                                transactionAuditUpdatedLabel(auditTransaction)
                            }}</DialogDescription
                        ></DialogHeader
                    ></DialogContent
                ></Dialog
            >
            <TransactionFormSheet
                :shared-management="sharedManagement"
                :template="activeTemplate"
                v-model:open="formOpen"
                :year="props.year"
                :month="props.month"
                :sheet="sheet"
                :transaction="editingTransaction"
                :confirm-shared-review="sharedReviewReturn !== null"
                @request-refund="requestRefund"
                @saved="returnFromSharedReview"
            />

            <Dialog
                :open="paymentConfirmationTransaction !== null"
                @update:open="
                    (open) => {
                        if (!open) closePaymentConfirmation();
                    }
                "
            >
                <DialogContent
                    @escape-key-down="
                        paymentConfirmationForm.processing &&
                        $event.preventDefault()
                    "
                    @interact-outside="
                        paymentConfirmationForm.processing &&
                        $event.preventDefault()
                    "
                >
                    <DialogHeader>
                        <DialogTitle>{{
                            t('transactions.sheet.confirmRegistration')
                        }}</DialogTitle>
                        <DialogDescription>{{
                            t(
                                'transactions.sheet.paymentConfirmation.description',
                            )
                        }}</DialogDescription>
                    </DialogHeader>
                    <dl
                        v-if="paymentConfirmationTransaction"
                        class="space-y-3 text-sm"
                    >
                        <div>
                            <dt class="text-muted-foreground">
                                {{
                                    t('transactions.sheet.grid.columns.detail')
                                }}
                            </dt>
                            <dd>
                                {{
                                    movementHeading(
                                        paymentConfirmationTransaction,
                                    ).title
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{
                                    t('transactions.sheet.grid.columns.amount')
                                }}
                            </dt>
                            <dd>
                                <SensitiveValue
                                    :value="
                                        formatCurrency(
                                            paymentConfirmationTransaction.amount_raw,
                                            transactionAmountCurrency(
                                                paymentConfirmationTransaction,
                                            ),
                                        )
                                    "
                                />
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{
                                    t(
                                        'transactions.sheet.grid.columns.accountResource',
                                    )
                                }}
                            </dt>
                            <dd>
                                {{
                                    paymentConfirmationTransaction.account_label
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('transactions.sheet.grid.columns.date') }}
                            </dt>
                            <dd>
                                {{
                                    formatDateLong(
                                        paymentConfirmationTransaction.date,
                                    )
                                }}
                            </dd>
                        </div>
                        <div
                            v-if="
                                paymentConfirmationTransaction
                                    .recurring_payment_links?.length
                            "
                        >
                            <dt class="text-muted-foreground">
                                {{
                                    t(
                                        'transactions.sheet.actions.openRecurring',
                                    )
                                }}
                            </dt>
                            <dd
                                v-for="link in paymentConfirmationTransaction.recurring_payment_links"
                                :key="link.occurrence_uuid"
                            >
                                {{ link.title }}
                            </dd>
                        </div>
                    </dl>
                    <p
                        v-for="(error, key) in paymentConfirmationForm.errors"
                        :key="key"
                        role="alert"
                        class="text-sm text-destructive"
                    >
                        {{ error }}
                    </p>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            :disabled="paymentConfirmationForm.processing"
                            @click="closePaymentConfirmation"
                            >{{
                                t('transactions.sheet.paymentProblem.cancel')
                            }}</Button
                        >
                        <Button
                            :disabled="paymentConfirmationForm.processing"
                            :aria-busy="paymentConfirmationForm.processing"
                            @click="confirmPaymentRegistration"
                            ><span
                                v-if="paymentConfirmationForm.processing"
                                role="status"
                                >{{
                                    t(
                                        'transactions.sheet.paymentConfirmation.processing',
                                    )
                                }}</span
                            ><span v-else>{{
                                t('transactions.sheet.confirmRegistration')
                            }}</span></Button
                        >
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <Dialog
                :open="undoRefundTransaction !== null"
                @update:open="
                    (open) => {
                        if (!open && !undoRefundForm.processing)
                            undoRefundTransaction = null;
                    }
                "
            >
                <DialogContent
                    @escape-key-down="
                        undoRefundForm.processing && $event.preventDefault()
                    "
                    @interact-outside="
                        undoRefundForm.processing && $event.preventDefault()
                    "
                >
                    <DialogHeader
                        ><DialogTitle>{{
                            t('transactions.sheet.actions.undoRefund')
                        }}</DialogTitle
                        ><DialogDescription>{{
                            t(
                                'transactions.sheet.paymentConfirmation.undoDescription',
                            )
                        }}</DialogDescription></DialogHeader
                    >
                    <p v-if="undoRefundTransaction" class="text-sm">
                        {{ movementHeading(undoRefundTransaction).title }} ·
                        {{ formatDateLong(undoRefundTransaction.date) }} ·
                        <SensitiveValue
                            :value="
                                formatCurrency(
                                    undoRefundTransaction.amount_raw,
                                    transactionAmountCurrency(
                                        undoRefundTransaction,
                                    ),
                                )
                            "
                        />
                    </p>
                    <p
                        v-for="(error, key) in undoRefundForm.errors"
                        :key="key"
                        role="alert"
                        class="text-sm text-destructive"
                    >
                        {{ error }}
                    </p>
                    <DialogFooter
                        ><Button
                            variant="outline"
                            :disabled="undoRefundForm.processing"
                            @click="undoRefundTransaction = null"
                            >{{
                                t('transactions.sheet.paymentProblem.cancel')
                            }}</Button
                        ><Button
                            :disabled="undoRefundForm.processing"
                            :aria-busy="undoRefundForm.processing"
                            @click="confirmUndoRefund"
                            >{{
                                t('transactions.sheet.actions.undoRefund')
                            }}</Button
                        ></DialogFooter
                    >
                </DialogContent>
            </Dialog>
            <Dialog
                :open="paymentProblemTransaction !== null"
                @update:open="
                    (open) => {
                        if (!open) closePaymentProblem();
                    }
                "
            >
                <DialogContent
                    class="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-lg"
                    @escape-key-down="
                        paymentProblemForm.processing && $event.preventDefault()
                    "
                    @interact-outside="
                        paymentProblemForm.processing && $event.preventDefault()
                    "
                >
                    <DialogHeader>
                        <DialogTitle class="flex items-center gap-2 pr-5"
                            ><TriangleAlert
                                class="size-5 shrink-0 text-amber-600 dark:text-amber-400"
                            />{{
                                t('transactions.sheet.paymentProblem.title')
                            }}</DialogTitle
                        >
                        <DialogDescription>{{
                            t('transactions.sheet.paymentProblem.description')
                        }}</DialogDescription>
                    </DialogHeader>
                    <div v-if="paymentProblemTransaction" class="space-y-4">
                        <div
                            class="space-y-1 rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm dark:border-white/10 dark:bg-slate-900/60"
                        >
                            <p class="font-medium break-words">
                                {{
                                    transactionCategoryLabel(
                                        paymentProblemTransaction,
                                    )
                                }}
                            </p>
                            <p
                                class="break-words text-slate-600 dark:text-slate-300"
                            >
                                {{
                                    movementHeading(paymentProblemTransaction)
                                        .title
                                }}
                            </p>
                            <p>
                                {{
                                    formatDateLong(
                                        paymentProblemTransaction.date,
                                    )
                                }}
                                ·
                                <SensitiveValue
                                    :value="
                                        formatCurrency(
                                            paymentProblemTransaction.amount_raw,
                                            transactionAmountCurrency(
                                                paymentProblemTransaction,
                                            ),
                                        )
                                    "
                                />
                            </p>
                        </div>
                        <div
                            class="space-y-2 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100"
                        >
                            <p>
                                {{
                                    t(
                                        'transactions.sheet.paymentProblem.effects',
                                    )
                                }}
                            </p>
                            <p>
                                {{
                                    t(
                                        'transactions.sheet.paymentProblem.nextStep',
                                    )
                                }}
                            </p>
                        </div>
                        <p
                            v-if="paymentProblemForm.errors.payment"
                            role="alert"
                            class="text-sm text-red-600"
                        >
                            {{ paymentProblemForm.errors.payment }}
                        </p>
                    </div>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            :disabled="paymentProblemForm.processing"
                            @click="closePaymentProblem"
                            >{{
                                t('transactions.sheet.paymentProblem.cancel')
                            }}</Button
                        >
                        <Button
                            variant="destructive"
                            :disabled="paymentProblemForm.processing"
                            @click="confirmPaymentProblem"
                            ><TriangleAlert class="mr-2 size-4" />{{
                                t('transactions.sheet.paymentProblem.confirm')
                            }}</Button
                        >
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                :open="refundingTransaction !== null"
                @update:open="
                    (value) => {
                        if (!value) {
                            refundingTransaction = null;
                            refundForm.clearErrors();
                        }
                    }
                "
            >
                <DialogContent class="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{{
                            t('transactions.sheet.dialog.refundTitle')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{
                                t('transactions.sheet.dialog.refundDescription')
                            }}
                        </DialogDescription>
                    </DialogHeader>

                    <div class="space-y-4">
                        <div
                            v-if="refundingTransaction"
                            class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm dark:border-white/10 dark:bg-slate-900/60"
                        >
                            <p
                                class="font-medium text-slate-950 dark:text-white"
                            >
                                {{
                                    transactionCategoryLabel(
                                        refundingTransaction,
                                    )
                                }}
                            </p>
                            <p class="mt-1 text-slate-600 dark:text-slate-300">
                                {{
                                    movementHeading(refundingTransaction).title
                                }}
                            </p>
                            <p
                                class="mt-3 text-xs text-slate-500 dark:text-slate-400"
                            >
                                {{ formatDateLong(refundingTransaction.date) }}
                                ·
                                <SensitiveValue
                                    :value="
                                        formatCurrency(
                                            refundingTransaction.amount_raw,
                                            currency,
                                        )
                                    "
                                />
                            </p>
                        </div>

                        <div class="space-y-2">
                            <label
                                class="text-sm font-medium text-slate-700 dark:text-slate-200"
                                for="refund-transaction-date"
                            >
                                {{ t('transactions.sheet.dialog.refundDate') }}
                            </label>
                            <AppDatePicker
                                id="refund-transaction-date"
                                v-model="refundForm.transaction_date"
                                :min="moveDateMin"
                                :max="moveDateMax"
                            />
                            <p
                                v-if="refundForm.errors.transaction_date"
                                class="text-sm text-rose-600 dark:text-rose-300"
                            >
                                {{ refundForm.errors.transaction_date }}
                            </p>
                            <p
                                v-if="refundTransactionError"
                                class="text-sm text-rose-600 dark:text-rose-300"
                            >
                                {{ refundTransactionError }}
                            </p>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            class="rounded-2xl"
                            @click="refundingTransaction = null"
                        >
                            {{ t('transactions.sheet.actions.cancel') }}
                        </Button>
                        <Button
                            type="button"
                            class="rounded-2xl"
                            @click="confirmRefund"
                        >
                            {{ t('transactions.sheet.dialog.refundConfirm') }}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                :open="deletingTransaction !== null"
                @update:open="
                    (value) => {
                        if (!value) {
                            deletingTransaction = null;
                        }
                    }
                "
            >
                <DialogContent class="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{{
                            t('transactions.sheet.dialog.deleteTitle')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{
                                t('transactions.sheet.dialog.deleteDescription')
                            }}
                        </DialogDescription>
                    </DialogHeader>

                    <div
                        v-if="deletingTransaction"
                        class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm dark:border-white/10 dark:bg-slate-900/60"
                    >
                        <p class="font-medium text-slate-950 dark:text-white">
                            {{ transactionCategoryLabel(deletingTransaction) }}
                        </p>
                        <p class="mt-1 text-slate-600 dark:text-slate-300">
                            {{ movementHeading(deletingTransaction).title }}
                        </p>
                        <p
                            class="mt-3 text-xs text-slate-500 dark:text-slate-400"
                        >
                            {{ formatDateLong(deletingTransaction.date) }} ·
                            <SensitiveValue
                                :value="
                                    formatCurrency(
                                        deletingTransaction.amount_raw,
                                        currency,
                                    )
                                "
                            />
                        </p>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            class="rounded-2xl"
                            @click="deletingTransaction = null"
                        >
                            {{ t('transactions.sheet.actions.cancel') }}
                        </Button>
                        <Button
                            type="button"
                            class="rounded-2xl bg-rose-600 text-white hover:bg-rose-700"
                            @click="confirmDelete"
                        >
                            {{ t('transactions.sheet.actions.deleteRow') }}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                :open="forceDeletingTransaction !== null"
                @update:open="
                    (value) => {
                        if (!value) {
                            forceDeletingTransaction = null;
                        }
                    }
                "
            >
                <DialogContent class="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{{
                            t('transactions.sheet.forceDeleteDialog.title')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{
                                t(
                                    'transactions.sheet.forceDeleteDialog.description',
                                )
                            }}
                        </DialogDescription>
                    </DialogHeader>

                    <div
                        v-if="forceDeletingTransaction"
                        class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm dark:border-rose-500/20 dark:bg-rose-500/10"
                    >
                        <p class="font-medium text-rose-950 dark:text-rose-100">
                            {{
                                transactionCategoryLabel(
                                    forceDeletingTransaction,
                                ) ?? forceDeletingTransaction.account_label
                            }}
                        </p>
                        <p class="mt-1 text-rose-700 dark:text-rose-200">
                            {{
                                movementHeading(forceDeletingTransaction).title
                            }}
                        </p>
                        <p
                            class="mt-3 text-xs text-rose-700/80 dark:text-rose-200/80"
                        >
                            {{ formatDateLong(forceDeletingTransaction.date) }}
                            ·
                            <SensitiveValue
                                :value="
                                    formatCurrency(
                                        forceDeletingTransaction.amount_raw,
                                        currency,
                                    )
                                "
                            />
                        </p>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            class="rounded-2xl"
                            @click="forceDeletingTransaction = null"
                        >
                            {{
                                t('transactions.sheet.forceDeleteDialog.cancel')
                            }}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            class="rounded-2xl"
                            @click="confirmForceDelete"
                        >
                            {{
                                t(
                                    'transactions.sheet.forceDeleteDialog.confirm',
                                )
                            }}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    </AppLayout>
</template>

<style scoped>
@property --summary-height {
    syntax: '*';
    inherits: true;
}

:global([data-slot='sidebar-inset']:has(.transaction-workspace)) {
    overflow-x: clip;
}

.transaction-workspace {
    grid-template-columns: minmax(0, 1fr);
}
.ledger-table :deep(td) {
    overflow-wrap: anywhere;
}
.ledger-table :deep(td > div),
.ledger-table :deep(td > p) {
    min-width: 0;
    max-width: 100%;
}
.ledger-table :deep(td:nth-child(7) span) {
    max-width: 100%;
}
.ledger-table :deep(td:nth-child(7) img) {
    max-width: 100%;
}
.ledger-table :deep(td button),
.ledger-table :deep(td input) {
    max-width: 100%;
}
.ledger-table :deep(td button) {
    overflow: hidden;
}
/*noinspection CssUnusedSymbol*/
.ledger-table :deep(td .pr-14) {
    padding-right: 1.5rem;
    padding-left: 0.25rem;
}
.ledger-table :deep(td > .flex),
.ledger-table :deep(td label) {
    flex-wrap: wrap;
    gap: 0.25rem;
}
/*noinspection CssUnusedSymbol*/
.ledger-table :deep(td .grid.rounded-2xl) {
    padding: 0.25rem;
}
.ledger-table :deep(th) {
    overflow-wrap: anywhere;
}
/*noinspection CssUnusedSymbol*/
.ledger-table :deep(td .whitespace-nowrap) {
    white-space: normal;
}
@media (min-width: 1280px) {
    .transaction-workspace {
        transition: grid-template-columns 450ms ease-in-out;
    }
    .transaction-workspace.summary-open {
        grid-template-columns: minmax(0, 1fr) 300px;
    }
    .transaction-workspace.summary-closed {
        grid-template-columns: minmax(0, 1fr) 36px;
    }
    .summary-rail {
        position: sticky;
        top: min(1rem, calc(100dvh - var(--summary-height, 0px) - 1rem));
        align-self: start;
    }
    .summary-toggle-track {
        position: absolute;
        inset: 0 auto 0 -18px;
        width: 36px;
        pointer-events: none;
    }
    .summary-toggle {
        position: absolute;
        top: 50%;
        transform: translateY(-50%);
        display: flex;
        width: 36px;
        height: 44px;
        pointer-events: auto;
        border-radius: 8px;
        background: var(--background);
        z-index: 1;
    }
    .summary-content {
        transform: translateX(0);
        opacity: 1;
        transition:
            transform 450ms ease-in-out,
            opacity 450ms ease-in-out,
            display 450ms allow-discrete;
    }
    .summary-closed .summary-content {
        transform: translateX(24px);
        opacity: 0;
        display: none;
        pointer-events: none;
    }
    @starting-style {
        .summary-content {
            transform: translateX(24px);
            opacity: 0;
        }
    }
    .summary-closed .summary-rail {
        position: relative;
        top: auto;
        align-self: stretch;
        min-height: 44px;
    }
    .summary-closed .summary-toggle-track {
        position: sticky;
        top: calc(50dvh - 22px);
        height: 44px;
    }
    .summary-closed .summary-toggle {
        background: var(--background);
    }
    .summary-content > :first-child {
        padding-left: 18px;
    }
}
@media (min-width: 1536px) {
    .transaction-workspace.summary-open {
        grid-template-columns: minmax(0, 1fr) 340px;
    }
}
@media (prefers-reduced-motion: reduce) {
    .transaction-workspace,
    .summary-content {
        transition: none;
    }
}
</style>
