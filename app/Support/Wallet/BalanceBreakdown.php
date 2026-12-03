<?php

namespace App\Support\Wallet;

use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Models\WalletCashMovement;
use App\Models\WalletCashReconciliation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where a balance on Where money is comes from, exactly: the parts that add up to it, in the
 * order they're added, and the lines behind each part with who added them and when. Built from
 * the same queries as the balance itself (WalletCashDailyExpected, ChannelBalances), so the parts
 * always add up to the figure on the page. No AI: this is the arithmetic.
 */
final class BalanceBreakdown
{
    /** Most lines a part lists one by one; the rest are in its total and count. */
    public const LINES = 50;

    /** Most lines in a channel's "latest" list. */
    public const RECENT = 20;

    /**
     * The cash drawer today: opening + cash sales + cash put in − cash taken out − expenses = Expected.
     *
     * @return array<string, mixed>
     */
    public static function drawer(Domain $domain, InventoryLocation $location, string $date, int $userId): array
    {
        $slug = $domain->name_slug;
        $locId = (int) $location->id;
        $recon = WalletCashReconciliation::query()->forWalletContext($slug, $locId)->whereDate('business_date', $date)->first();
        $figures = WalletCashDailyExpected::compute($slug, $locId, $date, $recon);
        $opening = CashControlSnapshot::build($domain, $location, $date, $userId);

        $movements = WalletCashDailyExpected::movementQuery($slug, $locId, $date, $recon)
            ->with('user:id,name')->orderBy('created_at')->orderBy('id')->get();
        $in = $movements->where('direction', 'in');
        $out = $movements->where('direction', 'out');

        $notes = [];
        if ($recon === null) {
            $notes[] = 'No opening was set for today yet, so the drawer starts from zero.';
        }
        if ($recon?->opening_basis_at !== null) {
            $notes[] = 'The opening was set again at '.$recon->opening_basis_at->format('g:i A').': only sales and lines after that count, the opening already holds what came before.';
        }

        return [
            'place' => 'drawer',
            'name' => 'Cash drawer',
            'date' => $date,
            'balance' => $figures['expected_cash'],
            'steps' => [
                [
                    'key' => 'opening',
                    'label' => 'Opening cash',
                    'hint' => 'The cash the drawer started the day with.',
                    'sign' => 1,
                    'amount' => $figures['opening_cash'],
                    'by' => $recon !== null ? ($opening['opening_last_updated_by_user']['name'] ?? null) : null,
                    'at' => $recon !== null ? $opening['opening_last_updated_at'] : null,
                ],
                [
                    'key' => 'cash_sales',
                    'label' => 'Cash sales',
                    'hint' => 'Sales paid in cash today, and the cash part of sales paid in parts. GCash, card and bank go to their own places.',
                    'sign' => 1,
                    'amount' => $figures['paid_cash_sales'],
                    'by_cashier' => self::cashSalesByCashier(WalletCashDailyExpected::salesQuery($slug, $locId, $date, $recon)),
                ],
                self::movementStep('cash_in', 'Cash put in', 'Cash added to the drawer by hand: float, owner money, cash from another store, other income.', 1, $figures['manual_in'], $in),
                self::movementStep('cash_out', 'Cash taken out', 'Cash taken from the drawer: owner withdrawals, transfers, supplier payments, the end-of-day cash-out to Cash on hand.', -1, $figures['manual_out'], $out->where('kind', '!=', WalletCashMovement::KIND_EXPENSE)),
                self::movementStep('expenses', 'Expenses paid', 'Expenses paid from the drawer.', -1, $figures['expenses'], $out->where('kind', WalletCashMovement::KIND_EXPENSE)),
            ],
            'notes' => $notes,
        ];
    }

