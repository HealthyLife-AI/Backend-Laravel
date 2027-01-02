<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 3, C: the cached explanation of the weight change between two readings, in Arabic and, once someone has read it
 * in English, in English beside it.
 */
#[Fillable(['subscriber_id', 'from_date', 'to_date', 'facts', 'text_ar', 'text_en', 'is_fallback', 'fallback_reason', 'fallback_reason_en', 'text_version', 'generated_at'])]
class WeightInsight extends Model
{
    /** The `fallback_reason` of a row nobody has read in Arabic: `text_ar` cannot be empty, so the fixed text holds its place. */
    public const NOT_REQUESTED = 'not_requested';

    public function isWrittenIn(string $lang): bool
    {
        return $lang === 'en' ? $this->text_en !== null : $this->fallback_reason !== self::NOT_REQUESTED;
    }

    public function text(string $lang): string
    {
        return (string) ($lang === 'en' ? $this->text_en : $this->text_ar);
    }

    /** Why the fixed text is shown; null when the words are the model's. */
    public function reason(string $lang): ?string
    {
        return $lang === 'en' ? $this->fallback_reason_en : $this->fallback_reason;
    }

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'facts' => 'array',
            'is_fallback' => 'boolean',
            'generated_at' => 'datetime',
        ];
    }
}
