<?php

declare(strict_types=1);

use App\Models\SiteSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * The home headline types its second line through a list of phrases. The admin
 * settings form only lists rows that exist, so the row is created here.
 * Phrases are separated by "|" because the form edits short values in a
 * single-line input.
 */
return new class extends Migration
{
    public function up(): void
    {
        SiteSetting::firstOrCreate(['key' => 'hero_phrases'], [
            'value' => 'Teknologi berguna. | Belajar jadi mudah. | Kerja lebih ringan.',
            'type' => 'text',
            'group' => 'hero',
        ]);
    }

    public function down(): void
    {
        SiteSetting::where('key', 'hero_phrases')->delete();
    }
};
