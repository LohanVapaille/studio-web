<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Models\BudgetTransaction;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export CSV des opérations (séparateur « ; », virgule décimale, UTF-8 avec BOM : s'ouvre tel quel dans Excel / Sheets).
 * Mêmes colonnes que l'ancien Google Sheet, plus le compte de destination des virements.
 */
class BudgetCsvExporter
{
    public const HEADER = ['date', 'type', 'categorie', 'libelle', 'montant', 'compte', 'compte_destination', 'note', 'date_approximative', 'avance_pour'];

    /** @param  Builder<BudgetTransaction>|iterable<BudgetTransaction>  $transactions */
    public function download(Builder|iterable $transactions, string $filename = 'budget.csv'): StreamedResponse
    {
        return response()->streamDownload(function () use ($transactions) {
            echo $this->toCsv($transactions);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param  Builder<BudgetTransaction>|iterable<BudgetTransaction>  $transactions */
    public function toCsv(Builder|iterable $transactions): string
    {
        $rows = $transactions instanceof Builder
            ? $transactions->with(['category', 'account', 'toAccount'])->reorder('date')->orderBy('id')->get()
            : collect($transactions)->sortBy(fn ($tx) => $tx->date->toDateString() . sprintf('%010d', $tx->id));

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADER, ';', '"', '');

        foreach ($rows as $tx) {
            fputcsv($out, [
                $tx->date->format('d/m/Y'),
                $tx->type->label(),
                $tx->category?->name ?? '',
                $tx->label,
                number_format((float) $tx->amount, 2, ',', ''),
                $tx->account?->name ?? '',
                $tx->type === BudgetType::Virement ? ($tx->toAccount?->name ?? '') : '',
                $tx->note ?? '',
                $tx->is_approx_date ? 'oui' : '',
                $tx->advance_for ?? '',
            ], ';', '"', '');
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
