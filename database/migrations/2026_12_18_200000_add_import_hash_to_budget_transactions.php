<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Anti-doublon de l'import du Google Sheet (budget:import) : relancer l'import n'ajoute rien. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->string('import_hash', 40)->nullable()->unique()->after('budget_recurrence_id');
        });
    }

    public function down(): void
    {
        Schema::table('budget_transactions', function (Blueprint $table) {
            $table->dropUnique(['import_hash']);
            $table->dropColumn('import_hash');
        });
    }
};
