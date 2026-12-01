<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A web page as a source of recognized prices: the address the user gave, the page that
 * was really captured and when, and why a capture failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_extractions', function (Blueprint $table) {
            $table->string('source_url', 2048)->nullable()->after('sheet_name');
            $table->string('final_url', 2048)->nullable()->after('source_url');
            $table->string('page_title', 255)->nullable()->after('final_url');
            $table->dateTime('captured_at')->nullable()->after('page_title');
            // Part of the page stayed outside the captured screens or the text limits.
            $table->boolean('page_truncated')->default(false)->after('captured_at');
            $table->string('error_code', 64)->nullable()->after('page_truncated');
        });
    }

    public function down(): void
    {
        Schema::table('price_extractions', function (Blueprint $table) {
            $table->dropColumn(['source_url', 'final_url', 'page_title', 'captured_at', 'page_truncated', 'error_code']);
        });
    }
};
