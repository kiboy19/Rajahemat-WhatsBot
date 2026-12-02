<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->nullable()
                ->constrained('whatsapp_accounts')
                ->nullOnDelete();
            $table->string('waha_session_name')->index();
            $table->string('event_type', 64)->index();
            $table->char('dedup_key', 64)->unique();
            $table->jsonb('payload_meta')->nullable();
            $table->string('processing_status', 48)->default('received')->index();
            $table->timestampTz('received_at')->index();
            $table->timestampTz('processed_at')->nullable();
            $table->text('error_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
