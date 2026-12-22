import { eur } from "../lib/format";
import { operationsUrl } from "../lib/nav";
import Link from "./Link";

/** Lignes « projet » sous le tableau des catégories : dépenses hors budget mensuel. */
export default function ProjectRows({ projects, month, urls }) {
    return projects.map((p) => (
        <div key={p.id} className="bdg-cats__row bdg-cats__row--project" role="row">
            <span className="bdg-cats__name" role="cell">
                <Link href={operationsUrl(urls.operations, { budget_project_id: p.id, month })} className="bdg-cats__link">
                    <span aria-hidden="true">{p.icon}</span> {p.name}
                </Link>
            </span>
            <span className="bdg-cats__progress" role="cell">
                <span className="bdg-cats__figures">
                    <strong>{eur(p.spent)}</strong> <span className="bdg-cats__share">projet · hors budget</span>
                </span>
            </span>
            <span className="bdg-cats__rest" role="cell">
                —
            </span>
            <span className="bdg-cats__avg" role="cell" />
            <span className="bdg-cats__year" role="cell">
                {p.count} opé.
            </span>
        </div>
    ));
}
