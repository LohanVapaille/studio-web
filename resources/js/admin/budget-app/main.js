// Vues React du budget perso (tableau de bord, statistiques), montées dans les pages Filament.
// Ce fichier est minuscule et chargé partout : React, les vues et Chart.js ne sont téléchargés
// que sur une page qui contient une vue ([data-budget-app]).
// Le panel est en mode SPA : on monte à chaque navigation (livewire:navigated) et on démonte avant de partir.
const roots = new Map();

function mountAll() {
    const elements = document.querySelectorAll("[data-budget-app]");
    if (!elements.length) return;

    import("./mount.jsx").then(({ mount }) => {
        elements.forEach(async (el) => {
            if (roots.has(el)) return;
            roots.set(el, null); // réservé pendant le chargement
            const root = await mount(el);
            if (!roots.has(el) || !el.isConnected) return root?.unmount(); // page quittée entre-temps
            roots.set(el, root);
        });
    });
}

function unmountAll() {
    roots.forEach((root) => root?.unmount());
    roots.clear();
}

document.addEventListener("livewire:navigated", mountAll);
document.addEventListener("livewire:navigating", unmountAll);
if (document.readyState !== "loading") mountAll();
else document.addEventListener("DOMContentLoaded", mountAll);
