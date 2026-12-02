<?php

namespace App\Http\Controllers\Domains;

use App\Helpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\SalesHistoryResource;
use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Models\VoidLog;
use App\Services\Sales\SalesHistoryQuery;
use App\Services\SaleService;
use App\Support\FreePlan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only history of completed sales (anything past the open-cart "pending" state).
 * Cashiers and other staff below manager only ever see their own sales.
 */
class SalesHistoryController extends Controller
{
    /** Statuses a sale can have once it has left the cart. */
    private const STATUSES = SalesHistoryQuery::STATUSES;

    private const PAYMENT_METHODS = SalesHistoryQuery::PAYMENT_METHODS;

    public function index(Request $request, Domain $domain)
    {
        $filters = $this->resolveFilters($request, $domain);
        $query = $this->baseQuery($domain, $filters);

        // Profit reveals product costs, so only staff who see all sales get it.
        $summary = SalesHistoryQuery::summary($query, $this->canSeeAllSales($request->user()), $filters['payment_method']);

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

        $sales = $this->withListRelations($query)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('SalesHistory/Index', [
            'items' => SalesHistoryResource::collection($sales),
            'filters' => [
                'start_date' => $filters['start']->toDateString(),
                'end_date' => $filters['end']->toDateString(),
                'location_id' => $filters['location_id'],
                'user_id' => $filters['user_id'],
                'payment_method' => $filters['payment_method'],
                'payment_status' => $filters['payment_status'],
                'search' => $filters['search'],
            ],
            'summary' => $summary,
            'options' => [
                'locations' => $this->canSeeAllSales($request->user())
                    ? InventoryLocation::query()->forDomain($domain->name_slug)->active()->orderBy('name')->get(['id', 'name'])
                    : [],
                'cashiers' => $this->canSeeAllSales($request->user())
                    ? User::query()->where('domain', $domain->name_slug)->orderBy('name')->get(['id', 'name'])
                    : [],
                'payment_methods' => self::PAYMENT_METHODS,
                'statuses' => self::STATUSES,
            ],
            'restrictedToOwnSales' => ! $this->canSeeAllSales($request->user()),
            // Set when the plan only keeps recent history: the date picker stops there and the CSV export is off.
            'historyLimit' => ($earliest = $this->earliestAllowedDate($domain)) ? [
                'days' => FreePlan::historyDays(),
                'earliest_date' => $earliest->toDateString(),
            ] : null,
            'domainName' => $domain->name,
        ]);
    }

