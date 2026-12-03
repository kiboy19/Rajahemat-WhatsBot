<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')
                ->constrained('whatsapp_accounts')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week'); // 0 = Minggu .. 6 = Sabtu
            $table->string('start_time', 8); // HH:MM:SS (inklusif)
            $table->string('end_time', 8); // HH:MM:SS (eksklusif, mendukung 24:00:00)
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index(['whatsapp_account_id', 'day_of_week']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_hours');
    }
};
