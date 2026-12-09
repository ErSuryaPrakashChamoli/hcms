<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Navy & Teal, the colours of the HumIQ logo, became the default theme (owner, 2026-12-09), and the owner wants the
 * whole public website in it. A copy of the site saved since the theme choice arrived (2026-12-08) may carry the old
 * Iris look, which the Site and brand step offered first: every saved copy (draft, live and earlier ones, so restoring
 * one keeps the logo colours) moves to Navy & Teal. Iris stays one click away in Website → Site and brand → Theme.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('website_revisions')) {
            return;
        }
        DB::table('website_revisions')->where('content', 'like', '%"theme"%')->orderBy('id')->chunkById(50, function ($rows) {
            foreach ($rows as $row) {
                $content = json_decode((string) $row->content, true);
                if (! is_array($content) || ($content['site']['theme'] ?? null) !== 'iris') {
                    continue;
                }
                $content['site']['theme'] = 'navy_teal';
                DB::table('website_revisions')->where('id', $row->id)->update(['content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
        });
    }

    /** Nothing to undo: which copies were Iris before is not kept, and Iris is a choice in Site and brand. */
    public function down(): void {}
};