    /**
     * Everything the detail drawer and the reprinted receipt need, voided lines included.
     */
    public function show(Request $request, Domain $domain, Sale $sale): JsonResponse
    {
        if ($sale->domain !== $domain->name_slug || ! in_array($sale->payment_status, self::STATUSES, true)) {
            abort(404);
        }
        if (! $this->canSeeAllSales($request->user()) && (int) $sale->user_id !== (int) $request->user()->id) {
            abort(404);
        }

        $sale->load([
            'customer:id,name',
            'user:id,name',
            'voidedBy:id,name',
            'voidApprovedBy:id,name',
            'location:id,name',
            'paymentCardType:id,name',
            'payments.paymentCardType:id,name',
            'saleDiscounts.discount:id,name',
            'saleDiscounts.mandatoryDiscount:id,name',
        ]);

        $items = SaleItem::withTrashed()
            ->where('sale_id', $sale->id)
            ->with(['product:id,name', 'modifiers'])
            ->orderBy('id')
            ->get();

        $voidLogs = VoidLog::query()
            ->whereIn('sale_item_id', $items->pluck('id'))
            ->with(['user:id,name', 'approver:id,name', 'saleItem' => fn ($q) => $q->withTrashed()->with('product:id,name')])
            ->orderBy('created_at')
            ->get();

        $timezone = config('app.timezone', 'UTC');
        $date = $sale->transaction_date ? Carbon::parse($sale->transaction_date)->timezone($timezone) : null;

        // Product costs are management information, so staff limited to their own sales don't get them.
        $profit = $this->canSeeAllSales($request->user()) ? $this->profitBreakdown($sale, $items) : null;

        return response()->json([
            'id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'transaction_date_display' => $date?->format('Y-m-d h:i A'),
            'cashier_name' => $sale->user?->name,
            'customer_name' => $sale->customer?->name ?? 'Walk-in',
            // Dine-in stores: "Dine-in · T1" or "Take-out" (null elsewhere).
            'order_type_label' => match ($sale->order_type) {
                Sale::ORDER_DINE_IN => 'Dine-in · '.$sale->tabLabel(),
                Sale::ORDER_TAKE_OUT => 'Take-out',
                default => null,
            },
            'location_name' => $sale->location?->name,
            'payment_method' => $sale->payment_method,
            'payment_card_type' => $sale->paymentCardType?->name,
            'payment_reference' => $sale->payment_reference,
            'payments' => $sale->payments->map->toDisplayArray()->all(),
            'payment_status' => $sale->payment_status,
            'void' => $sale->payment_status === 'voided' ? [
                'voided_at' => $sale->voided_at ? Carbon::parse($sale->voided_at)->timezone($timezone)->format('Y-m-d h:i A') : null,
                'voided_by' => $sale->voidedBy?->name,
                'approved_by' => $sale->voidApprovedBy?->name,
                'reason' => $sale->void_reason,
            ] : null,
            'can_void' => in_array($sale->payment_status, ['paid', 'partial'], true),
            'is_credit_sale' => (bool) $sale->is_credit_sale,
            'notes' => $sale->notes,
            'total_amount' => round((float) $sale->total_amount, 2),
            'discount_amount' => round((float) $sale->discount_amount, 2),
            'tax_amount' => round((float) $sale->tax_amount, 2),
            'grand_total' => round((float) $sale->grand_total, 2),
            'loyalty_points_redeemed' => (int) ($sale->loyalty_points_redeemed ?? 0),
            'loyalty_discount_amount' => round((float) ($sale->loyalty_discount_amount ?? 0), 2),
            'vat' => $domain->salesVatSettings(),
            'items' => $items->map(fn (SaleItem $item) => [
                'id' => $item->id,
                'product_name' => $item->product?->name ?? 'Deleted product',
                'modifiers' => $item->modifierSummary(),
                'notes' => $item->notes,
                'quantity' => (float) $item->quantity,
                'quantity_unit' => $item->product?->quantityUnit() ?? 'pc',
                'allows_decimal' => (bool) $item->product?->allowsDecimal(),
                'unit_price' => round((float) $item->unit_price, 2),
                'discount' => round((float) $item->discount, 2),
                // Worked out, not read: older lines whose quantity was bumped kept a stale stored subtotal.
                'subtotal' => round(max(0, (float) $item->unit_price * (float) $item->quantity - (float) $item->discount), 2),
                'voided' => $item->trashed(),
            ])->values(),
            'discounts' => $sale->saleDiscounts->map(function ($saleDiscount) {
                // SaleDiscount's `discount` accessor shadows the relation, so read the loaded relations directly.
                $source = $saleDiscount->discount_type === 'mandatory'
                    ? $saleDiscount->getRelation('mandatoryDiscount')
                    : $saleDiscount->getRelation('discount');

                return [
                    'name' => $source?->name ?? 'Discount',
                    'type' => $saleDiscount->discount_type,
                    'amount' => round((float) $saleDiscount->discount_amount, 2),
                ];
            })->values(),
            'void_logs' => $voidLogs->map(fn (VoidLog $log) => [
                'id' => $log->id,
                'product_name' => $log->saleItem?->product?->name,
                'amount' => round((float) $log->amount, 2),
                'reason' => $log->reason,
                'voided_by' => $log->user?->name,
                'approved_by' => $log->approver?->name,
                'voided_at' => $log->created_at?->timezone($timezone)->format('Y-m-d h:i A'),
            ])->values(),
            'profit' => $profit,
        ]);
    }

