// Montage d'une vue React du budget (chargé à la demande par main.js).
import { StrictMode } from "react";
import { createRoot } from "react-dom/client";

const VIEWS = {
    dashboard: () => import("./views/Dashboard"),
    statistics: () => import("./views/Statistics"),
};

export async function mount(el) {
    const load = VIEWS[el.dataset.budgetApp];
    if (!load) return null;

    const { default: View } = await load();
    const { urls, ...initial } = JSON.parse(el.dataset.props);
    const root = createRoot(el);
    root.render(
        <StrictMode>
            <View initial={initial} urls={urls} />
        </StrictMode>,
    );
    return root;
}
