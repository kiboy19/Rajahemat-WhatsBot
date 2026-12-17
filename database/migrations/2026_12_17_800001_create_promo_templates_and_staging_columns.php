<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table): void {
            $table->string('default_staging_phone', 32)->nullable()->after('expected_phone_e164');
        });

        Schema::create('promo_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts')->nullOnDelete();
            $table->string('name', 160);
            $table->string('title', 255);
            $table->boolean('auto_timestamp')->default(true);
            $table->string('product_title', 255)->nullable();
            $table->string('product_subtitle', 255)->nullable();
            $table->jsonb('price_tiers')->default('[]');
            $table->text('highlights')->nullable();
            $table->string('cta_heading', 255)->nullable();
            $table->jsonb('cta_links')->default('[]');
            $table->text('custom_caption')->nullable();
            $table->foreignId('banner_media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->string('last_staged_phone', 32)->nullable();
            $table->string('last_staged_chat_id', 120)->nullable();
            $table->string('last_staged_provider_message_id', 255)->nullable();
            $table->timestampTz('last_staged_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promo_templates');

        Schema::table('whatsapp_accounts', function (Blueprint $table): void {
            $table->dropColumn('default_staging_phone');
        });
    }
};
