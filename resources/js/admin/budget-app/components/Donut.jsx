import { useState } from "react";
import { eur, pct } from "../lib/format";
import Link from "./Link";

// Palette catégorielle vérifiée (daltonisme, ordre fixe, anneau refermé) : 6 couleurs, puis « Autres » en gris.
const PALETTE = ["#257de0", "#f47230", "#00b894", "#f2a600", "#ee7fac", "#008a17"];
const OTHER = "#94a3b8";

/**
 * Donut de répartition par catégorie : total au centre (ou la part survolée), légende chiffrée à côté.
 * La légende porte nom, montant et part : la couleur n'est jamais seule à identifier une catégorie.
 */
export default function Donut({ dist, title, type, empty, linkFor }) {
    const [active, setActive] = useState(null);
    const gap = dist.slices.length > 1 ? 0.6 : 0; // 2px de surface entre deux parts
    let offset = 0;
    const slices = dist.slices.map((s, i) => {
        const len = s.share * 100;
        const slice = {
            ...s,
            fill: s.isOther ? OTHER : s.color || PALETTE[i] || OTHER,
            dash: Math.max(0.01, len - gap),
            offset: 25 - offset, // départ à midi, sens horaire
        };
        offset += len;
        return slice;
    });
    const current = active === null ? null : slices[active];

    return (
        <section className="bdg-card bdg-donut-card" aria-label={title} onMouseLeave={() => setActive(null)}>
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">{title}</h2>
                {dist.count > 0 && (
                    <p className="bdg-card__sub">
                        {dist.count} opération{dist.count > 1 ? "s" : ""}
                    </p>
                )}
            </header>

            {slices.length === 0 ? (
                <p className="bdg-empty">{empty}</p>
            ) : (
                <div className="bdg-donut">
                    <div className="bdg-donut__chart">
                        <svg viewBox="0 0 42 42" className="bdg-donut__svg" role="img" aria-label={`${title} : ${slices.map((s) => `${s.name} ${eur(s.amount)} (${pct(s.share)})`).join(", ")}`}>
                            <circle cx="21" cy="21" r="15.9155" fill="none" className="bdg-donut__track" strokeWidth="5" />
                            {slices.map((s, i) => (
                                <circle
                                    key={i}
                                    cx="21"
                                    cy="21"
                                    r="15.9155"
                                    fill="none"
                                    stroke={s.fill}
                                    strokeWidth="5"
                                    strokeDasharray={`${s.dash.toFixed(3)} ${(100 - s.dash).toFixed(3)}`}
                                    strokeDashoffset={s.offset.toFixed(3)}
                                    className={`bdg-donut__slice${active !== null && active !== i ? " is-dim" : ""}${active === i ? " is-active" : ""}`}
                                    onMouseEnter={() => setActive(i)}
                                >
                                    <title>{`${s.name} : ${eur(s.amount)} (${pct(s.share)})`}</title>
                                </circle>
                            ))}
                        </svg>
                        <div className="bdg-donut__center" aria-hidden="true">
                            <div>
                                <strong>{eur(current ? current.amount : dist.total)}</strong>
                                <span>{current ? `${current.icon ?? ""} ${current.name} · ${pct(current.share)}` : type === "revenu" ? "reçus" : "dépensés"}</span>
                            </div>
                        </div>
                    </div>

                    <ol className="bdg-donut__legend">
                        {slices.map((s, i) => {
                            const url = linkFor && !s.isOther ? linkFor(s) : null;
                            const label = (
                                <>
                                    <span aria-hidden="true">{s.icon}</span> {s.name}
                                </>
                            );
                            return (
                                <li
                                    key={i}
                                    className={`bdg-donut__item${active === i ? " is-active" : ""}`}
                                    onMouseEnter={() => setActive(i)}
                                    onFocus={() => setActive(i)}
                                    onBlur={() => setActive(null)}
                                >
                                    <span className="bdg-donut__swatch" style={{ background: s.fill }} aria-hidden="true" />
                                    <span className="bdg-donut__name">{url ? <Link href={url}>{label}</Link> : label}</span>
                                    <span className="bdg-donut__amount">{eur(s.amount)}</span>
                                    <span className="bdg-donut__pct">{pct(s.share)}</span>
                                </li>
                            );
                        })}
                    </ol>
                </div>
            )}
        </section>
    );
}
