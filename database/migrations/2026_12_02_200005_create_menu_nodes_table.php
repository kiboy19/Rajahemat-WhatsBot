<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('menu_nodes')
                ->nullOnDelete();
            $table->string('option_key', 16)->nullable();
            $table->string('title', 160);
            $table->text('body_template')->nullable();
            $table->string('action_type', 40)->default('submenu');
            $table->foreignId('target_catalog_item_id')
                ->nullable()
                ->constrained('catalog_items')
                ->nullOnDelete();
            $table->string('target_category', 100)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_root')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index(['whatsapp_account_id', 'parent_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_nodes');
    }
};
