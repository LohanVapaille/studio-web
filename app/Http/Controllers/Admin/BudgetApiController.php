<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BudgetType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Budget\StoreBudgetTransactionRequest;
use App\Models\BudgetTransaction;
use App\Services\BudgetFormData;
use App\Services\BudgetSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Endpoints JSON de l'ajout rapide (derrière l'auth du back-office, cf. AdminPanelProvider). */
class BudgetApiController extends Controller
{
    public function __construct(private BudgetFormData $form, private BudgetSummaryService $summary) {}

    public function state(Request $request): JsonResponse
    {
        return response()->json($this->form->build($request->query('month')));
    }

    public function store(StoreBudgetTransactionRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($data['type'] !== BudgetType::Virement->value) {
            $data['to_budget_account_id'] = null;
        }

        $transaction = BudgetTransaction::create($data);
        $month = $transaction->date->format('Y-m');

        return response()->json([
            'transaction' => $this->summary->transactionRow($transaction->load(['category', 'account', 'toAccount'])),
            'suggestions' => $this->summary->labelSuggestions(),
            ...$this->form->live($month),
        ], 201);
    }

    /** « Annuler » du toast : suppression douce. */
    public function destroy(BudgetTransaction $transaction): JsonResponse
    {
        $month = $transaction->date->format('Y-m');
        $transaction->delete();

        return response()->json([
            'suggestions' => $this->summary->labelSuggestions(),
            ...$this->form->live($month),
        ]);
    }
}
