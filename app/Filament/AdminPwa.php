<?php

namespace App\Filament;

/**
 * Appli installable (PWA) « Lova · Budget » : le back-office s'ouvre directement sur le tableau de bord du budget.
 * Fichiers statiques dans public/ : admin.webmanifest, admin-sw.js (portée admin/), admin-offline.html, img/pwa/.
 * Les icônes sont tirées du favicon du panel (img/logo_lova.jpg).
 */
final class AdminPwa
{
    public const THEME_COLOR = '#4438ca';

    public static function head(): string
    {
        $asset = fn (string $path) => e(asset($path)) . '?v=' . @filemtime(public_path($path));

        return '<link rel="manifest" href="' . $asset('admin.webmanifest') . '">'
            . '<meta name="theme-color" content="' . self::THEME_COLOR . '">'
            . '<meta name="mobile-web-app-capable" content="yes">'
            // iPhone / iPad (Safari n'utilise pas les icônes du manifeste)
            . '<meta name="apple-mobile-web-app-capable" content="yes">'
            . '<meta name="apple-mobile-web-app-status-bar-style" content="default">'
            . '<meta name="apple-mobile-web-app-title" content="Budget">'
            . '<link rel="apple-touch-icon" href="' . $asset('img/pwa/apple-touch-icon.png') . '">';
    }

    /** Enregistre le service worker (une fois : le panel navigue ensuite sans rechargement). */
    public static function script(): string
    {
        $sw = json_encode(asset('admin-sw.js'), JSON_UNESCAPED_SLASHES);
        $scope = json_encode(rtrim(url('admin'), '/') . '/', JSON_UNESCAPED_SLASHES);

        return <<<HTML
            <script>
                if ("serviceWorker" in navigator) {
                    window.addEventListener("load", () => navigator.serviceWorker.register({$sw}, { scope: {$scope} }).catch(() => {}));
                }
            </script>
            HTML;
    }
}
