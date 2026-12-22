import { useCallback, useEffect, useRef, useState } from "react";
import { request } from "./api";

// Données d'une vue pour un mois, avec cache : revenir sur un mois déjà vu est instantané,
// et les mois voisins sont préchargés en tâche de fond.
const caches = { dashboard: new Map(), statistics: new Map() };

const shiftMonth = (month, by) => {
    const [y, m] = month.split("-").map(Number);
    const d = new Date(y, m - 1 + by, 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
};

export function useMonthData(view, initial, apiUrl) {
    const cache = caches[view];
    const [data, setData] = useState(initial);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const wanted = useRef(initial.month);

    useEffect(() => {
        cache.set(initial.month, initial);
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const fetchMonth = useCallback(
        (month) => {
            const url = new URL(apiUrl, window.location.origin);
            url.searchParams.set("month", month);
            return request(url.toString()).then((json) => {
                cache.set(json.month, json);
                return json;
            });
        },
        [apiUrl, cache],
    );

    const prefetch = useCallback(
        (month) => {
            const idle = window.requestIdleCallback ?? ((fn) => setTimeout(fn, 300));
            idle(() => [shiftMonth(month, -1), shiftMonth(month, 1)].forEach((m) => cache.has(m) || fetchMonth(m).catch(() => {})));
        },
        [cache, fetchMonth],
    );

    const load = useCallback(
        (month, { force = false } = {}) => {
            wanted.current = month;
            setError(null);
            if (!force && cache.has(month)) {
                setData(cache.get(month));
                prefetch(month);
                return;
            }
            setLoading(true);
            fetchMonth(month)
                .then((json) => {
                    if (wanted.current === month) setData(json);
                    prefetch(month);
                })
                .catch((e) => wanted.current === month && setError(e.message))
                .finally(() => wanted.current === month && setLoading(false));
        },
        [cache, fetchMonth, prefetch],
    );

    // Une opération a changé (modale « + », bouton « Enregistrer ») : tout le cache est périmé
    const reload = useCallback(() => {
        cache.clear();
        load(wanted.current, { force: true });
    }, [cache, load]);

    useEffect(() => {
        window.addEventListener("budget:updated", reload);
        prefetch(initial.month);
        return () => window.removeEventListener("budget:updated", reload);
    }, [reload]); // eslint-disable-line react-hooks/exhaustive-deps

    return { data, loading, error, load, reload, shiftMonth };
}
