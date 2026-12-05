<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_material_price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('material_id');
            $table->string('material_name');
            $table->string('role', 16);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('before');
            $table->json('after');
            $table->timestamp('changed_at');
            $table->index(['project_id', 'id']);
        });

        Schema::table('project_material_prices', function (Blueprint $table) {
            $table->json('last_price_check')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_material_prices', fn (Blueprint $table) => $table->dropColumn('last_price_check'));
        Schema::dropIfExists('project_material_price_changes');
    }
};
