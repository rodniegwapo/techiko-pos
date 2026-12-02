<?php

namespace Tests\Feature;

use App\Ai\Agents\FinanceExplainer;
use App\Http\Middleware\RoleBasedAccessControl;
use App\Http\Middleware\UserPermissionCheckMiddleware;
use App\Models\CashOnHandMovement;
use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\Permission;
use App\Models\RegisterShift;
use App\Models\User;
use App\Models\WalletCashMovement;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Ai\Prompts\AgentPrompt;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * "Explain" on Where money is, Cash in & out, Shifts & counts and Cash on hand: the AI gets the
 * page's own figures (with who did what), only for pages the user may open, never short or over
 * for someone who counts blind.
 */
class WalletExplainTest extends TestCase
{
    use RefreshDatabase;

    private Domain $domain;

    private InventoryLocation $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([UserPermissionCheckMiddleware::class, RoleBasedAccessControl::class, ValidateCsrfToken::class]);
        config([
            'services.finance_ai.provider' => 'gemini',
            'ai.providers.gemini.key' => 'test-key',
            'ai_billing.free_monthly_credits' => 20,
            'cache.default' => 'array',
        ]);
        $this->domain = Domain::query()->create(['name' => 'Explain Org', 'name_slug' => 'explain-org-'.Str::lower(Str::random(6))]);
        $this->store = InventoryLocation::query()->create([
            'domain' => $this->domain->name_slug, 'name' => 'Main', 'code' => Str::upper(Str::random(8)),
            'type' => 'store', 'is_active' => true, 'is_default' => true,
        ]);
    }

    private function user(string $role, int $level, string $name, array $routes = []): User
    {
        $r = Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $r->forceFill(['level' => $level])->save();
        $user = User::factory()->create(['name' => $name, 'domain' => $this->domain->name_slug, 'is_super_user' => false, 'location_id' => $this->store->id]);
        $user->assignRole($r);
        foreach ($routes as $route) {
            $user->givePermissionTo(Permission::query()->firstOrCreate(
                ['route_name' => $route, 'guard_name' => 'web'],
                ['name' => 'Test '.$route.' '.Str::uuid()],
            ));
        }
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return $user->fresh();
    }

    private function line(User $by, string $kind, string $direction, float $amount, ?PaymentCardType $channel = null, ?string $notes = null): void
    {
        WalletCashMovement::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'payment_card_type_id' => $channel?->id,
            'kind' => $kind, 'direction' => $direction, 'amount' => $amount, 'movement_date' => now()->toDateString(),
            'user_id' => $by->id, 'notes' => $notes,
        ]);
    }

    private function explain(User $who, array $payload)
    {
        return $this->actingAs($who)->postJson(route('domains.wallet.explain', ['domain' => $this->domain->name_slug]), $payload + ['location_id' => $this->store->id]);
    }

    public function test_where_money_is_says_why_a_balance_is_what_it_is_and_who_moved_it(): void
    {
        FinanceExplainer::fake(['GCash is at ₱700 because Ana moved ₱300 out.']);
        $ana = $this->user('cashier', 4, 'Ana Cruz');
        $boss = $this->user('manager', 3, 'Boss', ['wallet-cash-ledger.index']);
        $gcash = PaymentCardType::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'name' => 'GCash', 'kind' => 'ewallet', 'is_active' => true, 'sort_order' => 0,
        ]);
        $this->line($boss, 'adjustment', 'in', 1000, $gcash, 'Set to the app balance');
        $this->line($ana, 'ewallet_transfer_out', 'out', 300, $gcash, 'Paid the supplier');

        $this->explain($boss, ['page' => 'balances'])->assertOk()->assertJsonPath('text', 'GCash is at ₱700 because Ana moved ₱300 out.');

        FinanceExplainer::assertPrompted(fn (AgentPrompt $p) => $p->contains('"name": "GCash"')
            && $p->contains('"last_correction"') && $p->contains('Set to the app balance')
            && $p->contains('Moved out of channel') && $p->contains('"by": "Ana Cruz"') && $p->contains('Paid the supplier'));
    }

    public function test_cash_in_and_out_lists_who_added_the_lines_and_hides_count_differences_from_a_blind_counter(): void
    {
        FinanceExplainer::fake(['One.', 'Two.']);
        $ana = $this->user('cashier', 4, 'Ana Cruz', ['wallet-cash-ledger.index']);
        $boss = $this->user('manager', 3, 'Boss', ['wallet-cash-ledger.index']);
        $this->line($boss, 'owner_draw', 'out', 2500);
        $this->line($boss, 'adjustment', 'out', 40, null, 'AUTO_CC_COUNTED_VARIANCE');

        $this->explain($boss, ['page' => 'cash_in_out'])->assertOk();
        FinanceExplainer::assertPrompted(fn (AgentPrompt $p) => $p->contains('Owner took cash') && $p->contains('"person": "Boss"')
            && $p->contains('Count difference'));

        // The cashier counts blind: the line that books a count's difference is left out.
        $this->explain($ana, ['page' => 'cash_in_out'])->assertOk();
        FinanceExplainer::assertPrompted(fn (AgentPrompt $p) => $p->contains('"can_see_short_or_over": false')
            && $p->contains('Owner took cash') && ! $p->contains('Count difference'));
    }

    public function test_counts_tell_a_manager_who_was_off_but_never_a_blind_counter(): void
    {
        FinanceExplainer::fake(['One.', 'Two.']);
        $ana = $this->user('cashier', 4, 'Ana Cruz', ['register-shifts.index']);
        $boss = $this->user('manager', 3, 'Boss', ['register-shifts.index']);
        RegisterShift::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'user_id' => $ana->id,
            'business_date' => now()->toDateString(), 'status' => RegisterShift::NEEDS_REVIEW,
            'opening_cash' => 100, 'expected_cash' => 100, 'counted_cash' => 90, 'variance' => -10,
            'opened_at' => now()->subHours(8), 'closed_at' => now(),
        ]);

        $this->explain($boss, ['page' => 'counts', 'status' => 'all'])->assertOk();
        FinanceExplainer::assertPrompted(fn (AgentPrompt $p) => $p->contains('"can_see_short_or_over": true')
            && $p->contains('"difference": -10') && $p->contains('"short_count": 1') && $p->contains('"cashier": "Ana Cruz"'));

        $this->explain($ana, ['page' => 'counts', 'status' => 'all'])->assertOk();
        FinanceExplainer::assertPrompted(fn (AgentPrompt $p) => $p->contains('"can_see_short_or_over": false')
            && $p->contains('"counted_cash": 90') && ! $p->contains('"difference"') && ! $p->contains('short_count') && ! $p->contains('"expected_cash"'));
    }

    public function test_cash_on_hand_says_where_it_came_from_for_those_who_may_open_it(): void
    {
        FinanceExplainer::fake(['Collected ₱5,000 from Main.']);
        $owner = $this->user('admin', 2, 'Owner', ['cash-on-hand.index']);
        $ana = $this->user('cashier', 4, 'Ana Cruz', ['wallet-cash-ledger.index']);
        CashOnHandMovement::query()->create([
            'domain' => $this->domain->name_slug, 'direction' => 'in', 'amount' => 5000, 'kind' => CashOnHandMovement::COLLECTED,
            'location_id' => $this->store->id, 'movement_date' => now()->toDateString(), 'notes' => 'From Main', 'user_id' => $owner->id,
        ]);

        $this->explain($ana, ['page' => 'cash_on_hand'])->assertForbidden();
        $this->explain($owner, ['page' => 'cash_on_hand'])->assertOk()->assertJsonPath('text', 'Collected ₱5,000 from Main.');
        FinanceExplainer::assertPrompted(fn (AgentPrompt $p) => $p->contains('"balance_now"') && $p->contains('"kind": "collected"')
            && $p->contains('"store": "Main"') && $p->contains('"by": "Owner"'));
    }

    public function test_only_the_views_the_user_may_open_and_answers_are_cached(): void
    {
        FinanceExplainer::fake(['Once.'])->preventStrayPrompts();
        $ana = $this->user('cashier', 4, 'Ana Cruz', ['wallet-cash-ledger.index']);
        $boss = $this->user('manager', 3, 'Boss', ['wallet-cash-ledger.index']);
        $nobody = $this->user('cashier', 4, 'No Ledger');

        $this->explain($nobody, ['page' => 'balances'])->assertForbidden();
        // Every place's money is for managers; every store side by side, for owners and admins.
        $this->explain($ana, ['page' => 'cash_in_out', 'view' => 'all'])->assertForbidden();
        $this->explain($boss, ['page' => 'balances', 'tab' => 'stores'])->assertForbidden();

        $first = $this->explain($boss, ['page' => 'balances'])->assertOk()->assertJsonPath('cached', false)->json('credits_remaining');
        $this->explain($boss, ['page' => 'balances'])->assertOk()->assertJsonPath('cached', true)->assertJsonPath('credits_remaining', $first);
        FinanceExplainer::assertPromptedTimes(1);

        config(['ai.providers.gemini.key' => null]);
        $this->explain($boss, ['page' => 'cash_on_hand'])->assertForbidden();
        $this->explain($boss, ['page' => 'balances'])->assertStatus(503);
    }
}
