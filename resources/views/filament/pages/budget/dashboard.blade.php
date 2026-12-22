{{-- Tableau de bord du budget : vue React (resources/js/admin/budget-app/views/Dashboard.jsx). --}}
<x-filament-panels::page>
    <div wire:ignore data-budget-app="dashboard" data-props="{{ $this->props() }}">
        <div class="bdg"><p class="bdg-empty">Chargement du tableau de bord…</p></div>
    </div>
</x-filament-panels::page>
