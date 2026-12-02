<?php

namespace App\Support\Wallet;

use App\Models\Domain;
use App\Models\Expense;
use App\Models\InventoryLocation;
use App\Models\RegisterShift;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Models\WalletCashCountSubmission;
use App\Models\WalletCashMovement;
use App\Models\WalletCashReconciliation;
use App\Models\WalletShiftReopenLog;
use App\Services\ExpenseService;
use App\Support\FinanceAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A cashier's own shift: started with the cash they begin with, ended with their count. A count
 * off from Expected goes to a manager (needs_review) instead of stopping anyone: other cashiers
 * keep selling, and the same cashier may start a new shift if the store allows it. Nothing is
 * overwritten without a trace: every count is a submission row, every reopen a log row with what
 * the shift showed before.
 */
class RegisterShiftService
{
    /** A count within this of Expected matches. */
    private const TOLERANCE = 0.01;

    public function __construct(private ExpenseService $expenses) {}

    /**
     * What should be in this cashier's drawer: their opening, their cash sales, and the cash lines
     * added during their shift (book-only AUTO_CC_* lines aside, like the store's own Expected).
     *
     * Expenses paid from the drawer are their own line, not part of Cash out, so a reopened shift
     * shows them as what they are.
     *
     * @return array{opening_cash: float, paid_cash_sales: float, manual_in: float, manual_out: float, expenses: float, expected_cash: float}
     */
    public function figures(RegisterShift $shift): array
    {
        $sales = Sale::query()->where('register_shift_id', $shift->id)->where('payment_status', 'paid');
        $lines = WalletCashMovement::query()
            ->where('register_shift_id', $shift->id)
            ->inDrawer()
            ->whereNotIn('kind', [WalletCashMovement::KIND_SALE_PAYMENT, WalletCashMovement::KIND_SALE_VOID])
            ->forManualLedgerRunningBalance();

        $opening = round((float) $shift->opening_cash, 2);
        $cashSales = SalePayment::totalFor($sales, 'cash');
        $in = round((float) (clone $lines)->where('direction', 'in')->sum('amount'), 2);
        $outLines = (clone $lines)->where('direction', 'out');
        $expenses = round((float) (clone $outLines)->where('kind', WalletCashMovement::KIND_EXPENSE)->sum('amount'), 2);
        $out = round((float) (clone $outLines)->where('kind', '!=', WalletCashMovement::KIND_EXPENSE)->sum('amount'), 2);

        return [
            'opening_cash' => $opening,
            'paid_cash_sales' => $cashSales,
            'manual_in' => $in,
            'manual_out' => $out,
            'expenses' => $expenses,
            'expected_cash' => round($opening + $cashSales + $in - $out - $expenses, 2),
        ];
    }

