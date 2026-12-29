<?php

namespace App\Supports;

class EnabledFeatures
{
    /**
     * The optional features clients show or hide, for the web pages and the mobile API alike.
     *
     * @return array{imports_enabled: bool, reports_enabled: bool, credits_debts_enabled: bool, report_sections: array{kpis_enabled: bool, categories_enabled: bool, accounts_enabled: bool}, push_notifications_enabled: bool}
     */
    public static function toArray(): array
    {
        return [
            'imports_enabled' => (bool) config('features.imports.enabled'),
            'reports_enabled' => (bool) config('features.reports.enabled'),
            'credits_debts_enabled' => (bool) config('features.credits_debts.enabled'),
            'report_sections' => [
                'kpis_enabled' => (bool) config('features.reports.sections.kpis'),
                'categories_enabled' => (bool) config('features.reports.sections.categories'),
                'accounts_enabled' => (bool) config('features.reports.sections.accounts'),
            ],
            'push_notifications_enabled' => (bool) config('features.push_notifications.enabled'),
        ];
    }
}
