/** Barre de progression budget (rempli + part encore prévue en hachuré). */
export default function Bar({ ratio, planned = 0, budget }) {
    const fill = Math.min(100, Math.round(ratio * 1000) / 10);
    const plannedWidth = planned > 0 && ratio < 1 && budget ? Math.min(100 - fill, Math.round((planned / budget) * 1000) / 10) : 0;

    return (
        <span className="bdg-bar" role="presentation">
            <span className="bdg-bar__fill" style={{ width: `${fill}%` }} />
            {plannedWidth > 0 && <span className="bdg-bar__planned" style={{ width: `${plannedWidth}%` }} />}
        </span>
    );
}
