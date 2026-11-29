<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\ServiceTier;
use App\Support\FreePlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Super admins set the plans organizations subscribe to: price per month, AI credits and limits.
 * A new price counts from each organization's next payment (payments already recorded keep theirs).
 * Plans aren't deleted (payments point to them); turn one off instead.
 */
class ServiceTierController extends Controller
{
    /** What a plan can include (Domain::PLAN_FEATURES), as super admins see it. Every plan has the AI assistant. */
    private const FEATURE_LABELS = [
        'sales_history_unlimited' => 'Full sales history and CSV export',
        'multi_location' => 'More than one location',
        'advanced_inventory' => 'Stock movements, valuation and transfers',
        'expenses' => 'Expenses',
        'finance' => 'Finance (statements, P&L, VAT report)',
        'dine_in' => 'Dine-in: tables, open tabs and kitchen tickets',
    ];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'off'])],
            'billing' => ['nullable', Rule::in(['shown', 'hidden'])],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));
        $status = $filters['status'] ?? null;
        $billing = $filters['billing'] ?? null;

        $organizations = Domain::query()
            ->whereNotNull('current_service_tier_id')
            ->selectRaw('current_service_tier_id, COUNT(*) as total')
            ->groupBy('current_service_tier_id')
            ->pluck('total', 'current_service_tier_id');
        $freeHistoryDays = FreePlan::historyDays();

        $tiers = ServiceTier::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('slug', 'like', "%{$search}%")))
            ->when($status, fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($billing, fn ($q) => $q->where('shown_on_billing', $billing === 'shown'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return Inertia::render('Plans/Index', [
            // Free is always on and on the billing page; the search matches its name.
            'freePlan' => [
                ...FreePlan::all(),
                'organizations' => Domain::query()->whereNull('current_service_tier_id')->count(),
                'matches_filters' => $status !== 'off' && $billing !== 'hidden'
                    && ($search === '' || str_contains('free', Str::lower($search))),
            ],
            'filters' => ['search' => $search ?: null, 'status' => $status, 'billing' => $billing],
            'tiers' => $tiers->map(fn (ServiceTier $tier) => [
                'id' => $tier->id,
                'slug' => $tier->slug,
                'name' => $tier->name,
                'amount' => (float) $tier->amount,
                'ai_monthly_credits' => $tier->ai_monthly_credits,
                'features' => $tier->features ?? [],
                'max_products' => $tier->max_products,
                'max_users' => $tier->max_users,
                // Days of sales history it shows (null: all of it), like a free organization without full history.
                'history_days' => in_array('sales_history_unlimited', $tier->features ?? [], true) ? null : $freeHistoryDays,
                'marketing_bullets' => $tier->marketing_bullets ?? [],
                'is_active' => $tier->is_active,
                'shown_on_billing' => $tier->shown_on_billing,
                'sort_order' => $tier->sort_order,
                'organizations' => (int) ($organizations[$tier->id] ?? 0),
            ]),
            'featureOptions' => collect(self::FEATURE_LABELS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'planGating' => (bool) config('features.plan_gating', false),
            // Product limits only count while config features.unlimited_products is off.
            'productLimitsOn' => ! config('features.unlimited_products', true),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $base = Str::slug($data['name']) ?: 'plan';
        $slug = $base;
        for ($i = 2; ServiceTier::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        ServiceTier::query()->create(['features' => [], ...$data, 'slug' => $slug]);

        return back()->with('success', "Plan \"{$data['name']}\" added.");
    }

    public function update(Request $request, ServiceTier $serviceTier): RedirectResponse
    {
        // The slug stays: config (the Basic tier's bundled QR) is keyed by it.
        $serviceTier->update($this->validated($request));

        return back()->with('success', "Plan \"{$serviceTier->name}\" saved.");
    }

    /** The Free plan's limits (organizations without a plan). A blank limit is unlimited. */
    public function updateFree(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ai_monthly_credits' => ['required', 'integer', 'min:0', 'max:1000000'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_products' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'history_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'marketing_bullets' => ['sometimes', 'array'],
            'marketing_bullets.*' => ['nullable', 'string', 'max:200'],
        ]);

        $update = [
            'ai_monthly_credits' => (int) $data['ai_monthly_credits'],
            'max_users' => isset($data['max_users']) ? (int) $data['max_users'] : null,
            'max_products' => isset($data['max_products']) ? (int) $data['max_products'] : null,
            'history_days' => isset($data['history_days']) ? (int) $data['history_days'] : null,
        ];
        if (isset($data['marketing_bullets'])) {
            $update['marketing_bullets'] = self::cleanBullets($data['marketing_bullets']);
        }

        FreePlan::update($update);

        return back()->with('success', 'Free plan saved.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            // Left out, a plan keeps what it includes.
            'features' => ['sometimes', 'array'],
            'features.*' => ['string', 'distinct', Rule::in(Domain::PLAN_FEATURES)],
            'name' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'numeric', 'min:0', 'max:1000000', 'decimal:0,2'],
            'ai_monthly_credits' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'max_products' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['required', 'boolean'],
            'shown_on_billing' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
            'marketing_bullets' => ['sometimes', 'array'],
            'marketing_bullets.*' => ['nullable', 'string', 'max:200'],
        ]);

        if (isset($data['features'])) {
            $data['features'] = array_values($data['features']);
        }
        if (isset($data['marketing_bullets'])) {
            $data['marketing_bullets'] = self::cleanBullets($data['marketing_bullets']);
        }

        return $data;
    }

    /** Drops blank/whitespace-only lines a super admin left behind when editing the bullet list. */
    private static function cleanBullets(array $bullets): array
    {
        $trimmed = array_map(fn ($line) => trim((string) $line), $bullets);

        return array_values(array_filter($trimmed, fn ($line) => $line !== ''));
    }
}
