import { eur } from "../lib/format";

/** Colonne « Reste » d'une catégorie : —, montant, ou « dépassé de … ». */
export default function Remaining({ value }) {
    if (value === null || value === undefined) return "—";
    if (value < 0) return <span className="is-bad">dépassé de {eur(-value)}</span>;
    return eur(value);
}
