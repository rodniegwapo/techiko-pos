<?php

namespace App\Support\Wallet;

use App\Models\CashOnHandMovement;
use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\RegisterShift;
use App\Models\User;
use App\Models\WalletCashMovement;
use App\Support\RoutePermission;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The figures the AI explains each wallet tab from: built by the same code as the page, so the
 * AI tells the user what their page shows, never more. Each sheet also says who did what and
 * when, because "this balance is wrong" is most often an action someone forgot.
 * Without $withResult (someone who counts blind) nothing says how far off a count was.
 */
final class WalletExplainFacts
{
    /** Most lines a sheet lists one by one; the rest are only in the totals. */
    private const LINES = 15;

    /** The same plain words as walletLabels.js, so the AI names lines as the page does. */
    private const KIND_LABELS = [
        'cash_sale_topup' => 'Added float',
        'owner_draw' => 'Owner took cash',
        'ewallet_transfer_in' => 'Moved into channel',
        'ewallet_transfer_out' => 'Moved out of channel',
        'adjustment' => 'Correction',
        'expense' => 'Expense paid',
        'supplier_payment' => 'Paid supplier',
        'other_income' => 'Other income',
        'loan_received' => 'Loan received',
        'loan_payment' => 'Loan repayment',
        'asset_purchase' => 'Equipment bought',
        'owner_investment' => 'Owner put in money',
        'sale_payment' => 'Sale',
        'sale_void' => 'Sale voided',
        'credit_payment' => 'Credit payment',
        'owner_transfer_in' => 'Cash from another store',
        'transfer_out' => 'Transferred out',
        'transfer_in' => 'Transferred in',
        'to_cash_on_hand' => 'To Cash on hand',
        'from_cash_on_hand' => 'From Cash on hand',
    ];

    private const AUTO_NOTE_LABELS = [
        'AUTO_CC_OPENING' => 'Opening cash',
        'AUTO_CC_COUNTED_VARIANCE' => 'Count difference',
        'AUTO_CC_ENDSHIFT_CASHOUT' => 'Cash out to Cash on hand at end of day',
    ];

    /** Where money is: each place's balance and what made it so. */
    public function forBalances(Domain $domain, InventoryLocation $location, User $user, array $filters, bool $withResult): array
    {
        $slug = $domain->name_slug;
        $locId = (int) $location->id;
        $today = now()->toDateString();
        $date = isset($filters['date']) ? Carbon::parse($filters['date'])->toDateString() : $today;
        $drawer = CashControlSnapshot::build($domain, $location, $today, (int) $user->id);
        $channels = ChannelBalances::forLocation($slug, $locId);

        // Each channel's ledger lines by kind: the balance is these plus card and bank sales through it.
        $byKind = WalletCashMovement::query()->forWalletContext($slug, $locId)
            ->whereIn('payment_card_type_id', $channels->pluck('id'))
            ->groupBy('payment_card_type_id', 'kind', 'direction')
            ->selectRaw('payment_card_type_id, kind, direction, COUNT(*) AS n, SUM(amount) AS total')
            ->get()
            ->groupBy('payment_card_type_id');

        $facts = [
            'what' => 'Where the store\'s money is right now: the cash drawer and each payment channel (GCash, bank, card terminal)',
            'how_to_read' => 'The drawer is today\'s Expected cash. A channel\'s balance is all-time: every line ever recorded on it plus card and bank sales paid through it. A "Correction" (adjustment) line is how someone sets a channel to its real balance. When a balance looks wrong, the usual cause is a line someone added (or forgot to add): the recent lines say who and when.',
            'store' => $location->name,
            'today' => $today,
            'cash_drawer' => [
                'expected_now' => $drawer['expected_cash'],
                'opening_cash' => $drawer['opening_cash'],
                'cash_sales' => $drawer['paid_cash_sales'],
                'cash_put_in' => $drawer['manual_in'],
                'cash_taken_out' => $drawer['manual_out'],
                'expenses_paid_from_drawer' => $drawer['expenses'] ?? 0,
                'day_is_closed' => (bool) ($drawer['is_closed'] ?? false),
                'todays_lines' => $this->ledgerLines(
                    WalletCashMovement::query()->forWalletContext($slug, $locId)->whereNull('payment_card_type_id')->whereDate('movement_date', $today)
                        ->whereNotIn('kind', [WalletCashMovement::KIND_SALE_PAYMENT, WalletCashMovement::KIND_SALE_VOID]),
                    withResult: $withResult,
                ),
            ],
            'channels' => $channels->map(function (array $c) use ($byKind, $slug, $locId) {
                $kinds = collect($byKind[$c['id']] ?? []);
                $ledgerNet = round($kinds->sum(fn ($k) => $k->direction === 'in' ? (float) $k->total : -(float) $k->total), 2);
                $lastCorrection = WalletCashMovement::query()->forWalletContext($slug, $locId)
                    ->where('payment_card_type_id', $c['id'])->where('kind', 'adjustment')
                    ->with('user:id,name')->latest('movement_date')->latest('id')->first();

                return [
                    'name' => $c['name'],
                    'kind' => $c['kind'],
                    'active' => $c['is_active'],
                    'balance' => $c['balance'],
                    'card_and_bank_sales_through_it' => round($c['balance'] - $ledgerNet, 2),
                    'lines_by_kind' => $kinds->map(fn ($k) => [
                        'kind' => $this->kindLabel($k->kind),
                        'direction' => $k->direction,
                        'lines' => (int) $k->n,
                        'total' => round((float) $k->total, 2),
                    ])->values()->all(),
                    'last_correction' => $lastCorrection ? [
                        'date' => $lastCorrection->movement_date?->toDateString(),
                        'direction' => $lastCorrection->direction,
                        'amount' => (float) $lastCorrection->amount,
                        'by' => $lastCorrection->user?->name,
                        'note' => $lastCorrection->notes,
                    ] : null,
                    'recent_lines' => $this->ledgerLines(
                        WalletCashMovement::query()->forWalletContext($slug, $locId)->where('payment_card_type_id', $c['id']),
                        8,
                    ),
                ];
            })->values()->all(),
            'can_see_short_or_over' => $withResult,
        ];

        // Who holds what, by cashier: for those who see money by user, as on the page.
        if (RoutePermission::allows($user, 'register-shifts.money-by-user')) {
            $split = MoneyByPlace::build($slug, $locId, $date, (float) $drawer['expected_cash'], $channels);
            $facts['by_cashier_on'] = $date;
            $facts['by_cashier'] = collect($split['cashiers'] ?? [])->map(fn ($r) => [
                'cashier' => $r['user']['name'] ?? $r['user'] ?? null,
                'status' => $r['status'] ?? null,
                'total' => $r['total'] ?? null,
            ])->values()->all();
        }

        if (($filters['tab'] ?? null) === 'stores') {
            $facts['all_stores'] = AllStoresMoney::build($domain, (int) $user->id);
        }

        return $facts;
    }

