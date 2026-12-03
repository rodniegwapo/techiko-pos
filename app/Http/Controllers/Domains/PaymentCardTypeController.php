<?php

namespace App\Http\Controllers\Domains;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\Finance\FinancialAccount;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Support\Wallet\WalletLocationResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PaymentCardTypeController extends Controller
{
    /**
     * The old Money movement page, split into the wallet pages: old links land on the right one.
     */
    public function moneyMovement(Request $request, Domain $domain)
    {
        $query = $request->query();

        // Every peso across the business: Cash in & out's All places.
        if (($query['view'] ?? null) === 'all') {
            return redirect()->route('domains.wallet.cash-in-out', ['domain' => $domain, ...$query]);
        }

        $ledgerFilters = ['date_from', 'date_to', 'kind', 'rail', 'payment_card_type_id', 'page'];
        $target = array_intersect(array_keys($query), $ledgerFilters) ? 'domains.wallet.cash-in-out' : 'domains.wallet.drawer';

        return redirect()->route($target, ['domain' => $domain, ...$query]);
    }

    /**
     * Payment channels: the store's card terminals, e-wallets and banks.
     */
    public function index(Request $request, Domain $domain)
    {
        return Inertia::render('Wallet/CardTerminals', $this->channelPageProps($request, $domain));
    }

    /**
     * Full-page paid card sales detail for one terminal (Inertia).
     */
    public function details(Request $request, Domain $domain, PaymentCardType $paymentCardType)
    {
        if (! $request->user()->hasPermissionToRoute('payment-card-types.money')) {
            abort(403);
        }

        $location = WalletLocationResolver::resolve($request, $domain);
        $this->ensureInDomainLocation($domain, $location, $paymentCardType);

        $props = $this->channelPageProps($request, $domain);

        $props['moneyDetailsCardType'] = [
            'id' => (int) $paymentCardType->id,
            'name' => (string) $paymentCardType->name,
            'kind' => (string) ($paymentCardType->kind ?? 'card'),
            'is_active' => (bool) $paymentCardType->is_active,
        ];

        return Inertia::render('Wallet/CardTerminalMoneyDetails', $props);
    }

    /**
     * @return array<string, mixed>
     */
    private function channelPageProps(Request $request, Domain $domain): array
    {
        // The day carried over from the other wallet pages; a future one is refused.
        $request->validate(['business_date' => ['sometimes', 'date', 'before_or_equal:today']]);
        $location = WalletLocationResolver::resolve($request, $domain);

        return [
            'cardTypes' => PaymentCardType::query()
                ->forDomainLocation($domain->name_slug, $location->id)
                ->with('account:id,name,type,account_number')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            // Bank and e-wallet accounts a channel can pay into, with the stores' channels already in each.
            'accounts' => FinancialAccount::query()->forDomain($domain->name_slug)->where('is_active', true)
                ->with(['channels' => fn ($q) => $q->with('location:id,name')->orderBy('name')])
                ->orderBy('name')->get(['id', 'name', 'type', 'account_number'])
                ->map(fn (FinancialAccount $a) => [
                    'id' => $a->id,
                    'name' => $a->name,
                    'type' => $a->type,
                    'account_number' => $a->account_number,
                    'used_by' => $a->channels->map(fn (PaymentCardType $c) => $c->name.($c->location ? ' ('.$c->location->name.')' : ''))->values(),
                ]),
            'accountTypesForKind' => FinancialAccount::TYPES_FOR_CHANNEL_KIND,
            'walletCreditTotals' => $this->paidSalesTotalsByPaymentMethod($domain, $location, 'credit'),
            'walletEwalletTotals' => $this->paidSalesTotalsByPaymentMethod($domain, $location, 'e-wallet'),
            'walletBankTotals' => $this->paidSalesTotalsByPaymentMethod($domain, $location, 'bank'),
            'activeLocation' => [
                'id' => $location->id,
                'name' => $location->name,
            ],
        ];
    }

    /**
     * Today / yesterday sums for paid sales by payment method (domain-wide), same date rules as money().
     *
     * @return array{today_total: float, yesterday_total: float}
     */
    private function paidSalesTotalsByPaymentMethod(Domain $domain, InventoryLocation $location, string $paymentMethod): array
    {
        $base = Sale::query()
            ->where('domain', $domain->name_slug)
            ->where('location_id', $location->id)
            ->where('payment_status', 'paid');

        // Sales paid this way, and this way's part of sales paid in parts.
        $todayTotal = SalePayment::totalFor(
            (clone $base)->whereDate('transaction_date', now()->toDateString()),
            $paymentMethod
        );

        $yesterdayTotal = SalePayment::totalFor(
            (clone $base)->whereDate('transaction_date', now()->subDay()->toDateString()),
            $paymentMethod
        );

        return [
            'today_total' => (float) $todayTotal,
            'yesterday_total' => (float) $yesterdayTotal,
        ];
    }

