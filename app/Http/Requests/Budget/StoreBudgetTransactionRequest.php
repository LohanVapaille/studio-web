<?php

namespace App\Http\Requests\Budget;

use App\Enums\BudgetType;
use App\Models\BudgetCategory;
use App\Models\BudgetTransaction;
use App\Support\Money;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Ajout rapide d'une opération (dépense, revenu, virement). */
class StoreBudgetTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null; // routes déjà derrière l'auth du back-office
    }

    protected function prepareForValidation(): void
    {
        $amount = Money::parse($this->input('amount'));

        $this->merge([
            'amount' => $amount ?? $this->input('amount'), // virgule acceptée
            'label' => is_string($this->input('label')) ? trim($this->input('label')) : $this->input('label'),
            'budget_category_id' => $this->input('budget_category_id') ?: null,
            'budget_project_id' => $this->input('budget_project_id') ?: null,
            'advance_for' => $this->input('type') === BudgetType::Virement->value ? null : BudgetTransaction::normalizePerson($this->input('advance_for')),
            'to_budget_account_id' => $this->input('type') === BudgetType::Virement->value ? ($this->input('to_budget_account_id') ?: null) : null,
            'note' => $this->filled('note') ? trim((string) $this->input('note')) : null,
            'paid_by' => $this->input('type') === BudgetType::Depense->value ? BudgetTransaction::normalizePerson($this->input('paid_by')) : null,
            'my_share' => $this->filled('my_share') ? (Money::parse($this->input('my_share')) ?? $this->input('my_share')) : null,
        ]);
    }

    public function rules(): array
    {
        $type = $this->input('type');

        return [
            ...self::baseRules($type),
            // Dépense partagée : plusieurs prénoms séparés par des virgules ; un remboursement vient d'une seule personne
            'advance_for' => $type === BudgetType::Revenu->value
                ? ['nullable', 'string', 'max:100', 'not_regex:/[,;]/']
                : ['nullable', 'string', 'max:500'],
            'my_share' => ['nullable', 'numeric', 'min:0', 'lte:amount'],
            // Remboursement en nature : dépense payée par quelqu'un qui te devait de l'argent
            'paid_by' => ['nullable', 'string', 'max:100', 'prohibits:advance_for'],
        ];
    }

    /**
     * Règles partagées avec le formulaire d'édition de la liste des opérations.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function baseRules(?string $type): array
    {
        return [
            'type' => ['required', Rule::enum(BudgetType::class)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'label' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date_format:Y-m-d'],
            'budget_category_id' => ['nullable', 'integer', 'exists:budget_categories,id', self::categoryMatchesType($type)],
            'budget_account_id' => ['required', 'integer', 'exists:budget_accounts,id'],
            'to_budget_account_id' => $type === BudgetType::Virement->value
                ? ['required', 'integer', 'exists:budget_accounts,id', 'different:budget_account_id']
                : ['nullable'],
            'budget_project_id' => ['nullable', 'integer', 'exists:budget_projects,id'],
            'advance_for' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
            'is_approx_date' => ['sometimes', 'boolean'],
        ];
    }

    /** La catégorie doit être du même type que l'opération ; un virement n'en a pas. */
    public static function categoryMatchesType(?string $type): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($type) {
            if ($value === null || $value === '') {
                return;
            }

            if ($type === BudgetType::Virement->value) {
                $fail('Un virement n\'a pas de catégorie.');

                return;
            }

            $categoryType = BudgetCategory::whereKey($value)->value('type');

            if ($categoryType !== null && ($categoryType instanceof BudgetType ? $categoryType->value : $categoryType) !== $type) {
                $fail('Cette catégorie ne correspond pas au type d\'opération.');
            }
        };
    }

    public function attributes(): array
    {
        return [
            'amount' => 'montant',
            'label' => 'libellé',
            'budget_category_id' => 'catégorie',
            'budget_account_id' => 'compte',
            'to_budget_account_id' => 'compte de destination',
            'budget_project_id' => 'projet',
            'advance_for' => 'personne',
            'my_share' => 'ta part',
            'paid_by' => 'payé par',
        ];
    }

    public function messages(): array
    {
        return [
            'amount.gt' => 'Le montant doit être supérieur à 0.',
            'amount.numeric' => 'Montant illisible (ex. 12,50).',
            'to_budget_account_id.different' => 'Choisis deux comptes différents.',
            'advance_for.not_regex' => 'Un remboursement vient d\'une seule personne : saisis-en un par personne.',
            'paid_by.prohibits' => 'Choisis : payé pour quelqu\'un, ou payé par quelqu\'un qui te devait.',
            'my_share.lte' => 'Ta part ne peut pas dépasser le montant total.',
        ];
    }
}
