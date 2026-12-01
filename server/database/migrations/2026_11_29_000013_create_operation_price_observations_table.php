<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operation price observations: one price of one operation from one source
 * (organization + price + unit + date + region + evidence), shared or private.
 *
 * Backfill (all PRIVATE, nobody's existing data becomes shared):
 * - operation_prices rows linked to an operation  -> origin price_list
 * - operation_price_sources (legacy manual prices) -> origin legacy_source, unverified
 *
 * Calculations are not switched to observations here (block 4c).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_price_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained('operations')->cascadeOnDelete();
            $table->foreignId('observed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('visibility', 16)->default('shared');
            $table->string('origin', 24);
            $table->string('organization_name', 255);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('price_list_version_id')->nullable()->constrained('price_list_versions')->nullOnDelete();
            $table->foreignId('operation_price_id')->nullable()->unique()->constrained('operation_prices')->nullOnDelete();
            $table->unsignedBigInteger('legacy_price_source_id')->nullable()->unique();
            $table->decimal('source_price', 18, 4);
            $table->string('source_unit', 50);
            $table->char('currency', 3)->default('RUB');
            $table->string('conversion_method', 24);
            $table->decimal('conversion_factor', 18, 6)->nullable();
            $table->decimal('price_per_unit', 18, 4)->nullable();
            $table->foreignId('region_id')->nullable()->constrained('regions')->nullOnDelete();
            $table->timestamp('observed_at');
            $table->string('source_url', 2000)->nullable();
            $table->foreignId('evidence_record_id')->nullable()->constrained('evidence_records')->nullOnDelete();
            $table->boolean('is_documented')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['operation_id', 'visibility'], 'op_price_obs_operation_visibility_idx');
            $table->index(['observed_by_user_id', 'operation_id'], 'op_price_obs_user_operation_idx');
            $table->index('observed_at', 'op_price_obs_observed_at_idx');
        });

        $this->backfillFromOperationPrices();
        $this->backfillFromLegacySources();
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_price_observations');
    }

    private function backfillFromOperationPrices(): void
    {
        DB::table('operation_prices as op')
            ->join('price_list_versions as plv', 'plv.id', '=', 'op.price_list_version_id')
            ->join('price_lists as pl', 'pl.id', '=', 'plv.price_list_id')
            ->join('suppliers as s', 's.id', '=', 'pl.supplier_id')
            ->join('operations as o', 'o.id', '=', 'op.operation_id')
            ->whereNotNull('op.operation_id')
            ->orderBy('op.id')
            ->select([
                'op.id', 'op.operation_id', 'op.source_price', 'op.source_unit', 'op.conversion_factor',
                'op.price_per_internal_unit', 'op.currency', 'op.created_at',
                'plv.id as version_id', 'plv.file_path', 'plv.source_url', 'plv.effective_date', 'plv.captured_at',
                's.id as supplier_id', 's.name as supplier_name', 's.user_id as supplier_user_id',
                'o.unit as operation_unit',
            ])
            ->chunk(500, function ($rows) {
                $now = now();
                $insert = [];
                foreach ($rows as $row) {
                    $factor = $row->conversion_factor !== null ? (float) $row->conversion_factor : 1.0;
                    $sourcePrice = $row->source_price !== null && (float) $row->source_price > 0
                        ? (float) $row->source_price
                        : (float) $row->price_per_internal_unit;

                    $insert[] = [
                        'operation_id' => $row->operation_id,
                        'observed_by_user_id' => $row->supplier_user_id,
                        'visibility' => 'private',
                        'origin' => 'price_list',
                        'organization_name' => mb_substr((string) $row->supplier_name, 0, 255),
                        'supplier_id' => $row->supplier_id,
                        'price_list_version_id' => $row->version_id,
                        'operation_price_id' => $row->id,
                        'source_price' => $sourcePrice,
                        'source_unit' => mb_substr((string) ($row->source_unit ?: $row->operation_unit ?: 'шт.'), 0, 50),
                        'currency' => $row->currency ?: 'RUB',
                        'conversion_method' => abs($factor - 1.0) > 0.0000005 ? 'declared' : 'identity',
                        'conversion_factor' => $factor,
                        'price_per_unit' => (float) $row->price_per_internal_unit,
                        'observed_at' => $row->effective_date ?? $row->captured_at ?? $row->created_at ?? $now,
                        'source_url' => $row->source_url ? mb_substr((string) $row->source_url, 0, 2000) : null,
                        'is_documented' => !empty($row->file_path) || !empty($row->source_url)
                            || DB::table('price_import_sessions')
                                ->where('price_list_version_id', $row->version_id)
                                ->whereNotNull('file_path')
                                ->exists(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($insert !== []) {
                    DB::table('operation_price_observations')->insert($insert);
                }
            });
    }

    private function backfillFromLegacySources(): void
    {
        DB::table('operation_price_sources as src')
            ->join('operations as o', 'o.id', '=', 'src.operation_id')
            ->orderBy('src.id')
            ->select([
                'src.id', 'src.operation_id', 'src.type', 'src.value', 'src.unit', 'src.source_name',
                'src.document_ref', 'src.created_at', 'o.user_id', 'o.unit as operation_unit',
            ])
            ->chunk(500, function ($rows) {
                $now = now();
                $insert = [];
                foreach ($rows as $row) {
                    $documentUrl = is_string($row->document_ref) && preg_match('#^https?://#i', $row->document_ref)
                        ? mb_substr($row->document_ref, 0, 2000)
                        : null;
                    $sameUnit = $this->sameUnit($row->unit, $row->operation_unit);

                    $insert[] = [
                        'operation_id' => $row->operation_id,
                        'observed_by_user_id' => $row->user_id,
                        'visibility' => 'private',
                        'origin' => 'legacy_source',
                        'organization_name' => mb_substr((string) ($row->source_name ?: 'Ручная цена'), 0, 255),
                        'legacy_price_source_id' => $row->id,
                        'source_price' => (float) $row->value,
                        'source_unit' => mb_substr((string) ($row->unit ?: $row->operation_unit ?: 'шт.'), 0, 50),
                        'currency' => 'RUB',
                        'conversion_method' => $sameUnit ? 'identity' : 'missing',
                        'conversion_factor' => $sameUnit ? 1.0 : null,
                        'price_per_unit' => $sameUnit ? (float) $row->value : null,
                        'observed_at' => $row->created_at ?? $now,
                        'source_url' => $documentUrl,
                        'is_documented' => false,
                        'note' => $row->document_ref && !$documentUrl ? mb_substr((string) $row->document_ref, 0, 2000) : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($insert !== []) {
                    DB::table('operation_price_observations')->insert($insert);
                }
            });
    }

    private function sameUnit(?string $a, ?string $b): bool
    {
        return \App\Models\OperationPrice::normalizeUnit($a) === \App\Models\OperationPrice::normalizeUnit($b);
    }
};
