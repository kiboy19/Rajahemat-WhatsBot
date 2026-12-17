<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->string('color', 24)->default('indigo');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['whatsapp_account_id', 'name'], 'contact_groups_account_name_unique');
        });

        Schema::create('contact_group_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_group_id')->constrained('contact_groups')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->timestamp('added_at')->useCurrent();

            $table->unique(['contact_group_id', 'contact_id'], 'contact_group_members_unique');
        });

        Schema::create('contact_forward_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('status', 32)->default('active');
            $table->string('source_type', 32)->default('promo_studio');
            $table->string('source_chat_id', 120);
            $table->string('source_provider_message_id', 255);
            $table->string('source_preview', 500)->nullable();
            $table->boolean('source_has_media')->default(false);
            $table->string('source_sender_label', 160)->nullable();
            $table->jsonb('contact_group_ids')->nullable();
            $table->jsonb('target_contact_ids');
            $table->string('schedule_mode', 32)->default('single_random');
            $table->jsonb('schedule_config')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['whatsapp_account_id', 'status']);
        });

        Schema::create('contact_forward_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_forward_job_id')->constrained('contact_forward_jobs')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->unsignedSmallInteger('session_number')->default(1);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('expires_at');
            $table->string('status', 32)->default('scheduled');
            $table->timestamp('next_dispatch_at')->nullable();
            $table->string('pacing_status_note', 255)->nullable();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('circuit_breaker_reset_at')->nullable();
            $table->string('paused_reason', 120)->nullable();
            $table->unsignedInteger('total_contacts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['whatsapp_account_id', 'status', 'scheduled_at'], 'cfr_account_status_sched_idx');
        });

        Schema::create('contact_forward_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_forward_run_id')->constrained('contact_forward_runs')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('chat_id', 120);
            $table->string('contact_name_snapshot', 160);
            $table->string('phone_snapshot', 40)->nullable();
            $table->timestamp('scheduled_at');
            $table->string('status', 32)->default('pending');
            $table->string('provider_message_id', 255)->nullable();
            $table->smallInteger('ack_level')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('skip_or_fail_reason', 120)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['contact_forward_run_id', 'status', 'scheduled_at'], 'cfd_run_status_sched_idx');
            $table->index(['whatsapp_account_id', 'submitted_at'], 'cfd_account_submitted_idx');
            $table->index(['whatsapp_account_id', 'scheduled_at'], 'cfd_account_scheduled_idx');
            $table->index('provider_message_id', 'cfd_provider_msg_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_forward_deliveries');
        Schema::dropIfExists('contact_forward_runs');
        Schema::dropIfExists('contact_forward_jobs');
        Schema::dropIfExists('contact_group_members');
        Schema::dropIfExists('contact_groups');
    }
};
