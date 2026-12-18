<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget perso : totalement séparé de la compta pro (bank_transactions / import Linxo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('kind', 20)->default('courant'); // courant / epargne / placement
            $table->decimal('initial_balance', 12, 2)->default(0); // solde au moment où le suivi démarre
            $table->string('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('budget_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('icon', 16)->nullable(); // emoji
            $table->string('type', 20)->index(); // depense / revenu
            $table->decimal('monthly_budget', 10, 2)->nullable(); // dépenses uniquement
            $table->string('color', 20)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('budget_recurrences', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('label');
            $table->decimal('amount', 10, 2);
            $table->foreignId('budget_category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('budget_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('to_budget_account_id')->nullable()->constrained('budget_accounts')->nullOnDelete();
            $table->unsignedTinyInteger('day_of_month')->default(1); // ramené au dernier jour si le mois est plus court
            $table->unsignedTinyInteger('interval_months')->default(1); // 1 = mensuel, 12 = annuel
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('auto_create')->default(true); // false = simple prévision, à valider à la main
            $table->boolean('is_active')->default(true);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('budget_transactions', function (Blueprint $table) {
            $table->id();
            $table->date('date')->index();
            $table->string('type', 20)->index(); // depense / revenu / virement
            $table->foreignId('budget_category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label');
            $table->decimal('amount', 10, 2); // toujours positif, le sens vient du type
            // Dépense / revenu : le compte concerné. Virement : le compte débité.
            $table->foreignId('budget_account_id')->nullable()->constrained()->nullOnDelete();
            // Virement uniquement : le compte crédité.
            $table->foreignId('to_budget_account_id')->nullable()->constrained('budget_accounts')->nullOnDelete();
            $table->text('note')->nullable();
            $table->boolean('is_approx_date')->default(false);
            $table->foreignId('budget_recurrence_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // Une échéance de récurrence n'est générée qu'une fois (même supprimée ensuite).
            $table->unique(['budget_recurrence_id', 'date']);
        });

        Schema::create('budget_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_transactions');
        Schema::dropIfExists('budget_recurrences');
        Schema::dropIfExists('budget_categories');
        Schema::dropIfExists('budget_accounts');
        Schema::dropIfExists('budget_settings');
    }
};
