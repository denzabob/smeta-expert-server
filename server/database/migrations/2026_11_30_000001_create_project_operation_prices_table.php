<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operation prices fixed for a project.
 *
 * - status = pinned: the price is fixed with a snapshot of its justification
 *   (sources, method, spread). material_key > 0 pins the price for one material
 *   (per-sheet prices depend on the sheet size); 0 pins it for the whole operation.
 * - status = excluded: the operation's automatic rows are not counted in this
 *   project (material_key = 0, note holds the reason).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_operation_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('operation_id')->constrained('operations')->cascadeOnDelete();
            $table->unsignedBigInteger('material_key')->default(0);
            $table->string('status', 16);
            $table->decimal('price', 18, 4)->nullable();
            $table->string('unit', 50)->nullable();
            $table->string('source_mode', 16)->nullable();
            $table->string('method', 16)->nullable();
            $table->json('sample_json')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pinned_at');
            $table->timestamps();

            $table->unique(['project_id', 'operation_id', 'material_key'], 'project_operation_prices_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_operation_prices');
    }
};
