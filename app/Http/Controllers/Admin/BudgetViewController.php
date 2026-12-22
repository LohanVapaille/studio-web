<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BudgetProject;
use App\Models\BudgetRecurrence;
use App\Services\BudgetProjectService;
use App\Services\BudgetRecurrenceService;
use App\Services\BudgetViewData;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** JSON des vues React du budget (derrière l'auth du back-office, cf. AdminPanelProvider). */
class BudgetViewController extends Controller
{
    public function __construct(private BudgetViewData $views) {}

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json($this->views->dashboard($request->query('month')));
    }

    public function statistics(Request $request): JsonResponse
    {
        return response()->json($this->views->statistics($request->query('month')));
    }

    /** « Enregistrer » une échéance prévue d'une récurrence (prévision ou échéance anticipée). */
    public function recordRecurrence(Request $request, BudgetRecurrence $recurrence, BudgetRecurrenceService $recurrences): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $recurrences->record($recurrence, CarbonImmutable::parse($data['date']));

        return response()->json(['message' => '« ' . $recurrence->label . ' » enregistrée'], 201);
    }

    /** « Enregistrer » une mise de côté / un remboursement prévu d'un projet, à la date du jour. */
    public function recordProject(Request $request, BudgetProject $project, BudgetProjectService $projects): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'max:1000000']]);
        $projects->record($project, CarbonImmutable::today(), (float) $data['amount']);

        return response()->json(['message' => '« ' . $project->name . ' » : virement enregistré'], 201);
    }
}
