/** Onglets au style Filament (fi-tabs), changés côté navigateur : instantané. */
export default function Tabs({ tabs, active, onChange, label }) {
    return (
        <nav className="fi-tabs bdg-tabs" aria-label={label} role="tablist">
            {Object.entries(tabs).map(([key, text]) => (
                <button
                    key={key}
                    type="button"
                    role="tab"
                    aria-selected={active === key}
                    className={`fi-tabs-item${active === key ? " fi-active" : ""}`}
                    onClick={() => onChange(key)}
                >
                    <span className="fi-tabs-item-label">{text}</span>
                </button>
            ))}
        </nav>
    );
}
