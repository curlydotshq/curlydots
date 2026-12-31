<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('translation_values')
            ->select('translation_key_id', 'language_code')
            ->groupBy('translation_key_id', 'language_code')
            ->havingRaw('COUNT(*) > COUNT(DISTINCT version)')
            ->get();

        foreach ($duplicates as $group) {
            DB::transaction(function () use ($group) {
                $rows = DB::table('translation_values')
                    ->where('translation_key_id', $group->translation_key_id)
                    ->where('language_code', $group->language_code)
                    ->orderBy('version')->orderBy('id')->lockForUpdate()->get(['id', 'version']);

                // Keep both writes in insertion order, shifting later versions only as needed.
                $next = null;
                $updates = [];
                foreach ($rows as $row) {
                    $version = max($row->version, $next ?? $row->version);
                    if ($version > $row->version) {
                        $updates[$row->id] = $version;
                    }
                    $next = $version + 1;
                }

                // Move higher versions first to avoid colliding with the old unique index.
                foreach (array_reverse($updates, true) as $id => $version) {
                    DB::table('translation_values')->where('id', $id)->update(['version' => $version]);
                }
            });
        }

        Schema::table('translation_values', function (Blueprint $table) {
            $table->unique(['translation_key_id', 'language_code', 'version'], 'translation_values_version_unique');
            $table->dropUnique('translation_values_unique');
        });
    }

    public function down(): void
    {
        Schema::table('translation_values', function (Blueprint $table) {
            $table->unique(['translation_key_id', 'language_code', 'is_ai_translation', 'version'], 'translation_values_unique');
            $table->dropUnique('translation_values_version_unique');
        });
    }
};
