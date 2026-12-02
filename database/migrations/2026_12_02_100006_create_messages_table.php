<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')
                ->constrained('conversations')
                ->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->string('direction', 16)->index();
            $table->string('sender_type', 32)->index();
            $table->foreignId('sender_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedBigInteger('campaign_recipient_id')->nullable()->index();
            $table->text('body')->nullable();
            $table->foreignId('media_asset_id')
                ->nullable()
                ->constrained('media_assets')
                ->nullOnDelete();
            $table->string('media_placeholder')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->string('delivery_status', 32)->default('pending')->index();
            $table->smallInteger('ack_level')->nullable();
            $table->timestampTz('provider_timestamp')->index();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['whatsapp_account_id', 'provider_message_id']);
            $table->index(['conversation_id', 'provider_timestamp']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
