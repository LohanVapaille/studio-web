<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LovaApp;
use Illuminate\Http\JsonResponse;

/**
 * Liste publique des applications Lova, lue par chaque app (LovaTasks, LovaTrip…)
 * pour afficher son lanceur et son footer à partir du back-office.
 *
 * Seuls les champs publics sortent : jamais les coûts, le MRR, les notes ou l'URL d'admin.
 */
class LovaAppController extends Controller
{
    public function index(): JsonResponse
    {
        $apps = LovaApp::visible()->get()->map(fn (LovaApp $app) => [
            'slug' => $app->slug,
            'name' => $app->name,
            'tagline' => $app->tagline,
            'category' => $app->category,
            'url' => $app->url,
            'logo_url' => $app->logo_url,
            'accent_color' => $app->accent_color,
            'monogram' => $app->monogram,
            'status' => $app->status,
            'status_label' => $app->public_status,
            'is_available' => $app->isAvailable(),
            'is_featured' => $app->is_featured,
            'has_ai' => $app->has_ai,
            'features' => $app->features ?? [],
        ])->values();

        return response()
            ->json(['data' => $apps])
            ->header('Cache-Control', 'public, max-age=300');
    }
}
