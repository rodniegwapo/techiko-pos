<?php

namespace App\Support\Wallet;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\WalletCashMovement;
use App\Models\WalletCashReconciliation;
use Illuminate\Database\Eloquent\Builder;

final class WalletCashDailyExpected
{
    /**
     * @return array{
     *     opening_cash: float,
     *     paid_cash_sales: float,
     *     manual_in: float,
     *     manual_out: float,
     *     expenses: float,
     *     expected_cash: float
     * }
     */
    public static function compute(
        string $domainSlug,
        int $locationId,
        string $businessDate,
        ?WalletCashReconciliation $recon = null
    ): array {
        $openingCash = round((float) ($recon?->opening_cash ?? 0), 2);
        $salesQuery = self::salesQuery($domainSlug, $locationId, $businessDate, $recon);
        $movementBase = self::movementQuery($domainSlug, $locationId, $businessDate, $recon);

        // Cash sales, and the cash part of sales paid in parts.
        $paidCashSales = SalePayment::totalFor($salesQuery, 'cash');
        $manualIn = round((float) (clone $movementBase)->where('direction', 'in')->sum('amount'), 2);
        // Expenses paid from the drawer are their own line, apart from other cash taken out.
        $outBase = (clone $movementBase)->where('direction', 'out');
        $expenses = round((float) (clone $outBase)->where('kind', WalletCashMovement::KIND_EXPENSE)->sum('amount'), 2);
        $manualOut = round((float) (clone $outBase)->where('kind', '!=', WalletCashMovement::KIND_EXPENSE)->sum('amount'), 2);
        $expectedCash = round($openingCash + $paidCashSales + $manualIn - $manualOut - $expenses, 2);

        return [
            'opening_cash' => $openingCash,
            'paid_cash_sales' => $paidCashSales,
            'manual_in' => $manualIn,
            'manual_out' => $manualOut,
            'expenses' => $expenses,
            'expected_cash' => $expectedCash,
        ];
    }

    /** The paid sales of the day that count toward the drawer (after the opening was last set). */
    public static function salesQuery(string $domainSlug, int $locationId, string $businessDate, ?WalletCashReconciliation $recon = null): Builder
    {
        return Sale::query()
            ->where('domain', $domainSlug)
            ->where('location_id', $locationId)
            ->where('payment_status', 'paid')
            ->whereDate('transaction_date', $businessDate)
            ->when($recon?->opening_basis_at !== null, fn ($q) => $q->where('transaction_date', '>=', $recon->opening_basis_at));
    }

    /**
     * The drawer's cash in and out lines of the day that count toward Expected.
     *
     * Mirror physical ledger: exclude book-only AUTO_CC_* except end-shift cashout (cash leaves drawer).
     * Sale payment/void movements are excluded too: paid_cash_sales already counts them straight
     * from Sale/SalePayment, and e-wallet sale movements aren't physical cash in the drawer at all.
     * Lines on a payment channel move that channel's money, not the drawer's.
     */
    public static function movementQuery(string $domainSlug, int $locationId, string $businessDate, ?WalletCashReconciliation $recon = null): Builder
    {
        return WalletCashMovement::query()
            ->forWalletContext($domainSlug, $locationId)
            ->inDrawer()
            ->whereDate('movement_date', $businessDate)
            ->whereNotIn('kind', [WalletCashMovement::KIND_SALE_PAYMENT, WalletCashMovement::KIND_SALE_VOID])
            ->where(function ($q) {
                $q->whereNull('notes')
                    ->orWhere('notes', WalletCashBridgeExpected::NOTE_ENDSHIFT_CASHOUT)
                    ->orWhere('notes', 'not like', 'AUTO_CC_%');
            })
            ->when($recon?->opening_basis_at !== null, fn ($q) => $q->where('created_at', '>', $recon->opening_basis_at));
    }
}