    /**
     * JSON list for the Sales channel picker (active channels only; `?kind=` for one kind).
     */
    public function list(Request $request, Domain $domain)
    {
        $location = WalletLocationResolver::resolve($request, $domain);
        $kind = in_array($request->input('kind'), PaymentCardType::KINDS, true) ? $request->input('kind') : null;

        $types = PaymentCardType::query()
            ->forDomainLocation($domain->name_slug, $location->id)
            ->active()
            ->when($kind, fn ($q) => $q->ofKind($kind))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'kind', 'is_active']);

        return response()->json(['data' => $types]);
    }

    public function store(Request $request, Domain $domain)
    {
        $location = WalletLocationResolver::resolve($request, $domain);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueNameInLocation($domain, $location)],
            'kind' => ['nullable', Rule::in(PaymentCardType::KINDS)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ], $this->uniqueNameMessage());
        $kind = $validated['kind'] ?? 'card';
        $account = $this->validateAccount($request, $domain, $kind);

        $type = DB::transaction(fn () => PaymentCardType::query()->create([
            'domain' => $domain->name_slug,
            'location_id' => $location->id,
            'name' => $validated['name'],
            'kind' => $kind,
            'is_active' => true,
            'sort_order' => $validated['sort_order'] ?? 0,
            'financial_account_id' => $account['given'] ? $this->accountId($request, $domain, $account) : null,
        ]));
        $type->load('account:id,name,type,account_number');

        return response()->json([
            'success' => true,
            'data' => $type,
        ], 201);
    }

    /**
     * The account the channel pays into, when the request says: an existing one of a type that
     * fits the channel (`financial_account_id`, null for none), or a new one (`new_account`).
     *
     * @return array{given: bool, new: ?array<string, mixed>, id: ?int}
     */
    private function validateAccount(Request $request, Domain $domain, string $kind): array
    {
        $types = FinancialAccount::TYPES_FOR_CHANNEL_KIND[$kind] ?? ['bank', 'other'];
        if ($request->filled('new_account.name')) {
            $data = $request->validate([
                'new_account.name' => ['required', 'string', 'max:120', Rule::unique('financial_accounts', 'name')->where('domain', $domain->name_slug)],
                'new_account.account_number' => ['nullable', 'string', 'max:60'],
                'new_account.balance' => ['nullable', 'numeric', 'min:-99999999.99', 'max:999999999.99'],
            ], [
                'new_account.name.unique' => 'There is already an account with this name: pick it from the list.',
            ]);

            return ['given' => true, 'new' => [...$data['new_account'], 'type' => $types[0]], 'id' => null];
        }
        if (! $request->exists('financial_account_id')) {
            return ['given' => false, 'new' => null, 'id' => null];
        }
        $data = $request->validate([
            'financial_account_id' => ['nullable', 'integer', Rule::exists('financial_accounts', 'id')
                ->where('domain', $domain->name_slug)->whereIn('type', $types)],
        ], [
            'financial_account_id.exists' => 'Pick a '.($kind === 'ewallet' ? 'e-wallet' : 'bank').' account of this business.',
        ]);

        return ['given' => true, 'new' => null, 'id' => isset($data['financial_account_id']) ? (int) $data['financial_account_id'] : null];
    }

    /** Creates the new account (with its starting balance) when one was typed; inside the save's transaction. */
    private function accountId(Request $request, Domain $domain, array $account): ?int
    {
        if ($account['new'] === null) {
            return $account['id'];
        }
        $new = $account['new'];

        return FinancialAccount::createWithBalance(
            $domain->name_slug,
            ['name' => $new['name'], 'type' => $new['type'], 'account_number' => $new['account_number'] ?? null],
            isset($new['balance']) ? (float) $new['balance'] : null,
            today()->toDateString(),
            (int) $request->user()->id,
        )->id;
    }

    public function update(Request $request, Domain $domain, PaymentCardType $paymentCardType)
    {
        $location = WalletLocationResolver::resolve($request, $domain);
        $this->ensureInDomainLocation($domain, $location, $paymentCardType);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                $this->uniqueNameInLocation($domain, $location)->ignore($paymentCardType->id),
            ],
            'kind' => ['sometimes', Rule::in(PaymentCardType::KINDS)],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ], $this->uniqueNameMessage());
        $account = $this->validateAccount($request, $domain, $validated['kind'] ?? (string) ($paymentCardType->kind ?? 'card'));
        if (! $account['given'] && isset($validated['kind']) && $paymentCardType->financial_account_id
            && ! in_array($paymentCardType->account?->type, FinancialAccount::TYPES_FOR_CHANNEL_KIND[$validated['kind']] ?? [], true)) {
            throw ValidationException::withMessages(['financial_account_id' => 'Its account is not this type: pick another account or none.']);
        }

        DB::transaction(function () use ($request, $domain, $paymentCardType, $validated, $account) {
            if ($account['given']) {
                $validated['financial_account_id'] = $this->accountId($request, $domain, $account);
            }
            $paymentCardType->update($validated);
        });

        return response()->json([
            'success' => true,
            'data' => $paymentCardType->fresh(['account:id,name,type,account_number']),
        ]);
    }

    /**
     * Paid sales totals for today / yesterday and paginated transaction history for this card type.
     */
    public function money(Request $request, Domain $domain, PaymentCardType $paymentCardType)
    {
        $location = WalletLocationResolver::resolve($request, $domain);
        $this->ensureInDomainLocation($domain, $location, $paymentCardType);

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'history_from' => ['nullable', 'date', 'before_or_equal:today'],
            'history_to' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        $historyFrom = $validated['history_from'] ?? null;
        $historyTo = $validated['history_to'] ?? null;
        if ($historyFrom !== null && $historyTo !== null && $historyFrom > $historyTo) {
            throw ValidationException::withMessages([
                'history_to' => [__('The history end date must be on or after the start date.')],
            ]);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        // Card sales for a terminal, e-wallet sales for GCash, bank sales for a bank account.
        $method = PaymentCardType::methodForKind($paymentCardType->kind ?? 'card');
        $channelId = $paymentCardType->id;

        $paidHere = Sale::query()
            ->where('domain', $domain->name_slug)
            ->where('location_id', $location->id)
            ->where('payment_status', 'paid');

        $todayTotal = SalePayment::totalFor(
            (clone $paidHere)->whereDate('transaction_date', now()->toDateString()),
            $method,
            $channelId
        );

        $yesterdayTotal = SalePayment::totalFor(
            (clone $paidHere)->whereDate('transaction_date', now()->subDay()->toDateString()),
            $method,
            $channelId
        );

        // Sales paid wholly through this channel, and split sales with a part paid through it.
        $partHere = fn ($q) => $q->where('method', $method)->where('payment_card_type_id', $channelId);
        $historyBase = (clone $paidHere)
            ->where(function ($q) use ($method, $channelId, $partHere) {
                $q->where(fn ($single) => $single->where('payment_method', $method)->where('payment_card_type_id', $channelId))
                    ->orWhere(fn ($split) => $split->where('payment_method', 'split')->whereHas('payments', $partHere));
            })
            ->with(['payments' => $partHere]);

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $historyBase->where('invoice_number', 'like', $like);
        }
        if ($historyFrom !== null) {
            $historyBase->whereDate('transaction_date', '>=', $historyFrom);
        }
        if ($historyTo !== null) {
            $historyBase->whereDate('transaction_date', '<=', $historyTo);
        }

        $history = $historyBase
            ->orderByDesc('transaction_date')
            ->paginate($perPage, ['*'], 'page', $page);

        $history->setCollection(
            $history->getCollection()->map(function (Sale $sale) {
                $ts = $sale->transaction_date;
                if ($ts && ! $ts instanceof CarbonInterface) {
                    $ts = Carbon::parse($ts);
                }

                return [
                    'id' => $sale->id,
                    'invoice_number' => $sale->invoice_number,
                    // For a split sale, only what went through this channel.
                    'grand_total' => $sale->payment_method === 'split'
                        ? round((float) $sale->payments->sum('amount'), 2)
                        : (float) $sale->grand_total,
                    'is_split' => $sale->payment_method === 'split',
                    'transaction_date' => $ts ? $ts->toIso8601String() : null,
                ];
            })
        );

        return response()->json([
            'today_total' => (float) $todayTotal,
            'yesterday_total' => (float) $yesterdayTotal,
            'history' => $history,
        ]);
    }

    public function destroy(Request $request, Domain $domain, PaymentCardType $paymentCardType)
    {
        $location = WalletLocationResolver::resolve($request, $domain);
        $this->ensureInDomainLocation($domain, $location, $paymentCardType);

        if ($paymentCardType->sales()->exists()) {
            $paymentCardType->update(['is_active' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Payment channel deactivated because it is used on past sales.',
            ]);
        }

        $paymentCardType->delete();

        return response()->json([
            'success' => true,
            'message' => 'Payment channel deleted.',
        ]);
    }

    /** Channel names must be unique per store, or cashiers can't tell them apart at checkout. */
    private function uniqueNameInLocation(Domain $domain, InventoryLocation $location): Unique
    {
        return Rule::unique('payment_card_types', 'name')
            ->where('domain', $domain->name_slug)
            ->where('location_id', $location->id);
    }

    /** @return array<string, string> */
    private function uniqueNameMessage(): array
    {
        return ['name.unique' => 'A payment channel with this name already exists at this store.'];
    }

    private function ensureInDomainLocation(Domain $domain, InventoryLocation $location, PaymentCardType $paymentCardType): void
    {
        if (
            $paymentCardType->domain !== $domain->name_slug
            || (int) $paymentCardType->location_id !== (int) $location->id
        ) {
            abort(403);
        }
    }
}
