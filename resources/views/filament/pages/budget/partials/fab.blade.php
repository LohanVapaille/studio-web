{{-- Bouton « + » flottant + modale d'ajout (bottom sheet sur mobile), sur toutes les pages du budget. --}}
<div class="bdg bqa-root" x-data="budgetQuickAdd(@js($state), @js($endpoints), { modal: true })"
     x-on:keydown.escape.window="open && close()">
    <button type="button" class="bqa-fab" x-ref="fab" x-on:click="openModal()"
            aria-label="Ajouter une opération" aria-haspopup="dialog" :aria-expanded="open">
        <span aria-hidden="true">+</span>
    </button>

    <div class="bqa-modal" x-show="open" x-cloak>
        <div class="bqa-modal__backdrop" x-show="open" x-transition.opacity x-on:click="close()"></div>
        <div class="bqa-modal__sheet" role="dialog" aria-modal="true" aria-labelledby="bqa-modal-title"
             x-show="open" x-transition:enter="bqa-sheet-enter" x-transition:enter-start="bqa-sheet-from" x-trap.noscroll="open">
            <header class="bqa-modal__head">
                <h2 id="bqa-modal-title" class="bqa-modal__title">Nouvelle opération</h2>
                <a href="{{ $pageUrl }}" class="bqa-link">Plein écran</a>
                <button type="button" class="bqa-modal__close" x-on:click="close()" aria-label="Fermer">×</button>
            </header>
            @include('filament.pages.budget.partials.quick-add-form', ['idPrefix' => 'bqa-modal', 'autofocus' => false])
        </div>
    </div>

    @include('filament.pages.budget.partials.toast')
</div>
