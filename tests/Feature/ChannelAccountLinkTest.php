<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleBasedAccessControl;
use App\Http\Middleware\UserPermissionCheckMiddleware;
use App\Models\Domain;
use App\Models\ExpenseCategory;
use App\Models\Finance\FinancialAccount;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\User;
use App\Models\WalletCashMovement;
use App\Services\ExpenseService;
use App\Services\Finance\FinancialReportService;
use App\Support\Wallet\ChannelBalances;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A store's payment channel says which bank or e-wallet account it pays into: typed new on the
 * channel form, or picked from the business's accounts (BDO at two stores, one "BDO Savings").
 * The account's balance then moves with every line on its channels, at every store.
 */
class ChannelAccountLinkTest extends TestCase
{
    use RefreshDatabase;

    private Domain $domain;

    private InventoryLocation $main;

    private InventoryLocation $branch;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([UserPermissionCheckMiddleware::class, RoleBasedAccessControl::class, ValidateCsrfToken::class]);

        $this->domain = Domain::query()->create([
            'settings' => ['features' => ['finance' => true]],
            'name' => 'Link Org', 'name_slug' => 'link-org-'.Str::lower(Str::random(8)),
        ]);
        $this->main = $this->store('Makati', true);
        $this->branch = $this->store('SM Mall');
        $this->user = User::factory()->create(['domain' => $this->domain->name_slug, 'is_super_user' => true, 'location_id' => $this->main->id]);
    }

    private function store(string $name, bool $default = false): InventoryLocation
    {
        return InventoryLocation::query()->create([
            'domain' => $this->domain->name_slug, 'name' => $name, 'code' => Str::upper(Str::random(8)),
            'type' => 'store', 'is_active' => true, 'is_default' => $default,
        ]);
    }

    private function addChannel(InventoryLocation $at, string $name, string $kind, array $account = [])
    {
        return $this->actingAs($this->user)->postJson(
            route('domains.payment-card-types.store', ['domain' => $this->domain->name_slug]),
            ['name' => $name, 'kind' => $kind, 'location_id' => $at->id, ...$account],
        );
    }

    private function line(PaymentCardType $channel, string $direction, float $amount, string $kind = 'adjustment'): void
    {
        WalletCashMovement::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $channel->location_id, 'payment_card_type_id' => $channel->id,
            'direction' => $direction, 'amount' => $amount, 'kind' => $kind, 'movement_date' => today()->toDateString(),
            'user_id' => $this->user->id, 'notes' => 'test',
        ]);
    }

    public function test_a_channel_creates_its_account_and_another_stores_channel_picks_it(): void
    {
        $this->addChannel($this->main, 'BDO', 'bank', ['new_account' => ['name' => 'BDO Savings', 'account_number' => '0012-4421', 'balance' => 50000]])
            ->assertCreated()
            ->assertJsonPath('data.account.name', 'BDO Savings');

        $account = FinancialAccount::query()->where('domain', $this->domain->name_slug)->sole();
        $this->assertSame('bank', $account->type);
        $this->assertSame('0012-4421', $account->account_number);
        $this->assertEquals(50000, $account->balanceOn(today()->toDateString()), 'its starting balance');

        $this->addChannel($this->branch, 'BDO', 'bank', ['financial_account_id' => $account->id])->assertCreated();
        $this->addChannel($this->branch, 'Visa terminal', 'card', ['financial_account_id' => $account->id])->assertCreated();

        $this->assertSame(3, $account->channels()->count());
        $this->assertEqualsCanonicalizing(
            [$this->main->id, $this->branch->id, $this->branch->id],
            $account->channels()->pluck('location_id')->all(),
        );
    }

    public function test_an_account_of_the_wrong_type_or_another_business_is_refused(): void
    {
        $wallet = FinancialAccount::query()->create(['domain' => $this->domain->name_slug, 'name' => 'GCash Biz', 'type' => 'ewallet', 'is_active' => true]);
        $elsewhere = FinancialAccount::query()->create(['domain' => 'someone-else', 'name' => 'Their BDO', 'type' => 'bank', 'is_active' => true]);

        $this->addChannel($this->main, 'BDO', 'bank', ['financial_account_id' => $wallet->id])
            ->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        $this->addChannel($this->main, 'BDO', 'bank', ['financial_account_id' => $elsewhere->id])
            ->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        $this->addChannel($this->main, 'GCash', 'ewallet', ['new_account' => ['name' => 'GCash Biz']])
            ->assertStatus(422)->assertJsonValidationErrors('new_account.name');

        $this->assertSame(0, PaymentCardType::query()->where('domain', $this->domain->name_slug)->count());
    }

    public function test_the_accounts_balance_moves_with_every_line_on_its_channels_at_both_stores(): void
    {
        $account = FinancialAccount::createWithBalance($this->domain->name_slug, ['name' => 'GCash Biz', 'type' => 'ewallet'], 1000, today()->subDay()->toDateString(), $this->user->id);
        $makati = PaymentCardType::query()->create(['domain' => $this->domain->name_slug, 'location_id' => $this->main->id, 'name' => 'GCash', 'kind' => 'ewallet', 'is_active' => true, 'financial_account_id' => $account->id]);
        $mall = PaymentCardType::query()->create(['domain' => $this->domain->name_slug, 'location_id' => $this->branch->id, 'name' => 'GCash', 'kind' => 'ewallet', 'is_active' => true, 'financial_account_id' => $account->id]);

        $this->line($makati, 'in', 500, 'transfer_in');   // cash moved into GCash at Makati
        $this->line($mall, 'out', 35);                    // "Set actual" at SM Mall (a fee)
        $this->line($mall, 'in', 200, 'sale_payment');    // a GCash sale at SM Mall

        $this->assertEquals(1665, $account->fresh()->balanceOn(today()->toDateString()));

        $channels = ChannelBalances::forLocation($this->domain->name_slug, $this->main->id)->sum('balance')
            + ChannelBalances::forLocation($this->domain->name_slug, $this->branch->id)->sum('balance');
        $this->assertEquals(665, $channels, 'Where money is: the same 665 moved through the two channels');

        // The balance sheet counts it once: the account, not its channels again.
        $assets = collect(app(FinancialReportService::class)->balanceSheet($this->domain->name_slug)['assets'])->pluck('amount', 'key');
        $this->assertEquals(1665, $assets['ewallet']);
    }

    public function test_a_channel_with_no_account_is_on_the_balance_sheet_on_its_own(): void
    {
        $maya = PaymentCardType::query()->create(['domain' => $this->domain->name_slug, 'location_id' => $this->main->id, 'name' => 'Maya', 'kind' => 'ewallet', 'is_active' => true]);
        $this->line($maya, 'in', 300, 'sale_payment');

        $sheet = app(FinancialReportService::class)->balanceSheet($this->domain->name_slug);
        $this->assertEquals(300, collect($sheet['assets'])->firstWhere('key', 'ewallet')['amount']);
        $this->assertSame('Maya · Makati', collect($sheet['accounts'])->firstWhere('is_channel', true)['name']);
    }

    public function test_an_expense_paid_from_the_account_comes_off_its_channel_at_the_expenses_store(): void
    {
        $account = FinancialAccount::createWithBalance($this->domain->name_slug, ['name' => 'BDO Savings', 'type' => 'bank'], 10000, today()->subDay()->toDateString(), $this->user->id);
        foreach ([$this->main, $this->branch] as $store) {
            PaymentCardType::query()->create(['domain' => $this->domain->name_slug, 'location_id' => $store->id, 'name' => 'BDO', 'kind' => 'bank', 'is_active' => true, 'financial_account_id' => $account->id]);
        }
        ExpenseCategory::ensureDefaults($this->domain->name_slug);

        $expense = app(ExpenseService::class)->create([
            'domain' => $this->domain->name_slug, 'location_id' => $this->branch->id,
            'expense_category_id' => ExpenseCategory::query()->forDomain($this->domain->name_slug)->value('id'),
            'amount' => 1200, 'expense_date' => today()->toDateString(), 'description' => 'Rent',
            'payment_method' => 'bank', 'financial_account_id' => $account->id, 'user_id' => $this->user->id,
        ]);

        $line = WalletCashMovement::query()->findOrFail($expense->wallet_cash_movement_id);
        $this->assertSame($this->branch->id, (int) $line->location_id, 'the SM Mall BDO channel, not Makati\'s');
        // Counted once: through the channel, not again as "paid from the account".
        $this->assertEquals(8800, $account->fresh()->balanceOn(today()->toDateString()));
    }

    public function test_assets_and_loans_links_both_stores_channels_to_an_account(): void
    {
        $ids = collect([$this->main, $this->branch])->map(fn ($s) => PaymentCardType::query()->create([
            'domain' => $this->domain->name_slug, 'location_id' => $s->id, 'name' => 'BDO', 'kind' => 'bank', 'is_active' => true,
        ])->id)->all();
        $wallet = PaymentCardType::query()->create(['domain' => $this->domain->name_slug, 'location_id' => $this->main->id, 'name' => 'GCash', 'kind' => 'ewallet', 'is_active' => true]);
        $url = fn (string $name, array $p = []) => route('domains.'.$name, ['domain' => $this->domain->name_slug, ...$p]);

        // A GCash channel can't pay into a bank account.
        $this->actingAs($this->user)->post($url('finance.accounts.store'), ['name' => 'BDO Savings', 'type' => 'bank', 'channel_ids' => [$wallet->id]])
            ->assertSessionHasErrors('channel_ids.0');

        $this->actingAs($this->user)->post($url('finance.accounts.store'), ['name' => 'BDO Savings', 'type' => 'bank', 'channel_ids' => $ids, 'balance' => 100])
            ->assertSessionHasNoErrors();
        $account = FinancialAccount::query()->where('domain', $this->domain->name_slug)->sole();
        $this->assertEqualsCanonicalizing($ids, $account->channels()->pluck('id')->all());

        // Unlinking one store's channel from the account.
        $this->actingAs($this->user)->put($url('finance.accounts.update', ['account' => $account->id]), ['name' => 'BDO Savings', 'type' => 'bank', 'is_active' => true, 'channel_ids' => [$ids[0]]])
            ->assertSessionHasNoErrors();
        $this->assertSame([$ids[0]], $account->channels()->pluck('id')->all());
    }
}
