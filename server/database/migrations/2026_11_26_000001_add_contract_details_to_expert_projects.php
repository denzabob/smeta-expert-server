<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expert_projects', function (Blueprint $table) {
            $table->string('contract_number')->nullable();
            $table->date('contract_date')->nullable();
            $table->text('contract_subject')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('expert_projects')->whereNotNull('contract_number')
            ->orWhereNotNull('contract_date')->orWhereNotNull('contract_subject')->exists()) {
            throw new RuntimeException('Нельзя удалить столбцы с заполненными реквизитами договора.');
        }

        Schema::table('expert_projects', function (Blueprint $table) {
            $table->dropColumn(['contract_number', 'contract_date', 'contract_subject']);
        });
    }
};
