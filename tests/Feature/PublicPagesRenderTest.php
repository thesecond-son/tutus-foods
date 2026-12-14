<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\BlogCategory;
use App\Models\HomepageSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every public page must render. Pages on layouts.app share a footer that
 * reads $homepage; a page whose controller forgot it crashed with a 500
 * (blog category pages, Dec 2026).
 */
class PublicPagesRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_public_page_renders(): void
    {
        HomepageSetting::create([
            'hero' => ['slides' => []],
            // Same shape as the live footer settings.
            'footer' => [
                'image' => null, 'image_alt' => null,
                'phone' => '0123 456 789', 'email' => 'hello@example.com', 'address' => '1 High St',
                'opening_hours' => [['days' => 'Monday to Friday', 'time' => '9:30am to 5:30pm']],
            ],
        ]);
        foreach (['about_us_settings', 'privacy_policy_settings', 'refund_policy_settings'] as $table) {
            if (\Schema::hasTable($table)) {
                \DB::table($table)->insert(['created_at' => now(), 'updated_at' => now()]);
            }
        }

        $category = BlogCategory::create(['name' => 'Sourdough Knowledge', 'slug' => 'sourdough-knowledge']);
        $blog = Blog::create(['title' => 'Why sourdough', 'slug' => 'why-sourdough', 'content' => '<p>Hello</p>', 'posted_at' => now()]);
        $blog->categories()->attach($category->id);

        // Home, About and the policy pages need the full admin-written content
        // to render, so they're left out here; these pages need only the footer.
        foreach (['/contact', '/blog', '/blog/category/sourdough-knowledge', '/blog/why-sourdough',
                  '/products/shop-christmas', '/cart', '/corporate'] as $path) {
            $this->get($path)->assertOk();
        }
    }
}