    /**
     * Void a completed sale, approved with a manager PIN (same rule as voiding a cart item).
     */
    public function void(Request $request, Domain $domain, Sale $sale, SaleService $saleService): JsonResponse
    {
        if ($sale->domain !== $domain->name_slug || ! in_array($sale->payment_status, self::STATUSES, true)) {
            abort(404);
        }
        if (! $this->canSeeAllSales($request->user()) && (int) $sale->user_id !== (int) $request->user()->id) {
            abort(404);
        }

        $validated = $request->validate([
            'pin_code' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $saleService->voidSale($sale, $request->user(), $validated['pin_code'], trim($validated['reason']));

        return response()->json(['message' => 'Sale voided.']);
    }

    /**
     * Gross profit of one sale: what was paid less VAT, less the cost of the items still on it.
     * Voided lines are excluded; lines whose product had no cost are listed but count as zero.
     */
    private function profitBreakdown(Sale $sale, $items): array
    {
        $grandTotal = (float) $sale->grand_total;
        $vat = (float) $sale->tax_amount;
        $revenue = $grandTotal - $vat;

        $lines = $items->reject(fn (SaleItem $item) => $item->trashed())
            ->map(fn (SaleItem $item) => [
                'product_name' => $item->product?->name ?? 'Deleted product',
                'modifiers' => $item->modifierSummary(),
                'notes' => $item->notes,
                'quantity' => (float) $item->quantity,
                'quantity_unit' => $item->product?->quantityUnit() ?? 'pc',
                'allows_decimal' => (bool) $item->product?->allowsDecimal(),
                'unit_cost' => $item->unit_cost === null ? null : round((float) $item->unit_cost, 2),
                'line_cost' => $item->unit_cost === null ? null : round((float) $item->unit_cost * (float) $item->quantity, 2),
            ])->values();

        $cogs = (float) $lines->sum(fn ($line) => $line['line_cost'] ?? 0);
        $profit = $revenue - $cogs;

        return [
            'grand_total' => round($grandTotal, 2),
            'vat' => round($vat, 2),
            'revenue' => round($revenue, 2),
            'cogs' => round($cogs, 2),
            'profit' => round($profit, 2),
            'margin_percent' => $revenue > 0 ? round($profit / $revenue * 100, 1) : null,
            'items_missing_cost' => $lines->whereNull('unit_cost')->count(),
            'lines' => $lines,
        ];
    }

    /**
     * The filtered list as CSV — same filters as the page, not paginated.
     */
    public function export(Request $request, Domain $domain): StreamedResponse|JsonResponse
    {
        $filters = $this->resolveFilters($request, $domain);
        $query = $this->baseQuery($domain, $filters);

        $maxRows = config('vat_report.max_export_rows', 50000);
        $count = (clone $query)->count();
        if ($count > $maxRows) {
            return response()->json([
                'message' => "Export exceeds maximum of {$maxRows} rows ({$count} matching). Narrow the filters.",
            ], 422);
        }

        $filename = sprintf(
            'sales-history-%s-%s-%s.csv',
            preg_replace('/[^a-zA-Z0-9_-]+/', '-', $domain->name_slug),
            $filters['start']->format('Y-m-d'),
            $filters['end']->format('Y-m-d')
        );

        $query = $this->withListRelations($query)->orderBy('transaction_date')->orderBy('id');

        return response()->streamDownload(function () use ($query, $request) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($out, [
                'invoice_number', 'transaction_date', 'cashier', 'customer', 'location',
                'payment_method', 'payment_channel', 'payment_reference', 'payment_status', 'items', 'voided_items',
                'total_amount', 'discount_amount', 'tax_amount', 'grand_total',
            ]);

            foreach ($query->lazy(500) as $sale) {
                $row = (new SalesHistoryResource($sale))->toArray($request);
                fputcsv($out, [
                    $row['invoice_number'] ?? '#'.$row['id'],
                    $row['transaction_date_display'] ?? '',
                    $row['cashier_name'] ?? '',
                    $row['customer_name'],
                    $row['location_name'] ?? '',
                    $row['payment_method'] ?? '',
                    $row['payment_card_type'] ?? '',
                    $row['payment_reference'] ?? '',
                    $row['payment_status'],
                    $row['items_count'],
                    $row['voided_items_count'],
                    $row['total_amount'],
                    $row['discount_amount'],
                    $row['tax_amount'],
                    $row['grand_total'],
                ]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Validated filters with defaults applied and access rules enforced.
     *
     * @return array{start: Carbon, end: Carbon, location_id: ?int, user_id: ?int, payment_method: ?string, payment_status: ?string, search: ?string}
     */
    private function resolveFilters(Request $request, Domain $domain): array
    {
        $validated = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            // A store id, or "all" for every store; left out, the store picked in the header is used.
            'location_id' => ['nullable', function ($attribute, $value, $fail) {
                if ($value !== 'all' && filter_var($value, FILTER_VALIDATE_INT) === false) {
                    $fail('The location must be a store or "all".');
                }
            }],
            'user_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'payment_status' => ['nullable', Rule::in(self::STATUSES)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $start = Carbon::parse($validated['start_date'] ?? now()->toDateString())->startOfDay();
        $end = Carbon::parse($validated['end_date'] ?? $start->toDateString())->endOfDay();

        // Without unlimited history, the plan only looks back FreePlan::historyDays() days (today included).
        if ($earliest = $this->earliestAllowedDate($domain)) {
            $start = $start->max($earliest);
            $end = $end->max($earliest->copy()->endOfDay());
        }

        $locationId = isset($validated['location_id']) && $validated['location_id'] !== 'all'
            ? (int) $validated['location_id']
            : null;
        if (! $request->filled('location_id') && $this->canSeeAllSales($request->user())) {
            $active = Helpers::getActiveLocation($domain);
            // A warehouse doesn't sell: from there the list shows every store's sales.
            $locationId = $active?->isWarehouse() ? null : $active?->id;
        }
        if ($locationId && ! InventoryLocation::query()->forDomain($domain->name_slug)->whereKey($locationId)->exists()) {
            $locationId = null;
        }

        $userId = isset($validated['user_id']) ? (int) $validated['user_id'] : null;
        if (! $this->canSeeAllSales($request->user())) {
            $userId = (int) $request->user()->id;
        }

        return [
            'start' => $start,
            'end' => $end,
            'location_id' => $locationId,
            'user_id' => $userId,
            'payment_method' => $validated['payment_method'] ?? null,
            'payment_status' => $validated['payment_status'] ?? null,
            'search' => isset($validated['search']) ? trim($validated['search']) : null,
        ];
    }

    private function earliestAllowedDate(Domain $domain): ?Carbon
    {
        $days = FreePlan::historyDays();

        return $days === null || $domain->hasFeature('sales_history_unlimited')
            ? null
            : now()->subDays($days - 1)->startOfDay();
    }

    private function baseQuery(Domain $domain, array $filters): Builder
    {
        return SalesHistoryQuery::baseQuery($domain->name_slug, $filters);
    }

    private function withListRelations(Builder $query): Builder
    {
        return $query
            ->with(['user:id,name', 'customer:id,name', 'location:id,name', 'paymentCardType:id,name', 'payments.paymentCardType:id,name'])
            ->withCount([
                'saleItems as items_count',
                'saleItems as voided_items_count' => fn ($q) => $q->onlyTrashed(),
            ]);
    }

    /** Managers and above see everyone's sales; supervisors and cashiers see only their own. */
    private function canSeeAllSales(?User $user): bool
    {
        return SalesHistoryQuery::canSeeAllSales($user);
    }
}
