<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_config_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('payload_json');
            $table->foreignId('published_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestampTz('published_at')->useCurrent();

            $table->unique(['whatsapp_account_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_config_snapshots');
    }
};
