<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public website CMS (2026-11-29, platform-owned, no tenant_id):
 * - website_media: the image library (logo, favicon, share images, page and blog pictures). Files live on the private
 *   disk under website-media/ and are served by /media/{key}; the key is a random name, so a file never changes.
 * - website_posts: blog articles. Each post has its own lifecycle (draft → published, or scheduled for a date), as in
 *   every blog editor; the site-wide Publish stays for pages, menus and settings.
 * - website_enquiries.attribution: where a lead came from (UTM tags, ad click ids, referrer, landing page).
 * - users.website_role / website_permissions: the website team (SEO, marketing and content people). A member is a
 *   platform-level account (no tenant, not a platform operator) that can sign in only to the Website studio (/studio)
 *   and do only what its permissions allow there. Platform operators invite and remove members.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_media', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('title', 160);
            $table->string('alt', 250)->nullable();
            $table->string('original_name', 190)->nullable();
            $table->string('mime', 64);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('path', 255);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('website_posts', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('title', 160);
            $table->string('excerpt', 400)->nullable();
            $table->longText('body')->nullable();
            $table->string('cover', 64)->nullable();
            $table->string('category', 60)->nullable();
            $table->json('tags')->nullable();
            $table->string('author_name', 80)->nullable();
            $table->string('author_role', 80)->nullable();
            // draft | published (a published post with a future published_at is scheduled)
            $table->string('status', 16)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->boolean('featured')->default(false);
            $table->string('seo_title', 70)->nullable();
            $table->string('seo_description', 170)->nullable();
            $table->boolean('noindex')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'published_at'], 'website_posts_status');
            $table->index('category', 'website_posts_category');
        });

        Schema::table('website_enquiries', function (Blueprint $table) {
            $table->json('attribution')->nullable()->after('source_path');
        });

        Schema::table('users', function (Blueprint $table) {
            // manager | marketing | seo | editor | custom (null: not on the website team)
            $table->string('website_role', 24)->nullable();
            $table->json('website_permissions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['website_role', 'website_permissions']);
        });
        Schema::table('website_enquiries', function (Blueprint $table) {
            $table->dropColumn('attribution');
        });
        Schema::dropIfExists('website_posts');
        Schema::dropIfExists('website_media');
    }
};
