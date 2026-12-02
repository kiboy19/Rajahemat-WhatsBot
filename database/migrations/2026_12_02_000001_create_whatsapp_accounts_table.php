<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->string('waha_session_name')->unique();
            $table->string('expected_phone_e164', 32)->nullable();
            $table->string('connected_phone_e164', 32)->nullable();
            $table->string('connected_wa_id')->nullable();
            $table->string('connection_status', 32)->default('disconnected')->index();
            $table->boolean('requires_manual_verification')->default(true);
            $table->string('timezone', 64)->default('Asia/Jakarta');
            $table->text('closed_message_template')->nullable();
            $table->text('fallback_message_template')->nullable();
            $table->text('admin_handoff_message')->nullable();
            $table->unsignedSmallInteger('stale_message_minutes')->default(15);
            $table->unsignedSmallInteger('fallback_repeat_limit')->default(2);
            $table->unsignedSmallInteger('broadcast_delay_min_sec')->default(4);
            $table->unsignedSmallInteger('broadcast_delay_max_sec')->default(12);
            $table->unsignedBigInteger('active_config_snapshot_id')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_accounts');
    }
};
