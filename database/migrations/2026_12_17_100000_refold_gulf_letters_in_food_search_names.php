<?php

use App\Support\ArabicText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ArabicText now folds چ→ج, گ→ك and ڤ→ف, so the stored search form of a name that carries one of them must be
 * recomputed. Touches only those rows (none today for most databases); no column changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('foods')
            ->where(fn ($q) => $q->where('name_ar', 'like', '%چ%')->orWhere('name_ar', 'like', '%گ%')->orWhere('name_ar', 'like', '%ڤ%'))
            ->orderBy('id')
            ->each(fn ($row) => DB::table('foods')->where('id', $row->id)->update(['name_ar_normalized' => ArabicText::normalize($row->name_ar)]));
    }

    public function down(): void
    {
        // The folded form is derived data; there is nothing to restore.
    }
};
