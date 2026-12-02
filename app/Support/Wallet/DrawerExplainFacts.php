<?php

namespace App\Support\Wallet;

use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\RegisterShift;
use App\Models\User;

/**
 * The figures the AI explains a drawer from, worked out here and only put into words by the AI.
 * Without $withResult (someone who counts blind) nothing says how far off a count was: the AI
 * then explains how Expected is reached, never whether the drawer is short or over.
 */
final class DrawerExplainFacts
{
    public function __construct(private readonly RegisterShiftService $shifts) {}

    /** One cashier's shift. */
    public function forShift(RegisterShift $shift, bool $withResult): array
    {
        $detail = $this->shifts->detail($shift, $withResult);
        $row = $detail['shift'];
        $sales = collect($detail['sales'])->where('status', 'paid');

        return [
            'what' => 'One cashier shift at a store',
            'how_expected_is_worked_out' => 'Expected = opening cash + cash sales + cash put in − cash taken out − expenses paid from the drawer. Cash sales are sales paid in cash plus the cash part of split sales; card, e-wallet and bank payments never go into the drawer.',
            'shift' => [
                'cashier' => $row['user']['name'] ?? null,
                'store' => $row['store'],
                'business_date' => $row['business_date'],
                'status' => $row['status'],
                'opened_at' => $row['opened_at'],
                'closed_at' => $row['closed_at'],
                'still_open_from_an_earlier_day' => $row['overdue'],
            ],
            'figures' => $detail['figures'],
            'sales' => [
                'paid_sales' => $sales->count(),
                'paid_in_cash_only' => $sales->where('method', 'cash')->count(),
                'split_sales' => $sales->where('method', 'split')->map(fn ($s) => [
                    'invoice' => $s['invoice_number'],
                    'total' => $s['total'],
                    'cash_part' => $s['cash_part'],
                ])->values()->all(),
                'not_in_drawer' => $sales->whereNotIn('method', ['cash', 'split'])
                    ->groupBy(fn ($s) => $s['channel'] ?? $s['method'])
                    ->map(fn ($group) => round((float) $group->sum('total'), 2))->all(),
                'voided_or_refunded' => collect($detail['sales'])->whereIn('status', ['voided', 'refunded'])->count(),
            ],
            'cash_lines' => collect($detail['cash_lines'])->map(fn ($line) => [
                'at' => $line->created_at?->toIso8601String(),
                'kind' => $line->kind,
                'direction' => $line->direction,
                'amount' => round((float) $line->amount, 2),
                'note' => $line->notes,
            ])->values()->all(),
            'counts' => collect($detail['counts'])->map(fn ($c) => array_filter([
                'kind' => $c['kind'] === 'spot_check' ? 'spot check during the shift' : 'end of shift count',
                'at' => $c['counted_at'],
                'counted_cash' => $c['counted_cash'] !== null ? round((float) $c['counted_cash'], 2) : null,
                'expected_then' => $c['expected_cash'] !== null ? round((float) $c['expected_cash'], 2) : null,
                // Negative: short; positive: over.
                'difference' => $c['variance'] !== null ? round((float) $c['variance'], 2) : null,
            ], fn ($v) => $v !== null))->values()->all(),
            'reopens' => collect($detail['reopens'])->map(fn ($r) => ['at' => $r['at'], 'reason' => $r['reason']])->values()->all(),
            'can_see_short_or_over' => $withResult,
        ];
    }

    /** The store's whole day: every shift the viewer may see, adding up to the store's Expected. */
    public function forDay(Domain $domain, InventoryLocation $location, string $date, User $viewer, bool $withResult): array
    {
        $snapshot = CashControlSnapshot::build($domain, $location, $date, (int) $viewer->id);
        $byShift = DrawerByShift::build($domain->name_slug, (int) $location->id, $date, (float) $snapshot['expected_cash'], $viewer);

        return [
            'what' => 'The store\'s cash drawer for one day, made of each cashier\'s shift',
            'how_expected_is_worked_out' => 'Each shift: opening cash + cash sales + cash put in − cash taken out − expenses. The store\'s Expected is every cashier\'s tray plus cash at the store outside any shift.',
            'store' => $location->name,
            'business_date' => $date,
            'store_figures' => array_filter([
                'opening_cash' => $snapshot['opening_cash'] ?? null,
                'paid_cash_sales' => $snapshot['paid_cash_sales'] ?? null,
                'manual_in' => $snapshot['manual_in'] ?? null,
                'manual_out' => $snapshot['manual_out'] ?? null,
                'expenses' => $snapshot['expenses'] ?? null,
                'expected_cash' => $snapshot['expected_cash'] ?? null,
                'counted_cash' => $withResult ? ($snapshot['counted_cash'] ?? null) : null,
                'difference' => $withResult ? ($snapshot['variance'] ?? null) : null,
                'day_is_closed' => $snapshot['is_closed'] ?? null,
            ], fn ($v) => $v !== null),
            'cash_outside_any_shift' => $byShift['store_rest'],
            'shifts' => collect($byShift['rows'])->map(fn ($row) => array_filter([
                'cashier' => $row['user']['name'] ?? null,
                'status' => $row['status'],
                'from_an_earlier_day' => $row['earlier_day'],
                'opening_cash' => (float) $row['opening_cash'],
                'paid_cash_sales' => $row['paid_cash_sales'],
                'manual_in' => $row['manual_in'],
                'manual_out' => $row['manual_out'],
                'expenses' => $row['expenses'],
                'expected_cash' => (float) $row['expected_cash'],
                'counted_cash' => $withResult && $row['counted_cash'] !== null ? (float) $row['counted_cash'] : null,
                'difference' => $withResult && $row['variance'] !== null ? (float) $row['variance'] : null,
                'times_reopened' => $row['reopen_count'],
            ], fn ($v) => $v !== null))->values()->all(),
            'can_see_short_or_over' => $withResult,
        ];
    }
}
