{{-- Toast « Opération ajoutée · Annuler » (6 s), piloté par budgetQuickAdd. --}}
<div class="bqa-toast" x-show="toast.visible" x-transition x-cloak role="status" aria-live="polite">
    <span x-text="toast.message"></span>
    <button type="button" class="bqa-toast__undo" x-show="toast.undoId" x-on:click="undo()">Annuler</button>
</div>
