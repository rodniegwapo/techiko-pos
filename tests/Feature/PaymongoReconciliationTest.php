<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\PaymongoCheckout;
use App\Models\ServiceTier;
use App\Services\PayMongo\PayMongoHttpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The scheduled safety net behind the PayMongo webhook: re-checks pending checkouts once their QR
 * has expired, in case the webhook never arrived, and expires the ones that never got paid.
 * PayMongo is always faked here (the environment's key may be live).
 */
class PaymongoReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $paymongo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-15 09:00:00');
        config(['paymongo.secret_key' => 'sk_test_fake']);
        $this->paymongo = Mockery::mock(PayMongoHttpClient::class);
        $this->app->instance(PayMongoHttpClient::class, $this->paymongo);
    }

    private function domain(): Domain
    {
        return Domain::query()->create(['name' => 'Reconcile Org', 'name_slug' => 'reconcile-org-'.Str::lower(Str::random(8))]);
    }

    private function tier(): ServiceTier
    {
        return ServiceTier::query()->create([
            'slug' => 'premium-'.Str::lower(Str::random(4)), 'name' => 'Premium servicing', 'amount' => '1999.00', 'sort_order' => 1, 'is_active' => true,
        ]);
    }

    private function checkout(Domain $domain, ServiceTier $tier, string $intentId, int $amountCentavos, $expiresAt): PaymongoCheckout
    {
        return PaymongoCheckout::query()->create([
            'payment_intent_id' => $intentId,
            'domain' => $domain->name_slug,
            'service_tier_id' => $tier->id,
            'amount_centavos' => $amountCentavos,
            'months' => 1,
            'status' => PaymongoCheckout::STATUS_PENDING,
            'expires_at' => $expiresAt,
        ]);
    }

    public function test_a_stale_checkout_paymongo_now_confirms_is_fulfilled(): void
    {
        $domain = $this->domain();
        $tier = $this->tier();
        $checkout = $this->checkout($domain, $tier, 'pi_reconcile_paid', 199900, now()->subMinutes(5));

        $this->paymongo->shouldReceive('get')->with('payment_intents/pi_reconcile_paid')->once()
            ->andReturn(['data' => ['attributes' => ['status' => 'succeeded', 'amount' => 199900]]]);

        $this->artisan('paymongo:reconcile-checkouts')->assertExitCode(0);

        $this->assertSame(PaymongoCheckout::STATUS_PAID, $checkout->fresh()->status);
        $this->assertSame($tier->id, $domain->fresh()->current_service_tier_id);
    }

    public function test_a_checkout_still_unpaid_past_the_grace_window_is_expired(): void
    {
        $domain = $this->domain();
        $tier = $this->tier();
        $checkout = $this->checkout($domain, $tier, 'pi_reconcile_expire', 99900, now()->subMinutes(90));

        $this->paymongo->shouldReceive('get')->with('payment_intents/pi_reconcile_expire')->once()
            ->andReturn(['data' => ['attributes' => ['status' => 'awaiting_payment_method', 'amount' => 99900]]]);

        $this->artisan('paymongo:reconcile-checkouts')->assertExitCode(0);

        $fresh = $checkout->fresh();
        $this->assertSame(PaymongoCheckout::STATUS_EXPIRED, $fresh->status);
        $this->assertNotNull($fresh->failure_reason);
        $this->assertNull($domain->fresh()->current_service_tier_id);
    }

    public function test_a_checkout_past_expiry_but_within_grace_is_left_pending(): void
    {
        $domain = $this->domain();
        $tier = $this->tier();
        $checkout = $this->checkout($domain, $tier, 'pi_reconcile_grace', 49900, now()->subMinutes(10));

        $this->paymongo->shouldReceive('get')->with('payment_intents/pi_reconcile_grace')->once()
            ->andReturn(['data' => ['attributes' => ['status' => 'awaiting_payment_method', 'amount' => 49900]]]);

        $this->artisan('paymongo:reconcile-checkouts')->assertExitCode(0);

        $this->assertSame(PaymongoCheckout::STATUS_PENDING, $checkout->fresh()->status);
    }

    public function test_a_checkout_not_yet_expired_is_left_untouched(): void
    {
        $domain = $this->domain();
        $tier = $this->tier();
        $checkout = $this->checkout($domain, $tier, 'pi_reconcile_future', 29900, now()->addMinutes(10));

        // No PayMongo call is expected for this one: it isn't due yet. Mockery fails the test if the
        // command calls the client anyway, since no expectation is set for this intent id.
        $this->artisan('paymongo:reconcile-checkouts')->assertExitCode(0);

        $this->assertSame(PaymongoCheckout::STATUS_PENDING, $checkout->fresh()->status);
    }

    public function test_without_a_paymongo_key_the_command_exits_without_calling_paymongo(): void
    {
        config(['paymongo.secret_key' => '']);
        $domain = $this->domain();
        $tier = $this->tier();
        $checkout = $this->checkout($domain, $tier, 'pi_reconcile_unconfigured', 19900, now()->subMinutes(90));

        // No PayMongo call is expected: the command should short-circuit before touching the client.
        $this->artisan('paymongo:reconcile-checkouts')->assertExitCode(0);

        $this->assertSame(PaymongoCheckout::STATUS_PENDING, $checkout->fresh()->status);
    }
}
