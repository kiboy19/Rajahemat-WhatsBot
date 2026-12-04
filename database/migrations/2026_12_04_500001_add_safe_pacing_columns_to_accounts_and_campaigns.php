<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('broadcast_batch_size')->default(15)->after('broadcast_delay_max_sec');
            $table->unsignedSmallInteger('broadcast_batch_cooldown_min_sec')->default(600)->after('broadcast_batch_size');
            $table->unsignedSmallInteger('broadcast_batch_cooldown_max_sec')->default(900)->after('broadcast_batch_cooldown_min_sec');
            $table->unsignedSmallInteger('broadcast_hourly_limit')->default(30)->after('broadcast_batch_cooldown_max_sec');
            $table->unsignedSmallInteger('broadcast_daily_limit')->default(100)->after('broadcast_hourly_limit');
            $table->string('broadcast_window_start', 8)->default('08:00:00')->after('broadcast_daily_limit');
            $table->string('broadcast_window_end', 8)->default('20:30:00')->after('broadcast_window_start');
            $table->unsignedTinyInteger('broadcast_circuit_breaker_threshold')->default(3)->after('broadcast_window_end');
        });

        // Upgrade existing accounts still using the legacy unsafe 4-12s default to safer 30-60s defaults
        DB::table('whatsapp_accounts')
            ->where('broadcast_delay_min_sec', 4)
            ->where('broadcast_delay_max_sec', 12)
            ->update([
                'broadcast_delay_min_sec' => 30,
                'broadcast_delay_max_sec' => 60,
            ]);

        Schema::table('campaigns', function (Blueprint $table): void {
            $table->timestampTz('next_dispatch_at')->nullable()->index()->after('started_at');
            $table->string('pacing_status_note', 255)->nullable()->after('paused_reason');
            $table->unsignedSmallInteger('batch_sent_count')->default(0)->after('pacing_status_note');
            $table->unsignedTinyInteger('consecutive_failures')->default(0)->after('batch_sent_count');
            $table->timestampTz('circuit_breaker_reset_at')->nullable()->after('consecutive_failures');
            $table->boolean('append_opt_out_footer')->default(true)->after('content_fingerprint');
        });

        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->index('submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->dropIndex(['submitted_at']);
        });

        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropIndex(['next_dispatch_at']);
            $table->dropColumn([
                'next_dispatch_at',
                'pacing_status_note',
                'batch_sent_count',
                'consecutive_failures',
                'circuit_breaker_reset_at',
                'append_opt_out_footer',
            ]);
        });

        Schema::table('whatsapp_accounts', function (Blueprint $table): void {
            $table->dropColumn([
                'broadcast_batch_size',
                'broadcast_batch_cooldown_min_sec',
                'broadcast_batch_cooldown_max_sec',
                'broadcast_hourly_limit',
                'broadcast_daily_limit',
                'broadcast_window_start',
                'broadcast_window_end',
                'broadcast_circuit_breaker_threshold',
            ]);
        });
    }
};
