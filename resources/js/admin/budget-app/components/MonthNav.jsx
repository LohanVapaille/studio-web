import { ucfirst } from "../lib/format";

/** Sélecteur de mois : flèches, liste, « Aujourd'hui ». Tout change sur place, sans rechargement. */
export default function MonthNav({ month, options, isCurrent, onChange, shift, loading }) {
    return (
        <nav className="bdg-month" aria-label="Choisir le mois" aria-busy={loading || undefined}>
            <button type="button" className="bdg-month__arrow" aria-label="Mois précédent" onClick={() => onChange(shift(month, -1))}>
                ‹
            </button>
            <label className="bdg-sr" htmlFor="bdg-month-select">
                Mois affiché
            </label>
            <select id="bdg-month-select" className="bdg-month__select" value={month} onChange={(e) => onChange(e.target.value)}>
                {options.map((o) => (
                    <option key={o.value} value={o.value}>
                        {ucfirst(o.label)}
                    </option>
                ))}
            </select>
            <button type="button" className="bdg-month__arrow" aria-label="Mois suivant" onClick={() => onChange(shift(month, 1))}>
                ›
            </button>
            {!isCurrent && (
                <button type="button" className="bdg-month__today" onClick={() => onChange(null)}>
                    Aujourd'hui
                </button>
            )}
            {loading && <span className="bdg-loading" role="status">Chargement…</span>}
        </nav>
    );
}
