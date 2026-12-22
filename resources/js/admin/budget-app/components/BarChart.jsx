import { useEffect, useRef } from "react";
import { BarController, BarElement, CategoryScale, Chart, Legend, LinearScale, Tooltip } from "chart.js";

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Tooltip, Legend);

// Couleurs sémantiques, identiques à BudgetChartColors / _budget-tokens.scss
export const COLORS = { income: "#0d9488", expense: "#e11d48", savings: "#2563eb", neutral: "#94a3b8" };

const money = new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" });
const whole = new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 0 });

/** Jeu de données en barres : bout arrondi côté valeur, 2px d'écart entre barres voisines. */
export const dataset = (label, data, color) => ({
    label,
    data,
    backgroundColor: color,
    borderColor: "rgba(255, 255, 255, 0)",
    borderWidth: 0,
    borderRadius: { topLeft: 4, topRight: 4 },
    borderSkipped: "bottom",
    maxBarThickness: 18,
    categoryPercentage: 0.7,
    barPercentage: 0.9,
});

const options = {
    maintainAspectRatio: false,
    // Pas d'animation si le système demande de réduire les mouvements
    animation: window.matchMedia?.("(prefers-reduced-motion: reduce)").matches ? false : { duration: 250 },
    interaction: { mode: "index", intersect: false },
    plugins: {
        legend: { position: "bottom", labels: { usePointStyle: true, pointStyle: "rectRounded", boxWidth: 10 } },
        tooltip: { callbacks: { label: (ctx) => ` ${ctx.dataset.label} : ${money.format(ctx.parsed.y ?? ctx.parsed.x)}` } },
    },
    scales: {
        x: { grid: { display: false }, border: { display: false } },
        y: {
            beginAtZero: true,
            border: { display: false },
            grid: { color: "rgba(15, 23, 42, 0.06)" },
            ticks: { callback: (v) => `${whole.format(v)} €` },
        },
    },
};

// Chart.js annote les objets qu'on lui donne : chaque graphique reçoit ses propres copies
const copy = (labels, datasets) => ({ labels: [...labels], datasets: datasets.map((d) => ({ ...d, data: [...d.data] })) });

/** Graphique en barres (Chart.js) dans une carte ; le graphique est mis à jour sur place quand les données changent. */
export default function BarChart({ title, description, labels, datasets, summary }) {
    const canvas = useRef(null);
    const chart = useRef(null);

    useEffect(() => {
        chart.current = new Chart(canvas.current, { type: "bar", data: copy(labels, datasets), options });
        return () => {
            chart.current?.destroy();
            chart.current = null;
        };
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        if (!chart.current) return;
        chart.current.data = copy(labels, datasets);
        chart.current.update();
    }, [labels, datasets]);

    return (
        <section className="bdg-card bdg-chart">
            <header className="bdg-card__head">
                <h2 className="bdg-card__title">{title}</h2>
                {description && <p className="bdg-card__sub">{description}</p>}
            </header>
            <div className="bdg-chart__canvas">
                <canvas ref={canvas} role="img" aria-label={summary} />
            </div>
        </section>
    );
}
