import { useMemo, useState } from "react";
import { broadcastUpdate, notify, request } from "../lib/api";
import { eur, pct, ucfirst } from "../lib/format";
import { operationsUrl, syncQuery } from "../lib/nav";
import { currentMonth } from "../lib/months";
import { useMonthData } from "../lib/useMonthData";
import Bar from "../components/Bar";
import BarChart, { COLORS, dataset } from "../components/BarChart";
import Link from "../components/Link";
import MonthNav from "../components/MonthNav";
import ProjectRows from "../components/ProjectRows";
import Remaining from "../components/Remaining";

/** Tableau de bord du budget : chiffres du mois, à venir, projets, comptes, catégories, graphiques, mois par mois. */
export default function Dashboard({ initial, urls }) {
    const { data, loading, error, load, shiftMonth } = useMonthData("dashboard", initial, urls.api.dashboard);
    const s = data.summary;
    const o = data.overall;

    const changeMonth = (month) => {
        const target = month ?? currentMonth();
        syncQuery({ month: month ? target : null });
        load(target);
    };

    const ops = (filters) => operationsUrl(urls.operations, { month: data.month, ...filters });

    return (
        <div className="bdg" aria-busy={loading || undefined}>
            <MonthNav month={data.month} options={data.monthOptions} isCurrent={s.isCurrent} onChange={changeMonth} shift={shiftMonth} loading={loading} />
            {error && <p className="bdg-error" role="alert">{error}</p>}

            <div className={loading ? "bdg-stale" : undefined}>
                <div className="bdg">
                    <Kpis s={s} />
                    <Pending s={s} urls={urls} />
                    {data.projects.length > 0 && <ProjectsCard projects={data.projects} url={urls.projects} />}
                    {(data.advances?.people.length > 0 || s.advanceExpense > 0 || s.advanceIncome > 0) && (
                        <AdvancesCard advances={data.advances} s={s} urls={urls} />
                    )}
                    <Overall o={o} urls={urls} />
                    <Categories s={s} urls={urls} ops={ops} />
                    <Charts s={s} series={data.series} />
                    <SeriesTable series={data.series} month={data.month} onSelect={changeMonth} />
                </div>
            </div>
        </div>
    );
}

function Kpis({ s }) {
    const incomeRows = s.categories.filter((c) => c.type === "revenu" && c.spent > 0);

    return (
        <section className="bdg-kpis" aria-label="Chiffres du mois">
            <article className="bdg-kpi bdg-kpi--income">
                <h3 className="bdg-kpi__label">Revenus</h3>
                <p className="bdg-kpi__value">{eur(s.income)}</p>
                <p className="bdg-kpi__hint">
                    {s.pendingIncome > 0 ? `+ ${eur(s.pendingIncome)} prévus` : incomeRows.length ? incomeRows.map((c) => c.name).join(", ") : "Aucun revenu"}
                </p>
            </article>

            <article className="bdg-kpi bdg-kpi--expense">
                <h3 className="bdg-kpi__label">Dépenses</h3>
                <p className="bdg-kpi__value">{eur(s.expense)}</p>
                <p className="bdg-kpi__hint">
                    {s.budget > 0 ? `${pct(s.budgetRatio)} du budget de ${eur(s.budget, { decimals: 0 })}` : "Pas de budget défini"}
                    {s.projectExpense > 0 && (
                        <>
                            <br />
                            dont {eur(s.projectExpense)} de projets (hors budget)
                        </>
                    )}
                    {s.pendingExpense > 0 && (
                        <>
                            <br />+ {eur(s.pendingExpense)} prévus
                        </>
                    )}
                    {s.advanceExpense > 0 && (
                        <>
                            <br />
                            sans compter {eur(s.advanceExpense)} avancés pour d'autres
                        </>
                    )}
                </p>
            </article>

            <article className="bdg-kpi bdg-kpi--savings">
                <h3 className="bdg-kpi__label">Épargne</h3>
                <p className="bdg-kpi__value">{eur(s.savings)}</p>
                <p className="bdg-kpi__hint">Taux d'épargne : {pct(s.savingsRate)}</p>
            </article>

            <article className={`bdg-kpi bdg-kpi--rest${s.rest < 0 ? " is-negative" : ""}`}>
                <h3 className="bdg-kpi__label">Reste à vivre</h3>
                <p className="bdg-kpi__value">{eur(s.rest)}</p>
                <p className="bdg-kpi__hint">
                    {s.rest >= 0 ? "👍 Dans le vert" : "⚠️ Plus de sorties que d'entrées"}
                    {s.pending.length > 0 && (
                        <>
                            <br />
                            Fin de mois prévue : {eur(s.forecastRest)}
                        </>
                    )}
                </p>
            </article>
        </section>
    );
}

