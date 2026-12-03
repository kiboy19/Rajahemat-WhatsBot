<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keyword_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->string('normalized_keyword', 160);
            $table->string('match_type', 16)->default('exact');
            $table->unsignedInteger('priority')->default(100);
            $table->string('action_type', 40)->default('static_reply');
            $table->text('response_text')->nullable();
            $table->foreignId('target_menu_node_id')
                ->nullable()
                ->constrained('menu_nodes')
                ->nullOnDelete();
            $table->foreignId('target_catalog_item_id')
                ->nullable()
                ->constrained('catalog_items')
                ->nullOnDelete();
            $table->string('target_category', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index(['whatsapp_account_id', 'is_active', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keyword_rules');
    }
};