    /**
     * One shift in full: its figures, sales, cash lines, every count and every reopen (the shift's
     * side panel, and the facts the AI explains a drawer from). Without $withResult (someone who
     * counts blind) no count says how far off it was or what it was compared with.
     *
     * @return array{shift: array, figures: array, sales: \Illuminate\Support\Collection, cash_lines: \Illuminate\Support\Collection, counts: \Illuminate\Support\Collection, reopens: \Illuminate\Support\Collection}
     */
    public function detail(RegisterShift $shift, bool $withResult): array
    {
        $shift->loadMissing(['user:id,name', 'reviewedBy:id,name', 'location:id,name']);

        return [
            'shift' => $withResult ? $shift->toRow() : $shift->toBlindRow(),
            'figures' => $this->figures($shift),
            'sales' => $shift->sales()
                ->with(['paymentCardType:id,name', 'payments:id,sale_id,method,amount'])
                ->orderBy('transaction_date')
                ->get(['id', 'invoice_number', 'transaction_date', 'payment_method', 'payment_card_type_id', 'grand_total', 'payment_status'])
                ->map(fn (Sale $s) => [
                    'id' => $s->id,
                    'invoice_number' => $s->invoice_number,
                    'at' => $s->transaction_date ? \Illuminate\Support\Carbon::parse($s->transaction_date)->toIso8601String() : null,
                    'method' => $s->payment_method,
                    'channel' => $s->paymentCardType?->name,
                    'total' => (float) $s->grand_total,
                    // What of it went into the drawer: all of a cash sale, the cash part of a split one.
                    'cash_part' => match ($s->payment_method) {
                        'cash' => (float) $s->grand_total,
                        'split' => round((float) $s->payments->where('method', 'cash')->sum('amount'), 2),
                        default => 0.0,
                    },
                    'status' => $s->payment_status,
                ]),
            'cash_lines' => WalletCashMovement::query()
                ->where('register_shift_id', $shift->id)
                ->whereNotIn('kind', [WalletCashMovement::KIND_SALE_PAYMENT, WalletCashMovement::KIND_SALE_VOID])
                ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', 'not like', 'AUTO_CC_%'))
                ->orderBy('created_at')
                ->get(['id', 'kind', 'direction', 'amount', 'notes', 'payment_card_type_id', 'created_at']),
            'counts' => $shift->countSubmissions()->with(['countedBy:id,name'])->orderBy('counted_at')->get()
                ->map(fn ($c) => [
                    'id' => $c->id,
                    'counted_cash' => $c->counted_cash,
                    'expected_cash' => $withResult ? $c->expected_cash_snapshot : null,
                    'variance' => $withResult ? $c->variance_snapshot : null,
                    'notes' => $c->notes,
                    // spot_check during the shift, or shift: the count it ended with.
                    'kind' => $c->kind,
                    'counted_by' => $c->countedBy?->name,
                    'counted_at' => $c->counted_at?->toIso8601String(),
                    'approved_at' => $c->approved_at?->toIso8601String(),
                ]),
            'reopens' => $shift->reopenLogs()->with('reopenedBy:id,name')->orderBy('created_at')->get()
                ->map(fn ($l) => [
                    'id' => $l->id,
                    'by' => $l->reopenedBy?->name,
                    'at' => $l->created_at?->toIso8601String(),
                    'reason' => $l->reason,
                    // What the shift showed before it was reopened: its result only for those who may see it.
                    'before' => $withResult ? $l->before : collect($l->before ?? [])->except(['variance', 'expected_cash'])->all(),
                ]),
        ];
    }

