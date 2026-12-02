<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->string('external_chat_id');
            $table->string('external_lid')->nullable();
            $table->string('phone_e164', 32)->nullable();
            $table->boolean('identity_needs_review')->default(false)->index();
            $table->string('display_name')->nullable();
            $table->jsonb('tags')->default('[]');
            $table->timestampTz('last_inbound_at')->nullable();
            $table->timestampsTz();

            $table->unique(['whatsapp_account_id', 'external_chat_id']);
            $table->unique(['whatsapp_account_id', 'phone_e164']);
            $table->index(['whatsapp_account_id', 'external_lid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
