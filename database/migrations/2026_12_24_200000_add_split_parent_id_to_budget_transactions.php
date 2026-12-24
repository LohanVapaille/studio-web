<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dépense partagée (courses pour 5) : les avances aux autres pointent vers la ligne principale (ta part),
 * pour être affichées ensemble dans la liste des opérations.
 *
 * Rattrapage des partages déjà faits : lignes créées ensemble (même seconde, date, libellé, compte et type),
 * dont au moins une avance ; la ligne principale est ta part, sinon la première. Les avances reprennent
 * aussi le projet de la ligne principale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->foreignId('split_parent_id')->nullable()->after('advance_for')
                ->constrained('budget_transactions')->nullOnDelete();
        });

        DB::table('budget_transactions')
            ->where('type', 'depense')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'date', 'label', 'budget_account_id', 'created_at', 'advance_for', 'budget_project_id'])
            ->groupBy(fn ($tx) => implode('|', [$tx->created_at, $tx->date, $tx->label, $tx->budget_account_id]))
            ->filter(fn ($group) => $group->count() > 1 && $group->whereNotNull('advance_for')->isNotEmpty())
            ->each(function ($group) {
                $parent = $group->firstWhere('advance_for', null) ?? $group->first();
                $children = $group->where('id', '!=', $parent->id)->whereNotNull('advance_for');
                $projectId = $group->whereNotNull('budget_project_id')->first()?->budget_project_id;

                DB::table('budget_transactions')->whereIn('id', $children->pluck('id'))
                    ->update(['split_parent_id' => $parent->id, 'budget_project_id' => $projectId]);
            });
    }

    public function down(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('split_parent_id');
        });
    }
};
