<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expert_parties', function (Blueprint $table) {
            $table->string('inn_ogrn', 20)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('expert_parties')->whereNotNull('inn_ogrn')->exists()) {
            throw new RuntimeException('Нельзя удалить ИНН/ОГРН, заполненные в карточках участников.');
        }

        Schema::table('expert_parties', function (Blueprint $table) {
            $table->dropColumn('inn_ogrn');
        });
    }
};