    /** Cash in & out: what came in and went out in the period, the biggest lines, and who added them. */
    public function forCashInOut(Domain $domain, InventoryLocation $location, User $user, array $filters, bool $allPlaces, bool $withResult): array
    {
        if ($allPlaces) {
            $timeline = MoneyTimeline::build($this->request($user, [...$filters, 'per_page' => 100, 'page' => 1]), $domain, $location);
            $rows = collect($timeline['rows']->items());

            return [
                'what' => 'Every peso in and out of the business in the period: the cash drawer, payment channels, bank accounts and other money',
                'how_to_read' => 'Totals cover the whole period. Lines are grouped by place and by kind; only the largest are listed.',
                'store' => $location->name,
                'period' => ['from' => $timeline['filters']['date_from'], 'to' => $timeline['filters']['date_to']],
                'filters' => array_filter(['direction' => $timeline['filters']['direction'], 'where' => $timeline['filters']['where']]),
                'totals' => $timeline['totals'],
                'can_see_short_or_over' => $withResult,
                'listed_lines' => $rows->count().' of '.$timeline['rows']->total(),
                'by_place' => $this->sumBy($rows, fn ($r) => $r['where_name'] ?? $r['where_type'] ?? 'Other'),
                'by_kind' => $this->sumBy($rows, fn ($r) => $r['label'] ?? $this->kindLabel((string) $r['kind'])),
                'largest_lines' => $rows->sortByDesc('amount')->take(self::LINES)->map(fn ($r) => [
                    'date' => $r['date'], 'direction' => $r['direction'], 'amount' => $r['amount'],
                    'what' => $r['label'] ?? $this->kindLabel((string) $r['kind']), 'where' => $r['where_name'],
                ])->values()->all(),
            ];
        }

        $request = $this->request($user, $filters);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'kind' => ['nullable', 'string'],
            'payment_card_type_id' => ['nullable', 'integer'],
        ]);
        $base = $this->blind(WalletLedgerViewData::baseQuery($request, $domain, $location, $validated), $withResult);
        $in = round((float) (clone $base)->where('direction', 'in')->sum('amount'), 2);
        $out = round((float) (clone $base)->where('direction', 'out')->sum('amount'), 2);

        return [
            'what' => 'The store\'s cash and channel lines in the period: sales, cash added or taken out, transfers, corrections, expenses',
            'how_to_read' => 'Totals cover every line in the period. "By person" says who added the lines, which helps when someone does not remember an action.',
            'store' => $location->name,
            'period' => ['from' => $validated['date_from'] ?? 'the first line', 'to' => $validated['date_to'] ?? 'today'],
            'filters' => array_filter(['kind' => $validated['kind'] ?? null]),
            'totals' => ['in' => $in, 'out' => $out, 'net' => round($in - $out, 2)],
            'can_see_short_or_over' => $withResult,
            'by_kind' => (clone $base)->groupBy('kind', 'direction')
                ->selectRaw('kind, direction, COUNT(*) AS n, SUM(amount) AS total')->get()
                ->map(fn ($k) => ['kind' => $this->kindLabel($k->kind), 'direction' => $k->direction, 'lines' => (int) $k->n, 'total' => round((float) $k->total, 2)])
                ->sortByDesc('total')->values()->all(),
            'by_person' => (clone $base)->whereNotIn('kind', [WalletCashMovement::KIND_SALE_PAYMENT, WalletCashMovement::KIND_SALE_VOID])
                ->groupBy('user_id', 'direction')->with('user:id,name')
                ->selectRaw('user_id, direction, COUNT(*) AS n, SUM(amount) AS total')->get()
                ->map(fn ($p) => ['person' => $p->user?->name ?? 'The system', 'direction' => $p->direction, 'lines' => (int) $p->n, 'total' => round((float) $p->total, 2)])
                ->values()->all(),
            'largest_hand_added_lines' => $this->ledgerLines(
                (clone $base)->whereNotIn('kind', [WalletCashMovement::KIND_SALE_PAYMENT, WalletCashMovement::KIND_SALE_VOID])->reorder()->orderByDesc('amount'),
            ),
        ];
    }

    /** Shifts & counts: which counts were off and what is waiting, as the user may see them. */
    public function forCounts(Domain $domain, InventoryLocation $location, User $user, array $filters, string $view, bool $withResult): array
    {
        $common = ['store' => $location->name, 'can_see_short_or_over' => $withResult];

        if ($view === 'store') {
            $days = StoresCash::build($this->request($user, $filters), $domain, (int) $location->id);
            $strip = fn (array $r) => $withResult ? $r : array_diff_key($r, ['variance' => 1, 'expected_cash' => 1]);

            return [
                'what' => 'The store\'s cash count at the end of each day',
                'how_to_read' => $withResult
                    ? 'Each day: what was counted, what was expected, and the difference (negative means short, positive means over).'
                    : 'Each day: what was counted and the cash taken out.',
                ...$common,
                'days' => collect($days['rows'] ?? [])->map(fn ($r) => $strip((array) $r))->values()->all(),
                'totals' => $withResult ? ($days['totals'] ?? []) : array_diff_key((array) ($days['totals'] ?? []), ['variance' => 1]),
            ];
        }

        $status = $filters['status'] ?? RegisterShift::NEEDS_REVIEW;
        $base = RegisterShift::query()->forWalletContext($domain->name_slug, (int) $location->id)->visibleTo($user);
        $shifts = (clone $base)->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->with(['user:id,name', 'reviewedBy:id,name', 'location:id,name'])->withCount('reopenLogs')
            ->orderByDesc('business_date')->orderByDesc('id')->limit(50)->get();

        $rows = $shifts->map(function (RegisterShift $s) use ($withResult) {
            $row = $withResult ? $s->toRow() : $s->toBlindRow();

            return array_filter([
                'cashier' => $row['user']['name'] ?? null,
                'business_date' => $row['business_date'],
                'status' => $row['status'],
                'opening_cash' => $row['opening_cash'],
                'expected_cash' => $withResult ? $row['expected_cash'] : null,
                'counted_cash' => $row['counted_cash'],
                'difference' => $withResult ? $row['variance'] : null,
                'reviewed_by' => $row['reviewed_by'] ?? null,
                'times_reopened' => (int) $s->reopen_logs_count ?: null,
            ], fn ($v) => $v !== null);
        });

        $facts = [
            'what' => 'Cashier shifts and their end-of-shift counts',
            'how_to_read' => $withResult
                ? '"difference" is counted minus expected: negative means short, positive means over. "needs_review" means a manager has to look at the count.'
                : '"needs_review" means a manager has to look at the count.',
            ...$common,
            'showing' => $status,
            'shifts_by_status' => (clone $base)->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status'),
            'shifts' => $rows->values()->all(),
        ];

        if ($withResult) {
            $facts['by_cashier'] = $rows->groupBy('cashier')->map(fn (Collection $r, $who) => [
                'cashier' => $who,
                'shifts' => $r->count(),
                'short_count' => $r->filter(fn ($x) => ($x['difference'] ?? 0) < 0)->count(),
                'over_count' => $r->filter(fn ($x) => ($x['difference'] ?? 0) > 0)->count(),
                'total_difference' => round($r->sum(fn ($x) => (float) ($x['difference'] ?? 0)), 2),
            ])->values()->all();
        }

        return $facts;
    }

    /** Cash on hand: what the owner holds, where it came from and went, and who moved it. */
    public function forCashOnHand(Domain $domain, array $filters, bool $withResult): array
    {
        $slug = $domain->name_slug;
        $from = Carbon::parse($filters['date_from'] ?? now()->subDays(29))->toDateString();
        $to = Carbon::parse($filters['date_to'] ?? now())->toDateString();
        $period = CashOnHandMovement::query()->forDomain($slug)->whereDate('movement_date', '>=', $from)->whereDate('movement_date', '<=', $to);

        return [
            'what' => 'Cash on hand: the business\'s cash the owner has collected from the stores. It is still the business\'s money.',
            'how_to_read' => 'The balance is all-time. "Collected" lines come from stores (a shift or the end of a day); "to_store" went back to a store or warehouse; "owner_use" is what the owner spent it on.',
            'period' => ['from' => $from, 'to' => $to],
            'balance_now' => CashOnHand::balance($slug),
            'in_the_period' => (clone $period)->groupBy('kind', 'direction')
                ->selectRaw('kind, direction, COUNT(*) AS n, SUM(amount) AS total')->get()
                ->map(fn ($k) => ['kind' => $k->kind, 'direction' => $k->direction, 'lines' => (int) $k->n, 'total' => round((float) $k->total, 2)])
                ->values()->all(),
            'lines' => (clone $period)->with(['location:id,name', 'user:id,name', 'registerShift.user:id,name'])
                ->orderByDesc('movement_date')->orderByDesc('id')->limit(self::LINES)->get()
                ->map(fn (CashOnHandMovement $m) => array_filter([
                    'date' => $m->movement_date?->toDateString(),
                    'kind' => $m->kind,
                    'direction' => $m->direction,
                    'amount' => (float) $m->amount,
                    'store' => $m->location?->name,
                    'shift_of' => $m->registerShift?->user?->name,
                    'by' => $m->user?->name,
                    'note' => $m->notes,
                ], fn ($v) => $v !== null))->values()->all(),
            'waiting_to_collect' => collect(CashOnHand::waitingToCollect($slug))->map(fn (array $s) => array_filter([
                'store' => $s['store'] ?? null,
                'cashier' => $s['user']['name'] ?? null,
                'business_date' => $s['business_date'] ?? null,
                'counted_cash' => $s['counted_cash'] ?? null,
                'difference' => $withResult ? ($s['variance'] ?? null) : null,
            ], fn ($v) => $v !== null))->values()->all(),
            'warehouse_funds' => WarehouseFund::all($slug),
            'can_see_short_or_over' => $withResult,
        ];
    }

    /** The newest (or, if ordered, the first) ledger lines of a query, with who added each. */
    private function ledgerLines($query, int $limit = self::LINES, bool $withResult = true): array
    {
        return $this->blind($query, $withResult)->with('user:id,name')->when(! $query->getQuery()->orders, fn ($q) => $q->latest('movement_date')->latest('id'))
            ->limit($limit)->get()
            ->map(fn (WalletCashMovement $m) => array_filter([
                'date' => $m->movement_date?->toDateString(),
                'time' => $m->created_at?->format('g:i A'),
                'what' => self::AUTO_NOTE_LABELS[trim((string) $m->notes)] ?? $this->kindLabel((string) $m->kind),
                'direction' => $m->direction,
                'amount' => (float) $m->amount,
                'by' => $m->user?->name,
                'note' => str_starts_with((string) $m->notes, 'AUTO_') ? null : $m->notes,
            ], fn ($v) => $v !== null && $v !== ''))->values()->all();
    }

    /** Counting blind: leave out the automatic line that books a count's difference. */
    private function blind($query, bool $withResult)
    {
        return $query->when(! $withResult, fn ($q) => $q->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', '!=', 'AUTO_CC_COUNTED_VARIANCE')));
    }

    /** @param Collection<int, array> $rows */
    private function sumBy(Collection $rows, \Closure $key): array
    {
        return $rows->groupBy($key)->map(fn (Collection $r, $k) => [
            'name' => $k,
            'in' => round($r->where('direction', 'in')->sum('amount'), 2),
            'out' => round($r->where('direction', 'out')->sum('amount'), 2),
            'lines' => $r->count(),
        ])->sortByDesc(fn ($x) => $x['in'] + $x['out'])->values()->all();
    }

    private function kindLabel(string $kind): string
    {
        return self::KIND_LABELS[$kind] ?? str_replace('_', ' ', $kind);
    }

    /** A GET request carrying the page's filters, for the builders that read them from one. */
    private function request(User $user, array $filters): Request
    {
        $request = Request::create('/', 'GET', array_filter($filters, fn ($v) => $v !== null && $v !== ''));
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
