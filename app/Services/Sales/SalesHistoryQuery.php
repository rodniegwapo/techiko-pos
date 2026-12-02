<?php

namespace App\Services\Sales;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\Reports\ProfitAndLossService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Completed sales (anything past the open-cart "pending" state) and their totals, as the Sales
 * History page shows them. The AI assistant answers sales questions from here too, so the two
 * always agree. Cashiers and other staff below manager only ever see their own sales.
 */
class SalesHistoryQuery
{
    /** Statuses a sale can have once it has left the cart. */
    public const STATUSES = ['paid', 'partial', 'refunded', 'voided'];

    public const PAYMENT_METHODS = ['cash', 'card', 'e-wallet', 'bank', 'credit', 'split'];

    /**
     * @param  array{start: Carbon, end: Carbon, location_id: ?int, user_id: ?int, payment_method: ?string, payment_status: ?string, search: ?string}  $filters
     */
    public static function baseQuery(string $domainSlug, array $filters): Builder
    {
        return Sale::query()
            ->where('domain', $domainSlug)
            ->whereBetween('transaction_date', [$filters['start'], $filters['end']])
            ->whereIn('payment_status', $filters['payment_status'] ? [$filters['payment_status']] : self::STATUSES)
            ->when($filters['location_id'], fn ($q, $id) => $q->where('location_id', $id))
            ->when($filters['user_id'], fn ($q, $id) => $q->where('user_id', $id))
            // A method also finds the sales paid partly that way ("split" finds every sale paid in parts).
            ->when($filters['payment_method'], fn ($q, $method) => $q->where(function ($q) use ($method) {
                $q->where('payment_method', $method)
                    ->orWhere(fn ($split) => $split->where('payment_method', 'split')
                        ->whereHas('payments', fn ($p) => $p->where('method', $method)));
            }))
            ->when($filters['search'], function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('invoice_number', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"));
                });
            });
    }

    /**
     * The totals at the top of Sales History. Voided sales stay in the list but count for nothing;
     * profit reveals product costs, so it is only added when $withProfit.
     *
     * @return array{sales_count: int, gross: float, discounts: float, vat: float, net: float, sales_with_voids: int, voided_sales: int, cogs?: float, profit?: float, items_missing_cost?: int}
     */
    public static function summary(Builder $query, bool $withProfit, ?string $paymentMethod = null): array
    {
        $counted = (clone $query)->where('payment_status', '!=', 'voided');

        // Filtered to one way of paying, a split sale counts only for its part paid that way (as
        // SalePayment::totalFor does), so the other parts of it aren't added in.
        $share = '1';
        $totalsQuery = clone $counted;
        if ($paymentMethod !== null && $paymentMethod !== 'split') {
            $parts = SalePayment::query()
                ->select('sale_id')
                ->selectRaw('SUM(amount) as part')
                ->where('method', $paymentMethod)
                ->groupBy('sale_id');
            $totalsQuery->leftJoinSub($parts, 'method_parts', 'method_parts.sale_id', '=', 'sales.id');
            $share = "(CASE WHEN sales.payment_method = 'split' THEN COALESCE(method_parts.part, 0) / NULLIF(sales.grand_total, 0) ELSE 1 END)";
        }

        $totals = (clone $totalsQuery)
            ->selectRaw('COUNT(*) as sales_count')
            ->selectRaw("COALESCE(SUM(sales.total_amount * {$share}), 0) as gross")
            ->selectRaw("COALESCE(SUM(sales.discount_amount * {$share}), 0) as discounts")
            ->selectRaw("COALESCE(SUM(sales.tax_amount * {$share}), 0) as vat")
            ->selectRaw("COALESCE(SUM(sales.grand_total * {$share}), 0) as net")
            ->first();

        $summary = [
            'sales_count' => (int) $totals->sales_count,
            'gross' => round((float) $totals->gross, 2),
            'discounts' => round((float) $totals->discounts, 2),
            'vat' => round((float) $totals->vat, 2),
            'net' => round((float) $totals->net, 2),
            'sales_with_voids' => (clone $counted)->whereHas('saleItems', fn ($q) => $q->onlyTrashed())->count(),
            'voided_sales' => (clone $query)->where('payment_status', 'voided')->count(),
        ];

        if ($withProfit) {
            // Voided sales are excluded; voided lines are soft-deleted, so they drop out on their own.
            ['cogs' => $cogs, 'items_missing_cost' => $missingCost] = ProfitAndLossService::costOfGoodsSold($counted);
            if ($share !== '1') {
                // Each split sale's item costs count in the same share as its money.
                $cogs = (float) SaleItem::query()
                    ->joinSub(
                        (clone $totalsQuery)->select('sales.id')->selectRaw("{$share} as share"),
                        'shares',
                        'shares.id',
                        '=',
                        'sale_items.sale_id'
                    )
                    ->whereNotNull('sale_items.unit_cost')
                    ->sum(DB::raw('sale_items.unit_cost * sale_items.quantity * COALESCE(shares.share, 0)'));
            }
            $summary += [
                'cogs' => round($cogs, 2),
                'profit' => round((float) $totals->net - (float) $totals->vat - $cogs, 2),
                'items_missing_cost' => $missingCost,
            ];
        }

        return $summary;
    }

    /**
     * Managers and above see everyone's sales; supervisors and cashiers see only their own.
     * Goes by the assigned role's level: the users.role_level column defaults to 3 (manager)
     * for staff created in the app, so it can't tell a cashier apart.
     */
    public static function canSeeAllSales(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->is_super_user) {
            return true;
        }

        $roleLevel = $user->roles->min('level');

        return $roleLevel !== null ? (int) $roleLevel <= 3 : $user->isManagerOrAbove();
    }
}
