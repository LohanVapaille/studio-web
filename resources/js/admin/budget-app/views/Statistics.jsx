import { useState } from "react";
import { delta, deltaClass, eur, pct, ucfirst } from "../lib/format";
import { operationsUrl, queryParam, syncQuery } from "../lib/nav";
import { currentMonth } from "../lib/months";
import { useMonthData } from "../lib/useMonthData";
import Bar from "../components/Bar";
import Donut from "../components/Donut";
import Link from "../components/Link";
import Matrix from "../components/Matrix";
import MonthNav from "../components/MonthNav";
import ProjectRows from "../components/ProjectRows";
import Remaining from "../components/Remaining";
import Tabs from "../components/Tabs";

const TABS = { budget: "Budget", repartition: "Répartition" };

/**
 * Statistiques. Onglet « Budget » : dépenses du mois face au budget, puis vue annuelle catégories × mois.
 * Onglet « Répartition » : donuts des dépenses et des revenus (mois ou année).
 * Onglets, période et mois déjà vus changent sans aucun appel serveur.
 */
export default function Statistics({ initial, urls }) {
    const { data, loading, error, load, shiftMonth } = useMonthData("statistics", initial, urls.api.statistics);
    const [tab, setTab] = useState(() => (TABS[queryParam("tab")] ? queryParam("tab") : "budget"));
    const [period, setPeriod] = useState(() => (queryParam("period") === "annee" ? "annee" : "mois"));
    const b = data.breakdown;

    const changeMonth = (month) => {
        const target = month ?? currentMonth();
        syncQuery({ month: month ? target : null, year: null });
        load(target);
    };
    const changeTab = (value) => {
        setTab(value);
        syncQuery({ tab: value === "budget" ? null : value, period: value === "repartition" && period === "annee" ? "annee" : null });
    };
    const changePeriod = (value) => {
        setPeriod(value);
        syncQuery({ period: value === "annee" ? "annee" : null });
    };

    return (
        <div className="bdg" aria-busy={loading || undefined}>
            <MonthNav month={data.month} options={data.monthOptions} isCurrent={b.isCurrent} onChange={changeMonth} shift={shiftMonth} loading={loading} />
            {error && <p className="bdg-error" role="alert">{error}</p>}

            <Tabs tabs={TABS} active={tab} onChange={changeTab} label="Vues des statistiques" />

            <div className={`bdg${loading ? " bdg-stale" : ""}`}>
                {tab === "repartition" ? (
                    <Distribution data={data} period={period} onPeriod={changePeriod} urls={urls} />
                ) : (
                    <>
                        <MonthBreakdown b={b} urls={urls} />

                        <section className="bdg-card">
                            <header className="bdg-card__head">
                                <h2 className="bdg-card__title">Dépenses par catégorie · {data.year}</h2>
                                <p className="bdg-card__sub">
                                    Moyenne sur {data.expenses.elapsed} mois écoulé(s) · clique sur un mois pour le détailler ·{" "}
                                    <span className="bdg-legend is-warn">≥ 80 % du budget</span> <span className="bdg-legend is-over">▲ budget dépassé</span>
                                </p>
                            </header>
                            <Matrix matrix={data.expenses} withBudget selected={data.month} caption="Dépenses par catégorie et par mois" onSelectMonth={changeMonth} />
                        </section>

                        <section className="bdg-card">
                            <header className="bdg-card__head">
                                <h2 className="bdg-card__title">Revenus par catégorie · {data.year}</h2>
                            </header>
                            <Matrix matrix={data.incomes} withBudget={false} selected={data.month} caption="Revenus par catégorie et par mois" onSelectMonth={changeMonth} />
                        </section>
                    </>
                )}
            </div>
        </div>
    );
}

