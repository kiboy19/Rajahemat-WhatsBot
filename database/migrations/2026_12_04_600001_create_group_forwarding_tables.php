<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('group_jid', 120);
            $table->string('subject', 255);
            $table->boolean('is_announce')->default(false);
            $table->boolean('is_member')->default(true);
            $table->jsonb('tags')->default('[]');
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampsTz();

            $table->unique(['whatsapp_account_id', 'group_jid']);
        });

        Schema::create('group_forward_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('status', 32)->default('active')->index();
            $table->string('source_type', 32); // inbox | waha_chat
            $table->string('source_chat_id', 120);
            $table->string('source_provider_message_id', 255);
            $table->text('source_preview')->nullable();
            $table->boolean('source_has_media')->default(false);
            $table->string('source_sender_label', 160)->nullable();
            $table->jsonb('target_group_jids')->default('[]');
            $table->string('schedule_mode', 32); // now | multi_once | recurring
            $table->jsonb('recurrence_config')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('group_forward_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_forward_job_id')->constrained('group_forward_jobs')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('expires_at');
            $table->string('status', 32)->default('scheduled');
            $table->timestampTz('next_dispatch_at')->nullable()->index();
            $table->string('pacing_status_note', 255)->nullable();
            $table->unsignedSmallInteger('batch_sent_count')->default(0);
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestampTz('circuit_breaker_reset_at')->nullable();
            $table->string('paused_reason', 100)->nullable();
            $table->unsignedInteger('total_groups')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['whatsapp_account_id', 'status', 'scheduled_at'], 'gfr_acc_status_sched_idx');
        });

        Schema::create('group_forward_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_forward_run_id')->constrained('group_forward_runs')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('group_jid', 120);
            $table->string('group_subject_snapshot', 255);
            $table->string('status', 32)->default('pending');
            $table->string('provider_message_id', 255)->nullable()->index();
            $table->smallInteger('ack_level')->nullable();
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->string('skip_or_fail_reason', 100)->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->unique(['group_forward_run_id', 'group_jid']);
            $table->index(['whatsapp_account_id', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_forward_deliveries');
        Schema::dropIfExists('group_forward_runs');
        Schema::dropIfExists('group_forward_jobs');
        Schema::dropIfExists('whatsapp_groups');
    }
};
