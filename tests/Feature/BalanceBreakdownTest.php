<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleBasedAccessControl;
use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\Permission;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Models\WalletCashMovement;
use App\Models\WalletCashReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Where money is: "Where does this come from?" on each balance. The parts add up to the very
 * figure the page shows, and the lines behind them say who added each.
 */
class BalanceBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private Domain $domain;

    private InventoryLocation $store;

    private User $boss;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([RoleBasedAccessControl::class]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->domain = Domain::query()->create(['name' => 'Breakdown Org', 'name_slug' => 'breakdown-org-'.Str::lower(Str::random(6))]);
        $this->store = $this->store('Main Store');
        $this->boss = $this->user('Boss', ['wallet-cash-ledger.index']);
        $this->ana = $this->user('Ana', []);
    }

    private function store(string $name): InventoryLocation
    {
        return InventoryLocation::query()->create([
            'domain' => $this->domain->name_slug, 'name' => $name, 'code' => Str::upper(Str::random(8)),
            'type' => 'store', 'is_active' => true, 'is_default' => $name === 'Main Store',
        ]);
    }

    /** @param  list<string>  $permissions */
    private function user(string $name, array $permissions): User
    {
        $user = User::factory()->create(['name' => $name, 'domain' => $this->domain->name_slug, 'is_super_user' => false, 'location_id' => $this->store->id]);
        foreach ($permissions as $routeName) {
            $user->givePermissionTo(Permission::query()->firstOrCreate(
                ['route_name' => $routeName, 'guard_name' => 'web'],
                ['name' => 'Test '.$routeName.' '.Str::uuid()],
            ));
        }
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return $user->fresh();
    }

    private function channel(string $name, string $kind, ?InventoryLocation $store = null): PaymentCardType
    {
        return PaymentCardType::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => ($store ?? $this->store)->id,
            'name' => $name, 'kind' => $kind, 'is_active' => true, 'sort_order' => 0,
        ]);
    }

    private function line(User $by, string $kind, string $direction, float $amount, ?PaymentCardType $channel = null, ?string $notes = null): void
    {
        WalletCashMovement::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'payment_card_type_id' => $channel?->id,
            'direction' => $direction, 'amount' => $amount, 'kind' => $kind, 'notes' => $notes,
            'movement_date' => today()->toDateString(), 'user_id' => $by->id,
        ]);
    }

    private function sale(User $by, string $method, float $total, ?PaymentCardType $channel = null): Sale
    {
        return Sale::query()->create([
            'domain' => $this->domain->name_slug, 'user_id' => $by->id, 'location_id' => $this->store->id,
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)), 'payment_method' => $method,
            'payment_card_type_id' => $channel?->id, 'payment_status' => 'paid',
            'total_amount' => $total, 'discount_amount' => 0, 'tax_amount' => 0, 'grand_total' => $total,
            'transaction_date' => now(),
        ]);
    }

    private function breakdown(User $user, string $place)
    {
        return $this->actingAs($user)->getJson(route('domains.wallet.balances.breakdown', ['domain' => $this->domain->name_slug, 'place' => $place]));
    }

    /** The balances Where money is shows, by place key. */
    private function pageBalances(): array
    {
        $balances = [];
        $this->actingAs($this->boss)->get(route('domains.wallet.balances', ['domain' => $this->domain->name_slug]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$balances) {
                $props = $page->toArray()['props'];
                $balances['drawer'] = (float) $props['drawerExpected'];
                foreach ($props['channelBalances'] as $c) {
                    $balances['channel:'.$c['id']] = (float) $c['balance'];
                }
            });

        return $balances;
    }

    private function sumOfSteps(array $json): float
    {
        return round(collect($json['steps'])->sum(fn ($s) => $s['sign'] * $s['amount']), 2);
    }

    public function test_the_drawer_parts_add_up_to_expected_and_say_who_added_each_line(): void
    {
        WalletCashReconciliation::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'business_date' => today()->toDateString(), 'opening_cash' => 1000,
        ]);
        $this->sale($this->ana, 'cash', 350);
        $split = $this->sale($this->ana, 'split', 300);
        SalePayment::query()->create(['sale_id' => $split->id, 'method' => 'cash', 'amount' => 100]);
        SalePayment::query()->create(['sale_id' => $split->id, 'method' => 'card', 'amount' => 200]);
        $this->line($this->boss, 'cash_sale_topup', 'in', 200, null, 'Change for the day');
        $this->line($this->boss, 'owner_draw', 'out', 150);
        $this->line($this->ana, 'expense', 'out', 80, null, 'Ice');

        $json = $this->breakdown($this->boss, 'drawer')->assertOk()->json();

        $this->assertSame(1420.0, (float) $json['balance']); // 1000 + 450 + 200 − 150 − 80
        $this->assertSame($this->pageBalances()['drawer'], (float) $json['balance']);
        $this->assertSame((float) $json['balance'], $this->sumOfSteps($json));

        $steps = collect($json['steps'])->keyBy('key');
        $this->assertEquals(450, $steps['cash_sales']['amount']);
        $this->assertSame([['name' => 'Ana', 'count' => 2, 'amount' => 450]], array_map(fn ($c) => [...$c, 'amount' => (int) $c['amount']], $steps['cash_sales']['by_cashier']));
        $this->assertSame('Boss', $steps['cash_in']['lines'][0]['by']);
        $this->assertSame('Change for the day', $steps['cash_in']['lines'][0]['note']);
        $this->assertSame('Owner took cash', $steps['cash_out']['lines'][0]['what']);
        $this->assertSame('Ana', $steps['expenses']['lines'][0]['by']);
    }

    public function test_a_channel_adds_its_lines_and_card_sales_up_to_its_balance(): void
    {
        $gcash = $this->channel('GCash', 'ewallet');
        $terminal = $this->channel('BDO Terminal', 'card');
        $this->line($this->boss, 'adjustment', 'in', 1000, $gcash, 'Set to the app balance');
        $this->line($this->ana, 'sale_payment', 'in', 250, $gcash);
        $this->line($this->ana, 'ewallet_transfer_out', 'out', 300, $gcash, 'Paid the supplier');
        $this->sale($this->ana, 'card', 500, $terminal);
        $split = $this->sale($this->ana, 'split', 300);
        SalePayment::query()->create(['sale_id' => $split->id, 'method' => 'card', 'amount' => 200, 'payment_card_type_id' => $terminal->id]);
        SalePayment::query()->create(['sale_id' => $split->id, 'method' => 'cash', 'amount' => 100]);

        $page = $this->pageBalances();

        $g = $this->breakdown($this->boss, 'channel:'.$gcash->id)->assertOk()->json();
        $this->assertSame(950.0, (float) $g['balance']);
        $this->assertSame($page['channel:'.$gcash->id], (float) $g['balance']);
        $this->assertSame((float) $g['balance'], $this->sumOfSteps($g));
        $this->assertSame('Boss', $g['last_correction']['by']);
        $this->assertSame('Set to the app balance', $g['last_correction']['note']);
        $this->assertContains('Ana', array_column($g['recent'], 'by'));

        $t = $this->breakdown($this->boss, 'channel:'.$terminal->id)->assertOk()->json();
        $this->assertSame(700.0, (float) $t['balance']);
        $this->assertSame($page['channel:'.$terminal->id], (float) $t['balance']);
        $this->assertSame((float) $t['balance'], $this->sumOfSteps($t));
        $this->assertEqualsCanonicalizing(['card_bank_sales', 'split_parts'], array_column($t['steps'], 'key'));
        $this->assertCount(2, $t['recent']);
    }

    public function test_only_this_stores_channels_and_only_those_who_see_the_balances(): void
    {
        $elsewhere = $this->channel('Other GCash', 'ewallet', $this->store('Branch'));
        $this->breakdown($this->boss, 'channel:'.$elsewhere->id)->assertNotFound();
        $this->breakdown($this->boss, 'somewhere')->assertUnprocessable();

        $this->breakdown($this->ana, 'drawer')->assertForbidden();
        $channelsOnly = $this->user('Clerk', ['payment-card-types.index']);
        $this->breakdown($channelsOnly, 'drawer')->assertForbidden();
    }
}
