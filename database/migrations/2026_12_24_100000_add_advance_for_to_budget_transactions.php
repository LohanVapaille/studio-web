<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avances pour quelqu'un d'autre (chaussures payées pour ta copine, qui te rembourse) :
 * le nom de la personne. Une dépense avec un nom = tu as avancé, un revenu avec un nom = on t'a remboursé.
 * Ces opérations sont hors budget (ni dépenses, ni revenus, ni épargne) mais bougent bien le solde des comptes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->string('advance_for', 100)->nullable()->after('budget_project_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->dropIndex(['advance_for']);
            $table->dropColumn('advance_for');
        });
    }
};
