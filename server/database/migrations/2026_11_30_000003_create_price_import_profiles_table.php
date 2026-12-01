<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembered column mapping of a price list per organization: the next file from the
 * same organization is mapped automatically (by header text, so reordered columns work).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_import_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('organization_key', 255);
            $table->string('organization_name', 255);
            $table->json('mapping_json');
            $table->unsignedInteger('header_row_index')->default(0);
            $table->string('sheet_name', 255)->nullable();
            $table->string('default_unit', 50)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'organization_key'], 'price_import_profiles_user_org_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_import_profiles');
    }
};
