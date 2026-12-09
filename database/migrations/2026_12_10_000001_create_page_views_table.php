<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per storefront page view. No IP address or other personal data:
        // visitor_hash changes every day and can't be traced back to a person.
        Schema::create('page_views', function (Blueprint $table) {
            $table->id();
            $table->string('page_type', 30);
            $table->string('path', 255);
            $table->string('subject', 255)->nullable(); // product or blog post slug
            $table->char('visitor_hash', 64);
            $table->string('source', 50)->default('Direct');
            $table->timestamp('created_at')->index();
            $table->index(['page_type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_views');
    }
};
