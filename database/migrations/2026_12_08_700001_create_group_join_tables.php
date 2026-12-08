<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_join_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('status', 32)->default('queued')->index();
            $table->jsonb('auto_tags')->default('[]');
            $table->unsignedSmallInteger('delay_min_sec')->default(45);
            $table->unsignedSmallInteger('delay_max_sec')->default(90);
            $table->unsignedSmallInteger('batch_size')->default(5);
            $table->unsignedSmallInteger('batch_cooldown_min_sec')->default(600);
            $table->unsignedSmallInteger('batch_cooldown_max_sec')->default(900);
            $table->unsignedSmallInteger('batch_processed_count')->default(0);
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestampTz('next_dispatch_at')->nullable();
            $table->string('status_note', 255)->nullable();
            $table->string('paused_reason', 100)->nullable();
            $table->unsignedInteger('total_links')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['whatsapp_account_id', 'status', 'next_dispatch_at'], 'gjb_acc_status_next_idx');
        });

        Schema::create('group_join_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_join_batch_id')->constrained('group_join_batches')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('invite_code', 64);
            $table->string('invite_url', 255);
            $table->string('status', 32)->default('pending');
            $table->string('joined_group_jid', 120)->nullable();
            $table->string('group_subject', 255)->nullable();
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestampsTz();

            $table->unique(['group_join_batch_id', 'invite_code'], 'gji_batch_code_uq');
            $table->index(['group_join_batch_id', 'status'], 'gji_batch_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_join_items');
        Schema::dropIfExists('group_join_batches');
    }
};