/** Dépenses du mois face au budget, par catégorie. */
function MonthBreakdown({ b, urls }) {
    const ops = (filters) => operationsUrl(urls.operations, { month: b.month, type: "depense", ...filters });
    const over = b.budget > 0 && b.total > b.budget;

    return (
        <section className="bdg-card" aria-labelledby="bdg-month-title">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title" id="bdg-month-title">
                    Dépenses de {b.label}
                </h2>
                <p className="bdg-card__sub">Clique sur une catégorie pour voir ses opérations du mois.</p>
            </header>

            <dl className={`bdg-spend is-${b.status}`}>
                <div className="bdg-spend__main">
                    <dt>Dépensé</dt>
                    <dd>
                        <strong>{eur(b.total)}</strong>
                        {b.budget > 0 && (
                            <span className="bdg-spend__of">
                                {" "}
                                / {eur(b.budget, { decimals: 0 })} · {pct(b.ratio)}
                            </span>
                        )}
                    </dd>
                    {b.budget > 0 && <Bar ratio={b.ratio} planned={b.planned} budget={b.budget} />}
                </div>
                <div>
                    <dt>{over ? "Dépassement" : "Reste du budget"}</dt>
                    <dd className={over ? "is-bad" : undefined}>{b.budget > 0 ? eur(Math.abs(b.budget - b.total)) : "—"}</dd>
                </div>
                <div>
                    <dt>Catégories dépassées</dt>
                    <dd className={b.overCount ? "is-bad" : "is-good"}>
                        {b.overCount ? `▲ ${b.overCount}` : "✓ aucune"}
                        {b.warnCount > 0 && <small className="bdg-spend__warn"> + {b.warnCount} à ≥ 80 %</small>}
                    </dd>
                </div>
                <div>
                    <dt>vs {b.previousLabel}</dt>
                    <dd className={deltaClass(b.delta) || undefined}>{delta(b.delta)}</dd>
                </div>
                {b.projectTotal > 0 && (
                    <div>
                        <dt>Projets (hors budget)</dt>
                        <dd>{eur(b.projectTotal)}</dd>
                    </div>
                )}
                {b.planned > 0 && (
                    <div>
                        <dt>Encore prévu</dt>
                        <dd>{eur(b.planned)}</dd>
                    </div>
                )}
            </dl>

            <div className="bdg-cats bdg-cats--month" role="table" aria-label={`Dépenses de ${b.label} par catégorie`}>
                <div className="bdg-cats__row bdg-cats__row--head" role="row">
                    <span role="columnheader">Catégorie</span>
                    <span role="columnheader">Dépensé / budget</span>
                    <span role="columnheader">Reste</span>
                    <span role="columnheader">vs mois préc.</span>
                    <span role="columnheader">Opérations</span>
                </div>
                {b.rows.length === 0 && <p className="bdg-empty">Aucune dépense ce mois-ci.</p>}
                {b.rows.map((c) => (
                    <div key={c.id ?? "none"} className={`bdg-cats__row is-${c.status}`} role="row">
                        <span className="bdg-cats__name" role="cell">
                            <Link href={ops({ budget_category_id: c.id ?? "none" })} className="bdg-cats__link">
                                <span aria-hidden="true">{c.icon}</span> {c.name}
                            </Link>
                        </span>
                        <span className="bdg-cats__progress" role="cell">
                            <span className="bdg-cats__figures">
                                <strong>{eur(c.spent)}</strong>
                                {c.budget !== null ? (
                                    <>
                                        {" "}
                                        / {eur(c.budget, { decimals: 0 })}{" "}
                                        <span className="bdg-cats__pct">
                                            {pct(c.ratio)}
                                            {c.status === "over" && " ▲"}
                                        </span>
                                    </>
                                ) : (
                                    c.share !== null && c.spent > 0 && <span className="bdg-cats__share">{pct(c.share)} des dépenses · sans budget</span>
                                )}
                                {c.planned > 0 && <span className="bdg-cats__planned">+ {eur(c.planned)} prévus</span>}
                            </span>
                            {c.budget ? <Bar ratio={c.ratio} planned={c.planned} budget={c.budget} /> : null}
                        </span>
                        <span className="bdg-cats__rest" role="cell">
                            <Remaining value={c.remaining} />
                        </span>
                        <span className={`bdg-cats__avg ${deltaClass(c.delta)}`.trim()} role="cell">
                            <span className="bdg-cats__mobile-label">vs mois préc. </span>
                            {delta(c.delta)}
                        </span>
                        <span className="bdg-cats__year" role="cell">
                            {c.count} opé.
                        </span>
                    </div>
                ))}
                <ProjectRows projects={b.projects} month={b.month} urls={urls} />
            </div>
        </section>
    );
}

/** Onglet Répartition : bascule mois / année, puis les deux donuts. */
function Distribution({ data, period, onPeriod, urls }) {
    const dist = data.distribution[period];
    const label = period === "annee" ? String(data.year) : data.breakdown.label;
    // Les liens vers les opérations filtrent sur un mois : seulement en vue mensuelle
    const linkFor = (type) =>
        period === "mois"
            ? (s) =>
                  s.projectId
                      ? operationsUrl(urls.operations, { month: data.month, budget_project_id: s.projectId })
                      : operationsUrl(urls.operations, { month: data.month, type, budget_category_id: s.id ?? "none" })
            : null;

    return (
        <>
            <div className="bdg-period" role="group" aria-label="Période de la répartition">
                <button type="button" className="bdg-period__btn" aria-pressed={period === "mois"} onClick={() => onPeriod("mois")}>
                    {ucfirst(data.breakdown.label)}
                </button>
                <button type="button" className="bdg-period__btn" aria-pressed={period === "annee"} onClick={() => onPeriod("annee")}>
                    Année {data.year}
                </button>
            </div>

            <div className="bdg-donuts">
                <Donut dist={dist.depense} title={`Dépenses · ${label}`} type="depense" empty="Aucune dépense sur la période." linkFor={linkFor("depense")} />
                <Donut dist={dist.revenu} title={`Revenus · ${label}`} type="revenu" empty="Aucun revenu sur la période." linkFor={linkFor("revenu")} />
            </div>
        </>
    );
}
