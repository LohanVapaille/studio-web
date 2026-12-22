<?php

namespace App\Filament\Pages\Budget;

use App\Services\BudgetFormData;
use Illuminate\Foundation\Vite;

/**
 * Styles et scripts du budget perso.
 * Le panel est en mode SPA (navigation sans rechargement) : ils sont chargés sur toutes les pages
 * du panel pour être déjà là quand on arrive sur le budget depuis une autre page.
 */
final class BudgetAssets
{
    public static function isBudgetPage(): bool
    {
        return request()->routeIs('filament.admin.pages.budget*', 'filament.admin.resources.budget*', 'filament.admin.budget.configuration.*');
    }

    public static function head(): string
    {
        $vite = app(Vite::class);

        return ($vite->isRunningHot() ? $vite->reactRefresh()?->toHtml() : '')
            . $vite(['resources/css/admin/budget.scss', 'resources/js/admin/budget.js', 'resources/js/admin/budget-app/main.js'])->toHtml();
    }

    /** Props initiales d'une vue React, en JSON (Blade l'échappe dans l'attribut data-props). */
    public static function props(array $data): string
    {
        return json_encode([...$data, 'urls' => \App\Services\BudgetViewData::urls()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Bouton « + » et modale d'ajout : partout dans le budget sauf sur la page d'ajout elle-même. */
    public static function fab(): string
    {
        if (! self::isBudgetPage() || request()->routeIs('filament.admin.pages.budget.ajouter')) {
            return '';
        }

        return view('filament.pages.budget.partials.fab', [
            'state' => app(BudgetFormData::class)->build(),
            'endpoints' => self::endpoints(),
            'pageUrl' => BudgetQuickAdd::getUrl(),
        ])->render();
    }

    /** @return array{state: string, store: string, destroy: string} */
    public static function endpoints(): array
    {
        return [
            'state' => route('filament.admin.budget.api.state'),
            'store' => route('filament.admin.budget.api.store'),
            'destroy' => route('filament.admin.budget.api.destroy', ['transaction' => '__ID__']),
        ];
    }
}
