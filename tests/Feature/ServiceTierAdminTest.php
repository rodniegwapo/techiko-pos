<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleBasedAccessControl;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Permission;
use App\Models\ServiceTier;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\SubscriptionPaymentService;
use App\Support\FreePlan;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Super admins set plan prices and limits on the Plans page; a new price counts from the next payment. */
class ServiceTierAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([RoleBasedAccessControl::class, ValidateCsrfToken::class]);
        $this->travelTo('2026-10-15 09:00:00');
    }

    private function tier(array $attributes = []): ServiceTier
    {
        return ServiceTier::query()->create([
            'slug' => 'standard-'.Str::lower(Str::random(4)), 'name' => 'Standard servicing', 'amount' => '999.00',
            'sort_order' => 2, 'is_active' => true, ...$attributes,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['domain' => null, 'is_super_user' => true]);
    }

    private function plan(array $data = []): array
    {
        return [
            'name' => 'Standard servicing', 'amount' => 1099, 'ai_monthly_credits' => 1000, 'max_products' => null, 'max_users' => 10,
            'is_active' => true, 'shown_on_billing' => true, 'sort_order' => 2, ...$data,
        ];
    }

    public function test_a_new_price_counts_from_the_next_payment(): void
    {
        $tier = $this->tier();
        $domain = Domain::query()->create(['name' => 'Plan Org', 'name_slug' => 'plan-org-'.Str::lower(Str::random(6))]);
        $payments = app(SubscriptionPaymentService::class);
        $payments->record($domain, ['service_tier_id' => $tier->id, 'amount' => 999, 'method' => 'bank_transfer', 'paid_on' => '2026-10-15', 'reference_number' => 'R1'], null);

        $this->actingAs($this->superAdmin())->put(route('service-tiers.update', $tier), $this->plan())->assertSessionHasNoErrors();

        $tier->refresh();
        $this->assertEquals(1099, $tier->amount);
        $this->assertSame([1000, null, 10], [$tier->ai_monthly_credits, $tier->max_products, $tier->max_users]);
        $this->assertStringStartsWith('standard-', $tier->slug, 'the slug never changes');
        $this->assertEquals(1099, $payments->nextPayment($domain->fresh())['amount']);
        $this->assertEquals(999, SubscriptionPayment::query()->sole()->amount, 'recorded payments keep their amounts');
    }

    public function test_a_plan_is_added_with_a_unique_slug(): void
    {
        $this->tier(['slug' => 'pro-servicing']);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('service-tiers.store'), $this->plan(['name' => 'Pro servicing', 'amount' => 1499.5]))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('service-tiers.store'), $this->plan(['amount' => -1]))->assertSessionHasErrors('amount');
        $this->actingAs($admin)->post(route('service-tiers.store'), $this->plan(['name' => '']))->assertSessionHasErrors('name');

        $added = ServiceTier::query()->where('name', 'Pro servicing')->sole();
        $this->assertSame('pro-servicing-2', $added->slug);
        $this->assertEquals(1499.5, $added->amount);
    }

    public function test_a_plan_hidden_from_billing_is_left_off_the_billing_pages(): void
    {
        $shown = $this->tier(['name' => 'Basic servicing']);
        $hidden = $this->tier(['name' => 'Premium servicing', 'shown_on_billing' => false]);
        $this->assertTrue(ServiceTier::isHiddenFromBilling($hidden));
        $this->assertTrue(ServiceTier::isHiddenFromBilling($hidden->slug));
        $this->assertFalse(ServiceTier::isHiddenFromBilling($shown));

        $domain = Domain::query()->create(['name' => 'Bill Org', 'name_slug' => 'bill-org-'.Str::lower(Str::random(6)), 'locked_at' => now()]);
        $admin = User::factory()->create(['domain' => $domain->name_slug, 'is_super_user' => false]);
        $admin->givePermissionTo(Permission::query()->firstOrCreate(['route_name' => 'billing.servicing.index', 'guard_name' => 'web'], ['name' => 'Servicing']));
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($admin->fresh())->get(route('domains.subscription-on-hold', $domain))->assertInertia(fn (Assert $page) => $page
            ->has('tiers', 1)
            ->where('tiers.0.id', $shown->id)
            ->etc());

        $domain->update(['locked_at' => null]);
        $this->actingAs($admin->fresh())->get(route('domains.billing.servicing.index', $domain))->assertInertia(fn (Assert $page) => $page
            ->has('tiers', 1)
            ->where('tiers.0.id', $shown->id)
            ->etc());
    }

    public function test_the_plans_page_lists_plans_with_how_many_organizations_use_them(): void
    {
        $tier = $this->tier();
        Domain::query()->create(['name' => 'On Plan', 'name_slug' => 'on-plan-'.Str::lower(Str::random(6)), 'current_service_tier_id' => $tier->id]);

        $this->actingAs($this->superAdmin())->get(route('service-tiers.index'))->assertInertia(fn (Assert $page) => $page
            ->component('Plans/Index')
            ->where('tiers.0.id', $tier->id)
            ->where('tiers.0.organizations', 1)
            ->etc());
    }

    public function test_a_plans_marketing_bullets_are_saved_trimmed_and_shown_on_billing(): void
    {
        $tier = $this->tier(['shown_on_billing' => true]);
        $admin = $this->superAdmin();

        $this->actingAs($admin)
            ->put(route('service-tiers.update', $tier), $this->plan(['marketing_bullets' => ['First bullet', '  ', 'Second bullet  ', '']]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['First bullet', 'Second bullet'], $tier->fresh()->marketing_bullets);

        $this->actingAs($admin)->get(route('service-tiers.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tiers.0.marketing_bullets', ['First bullet', 'Second bullet'])
            ->etc());

        $domain = Domain::query()->create(['name' => 'Bullet Org', 'name_slug' => 'bullet-org-'.Str::lower(Str::random(6)), 'current_service_tier_id' => $tier->id]);
        $billingAdmin = User::factory()->create(['domain' => $domain->name_slug, 'is_super_user' => false]);
        $billingAdmin->givePermissionTo(Permission::query()->firstOrCreate(['route_name' => 'billing.servicing.index', 'guard_name' => 'web'], ['name' => 'Servicing']));
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($billingAdmin->fresh())->get(route('domains.billing.servicing.index', $domain))->assertInertia(fn (Assert $page) => $page
            ->where('tiers.0.marketing_features', ['First bullet', 'Second bullet'])
            ->etc());
    }

    public function test_the_free_plans_marketing_bullets_are_saved_and_shown_on_billing(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->put(route('service-tiers.free.update'), [
            'ai_monthly_credits' => 30, 'max_users' => null, 'max_products' => null, 'history_days' => null,
            'marketing_bullets' => ['Free bullet one', ' ', 'Free bullet two'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Free bullet one', 'Free bullet two'], FreePlan::marketingBullets());

        $domain = Domain::query()->create(['name' => 'Free Org', 'name_slug' => 'free-org-'.Str::lower(Str::random(6))]);
        $billingAdmin = User::factory()->create(['domain' => $domain->name_slug, 'is_super_user' => false]);
        $billingAdmin->givePermissionTo(Permission::query()->firstOrCreate(['route_name' => 'billing.servicing.index', 'guard_name' => 'web'], ['name' => 'Servicing']));
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($billingAdmin->fresh())->get(route('domains.billing.servicing.index', $domain))->assertInertia(fn (Assert $page) => $page
            ->where('freeTier.marketing_features', ['Free bullet one', 'Free bullet two', FreePlan::limitsSummary()])
            ->etc());
    }

    public function test_only_super_admins_manage_plans(): void
    {
        $tier = $this->tier();
        $staff = User::factory()->create(['domain' => 'some-org', 'is_super_user' => false]);

        // check.super.user sends everyone else away.
        $this->actingAs($staff)->get(route('service-tiers.index'))->assertRedirect();
        $this->actingAs($staff)->post(route('service-tiers.store'), $this->plan())->assertRedirect();
        $this->actingAs($staff)->put(route('service-tiers.update', $tier), $this->plan())->assertRedirect();
        $this->actingAs($staff)->put(route('service-tiers.free.update'), ['ai_monthly_credits' => 999])->assertRedirect();
        $this->assertEquals(999, $tier->fresh()->amount);
        $this->assertSame(1, ServiceTier::query()->count());
        $this->assertSame(FreePlan::defaults(), FreePlan::all());
    }

    public function test_plans_are_filtered_by_name_status_and_billing(): void
    {
        $standard = $this->tier(['name' => 'Standard servicing']);
        $premium = $this->tier(['name' => 'Premium servicing', 'slug' => 'premium-x', 'shown_on_billing' => false, 'sort_order' => 3]);
        $old = $this->tier(['name' => 'Old servicing', 'slug' => 'old-x', 'is_active' => false, 'sort_order' => 4]);
        $admin = $this->superAdmin();
        $ids = fn (array $query) => collect($this->actingAs($admin)->get(route('service-tiers.index', $query))
            ->viewData('page')['props']['tiers'])->pluck('id')->all();
        $freeShown = fn (array $query) => $this->actingAs($admin)->get(route('service-tiers.index', $query))
            ->viewData('page')['props']['freePlan']['matches_filters'];

        $this->assertSame([$standard->id, $premium->id, $old->id], $ids([]));
        $this->assertSame([$premium->id], $ids(['search' => 'prem']));
        $this->assertSame([$old->id], $ids(['status' => 'off']));
        $this->assertSame([$standard->id, $premium->id], $ids(['status' => 'active']));
        $this->assertSame([$premium->id], $ids(['billing' => 'hidden']));
        $this->assertSame([], $ids(['search' => 'free']));

        // Free is always on and on the billing page, and found by its name.
        $this->assertTrue($freeShown([]));
        $this->assertTrue($freeShown(['search' => 'fre', 'status' => 'active', 'billing' => 'shown']));
        $this->assertFalse($freeShown(['status' => 'off']));
        $this->assertFalse($freeShown(['billing' => 'hidden']));
        $this->assertFalse($freeShown(['search' => 'prem']));

        $this->actingAs($admin)->get(route('service-tiers.index', ['status' => 'maybe']))->assertSessionHasErrors('status');
    }

    public function test_the_free_plan_is_listed_with_its_organizations_and_saved(): void
    {
        $tier = $this->tier();
        Domain::query()->create(['name' => 'On Plan', 'name_slug' => 'on-plan-'.Str::lower(Str::random(6)), 'current_service_tier_id' => $tier->id]);
        Domain::query()->create(['name' => 'No Plan', 'name_slug' => 'no-plan-'.Str::lower(Str::random(6))]);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('service-tiers.index'))->assertInertia(fn (Assert $page) => $page
            ->where('freePlan.organizations', 1)
            ->where('freePlan.max_users', 2)
            ->where('freePlan.history_days', 31)
            ->where('tiers.0.history_days', 31)
            ->etc());

        $this->actingAs($admin)
            ->put(route('service-tiers.free.update'), ['ai_monthly_credits' => 50, 'max_users' => 3, 'max_products' => null, 'history_days' => null])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertSame([
            'ai_monthly_credits' => 50, 'max_users' => 3, 'max_products' => null, 'history_days' => null,
            'marketing_bullets' => FreePlan::defaults()['marketing_bullets'],
        ], FreePlan::all());

        $this->actingAs($admin)->put(route('service-tiers.free.update'), ['ai_monthly_credits' => null, 'max_users' => 0, 'history_days' => 4000])
            ->assertSessionHasErrors(['ai_monthly_credits', 'max_users', 'history_days']);
        $this->assertSame(50, FreePlan::aiCredits(), 'a rejected save changes nothing');
    }

    public function test_the_free_plans_limits_summary_bullet_tracks_real_limits_on_billing(): void
    {
        $this->assertSame('1 location, 2 users, last 31 days of sales history', FreePlan::limitsSummary());

        $this->actingAs($this->superAdmin())
            ->put(route('service-tiers.free.update'), ['ai_monthly_credits' => 30, 'max_users' => 2, 'max_products' => null, 'history_days' => 7])
            ->assertSessionHasNoErrors();

        $this->assertSame('1 location, 2 users, last 7 days of sales history', FreePlan::limitsSummary());

        $domain = Domain::query()->create(['name' => 'Summary Org', 'name_slug' => 'summary-org-'.Str::lower(Str::random(6))]);
        $billingAdmin = User::factory()->create(['domain' => $domain->name_slug, 'is_super_user' => false]);
        $billingAdmin->givePermissionTo(Permission::query()->firstOrCreate(['route_name' => 'billing.servicing.index', 'guard_name' => 'web'], ['name' => 'Servicing']));
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($billingAdmin->fresh())->get(route('domains.billing.servicing.index', $domain))->assertInertia(fn (Assert $page) => $page
            ->where('freeTier.marketing_features', fn ($bullets) => collect($bullets)->last() === '1 location, 2 users, last 7 days of sales history')
            ->etc());
    }

    public function test_a_stale_saved_limits_bullet_is_dropped_in_favor_of_the_live_summary(): void
    {
        AppSetting::put(FreePlan::SETTING, [
            'ai_monthly_credits' => 30, 'max_users' => 2, 'max_products' => null, 'history_days' => 31,
            'marketing_bullets' => ['AI assistant for your staff', '1 location, 2 users, last 31 days of sales history'],
        ]);

        $this->assertSame(['AI assistant for your staff'], FreePlan::marketingBullets());
        $this->assertSame('1 location, 2 users, last 31 days of sales history', FreePlan::limitsSummary());
    }
}
