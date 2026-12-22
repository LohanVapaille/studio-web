// Navigation : liens vers les autres pages du panel sans rechargement (mode SPA de Filament / Livewire).

export function navigate(event, href) {
    if (!href || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    if (window.Livewire?.navigate) {
        event.preventDefault();
        window.Livewire.navigate(href);
    }
}

/** Lien vers la liste des opérations avec ses filtres (équivalent de BudgetOperationsLink). */
export function operationsUrl(base, filters = {}) {
    const url = new URL(base, window.location.origin);
    Object.entries(filters).forEach(([name, value]) => {
        if (value !== null && value !== undefined && value !== "") url.searchParams.set(`filters[${name}][value]`, value);
    });
    return url.pathname + url.search;
}

/** Met à jour l'adresse (mois, onglet…) sans recharger, en gardant l'état d'historique de Livewire. */
export function syncQuery(params) {
    const url = new URL(window.location.href);
    Object.entries(params).forEach(([key, value]) => {
        if (value === null || value === undefined || value === "") url.searchParams.delete(key);
        else url.searchParams.set(key, value);
    });
    if (url.href !== window.location.href) window.history.replaceState(window.history.state, "", url.href);
}

/** Paramètre de l'adresse actuelle. */
export const queryParam = (name) => new URL(window.location.href).searchParams.get(name);
