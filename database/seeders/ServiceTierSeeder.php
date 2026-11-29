<?php

namespace Database\Seeders;

use App\Models\ServiceTier;
use Illuminate\Database\Seeder;

class ServiceTierSeeder extends Seeder
{
    public function run(): void
    {
        $tiers = [
            ['slug' => 'basic', 'name' => 'Basic servicing', 'amount' => '499.00', 'sort_order' => 10, 'max_products' => null, 'max_users' => 5, 'ai_monthly_credits' => 500,
                'features' => ['sales_history_unlimited'],
                'marketing_bullets' => [
                    '✅ Everything in Free',
                    '🧾 Full sales history with CSV export',
                    '👥 More users (see the limit above)',
                ]],
            ['slug' => 'standard', 'name' => 'Standard servicing', 'amount' => '999.00', 'sort_order' => 20, 'max_products' => null, 'max_users' => null, 'ai_monthly_credits' => 1000,
                'features' => ['sales_history_unlimited', 'multi_location', 'advanced_inventory', 'expenses', 'dine_in'],
                'marketing_bullets' => [
                    '✅ Everything in Basic',
                    '🏪 Multi-store: more stores and warehouses',
                    '🔄 Stock transfers, movements and valuation',
                    '🧾 Expenses (recurring too)',
                ]],
            ['slug' => 'premium', 'name' => 'Premium servicing', 'amount' => '1999.00', 'sort_order' => 30, 'max_products' => null, 'max_users' => null, 'ai_monthly_credits' => 2000,
                'features' => ['sales_history_unlimited', 'multi_location', 'advanced_inventory', 'expenses', 'finance', 'dine_in'],
                'marketing_bullets' => [
                    '✅ Everything in Standard',
                    '📊 Finance: P&L, cash flow, balance sheet, VAT report',
                    '📒 Supplier bills, receivables, loans and assets',
                    '✨ AI explanations and monthly business reviews',
                ]],
        ];

        foreach ($tiers as $tier) {
            ServiceTier::updateOrCreate(
                ['slug' => $tier['slug']],
                [
                    'name' => $tier['name'],
                    'amount' => $tier['amount'],
                    'sort_order' => $tier['sort_order'],
                    'max_products' => $tier['max_products'],
                    'max_users' => $tier['max_users'],
                    'ai_monthly_credits' => $tier['ai_monthly_credits'],
                    'features' => $tier['features'],
                    'marketing_bullets' => $tier['marketing_bullets'],
                    'is_active' => true,
                ]
            );
        }
    }
}