/** Récurrences pas encore passées et étapes des projets, avec « Enregistrer ». */
function Pending({ s, urls }) {
    const [busy, setBusy] = useState(null);

    if (!s.pending.length) return null;

    const record = async (p, key) => {
        setBusy(key);
        try {
            const res = p.recurrenceId
                ? await request(urls.api.recordRecurrence.replace("__ID__", p.recurrenceId), { method: "POST", body: { date: p.isoDate } })
                : await request(urls.api.recordProject.replace("__ID__", p.projectId), { method: "POST", body: { amount: p.amount } });
            notify(res.message);
            broadcastUpdate();
        } catch (e) {
            notify(e.message, "danger");
        } finally {
            setBusy(null);
        }
    };

    return (
        <section className="bdg-card">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">À venir ce mois-ci</h2>
                <p className="bdg-card__sub">Récurrences pas encore passées et étapes des projets : elles sont déjà comptées dans la fin de mois prévue.</p>
            </header>
            <ul className="bdg-pending">
                {s.pending.map((p, i) => {
                    const key = `${p.recurrenceId ?? "p" + p.projectId}-${p.isoDate}`;
                    const canRecord = p.recurrenceId || s.isCurrent;
                    return (
                        <li key={key + i} className="bdg-pending__item">
                            <span className="bdg-pending__date">{p.date}</span>
                            <span className="bdg-pending__label">
                                {p.label}
                                <small>
                                    {p.projectId ? `${p.category} · ${p.account}` : p.category ?? p.account} · {p.auto ? "automatique" : "à valider"}
                                    {p.isLate ? " · en retard" : ""}
                                </small>
                            </span>
                            <span className={`bdg-amount bdg-amount--${p.type}`}>{p.formatted}</span>
                            {canRecord ? (
                                <button type="button" className="bdg-btn bdg-btn--ghost" disabled={busy === key} onClick={() => record(p, key)}>
                                    {busy === key ? "…" : "Enregistrer"}
                                </button>
                            ) : (
                                <span />
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function ProjectsCard({ projects, url }) {
    return (
        <section className="bdg-card">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">Projets</h2>
                <p className="bdg-card__sub">
                    <Link href={url} className="bdg-link">
                        Gérer les projets
                    </Link>
                </p>
            </header>
            <ul className="bdg-projects">
                {projects.map((p) => {
                    const advance = p.mode === "avance";
                    const next = p.steps[0];
                    return (
                        <li key={p.id} className="bdg-project">
                            <div className="bdg-project__head">
                                <strong>{p.displayName}</strong>
                                <small>
                                    {p.endsOn ? `${p.startsOn.slice(0, 5)} → ${p.endsOn}` : p.startsOn} · {p.modeLabel}
                                </small>
                            </div>
                            <p className="bdg-project__figures">
                                {advance ? (
                                    <>
                                        Avancé {eur(p.advanced)} · remboursé {eur(p.repaid)}
                                        {p.remaining > 0 && (
                                            <>
                                                {" · "}
                                                <strong>reste {eur(p.remaining)}</strong>
                                            </>
                                        )}
                                    </>
                                ) : (
                                    <>
                                        <strong>{eur(p.saved)}</strong> mis de côté sur {eur(p.target, { decimals: 0 })}
                                    </>
                                )}
                                {p.spent > 0 && ` · dépensé ${eur(p.spent)}`}
                            </p>
                            {p.progress !== null && <Bar ratio={p.progress} />}
                            <p className="bdg-project__next">
                                {next
                                    ? `Prévu : ${eur(next.amount)} en ${next.label}${p.steps.length > 1 ? `, puis ${eur(p.steps[1].amount)}/mois` : ""}`
                                    : advance && p.remaining <= 0 && p.isOver
                                      ? "✓ Remboursé"
                                      : !advance && p.remaining <= 0
                                        ? "✓ Objectif atteint"
                                        : "Rien de prévu"}
                            </p>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

/** Avances pour d'autres (hors budget) : qui te doit combien. */
function AdvancesCard({ advances, s, urls }) {
    const people = advances?.people ?? [];

    return (
        <section className="bdg-card">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">On te doit{advances?.owed > 0 ? ` ${eur(advances.owed)}` : ""}</h2>
                <p className="bdg-card__sub">
                    Ce que tu as payé pour d'autres, hors budget.
                    {(s.advanceExpense > 0 || s.advanceIncome > 0) &&
                        ` Ce mois-ci : ${eur(s.advanceExpense)} avancés, ${eur(s.advanceIncome)} remboursés.`}{" "}
                    <Link href={operationsUrl(urls.operations, { advance_for: "any" })} className="bdg-link">
                        Voir les avances
                    </Link>
                </p>
            </header>
            {people.length > 0 ? (
                <ul className="bdg-pending">
                    {people.map((p) => (
                        <li key={p.name} className="bdg-pending__item">
                            <span className="bdg-pending__date">{p.lastDate}</span>
                            <span className="bdg-pending__label">
                                <Link href={operationsUrl(urls.operations, { advance_for: p.name })}>{p.name}</Link>
                                <small>
                                    Avancé {eur(p.advanced)} · remboursé {eur(p.repaid)}
                                </small>
                            </span>
                            <span className={`bdg-amount bdg-amount--${p.balance > 0 ? "depense" : "revenu"}`}>
                                {p.balance > 0 ? `te doit ${eur(p.balance)}` : `trop rendu ${eur(-p.balance)}`}
                            </span>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="bdg-card__sub">✓ Tout le monde t'a remboursé.</p>
            )}
        </section>
    );
}

function Overall({ o, urls }) {
    return (
        <section className="bdg-card">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">Depuis le début</h2>
                {o.since && <p className="bdg-card__sub">Depuis le {o.since}</p>}
            </header>
            <dl className="bdg-overall">
                <div>
                    <dt>Revenus</dt>
                    <dd className="bdg-amount--revenu">{eur(o.income)}</dd>
                </div>
                <div>
                    <dt>Dépenses</dt>
                    <dd className="bdg-amount--depense">{eur(o.expense)}</dd>
                </div>
                <div>
                    <dt>Épargne</dt>
                    <dd className="bdg-amount--epargne">{eur(o.savings)}</dd>
                </div>
                <div>
                    <dt>Taux d'épargne</dt>
                    <dd>
                        {pct(o.savingsRate)}{" "}
                        <small className={o.goalReached ? "is-good" : "is-bad"}>
                            {o.goalReached ? "✓" : "✗"} objectif {pct(o.savingsGoal)}
                        </small>
                    </dd>
                </div>
                <div className="bdg-overall__main">
                    <dt>
                        Solde estimé <small>(comptes courants)</small>
                    </dt>
                    <dd>{eur(o.estimatedBalance)}</dd>
                </div>
                <div className="bdg-overall__main">
                    <dt>Épargne totale</dt>
                    <dd className="bdg-amount--epargne">{eur(o.totalSavings)}</dd>
                </div>
                <div className="bdg-overall__main">
                    <dt>Patrimoine</dt>
                    <dd>{eur(o.netWorth)}</dd>
                </div>
            </dl>

            <ul className="bdg-accounts" aria-label="Soldes des comptes">
                {o.accounts.map((a) => (
                    <li key={a.id} className={`bdg-account${a.isSavings ? " is-savings" : ""}`}>
                        <Link href={operationsUrl(urls.operations, { budget_account_id: a.id })}>
                            <span className="bdg-account__name">{a.name}</span>
                            <span className="bdg-account__kind">{a.kindLabel}</span>
                            <span className={`bdg-account__balance${a.balance < 0 ? " is-negative" : ""}`}>{eur(a.balance)}</span>
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** « Où part ton argent » : une ligne par catégorie de dépense, puis les projets hors budget. */
function Categories({ s, urls, ops }) {
    const rows = s.categories.filter((c) => c.type === "depense");

    return (
        <section className="bdg-card">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">Où part ton argent</h2>
                <p className="bdg-card__sub">Clique sur une catégorie pour voir ses opérations.</p>
            </header>

            <div className="bdg-cats" role="table" aria-label="Dépenses par catégorie">
                <div className="bdg-cats__row bdg-cats__row--head" role="row">
                    <span role="columnheader">Catégorie</span>
                    <span role="columnheader">Dépensé / budget</span>
                    <span role="columnheader">Reste</span>
                    <span role="columnheader">Moy. / mois</span>
                    <span role="columnheader">Année</span>
                </div>
                {rows.length === 0 && <p className="bdg-empty">Aucune catégorie de dépense.</p>}
                {rows.map((c) => (
                    <div key={c.id ?? "none"} className={`bdg-cats__row is-${c.status}`} role="row">
                        <span className="bdg-cats__name" role="cell">
                            <Link href={ops({ budget_category_id: c.id ?? "none", type: "depense" })} className="bdg-cats__link">
                                <span aria-hidden="true">{c.icon}</span> {c.name}
                            </Link>
                        </span>
                        <span className="bdg-cats__progress" role="cell">
                            <span className="bdg-cats__figures">
                                <strong>{eur(c.spent)}</strong>
                                {c.budget !== null && (
                                    <>
                                        {" "}
                                        / {eur(c.budget, { decimals: 0 })} <span className="bdg-cats__pct">{pct(c.ratio)}</span>
                                    </>
                                )}
                                {c.planned > 0 && <span className="bdg-cats__planned">+ {eur(c.planned)} prévus</span>}
                            </span>
                            {c.budget ? <Bar ratio={c.ratio} planned={c.planned} budget={c.budget} /> : null}
                        </span>
                        <span className="bdg-cats__rest" role="cell">
                            <Remaining value={c.remaining} />
                        </span>
                        <span className="bdg-cats__avg" role="cell">
                            <span className="bdg-cats__mobile-label">Moy. </span>
                            {eur(c.average)}
                        </span>
                        <span className="bdg-cats__year" role="cell">
                            <span className="bdg-cats__mobile-label">Année </span>
                            {eur(c.yearTotal)}
                        </span>
                    </div>
                ))}
                <ProjectRows projects={s.projects} month={s.month} urls={urls} />
            </div>
        </section>
    );
}

/** Revenus / dépenses / épargne sur 12 mois, et budget vs dépensé par catégorie. */
function Charts({ s, series }) {
    const monthly = useMemo(
        () => ({
            labels: series.map((m) => m.label),
            datasets: [
                dataset("Revenus", series.map((m) => m.income), COLORS.income),
                dataset("Dépenses", series.map((m) => m.expense), COLORS.expense),
                dataset("Épargne", series.map((m) => m.savings), COLORS.savings),
            ],
        }),
        [series],
    );

    const rows = useMemo(() => s.categories.filter((c) => c.type === "depense" && (c.budget !== null || c.spent > 0)), [s]);
    const byCategory = useMemo(
        () => ({
            labels: rows.map((c) => `${c.icon ?? ""} ${c.name}`.trim()),
            datasets: [dataset("Budget", rows.map((c) => c.budget ?? 0), COLORS.neutral), dataset("Dépensé", rows.map((c) => c.spent), COLORS.expense)],
        }),
        [rows],
    );

    return (
        <div className="bdg-charts">
            <BarChart
                title="Mois par mois"
                description="12 derniers mois jusqu'au mois affiché"
                {...monthly}
                summary={series.map((m) => `${m.label} : revenus ${eur(m.income)}, dépenses ${eur(m.expense)}, épargne ${eur(m.savings)}`).join(" ; ")}
            />
            <BarChart
                title="Budget vs dépensé"
                description={s.label}
                {...byCategory}
                summary={rows.map((c) => `${c.name} : ${eur(c.spent)} dépensés sur ${eur(c.budget ?? 0)}`).join(" ; ")}
            />
        </div>
    );
}

/** Tableau mois par mois (sert aussi de version texte du graphique). */
function SeriesTable({ series, month, onSelect }) {
    return (
        <section className="bdg-card">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">Mois par mois</h2>
            </header>
            <div className="bdg-table-wrap">
                <table className="bdg-table">
                    <thead>
                        <tr>
                            <th scope="col">Mois</th>
                            <th scope="col">Revenus</th>
                            <th scope="col">Dépenses</th>
                            <th scope="col">Épargne</th>
                            <th scope="col">Reste</th>
                            <th scope="col">Reste cumulé</th>
                        </tr>
                    </thead>
                    <tbody>
                        {[...series].reverse().map((m) => (
                            <tr key={m.month} className={m.month === month ? "is-current" : undefined} aria-current={m.month === month || undefined}>
                                <th scope="row">
                                    <a
                                        href={`?month=${m.month}`}
                                        onClick={(e) => {
                                            e.preventDefault();
                                            onSelect(m.month);
                                        }}
                                    >
                                        {ucfirst(m.label)}
                                    </a>
                                </th>
                                <td className="bdg-amount--revenu">{eur(m.income)}</td>
                                <td className="bdg-amount--depense">{eur(m.expense)}</td>
                                <td className="bdg-amount--epargne">{eur(m.savings)}</td>
                                <td className={m.rest < 0 ? "is-bad" : undefined}>{eur(m.rest)}</td>
                                <td className={m.cumulativeRest < 0 ? "is-bad" : undefined}>{eur(m.cumulativeRest)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
