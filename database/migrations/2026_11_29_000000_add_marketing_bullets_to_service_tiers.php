<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Today's marketing copy (was config manual_billing.tier_marketing_bullets); super admins edit it on the Plans page from here on. */
    private const DEFAULTS = [
        'basic' => [
            '✅ Everything in Free',
            '🧾 Full sales history with CSV export',
            '👥 More users (see the limit above)',
        ],
        'standard' => [
            '✅ Everything in Basic',
            '🏪 Multi-store: more stores and warehouses',
            '🔄 Stock transfers, movements and valuation',
            '🧾 Expenses (recurring too)',
        ],
        'premium' => [
            '✅ Everything in Standard',
            '📊 Finance: P&L, cash flow, balance sheet, VAT report',
            '📒 Supplier bills, receivables, loans and assets',
            '✨ AI explanations and monthly business reviews',
        ],
    ];

    public function up(): void
    {
        Schema::table('service_tiers', function (Blueprint $table) {
            $table->json('marketing_bullets')->nullable()->after('features');
        });

        foreach (self::DEFAULTS as $slug => $bullets) {
            DB::table('service_tiers')
                ->whereRaw('LOWER(slug) = ?', [$slug])
                ->update(['marketing_bullets' => json_encode($bullets)]);
        }
    }

    public function down(): void
    {
        Schema::table('service_tiers', function (Blueprint $table) {
            $table->dropColumn('marketing_bullets');
        });
    }
};
