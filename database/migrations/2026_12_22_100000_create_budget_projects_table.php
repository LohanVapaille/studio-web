<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projets du budget perso (voyage, achat prévu…) : un montant, des dates et un compte « enveloppe ».
 * Mode « epargne » : on met de côté chaque mois avant le départ.
 * Mode « avance » : le compte avance l'argent, on le rembourse ensuite en N mensualités.
 * Les opérations rattachées à un projet ne comptent pas dans les budgets mensuels des catégories.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_projects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('icon', 16)->nullable(); // emoji
            $table->string('mode', 20)->default('epargne'); // epargne / avance
            $table->decimal('target_amount', 12, 2);
            $table->date('starts_on'); // début du projet (départ en voyage, date d'achat)
            $table->date('ends_on')->nullable(); // fin (retour de voyage)
            $table->foreignId('budget_account_id')->nullable()->constrained()->nullOnDelete(); // enveloppe : où l'argent est mis de côté / d'où il est avancé
            $table->date('repay_from')->nullable(); // avance : premier remboursement (ex. le lendemain du salaire)
            $table->unsignedTinyInteger('repay_months')->default(1); // avance : nombre de mensualités
            $table->text('note')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->foreignId('budget_project_id')->nullable()->after('budget_recurrence_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_project_id');
        });

        Schema::dropIfExists('budget_projects');
    }
};
