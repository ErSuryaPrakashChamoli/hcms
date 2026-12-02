<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The website's Tools menu card shipped without an illustration, so in a tall menu it was a dark panel with its words
 * pulled to the top and bottom. The site now draws a "Letters and calculators" illustration for it. Saved copies of the
 * site (every revision, so restoring one keeps the picture) get it only where the card is still the one we shipped:
 * a card an operator has re-worded or given an illustration of their own is left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->swap(from: 'none', to: 'tools');
    }

    public function down(): void
    {
        $this->swap(from: 'tools', to: 'none');
    }

    private function swap(string $from, string $to): void
    {
        if (! Schema::hasTable('website_revisions')) {
            return;
        }
        DB::table('website_revisions')->where('content', 'like', '%Free HR tools%')->orderBy('id')->chunkById(50, function ($rows) use ($from, $to) {
            foreach ($rows as $row) {
                $content = json_decode((string) $row->content, true);
                if (! is_array($content['header']['menus'] ?? null)) {
                    continue;
                }
                $changed = false;
                foreach ($content['header']['menus'] as $i => $menu) {
                    $feature = is_array($menu['feature'] ?? null) ? $menu['feature'] : [];
                    if (($feature['eyebrow'] ?? null) === 'Free HR tools' && ($feature['cta_url'] ?? null) === '/tools' && ($feature['visual'] ?? 'none') === $from) {
                        $content['header']['menus'][$i]['feature']['visual'] = $to;
                        $changed = true;
                    }
                }
                if ($changed) {
                    DB::table('website_revisions')->where('id', $row->id)->update(['content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
        });
    }
};