    /**
     * A payment channel, all time: its ledger lines by kind, plus card and bank sales through it.
     *
     * @return array<string, mixed>|null null when the channel isn't this store's
     */
    public static function channel(string $slug, int $locId, int $channelId): ?array
    {
        $channel = PaymentCardType::query()->forDomainLocation($slug, $locId)->whereKey($channelId)
            ->with(['account:id,name', 'account.channels' => fn ($q) => $q->with('location:id,name')->orderBy('name')])
            ->first(['id', 'name', 'kind', 'is_active', 'financial_account_id']);
        if ($channel === null) {
            return null;
        }
        $ids = [(int) $channel->id];

        $byKind = ChannelBalances::ledgerQuery($slug, $locId, $ids)
            ->groupBy('kind', 'direction')
            ->selectRaw('kind, direction, COUNT(*) AS n, SUM(amount) AS total')
            ->get();
        $wholeSales = ChannelBalances::wholeSalesQuery($slug, $locId, $ids)->selectRaw('COUNT(*) AS n, COALESCE(SUM(grand_total), 0) AS total')->first();
        $splitParts = ChannelBalances::splitPartsQuery($slug, $locId, $ids)->selectRaw('COUNT(*) AS n, COALESCE(SUM(sale_payments.amount), 0) AS total')->first();

        // Money in first, biggest first; then money out.
        $steps = $byKind->sortBy([['direction', 'asc'], fn ($a, $b) => (float) $b->total <=> (float) $a->total])
            ->map(fn ($k) => [
                'key' => 'ledger:'.$k->kind.':'.$k->direction,
                'label' => WalletKindLabels::kind((string) $k->kind).($k->kind === 'adjustment' ? ($k->direction === 'in' ? ' (added)' : ' (taken off)') : ''),
                'hint' => self::kindHint((string) $k->kind),
                'sign' => $k->direction === 'in' ? 1 : -1,
                'amount' => round((float) $k->total, 2),
                'count' => (int) $k->n,
            ])->values();
        if ((int) $wholeSales->n > 0) {
            $steps->push([
                'key' => 'card_bank_sales',
                'label' => ucfirst($channel->kind === 'bank' ? 'bank' : 'card').' sales',
                'hint' => 'Sales paid in full through this channel. They don\'t make a Cash in & out line, so they\'re added here.',
                'sign' => 1,
                'amount' => round((float) $wholeSales->total, 2),
                'count' => (int) $wholeSales->n,
            ]);
        }
        if ((int) $splitParts->n > 0) {
            $steps->push([
                'key' => 'split_parts',
                'label' => 'Part of split sales',
                'hint' => 'The part of sales paid in parts (cash + card, for example) that went through this channel.',
                'sign' => 1,
                'amount' => round((float) $splitParts->total, 2),
                'count' => (int) $splitParts->n,
            ]);
        }

        $lastCorrection = ChannelBalances::ledgerQuery($slug, $locId, $ids)->where('kind', 'adjustment')
            ->with('user:id,name')->latest('movement_date')->latest('id')->first();

        return [
            'place' => 'channel:'.$channel->id,
            'name' => (string) $channel->name,
            'kind' => (string) ($channel->kind ?? 'card'),
            'channel_id' => (int) $channel->id,
            'balance' => round($steps->sum(fn ($s) => $s['sign'] * $s['amount']), 2),
            'steps' => $steps->all(),
            'last_correction' => $lastCorrection ? self::line($lastCorrection) : null,
            'recent' => self::recentChannelLines($slug, $locId, $ids),
            'account' => $channel->account ? ['id' => (int) $channel->account->id, 'name' => (string) $channel->account->name] : null,
            'notes' => [
                'A channel\'s balance is all-time: everything ever recorded on it, not only today.',
                ...self::accountNote($channel),
            ],
        ];
    }

    /** @return list<string> which account the channel's money is in, and which other stores' channels share it */
    private static function accountNote(PaymentCardType $channel): array
    {
        $account = $channel->account;
        if ($account === null) {
            return ['It pays into no bank or e-wallet account: pick one under Payment channels to see it on Finance → Assets & loans.'];
        }
        $others = $account->channels
            ->reject(fn (PaymentCardType $c) => $c->id === $channel->id)
            ->map(fn (PaymentCardType $c) => $c->name.($c->location ? ' ('.$c->location->name.')' : ''))
            ->values();

        return ['Part of '.$account->name.($others->isNotEmpty() ? ', which also gets '.$others->implode(', ') : '')
            .': its balance on Finance → Assets & loans moves with this channel.'];
    }

