// Appels JSON au back-office (session + CSRF de Filament).

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? "";

export async function request(url, { method = "GET", body } = {}) {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-CSRF-TOKEN": csrfToken(),
            "X-Requested-With": "XMLHttpRequest",
        },
        credentials: "same-origin",
        body: body ? JSON.stringify(body) : undefined,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(response.status === 401 || response.status === 419 ? "Session expirée : recharge la page." : "Erreur, réessaie.");
        error.status = response.status;
        error.data = data;
        throw error;
    }
    return data;
}

/** Notification Filament (en haut à droite), comme côté PHP. */
export function notify(title, status = "success") {
    const N = window.FilamentNotification;
    if (N) new N().title(title)[status]().send();
}

/** Prévenir les autres composants (modale « + », listes Livewire) qu'une opération a changé. */
export function broadcastUpdate() {
    window.Livewire?.dispatch("budget-updated");
    window.dispatchEvent(new CustomEvent("budget:updated"));
}
