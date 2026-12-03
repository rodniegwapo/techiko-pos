<?php

namespace App\Support\Wallet;

use App\Models\PaymentCardType;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\WalletCashMovement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What each payment channel of a store (GCash, a bank account, a card terminal) holds now: its
 * wallet ledger lines (e-wallet sales, transfers, withdrawals, adjustments) plus card and bank
 * sales through it, which never post a ledger line. All-time; a "set actual balance" adjustment
 * is how a channel's starting money gets in.
 */
class ChannelBalances
{
    /**
     * @return Collection<int, array{id: int, name: string, kind: string, is_active: bool, account: ?array{id: int, name: string, account_number: ?string}, balance: float}>
     */
    public static function forLocation(string $domainSlug, int $locationId): Collection
    {
        $channels = PaymentCardType::query()
            ->forDomainLocation($domainSlug, $locationId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->with('account:id,name,account_number')
            ->get(['id', 'name', 'kind', 'is_active', 'financial_account_id']);

        if ($channels->isEmpty()) {
            return collect();
        }

        $ids = $channels->pluck('id')->all();

        $ledgerNet = self::ledgerQuery($domainSlug, $locationId, $ids)
            ->groupBy('payment_card_type_id')
            ->selectRaw("payment_card_type_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) AS net")
            ->pluck('net', 'payment_card_type_id');

        $sales = self::wholeSalesQuery($domainSlug, $locationId, $ids)
            ->groupBy('payment_card_type_id')
            ->selectRaw('payment_card_type_id, SUM(grand_total) AS total')
            ->pluck('total', 'payment_card_type_id');

        $splitParts = self::splitPartsQuery($domainSlug, $locationId, $ids)
            ->groupBy('sale_payments.payment_card_type_id')
            ->selectRaw('sale_payments.payment_card_type_id, SUM(sale_payments.amount) AS total')
            ->pluck('total', 'payment_card_type_id');

        return $channels->map(fn (PaymentCardType $c) => [
            'id' => (int) $c->id,
            'name' => (string) $c->name,
            'kind' => (string) ($c->kind ?? 'card'),
            'is_active' => (bool) $c->is_active,
            // The bank or e-wallet account it pays into (Finance → Assets & loans), when set.
            'account' => $c->account ? ['id' => (int) $c->account->id, 'name' => (string) $c->account->name, 'account_number' => $c->account->account_number] : null,
            'balance' => round(
                (float) ($ledgerNet[$c->id] ?? 0) + (float) ($sales[$c->id] ?? 0) + (float) ($splitParts[$c->id] ?? 0),
                2
            ),
        ])->values();
    }

    /**
     * How much the channels' money went up or down over the days after one date up to another
     * (all time when $afterDate is null), at whichever stores they are: the same three parts as
     * the balance. A bank account's balance follows its channels through this.
     *
     * @param  iterable<PaymentCardType>  $channels  with id and location_id
     */
    public static function changeBetween(string $domainSlug, iterable $channels, ?string $afterDate, string $upToDate): float
    {
        $total = 0.0;
        foreach (collect($channels)->groupBy('location_id') as $locationId => $group) {
            $ids = $group->pluck('id')->map(fn ($id) => (int) $id)->all();
            $sinceSale = fn (Builder $q, string $col) => $q
                ->when($afterDate, fn ($q) => $q->where($col, '>', $afterDate.' 23:59:59'))
                ->where($col, '<=', $upToDate.' 23:59:59');

            $ledger = self::ledgerQuery($domainSlug, (int) $locationId, $ids)
                ->when($afterDate, fn ($q) => $q->where('movement_date', '>', $afterDate))
                ->where('movement_date', '<=', $upToDate)
                ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) AS net")
                ->value('net');
            $sales = $sinceSale(self::wholeSalesQuery($domainSlug, (int) $locationId, $ids), 'transaction_date')->sum('grand_total');
            $parts = $sinceSale(self::splitPartsQuery($domainSlug, (int) $locationId, $ids), 'sales.transaction_date')->sum('sale_payments.amount');

            $total += (float) $ledger + (float) $sales + (float) $parts;
        }

        return round($total, 2);
    }

    /**
     * The channels' wallet ledger lines (e-wallet sales, transfers, corrections...).
     *
     * @param  list<int>  $channelIds
     */
    public static function ledgerQuery(string $domainSlug, int $locationId, array $channelIds): Builder
    {
        return WalletCashMovement::query()
            ->forWalletContext($domainSlug, $locationId)
            ->whereIn('payment_card_type_id', $channelIds);
    }

    /**
     * Sales paid in full by card or bank through the channels: they don't post ledger lines
     * (e-wallet ones already did).
     *
     * @param  list<int>  $channelIds
     */
    public static function wholeSalesQuery(string $domainSlug, int $locationId, array $channelIds): Builder
    {
        return Sale::query()
            ->where('domain', $domainSlug)
            ->where('location_id', $locationId)
            ->where('payment_status', 'paid')
            ->whereIn('payment_method', ['card', 'bank'])
            ->whereIn('payment_card_type_id', $channelIds);
    }

    /**
     * The card and bank parts of sales paid in parts, through the channels.
     *
     * @param  list<int>  $channelIds
     */
    public static function splitPartsQuery(string $domainSlug, int $locationId, array $channelIds): Builder
    {
        return SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.domain', $domainSlug)
            ->where('sales.location_id', $locationId)
            ->where('sales.payment_status', 'paid')
            ->where('sales.payment_method', 'split')
            ->whereIn('sale_payments.method', ['card', 'bank'])
            ->whereIn('sale_payments.payment_card_type_id', $channelIds);
    }
}
