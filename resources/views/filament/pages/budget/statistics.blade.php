{{-- Statistiques du budget : vue React (resources/js/admin/budget-app/views/Statistics.jsx). --}}
<x-filament-panels::page>
    <div wire:ignore data-budget-app="statistics" data-props="{{ $this->props() }}">
        <div class="bdg"><p class="bdg-empty">Chargement des statistiques…</p></div>
    </div>
</x-filament-panels::page>
