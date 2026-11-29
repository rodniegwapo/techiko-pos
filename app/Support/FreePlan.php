<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Domain;
use App\Services\DomainSubscriptionService;

/**
 * The Free plan's limits (organizations without a service tier), set by super admins on the Plans
 * page. Until they are changed, each falls back to its old fixed value. A null limit is unlimited.
 * The user and history limits only apply while plans are enforced (config features.plan_gating);
 * the product limit only while config features.unlimited_products is off.
 */
class FreePlan
{
    public const SETTING = 'free_plan';

    /** Locations a Free organization gets; not stored (there is nothing to pick it from), unlike users/history. */
    private const MAX_LOCATIONS = 1;

    /**
     * The old fixed copy for "1 location, 2 users, last 31 days of sales history" — dropped from
     * marketing_bullets wherever it's found (default or already saved), since limitsSummary() now
     * says the same thing from the real, current limits instead of a number frozen in the copy.
     */
    private const LEGACY_LIMITS_BULLET = '1 location, 2 users, last 31 days of sales history';

    /** @return array{ai_monthly_credits: int, max_users: ?int, max_products: ?int, history_days: ?int, marketing_bullets: array<int, string>} */
    public static function defaults(): array
    {
        return [
            'ai_monthly_credits' => (int) config('ai_billing.free_monthly_credits', 30),
            'max_users' => DomainSubscriptionService::FREE_TIER_MAX_USERS,
            'max_products' => DomainSubscriptionService::FREE_TIER_MAX_PRODUCTS,
            'history_days' => Domain::FREE_SALES_HISTORY_DAYS,
            // Today's marketing copy (was config manual_billing.free_tier_marketing_bullets); edited on the Plans page from here on.
            'marketing_bullets' => [
                'Point of sale, offline selling and receipts',
                'Unlimited products, discounts, customers and loyalty',
                'Stock tracking, adjustments and low-stock alerts',
                'Utang and cash drawer',
                'AI assistant for your staff',
            ],
        ];
    }

    /** @return array{ai_monthly_credits: int, max_users: ?int, max_products: ?int, history_days: ?int, marketing_bullets: array<int, string>} */
    public static function all(): array
    {
        $saved = AppSetting::get(self::SETTING, []);
        $merged = array_replace(self::defaults(), array_intersect_key(is_array($saved) ? $saved : [], self::defaults()));
        $merged['marketing_bullets'] = array_values(array_diff($merged['marketing_bullets'], [self::LEGACY_LIMITS_BULLET]));

        return $merged;
    }

    /** @param  array{ai_monthly_credits?: int, max_users?: ?int, max_products?: ?int, history_days?: ?int, marketing_bullets?: array<int, string>}  $limits */
    public static function update(array $limits): void
    {
        AppSetting::put(self::SETTING, array_replace(self::all(), array_intersect_key($limits, self::defaults())));
    }

    public static function aiCredits(): int
    {
        return (int) self::all()['ai_monthly_credits'];
    }

    public static function maxUsers(): ?int
    {
        return self::all()['max_users'];
    }

    public static function maxProducts(): ?int
    {
        return self::all()['max_products'];
    }

    public static function historyDays(): ?int
    {
        return self::all()['history_days'];
    }

    /** @return array<int, string> */
    public static function marketingBullets(): array
    {
        return self::all()['marketing_bullets'];
    }

    /** "1 location, 2 users, last 31 days of sales history" — always built from the real current limits. */
    public static function limitsSummary(): string
    {
        $users = self::maxUsers();
        $days = self::historyDays();

        return implode(', ', [
            self::MAX_LOCATIONS.' location',
            $users === null ? 'unlimited users' : "{$users} users",
            $days === null ? 'full sales history' : "last {$days} days of sales history",
        ]);
    }
}
