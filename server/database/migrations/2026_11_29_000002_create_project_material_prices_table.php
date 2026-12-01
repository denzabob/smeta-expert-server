<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_material_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->string('source_kind', 32);
            $table->foreignId('material_price_history_id')->nullable()->constrained('material_price_histories')->nullOnDelete();
            $table->foreignId('material_price_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('evidence_record_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('source_price', 18, 4);
            $table->string('source_unit', 50);
            $table->decimal('conversion_factor', 18, 6)->default(1);
            $table->decimal('price_per_calc_unit', 18, 4);
            $table->char('currency', 3)->default('RUB');
            $table->foreignId('region_id')->nullable()->constrained()->nullOnDelete();
            $table->date('price_date')->nullable();
            $table->string('method', 24)->default('single');
            $table->json('sample_json')->nullable();
            $table->json('source_details')->nullable();
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pinned_at');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'material_id', 'role'], 'project_material_prices_project_material_role_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_material_prices');
    }
};
