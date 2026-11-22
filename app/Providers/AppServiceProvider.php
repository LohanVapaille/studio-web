<?php

namespace App\Providers;

use App\Models\LovaApp;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Évite l'erreur "1071 - La clé est trop longue" sur les anciennes
        // configurations MySQL / MariaDB avec utf8mb4 (limite d'index).
        Builder::defaultStringLength(191);

        // Les envois de fichiers transitent par un dossier temporaire Livewire, placé par défaut
        // sur le disque par défaut. On l'impose sur le disque privé (storage/app/private, non
        // servi publiquement) pour qu'un export bancaire ne passe jamais par un dossier web,
        // même si FILESYSTEM_DISK est mal réglé en prod.
        config(['livewire.temporary_file_upload.disk' => 'local']);

        // Lanceur d'applications (header) et liste du footer : mêmes données que GET /api/lova-apps,
        // lues directement en base. Une seule requête, mise en cache et invalidée par LovaApp (saved/deleted).
        View::composer('components.app', function ($view) {
            $view->with('lovaNavApps', Cache::remember(LovaApp::NAV_CACHE_KEY, now()->addMinutes(10), fn () => LovaApp::visible()
                ->get(['id', 'name', 'slug', 'tagline', 'category', 'url', 'logo', 'accent_color', 'status'])));
        });
    }
}
