<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->foreignId('contact_id')
                ->constrained('contacts')
                ->cascadeOnDelete();
            $table->string('mode', 16)->default('bot')->index();
            $table->unsignedInteger('mode_version')->default(1);
            $table->foreignId('assigned_admin_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedBigInteger('current_menu_node_id')->nullable();
            $table->string('last_closed_notice_key')->nullable();
            $table->unsignedSmallInteger('consecutive_fallback_count')->default(0);
            $table->timestampTz('last_fallback_at')->nullable();
            $table->timestampTz('last_message_at')->nullable()->index();
            $table->string('last_message_preview', 255)->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestampsTz();

            $table->unique(['whatsapp_account_id', 'contact_id']);
            $table->index(['whatsapp_account_id', 'last_message_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
