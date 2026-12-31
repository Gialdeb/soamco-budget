<?php

namespace App\Support\ContextualHelp;

use App\Http\Resources\ContextualHelp\CurrentContextualHelpResource;
use App\Models\ContextualHelpEntry;
use App\Models\KnowledgeArticle;
use App\Supports\Locale\LocaleResolver;
use Illuminate\Http\Request;

class CurrentContextualHelpResolver
{
    public function __construct(
        protected LocaleResolver $localeResolver,
        protected ContextualHelpCache $contextualHelpCache,
    ) {}

    /**
     * @return array<int, array{key: string, label: string, description: string, route_names: array<int, string>}>
     */
    public function options(): array
    {
        $options = [
            [
                'key' => 'dashboard',
                'label' => 'Dashboard',
                'description' => 'Panoramica iniziale con indicatori, trend e controlli rapidi del periodo.',
                'route_names' => ['dashboard', 'dashboard.data'],
            ],
            [
                'key' => 'transactions',
                'label' => 'Transactions',
                'description' => 'Registro movimenti, filtro periodo e operazioni quotidiane sui movimenti.',
                'route_names' => ['transactions.index', 'transactions.show'],
            ],
            [
                'key' => 'recurring-entries',
                'label' => 'Recurring Entries',
                'description' => 'Gestione ricorrenze operative, pause, riprese e conversione delle occorrenze.',
                'route_names' => ['recurring-entries.index', 'recurring-entries.show'],
            ],
            ...((bool) config('features.credits_debts.enabled') ? [[
                'key' => 'credits-debts',
                'label' => 'Credits and Debts',
                'description' => 'Gestione crediti da incassare e debiti da pagare senza alterare subito i saldi reali.',
                'route_names' => ['credits-debts.index', 'credits-debts.show'],
            ]] : []),
            [
                'key' => 'budget-planning',
                'label' => 'Budget Planning',
                'description' => 'Preventivazione annuale per categoria, mese e conto condiviso quando presente.',
                'route_names' => ['budget-planning', 'budget-planning.data'],
            ],
            [
                'key' => 'categories',
                'label' => 'Categories',
                'description' => 'Gestione categorie personali e struttura gerarchica usata nei movimenti.',
                'route_names' => ['categories.edit'],
            ],
            [
                'key' => 'profile',
                'label' => 'Profile',
                'description' => 'Impostazioni profilo, preferenze personali e configurazione del proprio account.',
                'route_names' => ['profile.edit'],
            ],
            [
                'key' => 'exchange-rates',
                'label' => 'Exchange Rates',
                'description' => 'Consultazione dei tassi disponibili per il periodo e verifica delle conversioni.',
                'route_names' => ['exchange-rates.edit'],
            ],
            [
                'key' => 'banks',
                'label' => 'Banks',
                'description' => 'Anagrafica banche personali collegate ai conti e gestione delle fonti bancarie.',
                'route_names' => ['banks.edit'],
            ],
            [
                'key' => 'tracked-items',
                'label' => 'Tracked Items',
                'description' => 'Riferimenti, entita tracciate e tassonomia usata per collegare movimenti e ricorrenze.',
                'route_names' => ['tracked-items.edit'],
            ],
            [
                'key' => 'accounts',
                'label' => 'Accounts',
                'description' => 'Gestione conti, stato attivo, conto predefinito e vincoli di bilancio di base.',
                'route_names' => ['accounts.edit'],
            ],
            [
                'key' => 'years',
                'label' => 'Years',
                'description' => 'Gestione annualita disponibili, anno attivo e chiusura dei periodi storici.',
                'route_names' => ['years.edit'],
            ],
            [
                'key' => 'shared-categories',
                'label' => 'Shared Categories',
                'description' => 'Categorie condivise collegate agli account condivisi.',
                'route_names' => ['shared-categories.edit'],
            ],
            [
                'key' => 'exports',
                'label' => 'Exports',
                'description' => 'Scelta dataset/formato e download dei dati esportabili.',
                'route_names' => ['exports.edit'],
            ],
            [
                'key' => 'support',
                'label' => 'Support',
                'description' => 'Invio richieste di supporto dopo aver consultato la guida pubblica.',
                'route_names' => ['support.index'],
            ],
        ];

        return array_map(fn (array $option): array => [
            ...$option,
            'label' => __('contextual_help.'.$option['key'].'.label'),
            'description' => __('contextual_help.'.$option['key'].'.description'),
        ], $options);
    }

    /**
     * @return array<int, string>
     */
    public function supportedPageKeys(): array
    {
        return collect($this->options())
            ->pluck('key')
            ->all();
    }

    public function resolvePageKey(Request $request): ?string
    {
        foreach ($this->options() as $option) {
            if ($request->routeIs(...$option['route_names'])) {
                return $option['key'];
            }
        }

        return null;
    }

    public function resolveForRequest(Request $request): ?ContextualHelpEntry
    {
        $pageKey = $this->resolvePageKey($request);

        return $pageKey === null ? null : $this->resolveForPageKey($pageKey, $request);
    }

    public function resolveForPageKey(string $pageKey, Request $request): ?ContextualHelpEntry
    {
        $request->attributes->set(
            'contextual_help_locale',
            $this->localeResolver->current($request),
        );
        $request->attributes->set(
            'contextual_help_fallback_locale',
            $this->localeResolver->fallback(),
        );

        return ContextualHelpEntry::query()
            ->published()
            ->where('page_key', $pageKey)
            ->with([
                'translations',
                'knowledgeArticle.translations',
                'knowledgeArticle.section.translations',
            ])
            ->ordered()
            ->first();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolvePayloadForRequest(Request $request): ?array
    {
        $pageKey = $this->resolvePageKey($request);

        return $pageKey === null ? null : $this->payloadForPageKey($pageKey, $request);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function payloadForPageKey(string $pageKey, Request $request): ?array
    {
        $locale = $this->localeResolver->current($request);

        return $this->contextualHelpCache->remember(
            $pageKey,
            $locale,
            function () use ($pageKey, $request): ?array {
                $entry = $this->resolveForPageKey($pageKey, $request);

                if ($entry === null) {
                    return null;
                }

                return (new CurrentContextualHelpResource($entry))
                    ->resolve($request);
            },
        );
    }

    public function publicKnowledgeArticle(?KnowledgeArticle $knowledgeArticle): ?KnowledgeArticle
    {
        if ($knowledgeArticle === null) {
            return null;
        }

        if (! $knowledgeArticle->is_published || ! (bool) $knowledgeArticle->section?->is_published) {
            return null;
        }

        return $knowledgeArticle;
    }
}
