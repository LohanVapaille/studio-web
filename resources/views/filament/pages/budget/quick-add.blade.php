<x-filament-panels::page>
    <div class="bdg bqa-root bqa-page" x-data="budgetQuickAdd(@js($state), @js($endpoints))">
        @include('filament.pages.budget.partials.quick-add-form', ['idPrefix' => 'bqa-page', 'autofocus' => true])
        @include('filament.pages.budget.partials.toast')
    </div>
</x-filament-panels::page>