    /**
     * The expenses paid from this shift's drawer (recorded when it was ended, before a reopen), so
     * ending it again shows them to edit instead of adding them twice.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Expense>
     */
    public function recordedExpenses(RegisterShift $shift)
    {
        return Expense::query()
            ->whereIn('wallet_cash_movement_id', WalletCashMovement::query()
                ->where('register_shift_id', $shift->id)
                ->where('kind', WalletCashMovement::KIND_EXPENSE)
                ->select('id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * recordedExpenses() as the end-shift form takes them (an open shift only: an ended one isn't
     * ended again).
     *
     * @return list<array{id: int, expense_category_id: int, amount: float, description: ?string}>
     */
    public function recordedExpenseRows(RegisterShift $shift): array
    {
        return $shift->isOpen() ? $this->recordedExpenses($shift)->map(fn (Expense $e) => [
            'id' => (int) $e->id,
            'expense_category_id' => (int) $e->expense_category_id,
            'amount' => (float) $e->amount,
            'description' => $e->description,
        ])->values()->all() : [];
    }

    /**
     * What this person's drawer still holds from their last shift ended today: its count, less what
     * the owner collected to Cash on hand. Null before their first shift of the day.
     */
    public function carriedOpening(string $domainSlug, int $locationId, int $userId): ?float
    {
        $last = RegisterShift::query()->forWalletContext($domainSlug, $locationId)
            ->where('user_id', $userId)
            ->whereDate('business_date', now()->toDateString())
            ->where('status', '!=', RegisterShift::OPEN)
            ->latest('closed_at')->latest('id')
            ->first();

        return $last ? round((float) $last->counted_cash - (float) $last->collected_amount, 2) : null;
    }

    public function start(Domain $domain, InventoryLocation $location, User $user, float $openingCash, ?string $note = null): RegisterShift
    {
        $today = now()->toDateString();
        if (WalletShiftGuard::isClosed($domain->name_slug, (int) $location->id, $today)) {
            throw ValidationException::withMessages(['shift' => 'The store\'s day was ended. A manager reopens it before new shifts start.']);
        }
        if ($open = RegisterShift::openFor($domain->name_slug, (int) $location->id, (int) $user->id)) {
            throw ValidationException::withMessages(['shift' => $open->business_date->toDateString() === $today
                ? 'You already have a shift open at this store.'
                : 'Your shift from '.$open->business_date->format('M j').' is still open. End it first.']);
        }
        if (! $domain->allowsNewShiftWhileReview() && $this->hasShiftInReview($domain->name_slug, (int) $location->id, (int) $user->id)) {
            throw ValidationException::withMessages(['shift' => 'Your last shift is waiting for a manager to review its count.']);
        }

        return DB::transaction(function () use ($domain, $location, $user, $openingCash, $note, $today) {
            $carried = $this->carriedOpening($domain->name_slug, (int) $location->id, (int) $user->id);
            $storeDay = WalletCashReconciliation::query()
                ->forWalletContext($domain->name_slug, (int) $location->id)
                ->whereDate('business_date', $today)
                ->first();
            $todaysShifts = RegisterShift::query()->forWalletContext($domain->name_slug, (int) $location->id)
                ->whereDate('business_date', $today);

            if (! $storeDay) {
                // The first shift of the day opens the store's day with the cash it starts with.
                WalletOpeningCash::save($domain->name_slug, $location, $today, $openingCash, (int) $user->id, $note ?: 'Opened by '.$user->name.'\'s shift');
            } elseif ($carried !== null) {
                // A person's next shift reuses their drawer, already counted in. Cash put in or taken
                // out between shifts is a line on the store's day (no shift yet, so not this one's:
                // its opening already holds it).
                $diff = round($openingCash - $carried, 2);
                if (abs($diff) > self::TOLERANCE) {
                    WalletCashMovement::query()->create([
                        'domain' => $domain->name_slug,
                        'location_id' => $location->id,
                        'direction' => $diff > 0 ? 'in' : 'out',
                        'amount' => abs($diff),
                        'kind' => 'adjustment',
                        'notes' => ($diff > 0 ? 'Cash added' : 'Cash taken out').' at the start of '.$user->name.'\'s shift',
                        'movement_date' => $today,
                        'user_id' => $user->id,
                    ]);
                }
            } elseif ($openingCash > 0 && (clone $todaysShifts)->exists() && ! (clone $todaysShifts)->where('user_id', $user->id)->exists()) {
                // Each cashier has their own drawer: another person's opening is more cash at the store.
                // (The day's first shift takes its float from the store's opening.)
                WalletOpeningCash::save(
                    $domain->name_slug, $location, $today,
                    round((float) $storeDay->opening_cash + $openingCash, 2),
                    (int) $user->id,
                    'Added '.$user->name.'\'s opening (₱'.number_format($openingCash, 2).')',
                );
            }

            return RegisterShift::query()->create([
                'domain' => $domain->name_slug,
                'location_id' => $location->id,
                'business_date' => $today,
                'user_id' => $user->id,
                'opening_cash' => round($openingCash, 2),
                'opened_at' => now(),
                'notes' => $note,
                'status' => RegisterShift::OPEN,
            ]);
        });
    }

    /**
     * Ends a shift with its count, and any cash expenses paid from the drawer during it. No PIN:
     * a count that is off goes to a manager to review.
     *
     * With replace_recorded_expenses (the form showed the expenses already on a reopened shift),
     * the list is the shift's whole list: rows with an id change that expense, recorded ones left
     * out are removed, the rest are new. Without it, every row is a new expense.
     *
     * @param  array{counted_cash: float|string, notes?: ?string, replace_recorded_expenses?: bool, expenses?: list<array{id?: ?int, expense_category_id: int, amount: float|string, description: string}>}  $data
     */
    public function end(RegisterShift $shift, User $actor, array $data): RegisterShift
    {
        $this->ensureOwnerOrManager($shift, $actor);
        if (! $shift->isOpen()) {
            throw ValidationException::withMessages(['shift' => 'This shift was already ended.']);
        }

        return DB::transaction(function () use ($shift, $actor, $data) {
            $rows = $data['expenses'] ?? [];
            $recorded = $this->recordedExpenses($shift)->keyBy('id');
            if (! empty($data['replace_recorded_expenses'])) {
                $kept = collect($rows)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
                foreach ($recorded as $id => $expense) {
                    if (! in_array((int) $id, $kept, true)) {
                        $this->expenses->delete($expense);
                    }
                }
            }

            foreach ($rows as $row) {
                if (! empty($row['id'])) {
                    $expense = $recorded->get((int) $row['id']);
                    if (! $expense) {
                        throw ValidationException::withMessages(['expenses' => 'That expense isn\'t on this shift.']);
                    }
                    $this->expenses->update($expense, [
                        'expense_category_id' => (int) $row['expense_category_id'],
                        'amount' => $row['amount'],
                        'description' => $row['description'],
                    ]);

                    continue;
                }
                $this->expenses->create([
                    'domain' => $shift->domain,
                    'location_id' => $shift->location_id,
                    'expense_category_id' => (int) $row['expense_category_id'],
                    'amount' => $row['amount'],
                    'expense_date' => $shift->business_date->toDateString(),
                    'description' => $row['description'],
                    'payment_method' => 'cash_register',
                    // Its drawer line joins this shift (WalletCashMovement stamps the cashier's open shift).
                    'user_id' => $shift->user_id,
                ]);
            }

            $expected = $this->figures($shift)['expected_cash'];
            $counted = round((float) $data['counted_cash'], 2);
            $variance = round($counted - $expected, 2);
            $countedAt = now();

            $shift->update([
                'counted_cash' => $counted,
                'expected_cash' => $expected,
                'variance' => $variance,
                'notes' => $data['notes'] ?? $shift->notes,
                'closed_at' => $countedAt,
                'status' => abs($variance) <= self::TOLERANCE ? RegisterShift::CLOSED : RegisterShift::NEEDS_REVIEW,
            ]);

            WalletCashCountSubmission::query()->create([
                'domain' => $shift->domain,
                'location_id' => $shift->location_id,
                'kind' => WalletCashCountSubmission::SHIFT,
                'reconciliation_id' => WalletCashReconciliation::query()
                    ->forWalletContext($shift->domain, (int) $shift->location_id)
                    ->whereDate('business_date', $shift->business_date)
                    ->value('id'),
                'register_shift_id' => $shift->id,
                'business_date' => $shift->business_date->toDateString(),
                'counted_cash' => $counted,
                'expected_cash_snapshot' => $expected,
                'variance_snapshot' => $variance,
                'notes' => $data['notes'] ?? null,
                'counted_by' => $actor->id,
                'counted_at' => $countedAt,
            ]);

            return $shift->refresh();
        });
    }

    /**
     * Opens an ended shift again, with a reason. The log keeps what it showed (its count is in the
     * count history too), so ending it again adds a new count rather than replacing the old one.
     */
    public function reopen(RegisterShift $shift, User $actor, string $reason): RegisterShift
    {
        // The cashier themselves, or whoever reviews their count (their supervisor, a manager).
        if ((int) $shift->user_id !== (int) $actor->id) {
            $this->ensureCanReview($shift, $actor);
        }
        if ($shift->isOpen()) {
            throw ValidationException::withMessages(['shift' => 'This shift is already open.']);
        }
        if ($shift->status === RegisterShift::APPROVED) {
            throw ValidationException::withMessages(['shift' => 'A manager already approved this shift\'s count; record a correction in Cash in & out instead.']);
        }
        // Reopened, an earlier day's shift would take today's sales into that day's drawer.
        if ($shift->business_date->toDateString() < now()->toDateString()) {
            throw ValidationException::withMessages(['shift' => 'Only today\'s shifts can be reopened. Record a correction in Cash in & out for an earlier day.']);
        }
        if (RegisterShift::openFor($shift->domain, (int) $shift->location_id, (int) $shift->user_id)) {
            throw ValidationException::withMessages(['shift' => 'End the shift that is open now before reopening this one.']);
        }
        if (WalletShiftGuard::isClosed($shift->domain, (int) $shift->location_id, $shift->business_date->toDateString())) {
            throw ValidationException::withMessages(['shift' => 'The store\'s day was ended. A manager reopens it first.']);
        }

        return DB::transaction(function () use ($shift, $actor, $reason) {
            WalletShiftReopenLog::query()->create([
                'domain' => $shift->domain,
                'location_id' => $shift->location_id,
                'register_shift_id' => $shift->id,
                'business_date' => $shift->business_date->toDateString(),
                'reopened_by' => $actor->id,
                'closed_by' => $shift->user_id,
                'closed_at' => $shift->closed_at,
                'reason' => trim($reason),
                'before' => [
                    'status' => $shift->status,
                    'counted_cash' => $shift->counted_cash,
                    'expected_cash' => $shift->expected_cash,
                    'variance' => $shift->variance,
                ],
            ]);

            $shift->update([
                'status' => RegisterShift::OPEN,
                'counted_cash' => null,
                'expected_cash' => null,
                'variance' => null,
                'closed_at' => null,
            ]);

            return $shift->refresh();
        });
    }

    /**
     * A reviewer records a new count for an ended shift without reopening it: any day, so a count
     * reviewed after its day can still be corrected. The shift stays ended (no new sales join it);
     * its count and short/over change, and the old count stays in the count history with the new
     * one beside it. A count that now matches clears the review.
     */
    public function recount(RegisterShift $shift, User $actor, float $counted, string $reason): RegisterShift
    {
        if (! in_array($shift->status, [RegisterShift::CLOSED, RegisterShift::NEEDS_REVIEW], true)) {
            throw ValidationException::withMessages(['shift' => $shift->isOpen()
                ? 'The shift is still open.'
                : 'A manager already approved this shift\'s count; record a correction in Cash in & out instead.']);
        }
        if ((int) $shift->user_id !== (int) $actor->id) {
            $this->ensureCanReview($shift, $actor);
        }

        return DB::transaction(function () use ($shift, $actor, $counted, $reason) {
            $expected = $this->figures($shift)['expected_cash'];
            $counted = round($counted, 2);
            $variance = round($counted - $expected, 2);
            $reason = trim($reason);

            WalletCashCountSubmission::query()->create([
                'domain' => $shift->domain,
                'location_id' => $shift->location_id,
                'kind' => WalletCashCountSubmission::SHIFT,
                'reconciliation_id' => WalletCashReconciliation::query()
                    ->forWalletContext($shift->domain, (int) $shift->location_id)
                    ->whereDate('business_date', $shift->business_date)
                    ->value('id'),
                'register_shift_id' => $shift->id,
                'business_date' => $shift->business_date->toDateString(),
                'counted_cash' => $counted,
                'expected_cash_snapshot' => $expected,
                'variance_snapshot' => $variance,
                'notes' => 'Recount: '.$reason,
                'counted_by' => $actor->id,
                'counted_at' => now(),
            ]);

            $shift->update([
                'counted_cash' => $counted,
                'expected_cash' => $expected,
                'variance' => $variance,
                'status' => abs($variance) <= self::TOLERANCE ? RegisterShift::CLOSED : RegisterShift::NEEDS_REVIEW,
            ]);

            return $shift->refresh();
        });
    }

    /**
     * A spot check of your own tray during your shift: counted against the shift's Expected now, kept
     * with the shift's counts. It doesn't end the shift or touch the store's count. Always your own
     * drawer, owners and admins too: that is the cash that gets collected.
     */
    public function spotCheck(RegisterShift $shift, User $actor, float $counted, ?string $note = null): WalletCashCountSubmission
    {
        if (! $shift->isOpen()) {
            throw ValidationException::withMessages(['shift' => 'Only a shift that is still open can be spot checked.']);
        }
        if ((int) $shift->user_id !== (int) $actor->id) {
            throw ValidationException::withMessages(['shift' => 'You can only spot check your own drawer.']);
        }

        $expected = $this->figures($shift)['expected_cash'];
        $counted = round($counted, 2);

        return WalletCashCountSubmission::query()->create([
            'domain' => $shift->domain,
            'location_id' => $shift->location_id,
            'kind' => WalletCashCountSubmission::SPOT_CHECK,
            'reconciliation_id' => WalletCashReconciliation::query()
                ->forWalletContext($shift->domain, (int) $shift->location_id)
                ->whereDate('business_date', $shift->business_date)
                ->value('id'),
            'register_shift_id' => $shift->id,
            'business_date' => $shift->business_date->toDateString(),
            'counted_cash' => $counted,
            'expected_cash_snapshot' => $expected,
            'variance_snapshot' => round($counted - $expected, 2),
            'notes' => filled($note) ? trim($note) : null,
            'counted_by' => $actor->id,
            'counted_at' => now(),
        ]);
    }

    /** The shift's latest spot check, for the drawer page: null when it had none. */
    public static function lastSpotCheck(RegisterShift $shift): ?array
    {
        $row = $shift->countSubmissions()->where('kind', WalletCashCountSubmission::SPOT_CHECK)
            ->with('countedBy:id,name')->latest('counted_at')->latest('id')->first();

        return $row ? [
            'counted_cash' => (float) $row->counted_cash,
            'expected_cash' => (float) $row->expected_cash_snapshot,
            'variance' => (float) $row->variance_snapshot,
            'at' => $row->counted_at?->toIso8601String(),
            'by' => $row->countedBy?->name,
        ] : null;
    }

    /** A manager signs off an ended shift's count (and the count row it came from). */
    public function approve(RegisterShift $shift, User $actor, ?string $note = null): RegisterShift
    {
        if (! in_array($shift->status, [RegisterShift::CLOSED, RegisterShift::NEEDS_REVIEW], true)) {
            throw ValidationException::withMessages(['shift' => $shift->isOpen() ? 'The shift is still open.' : 'This shift was already approved.']);
        }
        if ((int) $shift->user_id !== (int) $actor->id) {
            $this->ensureCanReview($shift, $actor);
        }
        // Someone else checks a manager's own count; admins and owners may sign off their own.
        if ((int) $shift->user_id === (int) $actor->id && ! $actor->isSuperUser() && ! FinanceAccess::canSeeAllStores($actor)) {
            throw ValidationException::withMessages(['shift' => 'Another manager approves your own shift.']);
        }

        return DB::transaction(function () use ($shift, $actor, $note) {
            $now = now();
            $shift->update([
                'status' => RegisterShift::APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $now,
                'review_note' => filled($note) ? trim($note) : null,
            ]);
            // The count the shift ended with, not a spot check during it (older counts have no kind).
            $shift->countSubmissions()
                ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', WalletCashCountSubmission::SPOT_CHECK))
                ->latest('id')->first()?->update(['approved_by' => $actor->id, 'approved_at' => $now]);
            $this->bookCountDifference($shift, $actor);

            return $shift->refresh();
        });
    }

    /**
     * An approved count that came out short or over is what's really in the drawer: the difference
     * goes into the store's drawer as a correction, so its Expected holds what was counted (and
     * collecting the whole count can't take it below zero). It isn't stamped to the shift, whose
     * own Expected stays what it was. Nothing for a balanced count; once per shift (the note names
     * it, so the catch-up command can tell it's there).
     */
    public function bookCountDifference(RegisterShift $shift, User $actor): ?WalletCashMovement
    {
        $variance = round((float) $shift->variance, 2);
        if (abs($variance) < self::TOLERANCE) {
            return null;
        }

        $who = $shift->user?->name ?? 'a cashier';

        return WalletCashMovement::withoutEvents(fn () => WalletCashMovement::query()->create([
            'domain' => $shift->domain,
            'location_id' => $shift->location_id,
            'payment_card_type_id' => null,
            'direction' => $variance > 0 ? 'in' : 'out',
            'amount' => abs($variance),
            'kind' => 'adjustment',
            'transfer_group' => (string) Str::uuid(),
            'notes' => self::countDifferenceNote($shift, $who),
            'movement_date' => self::drawerDateFor($shift),
            'user_id' => $actor->id,
        ]));
    }

    /** The note on a shift's count difference line; "shift #{id}" finds it again. */
    public static function countDifferenceNote(RegisterShift $shift, string $who): string
    {
        return "Count difference on {$who}'s shift #{$shift->id}";
    }

    /**
     * The day whose drawer holds a shift's cash: its own business day while that store day is still
     * open; today once that day was ended and its cash carried into the next opening.
     */
    public static function drawerDateFor(RegisterShift $shift): string
    {
        $today = now()->toDateString();
        $day = $shift->business_date->toDateString();

        return $day < $today && ! WalletShiftGuard::isClosed($shift->domain, (int) $shift->location_id, $day) ? $day : $today;
    }

    public function hasShiftInReview(string $domainSlug, int $locationId, int $userId): bool
    {
        return RegisterShift::query()->forWalletContext($domainSlug, $locationId)
            ->where('user_id', $userId)->where('status', RegisterShift::NEEDS_REVIEW)->exists();
    }

    /**
     * Who reviews a cashier's count (approve, send back for a recount): a manager or above, or the
     * supervisor the cashier is assigned to (users.supervisor_id). Other supervisors don't.
     */
    private function ensureCanReview(RegisterShift $shift, User $actor): void
    {
        if (FinanceAccess::canManage($actor)) {
            return;
        }
        $cashierSupervisor = User::query()->whereKey($shift->user_id)->value('supervisor_id');
        if ((int) $cashierSupervisor !== (int) $actor->id) {
            throw ValidationException::withMessages(['shift' => 'Only this cashier\'s supervisor or a manager reviews this count.']);
        }
    }

    private function ensureOwnerOrManager(RegisterShift $shift, User $actor): void
    {
        if ((int) $shift->user_id !== (int) $actor->id && ! FinanceAccess::canManage($actor)) {
            throw ValidationException::withMessages(['shift' => 'Only the cashier or a manager can change this shift.']);
        }
    }
}
