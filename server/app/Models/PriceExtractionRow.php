<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recognized price row awaiting, or carrying, the user's decision. The recognized
 * values never change; corrections are stored next to them.
 */
class PriceExtractionRow extends Model
{
    /** The price and the name are in the referenced table row. */
    public const VERIFICATION_CONFIRMED = 'confirmed';
    /** The price is in the table, but not together with this name in the referenced row. */
    public const VERIFICATION_MISMATCH = 'mismatch';
    /** The price is not in the source text. */
    public const VERIFICATION_NOT_FOUND = 'not_found';
    /** A screenshot: only a person can compare it. */
    public const VERIFICATION_UNVERIFIABLE = 'unverifiable';

    public const DECISION_PENDING = 'pending';
    public const DECISION_ACCEPTED = 'accepted';
    public const DECISION_REJECTED = 'rejected';

    protected $fillable = [
        'extraction_id',
        'part_id',
        'source_id',
        'position',
        'name',
        'price',
        'price_text',
        'unit',
        'note',
        'source_line',
        'source_excerpt',
        'verification',
        'decision',
        'edited_name',
        'edited_price',
        'edited_unit',
        'confirmed_unverified',
        'decided_at',
        'price_import_item_id',
    ];

    protected $casts = [
        'position' => 'integer',
        'price' => 'decimal:4',
        'source_line' => 'integer',
        'edited_price' => 'decimal:4',
        'confirmed_unverified' => 'boolean',
        'decided_at' => 'datetime',
        'price_import_item_id' => 'integer',
    ];

    protected $attributes = [
        'decision' => self::DECISION_PENDING,
    ];

    public function extraction(): BelongsTo
    {
        return $this->belongsTo(PriceExtraction::class, 'extraction_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(PriceExtractionSource::class, 'source_id');
    }

    public function finalName(): string
    {
        return $this->edited_name ?? $this->name;
    }

    public function finalPrice(): float
    {
        return (float) ($this->edited_price ?? $this->price);
    }

    public function finalUnit(): ?string
    {
        return $this->edited_unit ?? $this->unit;
    }

    /** A table price the automatic check could not confirm needs the user's word. */
    public function needsConfirmation(): bool
    {
        return $this->edited_price === null
            && in_array($this->verification, [self::VERIFICATION_MISMATCH, self::VERIFICATION_NOT_FOUND], true);
    }

    /** What a person changed or vouched for, as shown in the price justification; null if nothing. */
    public function correctionNote(): ?string
    {
        $notes = [];

        if ($this->edited_price !== null) {
            $notes[] = "Цена исправлена вручную: распознано «{$this->price_text}».";
        } elseif ($this->confirmed_unverified) {
            $page = $this->extraction?->source_kind === PriceExtraction::KIND_URL;
            $notes[] = $this->verification === self::VERIFICATION_NOT_FOUND
                ? 'Цена не найдена в тексте ' . ($page ? 'страницы' : 'файла')
                    . ' автоматической проверкой и подтверждена пользователем.'
                : 'Соответствие цены строке ' . ($page ? 'страницы' : 'файла') . ' подтверждено пользователем.';
        }

        if ($this->edited_unit !== null) {
            $notes[] = $this->unit === null
                ? "Единица «{$this->edited_unit}» указана вручную."
                : "Единица исправлена вручную: распознано «{$this->unit}».";
        }

        return $notes === [] ? null : mb_substr(implode(' ', $notes), 0, 500);
    }
}
