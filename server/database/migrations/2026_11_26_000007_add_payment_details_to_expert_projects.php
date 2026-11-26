<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['cost', 'deposit_amount', 'payment_status', 'invoice_material_public_id'];

    public function up(): void
    {
        Schema::table('expert_projects', function (Blueprint $table) {
            $table->decimal('cost', 14, 2)->nullable();
            $table->decimal('deposit_amount', 14, 2)->nullable();
            $table->string('payment_status', 32)->nullable();
            $table->foreignUuid('invoice_material_public_id')->nullable()
                ->constrained('expert_project_materials', 'public_id')->nullOnDelete();
        });
    }

    public function down(): void
    {
        $rows = DB::table('expert_projects');
        foreach (self::COLUMNS as $column) {
            $rows->orWhereNotNull($column);
        }

        if ($rows->exists()) {
            throw new RuntimeException('В карточках дел заполнены данные об оплате. Удаление схемы остановлено.');
        }

        Schema::table('expert_projects', function (Blueprint $table) {
            $table->dropForeign(['invoice_material_public_id']);
            $table->dropColumn(self::COLUMNS);
        });
    }
};
