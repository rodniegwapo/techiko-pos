<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleBasedAccessControl;
use App\Http\Middleware\UserPermissionCheckMiddleware;
use App\Models\CreditTransaction;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\User;
use App\Models\WalletCashMovement;
use App\Models\WalletCashReconciliation;
use App\Support\Wallet\ChannelBalances;
use App\Support\Wallet\MoneyTimeline;
use App\Support\Wallet\WalletCashDailyExpected;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A credit (utang) payment taken in cash goes into the store's drawer: a credit_payment cash-in on
 * its wallet ledger, so the expected drawer cash includes it. Paid by GCash, card or bank: the same
 * line on the store's channel of that kind, so its balance on Where money is goes up. A store with
 * no such channel only records the store.
 */
class CreditPaymentWalletTest extends TestCase
{
    use RefreshDatabase;

    private Domain $domain;

    private InventoryLocation $store;

    private User $user;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([UserPermissionCheckMiddleware::class, RoleBasedAccessControl::class, ValidateCsrfToken::class]);

        $this->domain = Domain::query()->create(['name' => 'Utang Org', 'name_slug' => 'utang-org-'.Str::lower(Str::random(8))]);
        $this->store = InventoryLocation::query()->create([
            'domain' => $this->domain->name_slug, 'name' => 'Main', 'code' => Str::upper(Str::random(8)),
            'type' => 'store', 'is_active' => true, 'is_default' => true,
        ]);
        $this->user = User::factory()->create(['domain' => $this->domain->name_slug, 'is_super_user' => true, 'location_id' => $this->store->id]);
        $this->customer = Customer::query()->create([
            'domain' => $this->domain->name_slug, 'name' => 'Juan Dela Cruz',
            'email' => 'juan-'.Str::lower(Str::random(6)).'@example.test',
            'credit_enabled' => true, 'credit_limit' => 10000, 'credit_balance' => 0, 'credit_terms_days' => 30,
            'tier' => 'bronze', 'loyalty_points' => 0, 'lifetime_spent' => 0,
        ]);
        // ₱1,000 owed.
        $this->send(['transaction_type' => 'credit', 'amount' => 1000])->assertOk();
    }

    private function send(array $body)
    {
        return $this->actingAs($this->user)->postJson(
            route('domains.credits.transactions.store', ['domain' => $this->domain->name_slug, 'customer' => $this->customer->id]),
            $body,
        );
    }

    private function expectedCash(): float
    {
        return WalletCashDailyExpected::compute($this->domain->name_slug, $this->store->id, today()->toDateString())['expected_cash'];
    }

    public function test_a_cash_payment_goes_into_the_drawer_once(): void
    {
        $this->assertEquals(0, $this->expectedCash());

        $this->send(['transaction_type' => 'payment', 'amount' => 400, 'payment_method' => 'cash'])->assertOk();

        $payment = CreditTransaction::query()->where('transaction_type', 'payment')->sole();
        $this->assertSame($this->store->id, $payment->location_id);
        $line = WalletCashMovement::query()->findOrFail($payment->wallet_cash_movement_id);
        $this->assertSame(['in', 'credit_payment', 400.0, $this->store->id], [$line->direction, $line->kind, $line->amount, (int) $line->location_id]);
        $this->assertEquals(400, $this->expectedCash());

        // All money shows it once: as the drawer line, not again as a credit payment.
        $rows = collect(MoneyTimeline::build(Request::create('/'), $this->domain, $this->store)['rows']->items());
        $this->assertCount(1, $rows);
        $this->assertSame(['ledger', 'drawer', 400.0], [$rows[0]['source'], $rows[0]['where_type'], $rows[0]['amount']]);
    }

    public function test_a_store_with_no_channel_of_that_kind_records_the_store_only(): void
    {
        $this->send(['transaction_type' => 'payment', 'amount' => 300, 'payment_method' => 'e-wallet'])->assertOk();

        $payment = CreditTransaction::query()->where('transaction_type', 'payment')->sole();
        $this->assertSame($this->store->id, $payment->location_id);
        $this->assertNull($payment->wallet_cash_movement_id);
        $this->assertSame(0, WalletCashMovement::query()->count());
        $this->assertEquals(0, $this->expectedCash());

        $rows = collect(MoneyTimeline::build(Request::create('/', 'GET', ['business_wide' => 0]), $this->domain, $this->store)['rows']->items());
        $this->assertSame([['credit_payment', 'ewallet', $this->store->id]], $rows->map(fn ($r) => [$r['source'], $r['where_type'], $r['location_id']])->all());
    }

    private function channel(string $name, string $kind, ?InventoryLocation $at = null): PaymentCardType
    {
        return PaymentCardType::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => ($at ?? $this->store)->id, 'name' => $name,
            'kind' => $kind, 'is_active' => true, 'sort_order' => 0,
        ]);
    }

    public function test_a_gcash_payment_goes_onto_the_stores_gcash_channel(): void
    {
        $gcash = $this->channel('GCash', 'ewallet');

        // The store's only GCash is used without being picked.
        $this->send(['transaction_type' => 'payment', 'amount' => 300, 'payment_method' => 'e-wallet'])->assertOk();

        $payment = CreditTransaction::query()->where('transaction_type', 'payment')->sole();
        $line = WalletCashMovement::query()->findOrFail($payment->wallet_cash_movement_id);
        $this->assertSame(['in', 'credit_payment', 300.0, $this->store->id, $gcash->id], [$line->direction, $line->kind, $line->amount, (int) $line->location_id, (int) $line->payment_card_type_id]);
        $this->assertEquals(300, ChannelBalances::forLocation($this->domain->name_slug, $this->store->id)->firstWhere('id', $gcash->id)['balance']);
        $this->assertEquals(0, $this->expectedCash(), 'the drawer is left alone');
        $this->assertEquals(700, (float) $this->customer->fresh()->credit_balance);

        // Shown once on All money: as the channel line.
        $rows = collect(MoneyTimeline::build(Request::create('/', 'GET', ['business_wide' => 0]), $this->domain, $this->store)['rows']->items());
        $this->assertSame([['ledger', $gcash->id]], $rows->map(fn ($r) => [$r['source'], (int) $r['where_id']])->all());
    }

    public function test_a_card_or_bank_payment_goes_onto_the_channel_picked(): void
    {
        $this->channel('BDO', 'bank');
        $bpi = $this->channel('BPI', 'bank');

        // Two banks at the store: which one must be said.
        $this->send(['transaction_type' => 'payment', 'amount' => 200, 'payment_method' => 'bank'])
            ->assertStatus(422)->assertJsonValidationErrors('payment_card_type_id');
        $this->send(['transaction_type' => 'payment', 'amount' => 200, 'payment_method' => 'bank', 'payment_card_type_id' => $bpi->id])->assertOk();

        $line = WalletCashMovement::query()->sole();
        $this->assertSame($bpi->id, (int) $line->payment_card_type_id);
        $this->assertEquals(800, (float) $this->customer->fresh()->credit_balance);
    }

    public function test_another_stores_or_another_kinds_channel_is_refused(): void
    {
        $branch = InventoryLocation::query()->create([
            'domain' => $this->domain->name_slug, 'name' => 'Branch', 'code' => Str::upper(Str::random(8)),
            'type' => 'store', 'is_active' => true, 'is_default' => false,
        ]);
        $theirs = $this->channel('GCash', 'ewallet', $branch);
        $card = $this->channel('Visa', 'card');

        foreach ([$theirs, $card] as $wrong) {
            $this->send(['transaction_type' => 'payment', 'amount' => 100, 'payment_method' => 'e-wallet', 'payment_card_type_id' => $wrong->id])
                ->assertStatus(422)->assertJsonValidationErrors('payment_card_type_id');
        }
        $this->assertSame(0, CreditTransaction::query()->where('transaction_type', 'payment')->count());
        $this->assertSame(0, WalletCashMovement::query()->count());
    }

    public function test_a_closed_day_refuses_a_gcash_payment_too(): void
    {
        $this->channel('GCash', 'ewallet');
        WalletCashReconciliation::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'business_date' => today()->toDateString(),
            'opening_cash' => 0, 'is_closed' => true,
        ]);

        $this->send(['transaction_type' => 'payment', 'amount' => 300, 'payment_method' => 'e-wallet'])->assertStatus(422);

        $this->assertEquals(1000, (float) $this->customer->fresh()->credit_balance);
        $this->assertSame(0, WalletCashMovement::query()->count());
    }

    public function test_a_closed_shift_refuses_a_cash_payment(): void
    {
        WalletCashReconciliation::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->store->id, 'business_date' => today()->toDateString(),
            'opening_cash' => 0, 'is_closed' => true,
        ]);

        $this->send(['transaction_type' => 'payment', 'amount' => 400, 'payment_method' => 'cash'])->assertStatus(422);

        $this->assertSame(0, CreditTransaction::query()->where('transaction_type', 'payment')->count());
        $this->assertEquals(1000, (float) $this->customer->fresh()->credit_balance);
        $this->assertSame(0, WalletCashMovement::query()->count());
    }
}
