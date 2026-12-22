import { navigate } from "../lib/nav";

/** Lien interne au panel : navigation SPA (pas de rechargement complet). */
export default function Link({ href, children, ...props }) {
    return (
        <a href={href} onClick={(e) => navigate(e, href)} {...props}>
            {children}
        </a>
    );
}
