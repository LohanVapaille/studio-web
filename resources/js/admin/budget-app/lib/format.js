// Formats identiques à App\Support\Money (espace fine insécable en milliers, insécable avant € et %).

const formatters = new Map();

const formatter = (decimals) => {
    if (!formatters.has(decimals)) {
        formatters.set(
            decimals,
            new Intl.NumberFormat("fr-FR", { minimumFractionDigits: decimals, maximumFractionDigits: decimals, useGrouping: true }),
        );
    }
    return formatters.get(decimals);
};

/** « 1 234,50 € », « −12,00 € », « +1 500,00 € » (signed) */
export function eur(amount, { decimals = 2, signed = false } = {}) {
    const value = Math.round((Number(amount) || 0) * 100) / 100;
    const body = formatter(decimals).format(Math.abs(value)).replace(/[\s\u00a0]/g, "\u202f") + "\u00a0€";
    if (value < 0) return "−" + body;
    if (signed && value > 0) return "+" + body;
    return body;
}

/** 0.4 → « 40 % » ; null → « — » */
export const pct = (ratio) => (ratio === null || ratio === undefined ? "—" : formatter(0).format(ratio * 100).replace(/[\s\u00a0]/g, "\u202f") + "\u00a0%");

export const ucfirst = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : s);

/** Écart avec le mois précédent : « ▲ +12,00 € », « ▼ −3,00 € », « = » */
export const delta = (d) => (d === 0 ? "=" : (d > 0 ? "▲ +" : "▼ −") + eur(Math.abs(d)));
export const deltaClass = (d) => (d > 0 ? "is-bad" : d < 0 ? "is-good" : "");

export const cx = (...classes) => classes.filter(Boolean).join(" ");