    /**
     * @param  Collection<int, WalletCashMovement>  $lines
     * @return array<string, mixed>
     */
    private static function movementStep(string $key, string $label, string $hint, int $sign, float $amount, Collection $lines): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'hint' => $hint,
            'sign' => $sign,
            'amount' => $amount,
            'count' => $lines->count(),
            'lines' => $lines->take(self::LINES)->map(fn (WalletCashMovement $m) => self::line($m))->values()->all(),
        ];
    }

    /** @return list<array{name: string, count: int, amount: float}> */
    private static function cashSalesByCashier($salesQuery): array
    {
        $whole = (clone $salesQuery)->where('payment_method', 'cash')
            ->groupBy('user_id')->selectRaw('user_id, COUNT(*) AS n, SUM(grand_total) AS total')->get()->keyBy('user_id');
        $parts = SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->whereIn('sale_id', (clone $salesQuery)->where('payment_method', 'split')->select('sales.id'))
            ->where('sale_payments.method', 'cash')
            ->groupBy('sales.user_id')->selectRaw('sales.user_id, COUNT(*) AS n, SUM(sale_payments.amount) AS total')->get()->keyBy('user_id');

        $userIds = $whole->keys()->merge($parts->keys())->unique()->values();
        $names = User::query()->whereIn('id', $userIds)->pluck('name', 'id');

        return $userIds->map(fn ($id) => [
            'name' => (string) ($names[$id] ?? 'Unknown'),
            'count' => (int) ($whole[$id]->n ?? 0) + (int) ($parts[$id]->n ?? 0),
            'amount' => round((float) ($whole[$id]->total ?? 0) + (float) ($parts[$id]->total ?? 0), 2),
        ])->sortByDesc('amount')->values()->all();
    }

    /** The latest lines on a channel: its ledger lines and the card and bank sales through it, newest first. */
    private static function recentChannelLines(string $slug, int $locId, array $ids): array
    {
        $ledger = ChannelBalances::ledgerQuery($slug, $locId, $ids)->with('user:id,name')
            ->latest('created_at')->latest('id')->limit(self::RECENT)->get()
            ->map(fn (WalletCashMovement $m) => self::line($m));

        $sales = ChannelBalances::wholeSalesQuery($slug, $locId, $ids)->with('user:id,name')
            ->latest('transaction_date')->latest('id')->limit(self::RECENT)->get(['id', 'invoice_number', 'user_id', 'payment_method', 'grand_total', 'transaction_date'])
            ->map(fn (Sale $s) => [
                'at' => $s->transaction_date ? Carbon::parse($s->transaction_date)->toIso8601String() : null,
                'what' => ucfirst((string) $s->payment_method).' sale #'.$s->invoice_number,
                'direction' => 'in',
                'amount' => round((float) $s->grand_total, 2),
                'by' => $s->user?->name,
                'note' => null,
            ]);

        $parts = ChannelBalances::splitPartsQuery($slug, $locId, $ids)
            ->leftJoin('users', 'users.id', '=', 'sales.user_id')
            ->latest('sales.transaction_date')->latest('sale_payments.id')->limit(self::RECENT)
            ->get(['sales.invoice_number', 'sales.transaction_date', 'sale_payments.amount', 'users.name as cashier'])
            ->map(fn ($p) => [
                'at' => $p->transaction_date ? Carbon::parse($p->transaction_date)->toIso8601String() : null,
                'what' => 'Split sale #'.$p->invoice_number.' (part)',
                'direction' => 'in',
                'amount' => round((float) $p->amount, 2),
                'by' => $p->cashier,
                'note' => null,
            ]);

        return $ledger->concat($sales)->concat($parts)
            ->sortByDesc(fn ($l) => $l['at'] ?? '')->take(self::RECENT)->values()->all();
    }

    /** @return array{at: string|null, what: string, direction: string, amount: float, by: string|null, note: string|null} */
    private static function line(WalletCashMovement $m): array
    {
        return [
            'at' => ($m->created_at ?? $m->movement_date)?->toIso8601String(),
            'date' => $m->movement_date?->toDateString(),
            'what' => WalletKindLabels::line($m),
            'direction' => (string) $m->direction,
            'amount' => round((float) $m->amount, 2),
            'by' => $m->user?->name,
            'note' => WalletKindLabels::note($m),
        ];
    }

    private static function kindHint(string $kind): string
    {
        return match ($kind) {
            'adjustment' => 'Corrections: someone used "Set actual" (or added a correction) so the balance matches the app or bank statement.',
            'sale_payment' => 'E-wallet sales paid into this channel.',
            'sale_void' => 'E-wallet sales that were voided, taken back off.',
            'ewallet_transfer_in', 'transfer_in' => 'Money moved into this channel from another place.',
            'ewallet_transfer_out', 'transfer_out' => 'Money moved out of this channel to another place.',
            'owner_draw' => 'Money the owner took from this channel.',
            'expense' => 'Expenses paid from this channel.',
            'supplier_payment' => 'Suppliers paid from this channel.',
            'credit_payment' => 'Customers paying back credit (utang) into this channel.',
            default => 'Lines recorded on this channel in Cash in & out.',
        };
    }
}
