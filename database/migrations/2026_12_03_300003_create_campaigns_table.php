<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $isPgsql = DB::getDriverName() === 'pgsql';

        Schema::create('campaigns', function (Blueprint $table) use ($isPgsql): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('status', 32)->default('draft');
            $table->string('content_type', 16)->default('text');
            $table->text('body_snapshot')->nullable();
            $table->foreignId('media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->char('content_fingerprint', 64);
            if ($isPgsql) {
                $table->jsonb('audience_filter_snapshot')->nullable();
            } else {
                $table->json('audience_filter_snapshot')->nullable();
            }
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('paused_reason', 64)->nullable();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->timestampsTz();

            $table->index(['whatsapp_account_id', 'status']);
            $table->index(['status', 'scheduled_at']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaigns');
    }
};
