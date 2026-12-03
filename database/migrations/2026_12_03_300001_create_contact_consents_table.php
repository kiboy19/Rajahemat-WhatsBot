<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('status', 32)->default('unknown');
            $table->string('source', 40)->default('manual_dashboard');
            $table->timestampTz('consented_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['whatsapp_account_id', 'contact_id']);
            $table->index(['whatsapp_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_consents');
    }
};
