<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_dates', function (Blueprint $table) {
            $table->id();
            $table->string('name');                       // e.g. "Christmas closure"
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('blocks_pickup')->default(true);
            $table->boolean('blocks_delivery')->default(true);
            $table->text('customer_message')->nullable(); // shown at checkout
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_dates');
    }
};
