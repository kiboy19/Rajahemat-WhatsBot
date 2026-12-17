<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promo_templates', function (Blueprint $table): void {
            $table->jsonb('products')->nullable()->after('price_tiers');
            $table->unsignedInteger('usdt_rate_idr')->default(18300)->after('products');
            $table->boolean('auto_convert_usdt')->default(true)->after('usdt_rate_idr');
        });
    }

    public function down(): void
    {
        Schema::table('promo_templates', function (Blueprint $table): void {
            $table->dropColumn(['products', 'usdt_rate_idr', 'auto_convert_usdt']);
        });
    }
};
