import { eur } from "../lib/format";

/** Tableau catégories × mois d'une année. Un clic sur un mois l'affiche (sans rechargement). */
export default function Matrix({ matrix, withBudget, caption, selected, onSelectMonth }) {
    const cols = 15 + (withBudget ? 1 : 0);

    return (
        <div className="bdg-table-wrap">
            <table className="bdg-table bdg-matrix">
                <caption className="bdg-sr">{caption}</caption>
                <thead>
                    <tr>
                        <th scope="col">Catégorie</th>
                        {matrix.months.map((m) => (
                            <th key={m.month} scope="col" className={selected === m.month ? "is-selected" : undefined} aria-current={selected === m.month || undefined}>
                                <a
                                    href={`?month=${m.month}`}
                                    onClick={(e) => {
                                        e.preventDefault();
                                        onSelectMonth(m.month);
                                    }}
                                >
                                    {m.label}
                                </a>
                            </th>
                        ))}
                        <th scope="col">Total</th>
                        <th scope="col">Moy. / mois</th>
                        {withBudget && <th scope="col">Budget</th>}
                    </tr>
                </thead>
                <tbody>
                    {matrix.rows.length === 0 && (
                        <tr>
                            <td colSpan={cols} className="bdg-empty">
                                Aucune donnée pour cette année.
                            </td>
                        </tr>
                    )}
                    {matrix.rows.map((row) => (
                        <tr key={row.projectId ? `p${row.projectId}` : row.id ?? "none"}>
                            <th scope="row">
                                <span aria-hidden="true">{row.icon}</span> {row.name}
                            </th>
                            {matrix.months.map((m) => {
                                const value = row.values[m.month];
                                const ratio = withBudget && row.budget ? value / row.budget : null;
                                const state = ratio === null ? "" : ratio > 1 ? "is-over" : ratio >= 0.8 ? "is-warn" : "";
                                return (
                                    <td key={m.month} className={`${state} ${value === 0 ? "is-zero" : ""}`.trim() || undefined}>
                                        {value === 0 ? "·" : eur(value, { decimals: 0 })}
                                        {state === "is-over" && (
                                            <span className="bdg-matrix__flag" title="Budget dépassé">
                                                ▲<span className="bdg-sr"> budget dépassé</span>
                                            </span>
                                        )}
                                    </td>
                                );
                            })}
                            <td className="bdg-matrix__total">{eur(row.total)}</td>
                            <td>{eur(row.average)}</td>
                            {withBudget && <td>{row.budget !== null ? eur(row.budget, { decimals: 0 }) : "—"}</td>}
                        </tr>
                    ))}
                </tbody>
                {matrix.rows.length > 0 && (
                    <tfoot>
                        <tr>
                            <th scope="row">Total</th>
                            {matrix.months.map((m) => (
                                <td key={m.month}>{matrix.totals[m.month] === 0 ? "·" : eur(matrix.totals[m.month], { decimals: 0 })}</td>
                            ))}
                            <td className="bdg-matrix__total">{eur(matrix.total)}</td>
                            <td>{eur(matrix.total / Math.max(1, matrix.elapsed))}</td>
                            {withBudget && <td>{eur(matrix.rows.reduce((sum, r) => sum + (r.budget ?? 0), 0), { decimals: 0 })}</td>}
                        </tr>
                    </tfoot>
                )}
            </table>
        </div>
    );
}
