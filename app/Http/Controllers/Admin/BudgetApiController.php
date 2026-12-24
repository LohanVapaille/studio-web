<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BudgetType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Budget\StoreBudgetTransactionRequest;
use App\Models\BudgetTransaction;
use App\Services\BudgetAdvanceSettler;
use App\Services\BudgetAdvanceSplitter;
use App\Services\BudgetFormData;
use App\Services\BudgetSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Endpoints JSON de l'ajout rapide (derrière l'auth du back-office, cf. AdminPanelProvider). */
class BudgetApiController extends Controller
{
    public function __construct(private BudgetFormData $form, private BudgetSummaryService $summary) {}

    public function state(Request $request): JsonResponse
    {
        return response()->json($this->form->build($request->query('month')));
    }

    public function store(StoreBudgetTransactionRequest $request, BudgetAdvanceSplitter $splitter, BudgetAdvanceSettler $settler): JsonResponse
    {
        $data = $request->validated();
        $myShare = isset($data['my_share']) ? (float) $data['my_share'] : null;
        $paidBy = $data['paid_by'] ?? null;
        unset($data['my_share'], $data['paid_by']);

        if ($data['type'] !== BudgetType::Virement->value) {
            $data['to_budget_account_id'] = null;
        }

        // Dépense payée pour d'autres : ta part dans le budget, une avance par personne pour le reste
        $names = $data['type'] === BudgetType::Depense->value ? BudgetAdvanceSplitter::parseNames($data['advance_for'] ?? null) : [];

        if ($paidBy !== null) {
            // Payé par quelqu'un qui te devait : ta dépense + son remboursement en nature
            try {
                $transaction = $settler->settle($paidBy, $data);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['paid_by' => $e->getMessage()]);
            }
            $created = collect([$transaction]);
        } elseif ($names !== []) {
            try {
                $created = $splitter->split(new BudgetTransaction([...$data, 'advance_for' => null]), $names, $myShare);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['my_share' => $e->getMessage()]);
            }
            $transaction = $created->first();
        } else {
            $transaction = BudgetTransaction::create($data);
            $created = collect([$transaction]);
        }

        $month = $transaction->date->format('Y-m');

        return response()->json([
            'transaction' => $this->summary->transactionRow($transaction->load(['category', 'account', 'toAccount'])),
            'ids' => $created->pluck('id')->all(),
            'myShare' => round((float) $created->whereNull('advance_for')->sum('amount'), 2),
            'advanced' => round((float) $created->whereNotNull('advance_for')->sum('amount'), 2),
            'total' => round((float) $created->sum('amount'), 2),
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
